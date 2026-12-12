# Partload Legacy Reconstruction Register

**Baseline Nexus HEAD:** `dbee74d516a7a0d57a2d9ba82e3ceda28efd1b35`  
**Working code tip (local, ahead of `origin/main` by 10):** `d5c98f2113df12ccd84a312005f1b8c49ef3b07a`  
**Legacy (read-only):** `/Users/ttc/Sites/truckbill/_legacy_refs/truckbill_partload`  
**CI at start:** Pest/MySQL green on baseline; Playwright Partload + Fleet Phase 10 failing  
**Status:** Reconstruction **corrected in code**; local Pest/Playwright recovery verified on tip — **7/7** Partload print formats have populated Nexus PDFs under `storage/app/e2e/partload-legacy-reconstruction/print/` (6 with legacy side-by-side); bilty register polish and PO visual sign-off **Pending** (`PARTLOAD_PRINT_FORMAT_MAPPING.md`)

## Authority hierarchy

1. Explicit Product Owner requirements
2. Actual legacy Partload operations and screens
3. Approved Nexus security / subscription / financial / architecture
4. Approved modern Nexus UX (Searchable Select, NumericInput, Quick Add, confirmations)

Historical certification docs are claims to verify, not proof of parity.

## Legacy operational model (verified)

Hub-and-spoke **station** graph. **Main Challan is optional.** Challans load **own Bilties and/or inward forward GR lines**. Delivery Receipt applies to **inward `disposition=delivery` GR lines**. Origin Bilty `Delivered` can be set without DR. TBB invoicing is **independent of movement** (eligibility may allow invoicing after dispatch in Nexus unified rules — approved intentional difference vs forcing DR first).

### Payment terms (legacy)

| Term   | Collection                  | Invoice                                      |
| ------ | --------------------------- | -------------------------------------------- |
| Paid   | At booking (cash/bank)      | Not TBB credit invoice                       |
| To Pay | At delivery (DR)            | Not ordinary credit invoice for same freight |
| TBB    | Customer invoice + receipts | Eligible billed freight                      |
| FOC    | Zero freight                | N/A                                          |

### Navigation (legacy)

OPERATIONS: Bilties, Loading Reports, Challans, Main Challans  
TRANSACTIONS: Inward, Delivery Receipts, Invoices  
Shortcuts: F9 Bilty, F7 Challan, F8 Main, F5 Inward, F6 DR

## Side-by-side discrepancy matrix (PO-visible)

| Legacy screen                                     | Previous Nexus difference                                  | Classification                                      | Correction status                                                                                                                                                             |
| ------------------------------------------------- | ---------------------------------------------------------- | --------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Bilty Create (5 numbered sections, Payment first) | Shared FTL `Lrf*` chrome; different section order          | Incorrect UI                                        | Corrected — Partload bilty form sections (numbered; Payment first; bilty #/date in booking header)                                                                            |
| Bilty Register columns                            | Partial column/action polish                               | Partial parity                                      | Pending                                                                                                                                                                       |
| Challan Create (Bilty + Inward rows, Select All)  | Combined selection present; UX polish gaps                 | Incorrect UI / partial                              | **Corrected** — numbered sections (route → loading → charges → remark); station filter + Select All on visible rows; Booking/Crossing type column; To Account in charges only |
| Main Challan (optional)                           | Forced via primary CTA earlier; To Account removed from MC | Partial / intentional                               | **Corrected** — draft challan primary no longer forces MC; secondary Create Main Challan link; consolidated pkgs/weight                                                       |
| Loading Report                                    | Exists (stateless print)                                   | Partial parity                                      | Populated legacy+Nexus PDFs — `storage/app/e2e/partload-legacy-reconstruction/print/15-*`; visual PO sign-off **Pending**                                                     |
| Inward (disposition delivery/forward)             | Create/show only; bilty CTA omitted challan_id             | Incorrect workflow                                  | **Corrected** — `challan_id` prefill sync; delivery vs forward labels clarified                                                                                               |
| Delivery Receipt                                  | Present                                                    | Partial parity                                      | **Corrected** — create/show aligned with inward delivery lines + To Pay collection; print `13-*` populated; visual PO **Pending**                                             |
| Partload Invoice UI                               | Folded into unified FTL Customer Invoice (“Memo/POD”)      | Approved intentional backend; Incorrect UI language | **Corrected** — Partload-only copy on FTL create/edit; invoice show “Reference” column when all lines Partload                                                                |
| Customer Payment                                  | Unified broker invoice payments                            | Approved intentional                                | **Corrected** — payment confirm remount + poll fix; local Playwright recovery on tip (`CI_230_RECOVERY_REGISTER.md`)                                                          |
| Reports / ledgers                                 | 3 report types vs legacy ledgers                           | Missing / Deferred                                  | Partial reports; Phase 11 analytics deferred                                                                                                                                  |

## Approved intentional differences

| Topic           | Decision                                                                                    |
| --------------- | ------------------------------------------------------------------------------------------- |
| Invoice storage | Unified `broker_invoices` + FTL eligibility — **do not** restore `partload_invoices` tables |
| TBB eligibility | To-Be-Billed only for unified invoice; Paid/To Pay settle via booking/DR                    |
| UX components   | Searchable Select, NumericInput, green header Quick Add, ConfirmationDialog                 |
| Subscription    | Base Partload without requiring unpurchased Challan/Inward add-ons                          |
| Driver          | Nexus party driver master (legacy free-text driver_name)                                    |

## Workflow alternatives (must not force linear MC path)

1. Bilty → Challan → Dispatch → Inward → DR (no Main Challan)
2. Bilty → Challan → Main Challan → Dispatch → Inward → DR
3. Inward (external) → forward → Challan → …
4. Inward delivery disposition → DR only
5. TBB → Customer Invoice (+ Payment) without inventing Broker Memo/POD

## CI / environment (this batch)

| Issue                                                | Root cause                                                           | Correction                                                                                  |
| ---------------------------------------------------- | -------------------------------------------------------------------- | ------------------------------------------------------------------------------------------- |
| Payment dialog stays visible after successful POST   | E2E poll treated `open` as success; Form remount dropped `onSuccess` | Close on payment count / balance change; poll until `hidden` or throw on confirmation-error |
| Fleet Phase 10 `input[type=number]` / missing testid | NumericInput `type=text` did not forward `data-testid`               | Forward `data-testid`; e2e accepts `inputmode`                                              |
| Local goto timeouts                                  | Overloaded shared demo server                                        | Prefer dedicated disposable DB + healthy app URL for certification                          |

## Evidence roots

- `storage/app/e2e/partload-legacy-reconstruction/`
- `storage/app/e2e/partload-legacy-reconstruction/print/` — Partload print mapping evidence (`PRINT_EVIDENCE_MANIFEST.md`)
- `storage/app/e2e/global-ux-certification/`

## Print format reconstruction (2026-12-11)

| Format           | Legacy                                     | Nexus route                                          | Evidence prefix                         | Certification            |
| ---------------- | ------------------------------------------ | ---------------------------------------------------- | --------------------------------------- | ------------------------ |
| Bilty            | `bilties.print` / `prints/bilty.blade.php` | `branch.partload.bilties.print`                      | `10-partload-bilty-*`                   | Populated legacy + Nexus |
| Challan          | `challans.print`                           | `branch.partload.challans.print`                     | `11-partload-challan-*`                 | Populated legacy + Nexus |
| Main challan     | `main-challans.print`                      | `branch.partload.main-challans.print`                | `12-partload-main-challan-*`            | Populated legacy + Nexus |
| Delivery receipt | `delivery-receipts.print`                  | `branch.partload.delivery-receipts.print`            | `13-partload-delivery-receipt-*`        | Populated legacy + Nexus |
| Customer invoice | `invoices.print`                           | `branch.broker.invoices.print` (`partload` template) | `14-partload-invoice-*`                 | Populated legacy + Nexus |
| Loading report   | `loading-reports.print` (POST)             | `branch.partload.loading-reports.print`              | `15-partload-loading-report-*`          | Populated legacy + Nexus |
| Payment receipt  | _(none)_                                   | `branch.broker.invoices.payments.print`              | `16-partload-payment-receipt-nexus.pdf` | Nexus PDF only           |
