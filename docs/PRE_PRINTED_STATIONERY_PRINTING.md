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
    },
    "print_offset": {
        "offset_x_mm": 0,
        "offset_y_mm": 0
    }
}
```

Coordinates are **millimetres from the top-left of each copy’s local origin**, then shifted by copy offsets, simple `print_offset`, and optional named calibration.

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

## 4. Owner Panel UX (simplified three-step)

Owner nav → **Stationery Layouts** (`/management/stationery-layouts`):

### Register

- Primary columns only: Layout Name, Document Type, Paper Size, Copies, Default, Status, Actions.
- Primary action: **Edit layout**. Preview, Test print, Duplicate, Export, Set as default, Activate/Deactivate, Delete live in the secondary menu.
- Calibration profiles and Import are under **Advanced** (not inline on the register).
- **No customer-specific seed buttons** in shared UI.

### New Layout dialog

- Name, document type, paper size (A4/A5/custom), width/height mm (custom only), copies 1–4, optional default branch.
- Optional **Start from sample example (Sample — Partload Bilty)** — generic dual-copy fixture only.

### Designer (three steps)

1. **Paper setup** — name, document type, paper size, orientation, copies, optional stationery background upload. Suggested copy arrangement from paper size + copy count (editable).
2. **Place fields** — two-panel workspace: searchable field palette + field groups (Goods, Charges, Consignor, Consignee, Freight Summary) on the left; full stationery preview with drag/resize, sample values, zoom / Fit to page in the centre. Compact contextual toolbar (font size, bold, alignment, delete) when a field is selected. **Apply to all copies** replicates placements. Exact mm coordinates, fonts, overflow, grid/snap, calibration profiles, import/export live under **Advanced settings**.
3. **Test & save** — Preview / Test print, simple left/right/up/down print alignment (`layout_json.print_offset`, merged with optional named calibration at render), Save, optional Set as default.

Screenshots (2026-12-15 simplify verification):

- `docs/assets/stationery-register-after.png` — slim register
- `docs/assets/stationery-designer-paper-setup.png` — step 1 Paper
- `docs/assets/stationery-designer-after.png` — step 2 Place fields
- `docs/assets/stationery-designer-test-save.png` — step 3 Test & save
- `docs/assets/bilty-one-click-print.png` — bilty Print with default layout

## 5. Branch print integration (Partload Bilty)

Daily operator path when a default stationery layout is assigned: **Open Bilty → Print** (one primary action). The default layout and saved `print_offset` are applied automatically. **Change print layout** / Standard print remain available when needed.

Resolution order:

1. Operator-selected stationery layout (Change print layout), or
2. Branch assignment default, or
3. Company assignment default, else
4. Standard template path (existing) via `branch.documents.pdf`.

Data-only PDF: `branch.documents.stationery-pdf` → `StationeryDocumentPdfController`.  
Modes coexist. Existing Print Ask / printed-status behaviour preserved. Printing does not create bilty/accounting rows.

## 6. Generic sample template

Optional example name: **Sample — Partload Bilty** (`StationeryLayoutService::samplePartloadBiltyLayoutJson()`).

- Two generic copies: **Copy 1** / **Copy 2** (operators rename as needed).
- Illustrative field/goods-region coordinates only — measure physical stationery before production.
- Not auto-created for every company; not exposed as a global customer-named seed.

## 7. Security

- Owner-only mutate; company tenant FKs; branch assignment must belong to company.
- Background files: validated MIME/size; company-scoped `StoredFile`.
- No executable expressions in layout JSON.
- Soft delete; audit via existing AuditedTransaction patterns where mutations are transactional.

## 8. Verification gates

| Gate                                                             | Status                                                                  |
| ---------------------------------------------------------------- | ----------------------------------------------------------------------- |
| Architecture + schema                                            | Done                                                                    |
| Domain services + data-only PDF (mm MediaBox, no branding text)  | Pest `StationeryLayoutAndPdfTest` / `StationeryLayoutOwnerAndPrintTest` |
| Customer-neutral sample (no Tirupati seed route)                 | Pest + browser                                                          |
| Simplified three-step designer + slim register + one-click print | Browser + Pest (print_offset) — see simplify commits below              |
| Physical printer alignment on measured stationery                | **Not certified** until real test print on measured forms               |

### UI root cause (previous designer)

Nested Owner shell padding + non-fullscreen page layout left a short clipped canvas and large empty bands; calibration sat as an unstructured form under the register; a customer-named seed action appeared globally. The simplify pass hides technical controls behind Advanced and uses directional print alignment instead of requiring calibration literacy for the basic path.

## 9. Configuration user guide (short)

1. Owner → Stationery Layouts → select company.
2. **New layout** → Paper setup (size, orientation, copies, optional background) → Continue.
3. **Place fields** → drag fields or insert a field group; use Apply to all copies when needed; Advanced only if exact mm / fonts required.
4. **Test & save** → Preview / Test print → nudge alignment with arrows → Save → Set as default.
5. Daily: Branch → Partload Bilty → **Print** (default stationery) → **Actual Size / 100%**. Use Change print layout only when switching templates.

## 10. Remaining limitations

- Physical alignment not certified (sample coordinates ≠ measured sheet).
- Region (goods/charges) advanced column editing remains under Advanced / sample JSON; basic groups place sensible defaults.
- Formal Playwright journey still Pending (manual browser verification completed).
- Other document types (Broker/OwnFleet/Challan/Invoice) not enabled in field registry yet.
- Advanced crop/rotate UI for backgrounds is basic (opacity + replace/remove).

## 11. Commit hashes

| Milestone                                   | SHA        |
| ------------------------------------------- | ---------- |
| Architecture doc                            | `4d2bba92` |
| Storage / domain / Pest                     | `d8b320ac` |
| Owner designer + stationery PDF             | `7bdf4136` |
| Partload bilty print integration            | `2ec4d240` |
| Docs / parity matrix                        | `a04a29e1` |
| Remove customer-specific refs               | `7564de69` |
| Redesign layout register                    | `1bd8b8eb` |
| Reconstruct full-screen designer            | `dfc66823` |
| Persist print_offset + layout_json save fix | `7dbeb614` |
| Simplify three-step designer                | `372f2457` |
| Simplify layout register                    | `1f76661f` |
| One-click default bilty print               | `326e6aa5` |
| Simplify experience Pest coverage           | `edfd1962` |
| Docs: simplified configuration guide        | pending    |
