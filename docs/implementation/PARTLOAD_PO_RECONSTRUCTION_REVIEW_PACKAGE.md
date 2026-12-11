# Partload Reconstruction — Product Owner Review Package

**Engineering status:** LOCALLY PARTIAL — core workflow corrections implemented; full browser/print visual acceptance and remaining fields still open.  
**Product Owner acceptance:** **Not claimed.**  
**Baseline before batch:** `a1cd0bf344dead1d845fdf4d02b82761f3be66aa`  
**Authority:** `PARTLOAD_AUTHORITATIVE_LEGACY_WORKFLOW.md`, `PARTLOAD_AUTHORITATIVE_SCREEN_MAPPING.md`, `PARTLOAD_WORKFLOW_MISALIGNMENT_REGISTER.md`

## How to open reconstructed screens (demo workspace)

| Screen                       | Nexus route                                                         |
| ---------------------------- | ------------------------------------------------------------------- |
| Bilty                        | `/partload/bilties`                                                 |
| Loading Report               | `/partload/loading-reports/create`                                  |
| Challan                      | `/partload/challans` (create defaults to Dispatch / In Transit)     |
| Main Challan                 | `/partload/main-challans`                                           |
| Inward (electronic / manual) | `/partload/inwards/create` · `/partload/inwards/create?mode=manual` |
| Delivery Receipt             | `/partload/delivery-receipts` (inward delivery GR only)             |
| Invoices                     | `/invoices/ftl` (also under Transactions — Partload)                |

Demo fixtures: `LocalDemoWorkspaceSeeder` Partload company (no credentials in this package).

## Corrected vs previous Nexus (summary)

| Operation        | Legacy                             | Previous Nexus                   | Corrected Nexus                          | Verification                |
| ---------------- | ---------------------------------- | -------------------------------- | ---------------------------------------- | --------------------------- |
| Navigation       | Ops + Transactions                 | Mixed Partload ops               | Ops + Transactions — Partload            | Code                        |
| Challan save     | Bilty In Transit                   | Draft until Dispatch             | Default dispatch on create               | Pest Feature/Partload 28/28 |
| Inward           | Manual typed challan               | FK-only                          | Electronic + Manual modes                | Pest + UI                   |
| Disposition      | vs branch station                  | vs challan header                | vs receiving branch stations             | Service                     |
| Delivery Receipt | Inward GR only; no Delivered write | Local pending + Delivered        | Inward-only; no Delivered write          | Pest                        |
| TBB invoice      | Consignor party                    | billing_customer + delivered CTA | Consignor/billing; CTA without Delivered | Pest                        |

## Remaining for PO / engineering

1. Challan **Delivery At** field (PL-WF-015).
2. Full browser screenshot package (legacy runnable stack still Pending).
3. Fresh print visual regeneration after workflow changes.
4. Playwright complete-workflow re-cert after reconstruction.
5. `composer ci:preflight` on disposable `:5433` (container `nexus-pg-test-5433`, password `secret` per `tests/bootstrap.php`).
6. Explicit Product Owner acceptance.

## Evidence distinction

| Layer                      | Status                                         |
| -------------------------- | ---------------------------------------------- |
| Engineering implementation | Partial → core findings Corrected              |
| Functional parity (Pest)   | Feature/Partload **28/28** on PG `:5433`       |
| Visual parity              | Pending                                        |
| Responsive verification    | Deferred (out of this assignment scope per PO) |
| Product Owner acceptance   | **Pending**                                    |
