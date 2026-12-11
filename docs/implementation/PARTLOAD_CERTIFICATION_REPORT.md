# Partload Certification Report

**Reconstruction baseline HEAD:** `dbee74d516a7a0d57a2d9ba82e3ceda28efd1b35`  
**Working code tip:** `d5c98f2113df12ccd84a312005f1b8c49ef3b07a` (local branch **11** commits ahead of `origin/main`, including this certification docs commit)  
**Verdict:** **LOCALLY PARTIAL** — reconstruction, matrices, and local Pest/Playwright recovery verified on tip; **remaining:** full side-by-side legacy screenshots, populated print evidence, **~173** global product screens without per-screen browser certification, **remote CI not re-run** on new HEAD.  
**Phase 11:** Not started  
**No push performed**

## Overall verdict

| Dimension                                           | Status                                                                                                                                                                                                                                                 |
| --------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Legacy workflow / UI reconstruction                 | **Verified** in code + register (`PARTLOAD_LEGACY_RECONSTRUCTION_REGISTER.md`)                                                                                                                                                                         |
| Payment-term + status matrices                      | **Verified** (`PARTLOAD_PAYMENT_TERM_MATRIX.md`, `PARTLOAD_STATUS_TRANSITION_MATRIX.md`)                                                                                                                                                               |
| Partload-focused Pest (PG `:5433`)                  | **PASS** — 161 tests (`--filter=Partload`)                                                                                                                                                                                                             |
| MySQL focused disposable `:3307`                    | **PASS** — 9 tests                                                                                                                                                                                                                                     |
| Broker / OwnFleet / Unified Partload feature filter | **PASS** — 177 tests                                                                                                                                                                                                                                   |
| `composer ci:preflight` (`NEXUS_TEST_DB_PORT=5433`) | **PASS** (exit 0)                                                                                                                                                                                                                                      |
| Partload Playwright (`tests/e2e/partload/`)         | **LOCALLY PARTIAL (high confidence)** — 9/10 on `playwright-final.log` (confirmation failed); confirmation spec **1 passed** after fix (`playwright-confirm.log`); full **10/10** suite log (`playwright-suite-green.log`) **in progress** at doc pass |
| Populated print + legacy PDF side-by-side           | **Pending**                                                                                                                                                                                                                                            |
| Global UX screen matrix (~173 pending)              | **Pending** (`GLOBAL_UX_CERTIFICATION_REPORT.md`)                                                                                                                                                                                                      |
| Remote GitHub Actions on tip                        | **Not claimed**                                                                                                                                                                                                                                        |
| Phase 11                                            | **Not started**                                                                                                                                                                                                                                        |

## Snapshot

| Item                                                            | Status this batch                                                                                                                         |
| --------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------- |
| Legacy hub model + optional Main Challan                        | Documented and corrected in code (see register)                                                                                           |
| Bilty legacy section UI (numbered; Payment first)               | Corrected                                                                                                                                 |
| Challan workspace (sections, Select All, crossing/booking type) | Corrected                                                                                                                                 |
| Inward delivery vs forward + `challan_id` prefill               | Corrected                                                                                                                                 |
| Delivery Receipt + To Pay collection context                    | Corrected in code; populated print not certified                                                                                          |
| TBB via unified FTL customer invoice only                       | Reconciled (`PARTLOAD_PAYMENT_TERM_MATRIX.md`)                                                                                            |
| Payment-term + status-transition matrices                       | Authored/updated (`PARTLOAD_PAYMENT_TERM_MATRIX.md`, `PARTLOAD_STATUS_TRANSITION_MATRIX.md`)                                              |
| CI Playwright payment-dialog + inward path stability            | Fixed (`9a739c50`, `d5c98f21`); local recovery evidence under `partload-legacy-reconstruction/`                                           |
| Fleet `NumericInput` `data-testid`                              | Implemented (see `CI_230_RECOVERY_REGISTER.md`)                                                                                           |
| Responsive UX continuation                                      | `6d55abfb` on reconstruction branch                                                                                                       |
| Populated print / side-by-side PDF evidence                     | **Pending**                                                                                                                               |
| Per-screen browser matrix                                       | **~173** screens pending (`RESPONSIVE_UI_SCREEN_INVENTORY.md`; **~42** reviewed)                                                          |
| **Final HEAD (after docs commit)**                              | Branch **11** ahead of `origin/main`; code tip `d5c98f21`; docs commit `docs(certification): finalize partload reconstruction acceptance` |

## Verification (local, disposable DB)

| Command / scope                                         | Result            | Notes                                                     |
| ------------------------------------------------------- | ----------------- | --------------------------------------------------------- |
| Pest `--filter=Partload` (PG `NEXUS_TEST_DB_PORT=5433`) | **161 passed**    | Partload-focused regression slice                         |
| MySQL focused (`:3307`)                                 | **9 passed**      | CI recovery cases                                         |
| Pest Broker / OwnFleet / UnifiedPartload filter         | **177 passed**    | Cross-workflow feature slice                              |
| `composer ci:preflight` (`NEXUS_TEST_DB_PORT=5433`)     | **exit 0**        | Full local preflight green                                |
| Playwright `tests/e2e/partload/`                        | See verdict table | Logs in `storage/app/e2e/partload-legacy-reconstruction/` |

## Reconstruction batch — verified scope completed

Authoritative discrepancy/workflow log: `PARTLOAD_LEGACY_RECONSTRUCTION_REGISTER.md`.

| Area                              | Outcome                                                                                                                           |
| --------------------------------- | --------------------------------------------------------------------------------------------------------------------------------- |
| Operational workflow architecture | Hub-and-spoke stations; Main Challan **optional**; non-linear paths documented                                                    |
| Bilty create/edit                 | Legacy-style numbered sections; payment term first; booking header for bilty #/date                                               |
| Challan create                    | Numbered sections (route → loading → charges → remark); station filter + Select All; Booking/Crossing type; To Account in charges |
| Main Challan                      | Draft challan primary CTA no longer forces MC; secondary Create Main Challan; consolidated packages/weight                        |
| Inward                            | Delivery vs forward disposition; `challan_id` prefill from bilty CTA                                                              |
| Delivery Receipt                  | Create/show tied to inward delivery lines; To Pay collection semantics                                                            |
| Unified invoicing                 | Partload TBB on unified `broker_invoices` / FTL invoice UI copy; Paid/To Pay/FOC paths per payment-term matrix                    |
| Payment / E2E stability           | Payment confirm remount + poll semantics; inward/payment path stabilization on tip                                                |
| Documentation maps                | Legacy workflow map (`35526114`), financial reconciliation doc, print format mapping status                                       |

## Logical commits (reconstruction baseline → working tip)

1. `35526114` — `docs(partload): map actual legacy workflows and ui discrepancies`
2. `4de57407` — `refactor(partload): reconstruct operational workflow architecture`
3. `17ca685b` — `refactor(partload): align bilty and challan workspaces with legacy`
4. `11f667f8` — `refactor(partload): reconstruct inward and delivery operations`
5. `7a708eaf` — `fix(partload): reconcile payment terms and unified invoicing`
6. `c5ad2d2f` — `fix(ci): resolve remaining operational and environment regressions`
7. `6d55abfb` — `refactor(ux): complete remaining responsive screen corrections`
8. `b1e76172` — `docs(certification): record cumulative acceptance evidence`
9. `9a739c50` — `fix(ci): stabilize partload e2e payment and inward paths`
10. `d5c98f21` — `test(e2e): certify legacy partload workflow parity`

## Remaining (open)

| Gap                                     | Notes                                                                                                  |
| --------------------------------------- | ------------------------------------------------------------------------------------------------------ |
| Full Partload Playwright 10/10 log      | Treat **9 + confirmation fix** as high-confidence partial until `playwright-suite-green.log` completes |
| Print format parity                     | Templates/routes may exist; **populated** PDF + side-by-side legacy comparison **Pending**             |
| Bilty register column/action polish     | Register: Partial parity — Pending                                                                     |
| Loading Report print evidence           | Pending                                                                                                |
| Partload report types vs legacy ledgers | Partial reports; analytics deferred (not Phase 11 scope claim)                                         |
| Browser financial reconciliation matrix | **Pending** — see `PARTLOAD_FINANCIAL_RECONCILIATION.md`                                               |
| ~173 screens responsive/visual review   | `RESPONSIVE_UI_SCREEN_INVENTORY.md` cumulative **~42** reviewed, **~173** pending                      |
| Dedicated concurrency certification     | Not executed as a separate group this batch                                                            |
| Remote CI                               | **Not re-run** on `d5c98f21` — PO push required to claim Actions green                                 |

## Evidence policy

Do **not** treat this report as full browser certification unless dated artifacts exist under `storage/app/e2e/` for the claimed journeys.

| Path                                              | This batch                                                                                                                                                           |
| ------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `storage/app/e2e/partload-legacy-reconstruction/` | `playwright-final.log` (9 passed, 1 failed confirmation), `playwright-confirm.log` (1 passed), `playwright-suite-green.log` (full suite **in progress** at doc pass) |
| `storage/app/e2e/partload-certification/`         | Directory present; no new captures claimed                                                                                                                           |
| `storage/app/e2e/partload-ui-final/`              | Prior visual-layout captures (Dec 2026); supplements layout specs, not print/side-by-side legacy parity                                                              |

## Related registers

- `PARTLOAD_LEGACY_RECONSTRUCTION_REGISTER.md`
- `PARTLOAD_LEGACY_SCREEN_MAPPING.md`
- `PARTLOAD_PRINT_FORMAT_MAPPING.md`
- `PARTLOAD_PAYMENT_TERM_MATRIX.md`
- `PARTLOAD_STATUS_TRANSITION_MATRIX.md`
- `PARTLOAD_OPERATIONAL_WORKFLOW.md`
- `GLOBAL_UX_CERTIFICATION_REPORT.md`
- `CI_230_RECOVERY_REGISTER.md`
