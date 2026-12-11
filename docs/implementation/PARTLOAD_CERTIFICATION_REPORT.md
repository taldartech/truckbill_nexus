# Partload Certification Report

**Reconstruction baseline HEAD:** `dbee74d516a7a0d57a2d9ba82e3ceda28efd1b35`  
**Working code tip (local, ahead of `origin/main` by 7):** `6d55abfbfcd7c0da176da842a9565dde1d4f286a` (`git rev-parse HEAD` at documentation pass)  
**Verdict:** **LOCALLY PARTIAL** — reconstruction batch landed in code/docs registers; **full Playwright journeys** and **legacy side-by-side** evidence are **not** certified in this pass.  
**Phase 11:** Not started  
**No push performed**

## Snapshot

| Item                                                             | Status this batch                                                                                   |
| ---------------------------------------------------------------- | --------------------------------------------------------------------------------------------------- |
| Legacy hub model + optional Main Challan                         | Documented and corrected in code (see register)                                                     |
| Bilty legacy section UI (numbered; Payment first)                | Corrected                                                                                           |
| Challan workspace (sections, Select All, crossing/booking type)  | Aligned; section polish partially open in register                                                  |
| Inward delivery vs forward + `challan_id` prefill                | Corrected                                                                                           |
| Delivery Receipt + To Pay collection context                     | Aligned in code; print/browser not re-certified here                                                |
| TBB via unified FTL customer invoice only                        | Reconciled (`PARTLOAD_PAYMENT_TERM_MATRIX.md`)                                                      |
| Payment-term + status-transition matrices                        | Authored/updated (`PARTLOAD_PAYMENT_TERM_MATRIX.md`, `PARTLOAD_STATUS_TRANSITION_MATRIX.md`)        |
| CI Playwright payment-dialog + Fleet `NumericInput` testid fixes | Implemented (`PARTLOAD_LEGACY_RECONSTRUCTION_REGISTER.md` § CI) — **full suite re-run not claimed** |
| Responsive UX continuation                                       | Local commit on tip (`6d55abfb`)                                                                    |
| Populated print / side-by-side PDF evidence                      | **Pending**                                                                                         |
| Full Partload Playwright certification journeys                  | **Pending** (no artifacts under `storage/app/e2e/partload-legacy-reconstruction/`)                  |
| Per-screen browser matrix                                        | **~173** screens still pending review (`RESPONSIVE_UI_SCREEN_INVENTORY.md`)                         |
| **Final HEAD (after docs commit)**                               | TBD — update when committed                                                                         |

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
| Payment / E2E stability           | Payment confirm remount + poll semantics; `data-testid` on NumericInput for Fleet Phase 10 selectors                              |
| Documentation maps                | Legacy workflow map (`35526114`), financial reconciliation doc, print format mapping status                                       |

## Logical commits (reconstruction baseline → working tip)

1. `35526114` — `docs(partload): map actual legacy workflows and ui discrepancies`
2. `4de57407` — `refactor(partload): reconstruct operational workflow architecture`
3. `17ca685b` — `refactor(partload): align bilty and challan workspaces with legacy`
4. `11f667f8` — `refactor(partload): reconstruct inward and delivery operations`
5. `7a708eaf` — `fix(partload): reconcile payment terms and unified invoicing`
6. `c5ad2d2f` — `fix(ci): resolve remaining operational and environment regressions`
7. `6d55abfb` — `refactor(ux): complete remaining responsive screen corrections`

## Remaining (open)

| Gap                                     | Notes                                                                                                        |
| --------------------------------------- | ------------------------------------------------------------------------------------------------------------ |
| Full Partload Playwright journeys       | Re-run with healthy disposable DB / app URL; capture under `storage/app/e2e/partload-legacy-reconstruction/` |
| Print format parity                     | Templates/routes may exist; **populated** PDF + side-by-side legacy comparison **Pending**                   |
| Bilty register column/action polish     | Register: Partial parity — Pending                                                                           |
| Loading Report print evidence           | Pending                                                                                                      |
| Partload report types vs legacy ledgers | Partial reports; analytics deferred (not Phase 11 scope claim)                                               |
| Browser financial reconciliation matrix | **Pending** — see `PARTLOAD_FINANCIAL_RECONCILIATION.md`                                                     |
| ~173 screens responsive/visual review   | `RESPONSIVE_UI_SCREEN_INVENTORY.md` cumulative **~42** reviewed, **~173** pending                            |
| Dedicated concurrency certification     | Not executed as a separate group this batch                                                                  |
| Remote CI                               | Not claimed                                                                                                  |

## Evidence policy

Do **not** treat this report as full browser certification unless dated artifacts exist under `storage/app/e2e/` for the claimed journeys.

| Path                                              | This batch                                                                                            |
| ------------------------------------------------- | ----------------------------------------------------------------------------------------------------- |
| `storage/app/e2e/partload-legacy-reconstruction/` | Directory present; **empty** at doc pass — no reconstruction capture                                  |
| `storage/app/e2e/partload-certification/`         | Directory present; **empty**                                                                          |
| `storage/app/e2e/partload-ui-final/`              | Prior visual-layout captures (Dec 2026); **not** substituted for reconstruction journey certification |

## Related registers

- `PARTLOAD_LEGACY_RECONSTRUCTION_REGISTER.md`
- `PARTLOAD_LEGACY_SCREEN_MAPPING.md`
- `PARTLOAD_PRINT_FORMAT_MAPPING.md`
- `PARTLOAD_PAYMENT_TERM_MATRIX.md`
- `PARTLOAD_STATUS_TRANSITION_MATRIX.md`
- `PARTLOAD_OPERATIONAL_WORKFLOW.md`
