# Product Legacy Replacement Readiness

**Date:** 13 December 2026  
**Legacy refs (read-only):** `_legacy_refs/truckbill_broker`, `truckbill_ownfleet`, `truckbill_partload`  
**Feature freeze:** No broad reconstruction without verified discrepancy.

## Broker

| Area                                                                                | Status                           | Evidence                                                     |
| ----------------------------------------------------------------------------------- | -------------------------------- | ------------------------------------------------------------ |
| Enquiry → Quotation → Conversion → Bilty → Hire → Voucher → POD → Invoice → Payment | Implemented                      | LegacyParity Broker + `tests/e2e/broker/`                    |
| Market vehicle / Truck Owner vs Transporter payee                                   | Implemented                      | Hire services + UI                                           |
| Linked Bilties + Combined Payment                                                   | Implemented                      | Linked bilty Pest/e2e                                        |
| TDS / advance / pump / bulk voucher                                                 | Implemented                      | LegacyParity + services                                      |
| Invoice deductions / GST / reverse                                                  | Implemented (PR #11 corrections) | `InvoiceDeductionsTest`                                      |
| Full interactive re-cert this pass                                                  | Partial                          | Relies on existing suites + CI; not every journey re-clicked |

**Verdict:** **Operationally ready for Phase 11 planning** with external tax-invoice gate and residual float-helper cleanup (Low).

## OwnFleet

| Area                                                      | Status               | Evidence                            |
| --------------------------------------------------------- | -------------------- | ----------------------------------- |
| Vehicle-first Bilty (no mandatory standalone Trip create) | Preserved            | Navigation + Trip from Bilty        |
| One-way / Round / Multi-Point                             | Implemented          | Trip types e2e                      |
| Expenses Fuel/RTO/Toll + category protection              | Implemented (PR #13) | `ExpenseCategoryProtectionTest`     |
| Trip profitability / invoice / payment                    | Implemented          | OwnFleet LegacyParity + invoice e2e |
| Phase 10 assets lifecycle                                 | Locally certified    | Fleet Phase 10 Playwright CI #251   |
| Double recognition of inventory vs expense                | Guarded in design    | Phase 10 certification              |

**Verdict:** **Operationally ready** with PO residuals on multi-vehicle freight and depreciation out of scope.

## Partload / Parchun

| Module                            | Reconstruction  | Runtime verification                             |
| --------------------------------- | --------------- | ------------------------------------------------ |
| Bilty                             | Complete        | Playwright + Pest; FOC/cancel hardened this pass |
| Loading Report                    | Complete        | Reconstruction register                          |
| Challan (no Draft)                | Complete        | Enum + CI; Draft absent                          |
| Main Challan                      | Complete        | Print omits removed To Account/Cr/Dr             |
| Inward                            | Complete        | Pest + e2e                                       |
| Delivery Receipt                  | Complete        | Pest + e2e                                       |
| Payment terms Paid/To Pay/TBB/FOC | Implemented     | Matrix + FOC zeroing this pass                   |
| QR/Exchange                       | Not implemented | Blocked on `AUD-GAP-006`                         |
| PO formal acceptance              | Pending         | Package required                                 |

**Verdict:** **Engineering ready for PO acceptance**; not formally PO-accepted. QR/Exchange remains gated.

## Cross-product unified invoice

Unified `broker_invoices` / FTL stack for Broker, OwnFleet, Partload — preserved. Zero/negative totals rejected; GST-only revise; print footing once (PR #11).

## Migration note

No active Nexus production customers → no Nexus historical data migration. Legacy app customer migration remains **Phase 11 strategy**, not this assignment.
