# CI #202 Regression Recovery Register

**Remote HEAD investigated:** `bc30c776e1e912321ae0f141b97729e12d9157da`  
**Workflow:** [GitHub Actions #202](https://github.com/taldartech/truckbill_nexus/actions/runs/47741796108)  
**Date:** 7 December 2026

## Summary counts (remote)

| Engine                          | Failed | Passed | Notes                                                         |
| ------------------------------- | -----: | -----: | ------------------------------------------------------------- |
| PostgreSQL Feature/LegacyParity |     86 |  1,886 | Financial concurrency / seeder / login Playwright not reached |
| MySQL dialect/TDS/Tax/Party     |      0 |     52 | Passed                                                        |
| MySQL Phase 5/6 certification   |     13 |    210 | LegacyParity / Phase 10 / seeders not reached                 |
| Phase 10 Playwright             |      0 |      6 | Navigation + operational transactions green                   |

## Root-cause distribution

| Root cause                                                                                    | Approx. failures | Defect class | Corrective change                                                                                                 |
| --------------------------------------------------------------------------------------------- | ---------------: | ------------ | ----------------------------------------------------------------------------------------------------------------- |
| Missing Broker `invoice` add-on in operational fixtures (`brokerWorkspace` / `tripWorkspace`) |              ~60 | Fixture      | Default operational Broker fixture purchases `lorry_hire_voucher` + `invoice`; explicit base/hire/invoice helpers |
| Obsolete entitlement matrix expectations (hire/challan/invoice implied by base plans)         |              ~25 | Fixture/Test | `createIsolatedCompany` accepts `addonCodes`; nav/capability assertions match commercial catalogue                |
| Missing `lorry_hire_voucher` on combined Broker+OwnFleet fixtures                             |               ~4 | Fixture      | Pass hire add-on where hire is exercised                                                                          |
| `FtlInvoiceAccess::allowedContexts` gated all workflows on Broker Invoice                     |               ≥2 | Production   | Per-workflow capability + permission evaluation                                                                   |
| Lorry Hire OwnFleet bilty test expected `ValidationException` but hit entitlement first       |                2 | Test         | Separate entitlement vs OwnFleet-bilty validation tests                                                           |
| Hardcoded operating-cost expense dates vs dynamic trip LR date                                |                1 | Fixture      | Dates derived from company today / LR date                                                                        |
| Owner online purchase expected `pending_payment` while Razorpay disabled                      |                1 | Test         | Assert online checkout unavailable; quote still valid                                                             |
| Round-trip eligible receipts empty under Broker Invoice gate                                  |                1 | Production   | Fixed by `FtlInvoiceAccess`                                                                                       |

## Individual failure classes (CI #202)

### A. Broker Invoice add-on (`BrokerDomainException`)

Observed message: _The Broker Invoice add-on is not included in this Company's subscription…_

Affected classes (PostgreSQL and/or MySQL Phase 5/6), including:

- `Tests\Feature\Broker\BrokerInvoiceServiceTest`
- `Tests\Feature\Broker\MemoPodHttpTest`
- `Tests\Feature\Financial\FinancialInvariantsTest`
- `Tests\Feature\Financial\InvoiceFinancialConcurrencyTest`
- `Tests\Feature\EffectiveBranchGstInvoiceTest`
- `Tests\Feature\OperationalGapClosureTest`
- `Tests\Feature\Accounting\CustomerAdvancePostingTest`
- `Tests\Feature\Accounting\OperationalPostingBridgeTest`
- `Tests\Feature\Accounting\AccountingAddonLifecycleAndReconciliationTest`
- `Tests\Feature\Accounting\AccountingDayBookPostingTest`
- `Tests\Feature\Print\DocumentPrintFormatsAndAttachmentsTest`
- `Tests\Feature\Print\UnifiedDocumentRenderingAndAttachmentTest`
- `Tests\Feature\CustomerInvoice\FtlInvoiceTest`
- `Tests\LegacyParity\Broker\LegacyBrokerInvoiceFeatureParityTest`
- `Tests\LegacyParity\Broker\LegacyBrokerCustomInvoiceFeatureParityTest`
- Related LegacyParity Broker tally/company/subscription/audit invoice paths

**Corrective commit theme:** `fix(testing): align broker fixtures with purchased feature entitlements`

### B. Unified FTL OwnFleet authorization

Observed: _Not authorized to create invoices for OwnFleet Bilties._

**Production defect:** `app/Domains/CustomerInvoice/Ftl/FtlInvoiceAccess.php` required Broker Invoice view before evaluating OwnFleet rules.

**Corrective commit theme:** `fix(invoices): authorize unified ftl invoices by source workflow`

### C. Entitlement matrix / HTTP 403

`Tests\Feature\EntitlementAndDriverWorkflowTest` — Broker Micro nav, Partload challan routes, multi-company switching, combined/full suite capability expectations.

**Corrective commit theme:** `fix(testing): correct entitlement matrix and legacy parity regressions`

### D. Round-trip invoice eligibility

`Tests\Feature\OwnFleet\OwnFleetTripTypesBiltyTest` — eligible receipt arrays.

Resolved by FtlInvoiceAccess fix (OwnFleet creatable without Broker Invoice add-on).

### E. Vehicle operating cost dates

`Tests\Feature\OwnFleetAssets\VehicleOperatingCostReconciliationTest`

**Corrective commit theme:** `fix(testing): eliminate operating cost and business date fixture regressions`

### F. Owner subscription UI

`Tests\Feature\Phase3SubscriptionUiTest`

**Corrective commit theme:** `fix(subscription): align owner purchase tests with production payment architecture`

### G. Direct Payment GST / coupon / numbering

Additional certification in `DirectSubscriptionPaymentTest` (₹5,000 − ₹500 + 18% GST = ₹5,310) and existing numbering suite.

**Corrective commit theme:** `fix(billing): certify direct payment tax coupon and invoice integrity`

### H. Playwright simulate-payment skips

Migrated to CRM Direct Payment helper `tests/e2e/fixtures/direct-payment.ts`.

**Corrective commit theme:** `test(e2e): migrate subscription journeys to genuine direct payment workflows`

## Verification status (local)

| Gate                                                                                  | Status                                        |
| ------------------------------------------------------------------------------------- | --------------------------------------------- |
| Focused PG Feature regressions (Broker/FTL/Entitlement/OwnFleet/Phase3/OperatingCost) | **Passed (105/105)**                          |
| LegacyParity Broker + DayBook + Print (PG)                                            | **Passed (316/316)**                          |
| Direct Payment GST+coupon illustrative                                                | **Passed**                                    |
| Disposable MySQL `:3307` Feature slice                                                | **Passed (89/89)**                            |
| Disposable MySQL LegacyParity Broker + DP + numbering                                 | **Passed (322/322)**                          |
| Financial concurrency group                                                           | **Passed (13/13)**                            |
| `composer ci:preflight` (`NEXUS_TEST_DB_PORT=5433`)                                   | **Exit 0**                                    |
| Remote CI after push                                                                  | **Not claimed** — Product Owner push required |

## Preservation note (2026-12-08)

Razorpay credential-driven simplification and platform Support Ticket delivery **did not** reintroduce the CI #202 Broker Invoice / Lorry Hire / OwnFleet FTL / round-trip / operating-cost fixture regressions. Focused PG payment+support and MySQL `:3307` slices remain green on disposable engines. Remote Actions after push remain Product Owner–owned.

## Genuine external gates

- Live Razorpay merchant onboarding / settlement evidence (credential-driven app config is local; production merchant approval is external)
- Remote GitHub Actions green on pushed HEAD

## Negative entitlement preservation

Broker Micro without add-ons still cannot create Lorry Hire, Voucher Payments, or Broker Invoices. Owner/Internal activation must purchase add-ons explicitly. Unified FTL OwnFleet invoicing does **not** require Broker Invoice.
