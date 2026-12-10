# CI #226 Recovery Register

**CI run:** https://github.com/taldartech/truckbill_nexus/actions/runs/48484216895  
**Baseline HEAD:** `6e7cafd2745b311553cdb20165557b53e5c59b77`  
**Observed:** PostgreSQL 2,067 passed / 16 failed / 3 skipped; MySQL Phase 5/6 cert 222 passed / 2 failed; Partload Playwright 4 failed; Fleet Phase 10 Playwright passed.

## Failure register

| #   | Suite      | Failure                                                               | Root cause                                                      | Correction                                                        |
| --- | ---------- | --------------------------------------------------------------------- | --------------------------------------------------------------- | ----------------------------------------------------------------- |
| 1   | PG + MySQL | `BrokerOperationalReportTest` — Select a valid Pump Vendor party      | Paid-to-Pump fixtures used free-text `pump_reference` only      | `brokerCreatePumpVendorParty()` + `pump_vendor_party_id`          |
| 2   | PG + MySQL | `LorryHireCancellationTest` — same                                    | Same                                                            | Same                                                              |
| 3   | PG         | `LegacyBrokerTallyAccountingParityTest` LEG-BRO-00038                 | Same                                                            | Same                                                              |
| 4   | PG         | `LegacyBrokerFreightFeatureParityTest` LEG-BRO-00142                  | Same                                                            | Same                                                              |
| 5   | PG         | `LegacyBrokerSubscriptionAndReportParityTest`                         | Same                                                            | Same                                                              |
| 6   | PG         | `DocumentPrintFormatsAndAttachmentsTest` — Unknown template selection | Test saved obsolete customer-invoice key `gst`                  | Use `legacy_modern`                                               |
| 7   | PG         | Legacy Partload edit — Only pending LRs can be edited                 | `parAccBilty()` force-filled Delivered                          | Leave Pending; mark Delivered only inside `parAccFtlInvoice()`    |
| 8–9 | PG         | Legacy Partload accounting — Bilty not eligible for loading (×2)      | Same force-fill                                                 | Same                                                              |
| 10  | PG         | `OperationalGapClosureTest` — Enum Paid vs `'paid'`                   | Assertion used string after enum cast                           | Assert `BrokerInvoicePaymentStatus::Paid`                         |
| 11  | PG         | `Phase3MastersUiTest` station create owner-only                       | Outdated Owner-only expectation; admin has PLATFORM_CREATE/EDIT | Assert permission-gated create/edit; viewer forbidden             |
| 12  | PG         | `LegacyPartloadMastersAndContextParityTest` branch_id                 | Asserted dropped `partload_invoices`                            | Assert `broker_invoices`                                          |
| 13  | PG         | `ComprehensiveSecurityAuditRegressionTest` net_settlement_amount      | Payload no longer includes removed keys                         | `missing()` for net_settlement_amount / dr_cr_label               |
| 14  | PG         | `LegacyPartloadAccountingParityTest` voucher label                    | Accounting drill-down hard-coded Broker                         | Resolve via `CustomerInvoiceDeletionEligibility::displaySource()` |
| 15  | PG         | `LegacyOwnFleetMastersAndDriversParityTest` MasterDomainException     | Admin member has PLATFORM_EDIT                                  | Expect throw for operator (create without edit)                   |
| 16  | PG         | `LegacyPartloadOperationsParityTest` from_station_name                | Invoice line payload omitted station names                      | Add `from_station_name` / `to_station_name`                       |
| 17  | Playwright | `complete-workflow.spec.ts` / `ptl-certification.spec.ts`             | DR confirm navigation aborted before Delivered                  | Wait for delivery-receipt show URL after confirm                  |
| 18  | Playwright | `confirmation-dialogs.spec.ts` receipt summary                        | HTML `max={balance_due}` blocked over-balance confirm           | Remove client max; server remains authoritative                   |
| 19  | Playwright | `workspace-smoke.spec.ts`                                             | Expected `\+ Add` text; control was aria-label Add from station | Assert Add from station role                                      |

## Preserved product rules

- Mandatory Pump Vendor party on new Paid to Pump vouchers (no free-text restore).
- Unified FTL / `broker_invoices` architecture (no obsolete invoice tables).
- Owner-scoped Masters with separate Create / Edit / Delete permissions.
- Source module preserved for Partload / Own Fleet / Broker customer invoices.

## Local verification (affected files)

- 208 Pest tests passed across the register’s PHP files (`php artisan test --compact` on the listed suites).
