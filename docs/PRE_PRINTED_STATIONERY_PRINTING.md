# Pre-Printed Stationery Printing

**Status:** Implemented for Partload Bilty (physical printer alignment **not** certified)  
**Date:** 2026-12-15  
**Governing intent:** Configurable data-only printing onto customer-owned pre-printed stationery without customer-specific hardcoding.

## 1. Relationship to existing print architecture

TruckBill already has:

| Layer                                                          | Role                                                            |
| -------------------------------------------------------------- | --------------------------------------------------------------- |
| `config/print_templates.php` + `PrintTemplateRegistry`         | Catalog of **standard** HTML/Inertia layout variants            |
| `print_template_configurations`                                | Company/branch default **standard** template key, paper, copies |
| `DocumentPrintDataProvider` + `DocumentPrintAttachmentService` | Authoritative document payloads + PDF/email/WhatsApp            |
| `UnifiedPdfRenderer`                                           | Pure-PHP PDF-1.4 for standard operational attachments           |

**Pre-printed stationery** is a **parallel printing mode**, not a replacement for standard templates:

- **Standard** — full branded document (existing path unchanged).
- **Data-Only** — absolute millimetre placement of registry fields only; no branding, borders, labels, or stationery background in the PDF.

Shared pieces reused: document type enum, owner authorization patterns, `StoredFile` / `PrivateFileService` for reference backgrounds, Partload bilty data from `DocumentPrintDataProvider`, FreeSans fonts already embedded by `UnifiedPdfRenderer`.

## 2. Domain model

### Tables

1. `print_stationery_layouts` — named layout for a `document_type` (initially `partload_bilty`).
2. `print_stationery_layout_assignments` — company / optional branch default + active assignment.
3. `print_calibration_profiles` — per-company named offset/scale; applied at render time without mutating layout coordinates.

Layout geometry lives in validated JSON (`layout_json`) with `schema_version`. Soft deletes preserve historical integrity.

### Layout JSON (schema v1)

```json
{
    "schema_version": 1,
    "paper": {
        "size": "custom",
        "width_mm": 210,
        "height_mm": 148,
        "orientation": "landscape"
    },
    "copies": [
        {
            "key": "consignee",
            "name": "Consignee Copy",
            "offset_x_mm": 0,
            "offset_y_mm": 0,
            "width_mm": 210,
            "height_mm": 74
        },
        {
            "key": "driver",
            "name": "Driver Copy",
            "offset_x_mm": 0,
            "offset_y_mm": 74,
            "width_mm": 210,
            "height_mm": 74
        }
    ],
    "fields": [
        {
            "id": "f1",
            "field_key": "gr_number",
            "copy_key": "consignee",
            "x_mm": 150,
            "y_mm": 12,
            "width_mm": 40,
            "height_mm": 6,
            "font_family": "FreeSans",
            "font_size_pt": 10,
            "font_weight": "bold",
            "align": "left",
            "valign": "middle",
            "wrap": false,
            "overflow": "warn",
            "visible": true
        }
    ],
    "regions": [
        {
            "id": "goods",
            "type": "goods_rows",
            "copy_key": "consignee",
            "x_mm": 10,
            "y_mm": 40,
            "row_height_mm": 5,
            "max_rows": 6,
            "columns": [
                {
                    "field_key": "packages",
                    "x_mm": 10,
                    "width_mm": 12,
                    "align": "center"
                },
                {
                    "field_key": "goods_description",
                    "x_mm": 24,
                    "width_mm": 70,
                    "align": "left",
                    "wrap": true
                },
                {
                    "field_key": "charged_weight_kg",
                    "x_mm": 100,
                    "width_mm": 18,
                    "align": "right"
                },
                {
                    "field_key": "freight_rate",
                    "x_mm": 120,
                    "width_mm": 16,
                    "align": "right"
                },
                {
                    "field_key": "line_freight",
                    "x_mm": 160,
                    "width_mm": 22,
                    "align": "right"
                }
            ]
        }
    ],
    "reference": {
        "opacity": 0.35,
        "rotation_deg": 0,
        "crop": null
    }
}
```

Coordinates are **millimetres from the top-left of each copy’s local origin**, then shifted by copy offsets and calibration.

### Field registry

`StationeryFieldRegistry` exposes allow-listed keys per document type. Templates may only reference registry keys — never raw columns or expressions.

Partload Bilty weights are always **KG** (`ADV-WEIGHT-KG`).

## 3. Rendering

`StationeryDataOnlyPdfRenderer`:

- Sets page box to exact `width_mm` × `height_mm`.
- Draws text only (no background image XObject in production data-only PDFs).
- Applies calibration: `x' = offset_x + x * scale_x`, same for y.
- Emits overflow warnings in the API response / designer; does not silently drop data or invent extra stationery sheets without policy.
- Test/calibration marks are opt-in and never enabled on production print.

## 4. Owner Panel UX

Owner nav → **Stationery Layouts** (`/management/stationery-layouts`):

- List / create / edit / duplicate / archive / set default / assign branch.
- Visual designer: field palette | canvas (mm, snap, zoom, multi-select, undo/redo) | properties.
- Reference background upload via `PrivateFileService` (design/preview only; never embedded in data-only PDF).
- Calibration profiles (offset/scale) saved per company; applied at render time only.
- Import / export JSON (no transaction data, no credentials).
- **Seed Tirupati provisional** creates a company-scoped layout from fixture JSON.

## 5. Branch print integration (Partload Bilty)

`partload/bilties/print` offers Standard vs Pre-printed stationery mode when layouts exist.

Print actions resolve:

1. Operator-selected stationery layout (+ optional calibration), or
2. Branch assignment default, or
3. Company assignment default, else
4. Standard template path (existing) via `branch.documents.pdf`.

Data-only PDF: `branch.documents.stationery-pdf` → `StationeryDocumentPdfController`.  
Modes coexist. Existing Print Ask / printed-status behaviour preserved. Printing does not create bilty/accounting rows.

## 6. Tirupati Road Lines provisional template

Company-scoped layout name: **Tirupati Road Lines — Partload Bilty** (`layout_json.provisional = true`).

- Two copies: Consignee + Driver (vertical stack on one sheet ≈ 210×148 mm provisional).
- Fields mapped to GR No., Date, From, To, parties, GSTINs, nags/goods/weight/rate/amount, PM, GST Payable By.
- Coordinates are **provisional** from visual reference — require physical measurement + test print before production certification.
- No Tirupati branding hardcoded in shared PHP/TS; only fixture JSON from `StationeryLayoutService::tirupatiProvisionalLayoutJson()`.

## 7. Security

- Owner-only mutate; company tenant FKs; branch assignment must belong to company.
- Background files: validated MIME/size; company-scoped `StoredFile`.
- No executable expressions in layout JSON.
- Soft delete; audit via existing AuditedTransaction patterns where mutations are transactional.

## 8. Verification gates

| Gate                                                            | Status                                                                  |
| --------------------------------------------------------------- | ----------------------------------------------------------------------- |
| Architecture + schema                                           | Done                                                                    |
| Domain services + data-only PDF (mm MediaBox, no branding text) | Pest `StationeryLayoutAndPdfTest` / `StationeryLayoutOwnerAndPrintTest` |
| Owner CRUD, Tirupati seed, export/import, default assignment    | Pest feature coverage                                                   |
| Owner designer + Partload print mode UI                         | Implemented; formal Playwright Pending                                  |
| Physical printer alignment on measured stationery               | **Not certified** until real test print on measured forms               |

## 9. Configuration user guide (short)

1. Owner → Stationery Layouts → select company.
2. Seed Tirupati provisional **or** create blank layout → open designer.
3. Upload reference scan (optional), drag registry fields, set mm coordinates / fonts.
4. Configure copies (Duplicate layout → new copy for Driver/Consignee stacks).
5. Save → Set as default (company or branch) → Test print with calibration marks on blank paper.
6. Create a calibration profile for each workstation/printer; apply offsets without editing the template.
7. Branch → Partload Bilty → Print → choose Pre-printed stationery → Open data-only PDF → print at **Actual Size / 100%**.

## 10. Remaining limitations

- Physical alignment not certified (photograph ≠ measured sheet).
- Designer lacks full ruler ticks / crop UI maturity; region editing is JSON-backed (goods/charges regions ship in Tirupati fixture).
- Formal Playwright journey Pending.
- Other document types (Broker/OwnFleet/Challan/Invoice) not enabled in field registry yet.

## 11. Commit hashes

| Milestone                        | SHA        |
| -------------------------------- | ---------- |
| Architecture doc                 | `4d2bba92` |
| Storage / domain / Pest          | `d8b320ac` |
| Owner designer + stationery PDF  | `7bdf4136` |
| Partload bilty print integration | `2ec4d240` |
| Docs / parity matrix             | `a04a29e1` |
