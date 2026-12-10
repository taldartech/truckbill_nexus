# CI #230 Recovery Register

**CI run:** https://github.com/taldartech/truckbill_nexus/actions/runs/48543038376  
**Baseline HEAD:** `9c358c96337cc7be668fbc84088a4efa4bf74423`  
**Jobs:** PostgreSQL FAIL (3) · Partload Playwright FAIL (3) · MySQL PASS · Fleet Phase 10 Playwright PASS

---

## 1. PostgreSQL — FtlInvoiceConflictException × 3

| #   | Test                                                    | Failure                                                          | Root cause                                                                                                               | Correction                                                                      | Verification                        |
| --- | ------------------------------------------------------- | ---------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------ | ------------------------------------------------------------------------------- | ----------------------------------- |
| 1   | `ComprehensiveFinancialIntegrityRegressionTest` FIN-001 | `FtlInvoiceConflictException` at `FtlInvoiceEligibility.php:106` | Fixture used Partload **To Pay**; unified FTL eligibility is **To-Be-Billed only**. Intent is invoice/payment **dates**. | LR created as `ToBeBilled`.                                                     | **PASS** PG `:5433` + MySQL `:3307` |
| 2   | Same file FIN-003                                       | Same on invoice create                                           | One To Pay LR used for duplicate-DR **and** invoice overpayment.                                                         | Split: To Pay for duplicate DR; separate TBB for invoice + overpayment.         | **PASS** PG + MySQL                 |
| 3   | `OperationalGapClosureTest` Partload journey            | Ineligible bilty when invoicing `[toPay, tbb]`                   | Due-DR To Pay + TBB on one invoice; eligibility correctly rejects To Pay.                                                | Invoice only TBB; assert To Pay create throws; duplicate guard on invoiced TBB. | **PASS** PG + MySQL                 |

**Policy:** Eligibility rules were **not** relaxed. List + create share `FtlInvoiceEligibility`.

---

## 2. Partload Playwright — payment confirmation stuck

| Spec                           | Location                                   | Failure                          | Root cause                                                                                                                                                     | Correction                                                                                                                                              | Verification                         |
| ------------------------------ | ------------------------------------------ | -------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------ |
| `complete-workflow.spec.ts:20` | `partload-workflow.ts` dialog `toBeHidden` | Dialog visible 30s after confirm | POST `/payments` **succeeded**. Form `key={invoice.balance_due}` remounts; Inertia callbacks on unmounted Form never run → `confirmOpen` + `submitting` stuck. | `useEffect` closes confirmation when `balance_due` changes; harden Form `onSuccess`/`onError`; NumericInput controlled amounts with Fill Net/TDS state. | Local Playwright re-run (this batch) |
| `ptl-certification.spec.ts:25` | Same helper                                | Same                             | Same                                                                                                                                                           | Same                                                                                                                                                    | Local Playwright re-run (this batch) |

---

## 3. Partload Playwright — Quick Add layout

| Spec                        | Location                                 | Failure                                    | Root cause                                                    | Correction                                                                                           | Verification                         |
| --------------------------- | ---------------------------------------- | ------------------------------------------ | ------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------- | ------------------------------------ |
| `ptl-ui-layout.spec.ts:152` | `assertQuickAddAligned` + goods selector | Missing `@data-quick-add-control` ancestor | Goods/Package Type use header “+ Add” without shared wrapper. | Mark shells with `data-quick-add-control`; assert Add above input, right-aligned, full-width select. | Local Playwright re-run (this batch) |

---

## 4. Jobs preserved

| Job                             | #230                        | Post-fix                                                        |
| ------------------------------- | --------------------------- | --------------------------------------------------------------- |
| PostgreSQL Feature/LegacyParity | 2084 pass / 3 fail / 3 skip | Focused recovered cases **PASS** (8-worker filter + full files) |
| MySQL                           | Pass                        | Focused recovered cases **PASS** on disposable `:3307`          |
| playwright-partload             | 7 pass / 3 fail             | See local re-run result                                         |
| playwright-fleet-phase10        | Pass                        | Unchanged                                                       |

---

## 5. Status

| Item                                   | Status                                                      |
| -------------------------------------- | ----------------------------------------------------------- |
| Root-cause analysis                    | Done                                                        |
| Eligibility test corrections           | Done (fixtures only)                                        |
| Payment dialog remount race            | Done                                                        |
| Quick Add control markers + assertions | Done                                                        |
| Focused Pest PG                        | **PASS** (11 tests / 110 assertions including Main Challan) |
| Focused Pest MySQL `:3307`             | **PASS** (11 tests)                                         |
| Eight-worker PG filter                 | **PASS**                                                    |
| Partload Playwright recovered specs    | See terminal / acceptance report                            |
| Full `ci:preflight`                    | Pending final validation                                    |
