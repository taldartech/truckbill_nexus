# CI #230 Recovery Register

**Latest CI run:** https://github.com/taldartech/truckbill_nexus/actions/runs/48715005662  
**Recovery baseline HEAD:** `dbee74d516a7a0d57a2d9ba82e3ceda28efd1b35`  
**Prior run (fixture eligibility):** https://github.com/taldartech/truckbill_nexus/actions/runs/48543038376 — HEAD `9c358c96337cc7be668fbc84088a4efa4bf74423`

| Run         | Jobs (summary)                                                                                               |
| ----------- | ------------------------------------------------------------------------------------------------------------ |
| 48543038376 | PostgreSQL FAIL (3) · Partload Playwright FAIL (3) · MySQL PASS · Fleet P10 PASS                             |
| 48715005662 | Pest green · Partload Playwright payment-dialog poll FAIL · Fleet P10 locator FAIL (addressed in this batch) |

---

## 1. PostgreSQL — FtlInvoiceConflictException × 3 (run 48543038376)

| #   | Test                                                    | Failure                                                          | Root cause                                                                                                               | Correction                                                                      | Verification                        |
| --- | ------------------------------------------------------- | ---------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------ | ------------------------------------------------------------------------------- | ----------------------------------- |
| 1   | `ComprehensiveFinancialIntegrityRegressionTest` FIN-001 | `FtlInvoiceConflictException` at `FtlInvoiceEligibility.php:106` | Fixture used Partload **To Pay**; unified FTL eligibility is **To-Be-Billed only**. Intent is invoice/payment **dates**. | LR created as `ToBeBilled`.                                                     | **PASS** PG `:5433` + MySQL `:3307` |
| 2   | Same file FIN-003                                       | Same on invoice create                                           | One To Pay LR used for duplicate-DR **and** invoice overpayment.                                                         | Split: To Pay for duplicate DR; separate TBB for invoice + overpayment.         | **PASS** PG + MySQL                 |
| 3   | `OperationalGapClosureTest` Partload journey            | Ineligible bilty when invoicing `[toPay, tbb]`                   | Due-DR To Pay + TBB on one invoice; eligibility correctly rejects To Pay.                                                | Invoice only TBB; assert To Pay create throws; duplicate guard on invoiced TBB. | **PASS** PG + MySQL                 |

**Policy:** Eligibility rules were **not** relaxed. List + create share `FtlInvoiceEligibility`.

---

## 2. Partload Playwright — payment confirmation stuck (runs 48543038376, 48715005662)

| Spec                        | Location               | Failure                                                  | Root cause                                                                                                                                                                                                                               | Correction                                                                                                                                                                                                                                      | Verification                         |
| --------------------------- | ---------------------- | -------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------ |
| `complete-workflow.spec.ts` | `partload-workflow.ts` | Dialog stuck after confirm (poll / `toBeHidden` timeout) | POST `/payments` **succeeded**. Invoice panel `key={balance_due}` remounts; Inertia Form callbacks on unmounted form never ran → `confirmOpen` stuck. Earlier helper polled dialog **`open` attribute** and treated presence as success. | `broker/invoices/show.tsx`: close on `paymentCount` / `balanceKey` change **and** `onSuccess`; NumericInput controlled amounts for Fill Net/TDS. `partload-workflow.ts`: **`expect.poll` until dialog hidden** (or surface confirmation-error). | Local Playwright re-run (this batch) |
| `ptl-certification.spec.ts` | Same helper            | Same                                                     | Same                                                                                                                                                                                                                                     | Same                                                                                                                                                                                                                                            | Local Playwright re-run (this batch) |

---

## 3. Partload Playwright — Quick Add layout (run 48543038376)

| Spec                        | Location                                 | Failure                                    | Root cause                                                    | Correction                                                                                           | Verification                         |
| --------------------------- | ---------------------------------------- | ------------------------------------------ | ------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------- | ------------------------------------ |
| `ptl-ui-layout.spec.ts:152` | `assertQuickAddAligned` + goods selector | Missing `@data-quick-add-control` ancestor | Goods/Package Type use header “+ Add” without shared wrapper. | Mark shells with `data-quick-add-control`; assert Add above input, right-aligned, full-width select. | Local Playwright re-run (this batch) |

---

## 4. Fleet Phase 10 Playwright — NumericInput locators (run 48715005662)

| Spec                                        | Failure                     | Root cause                                                                                                        | Correction                                                                                             | Verification                  |
| ------------------------------------------- | --------------------------- | ----------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------ | ----------------------------- |
| `fleet-assets-phase10-transactions.spec.ts` | Numeric fields not fillable | Job-card / purchase flows targeted `input[type="number"]`; app uses `NumericInput` (`type="text"` + `inputmode`). | Locators union `input[inputmode="decimal"]`, `input[inputmode="numeric"]`, and legacy `type="number"`. | Fleet P10 spec (this batch)   |
| Shared component                            | Missing stable hooks        | Playwright could not target amount fields reliably.                                                               | `NumericInput` forwards optional **`data-testid`** to the underlying input.                            | Component + e2e where applied |

---

## 5. Jobs preserved

| Job                             | #230 (48543038376)          | #48715005662 / post-fix                                   |
| ------------------------------- | --------------------------- | --------------------------------------------------------- |
| PostgreSQL Feature/LegacyParity | 2084 pass / 3 fail / 3 skip | Eligibility fixture corrections **PASS** (focused reruns) |
| MySQL                           | Pass                        | Focused recovered cases **PASS** on disposable `:3307`    |
| Pest (unit/feature)             | —                           | **Green** on `dbee74d5`                                   |
| playwright-partload             | 7 pass / 3 fail             | Payment dialog poll + invoice close fixes (this batch)    |
| playwright-fleet-phase10        | Pass on 48543038376         | NumericInput locator alignment (this batch)               |

---

## 6. Status (HEAD `dbee74d5` + this batch)

| Item                                   | Status                                                    |
| -------------------------------------- | --------------------------------------------------------- |
| Root-cause analysis                    | Done                                                      |
| Eligibility test corrections           | Done (fixtures only)                                      |
| Payment dialog remount race            | Done (`balanceKey` + `paymentCount` + `onSuccess`)        |
| E2E poll until dialog hidden           | Done (`submitBrokerInvoicePayment`)                       |
| Quick Add control markers + assertions | Done (prior batch)                                        |
| Fleet Phase 10 NumericInput locators   | Done                                                      |
| `NumericInput` `data-testid` forward   | Done                                                      |
| Partload DR / bilty register UI parity | Done (this batch — see `PARTLOAD_UI_CORRECTION_REGISTER`) |
| Full `ci:preflight`                    | Pending final validation                                  |
