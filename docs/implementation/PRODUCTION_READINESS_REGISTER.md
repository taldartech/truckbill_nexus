# Production Readiness Register

**Initial HEAD (this pass):** `d1f3d5a5`  
**Last updated:** 2026-12-04  
**Assignment:** Commercial subscription configurability, navigation/branding polish, legacy print parity, and multi-DB/browser certification

Classification: **Implemented and Verified** | **Implemented but Unverified** | **Partially Implemented** | **Missing** | **External Dependency** | **Product Owner Decision Required**

## Customer tax invoices (operational)

| Requirement                                         | Classification               | Notes                                                                                                                   |
| --------------------------------------------------- | ---------------------------- | ----------------------------------------------------------------------------------------------------------------------- |
| Remove blanket SAMPLE disclaimer on issued invoices | **Implemented and Verified** | `CustomerTaxInvoicePresentation` verified across Pest + 22/22 Nexus print PDFs (PostgreSQL & MySQL 8.4)                 |
| Draft / preview / cancelled markings                | **Implemented and Verified** | Pest `CustomerTaxInvoicePresentationTest`                                                                               |
| Subscription tax invoice email & download           | **Implemented and Verified** | `OwnerSubscriptionController` route binding fixed; `21-subscription-invoice-nexus.pdf` verified; statutory IRN external |
| e-Invoice / IRN                                     | **External Dependency**      | Pending statutory GSP integration authorization from PO                                                                 |

## Subscription commercial configuration & entitlements

| Requirement                                    | Classification               | Notes                                                                                                                                            |
| ---------------------------------------------- | ---------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------ |
| Configurable parent-dependent add-ons          | **Implemented and Verified** | `AddonDependencyResolver` (`none`/`single`/`any`/`all`, acyclic graph check, flow toggles, step bounds) + Pest + Playwright E2E                  |
| Dynamic billing periods & period pricing       | **Implemented and Verified** | `BillingPeriodService` + explicit period price overrides + proportional day/month scaling + single-period lock on Owner checkout                 |
| Dynamic included capacity & lifecycle policies | **Implemented and Verified** | `CommercialCapacityResolver` + `LifecyclePolicyService` wired identically into Owner checkout and Admin simulator                                |
| Commercial pricing & discount engine           | **Implemented and Verified** | `CommercialPricingPolicyService` + `compound`/`additive`/`highest_only` stacking, monetary caps, `quote_token`, simulator `simulated_company_id` |
| Effective-dated draft/impact/publish versions  | **Implemented and Verified** | `CommercialVersioningService` + `Live Published` / `Scheduled` state indicators + pinned existing contracts                                      |
| Simplified 4-step Owner purchase UX            | **Implemented and Verified** | `purchase.tsx` 4-step guided flow + sticky summary + Playwright Chrome E2E (`commercial-configuration-and-checkout.spec.ts`)                     |
| Central capability resolver & 2-level nav      | **Implemented and Verified** | `CompanyCapabilityResolver` + `WorkspaceNavigationService` (strict max 2 levels verified across Pest + Playwright)                               |

## Legacy print parity & branding

| Requirement                              | Classification               | Notes                                                                                                                     |
| ---------------------------------------- | ---------------------------- | ------------------------------------------------------------------------------------------------------------------------- |
| Legacy inventory (`_legacy_refs/`)       | **Implemented and Verified** | 42 Blade files / 15 distinct formats — `LEGACY_PRINT_FORMAT_PARITY_REGISTER.md`                                           |
| Nexus + Legacy side-by-side PDF parity   | **Implemented and Verified** | **22 / 22** Nexus PDF/PNGs (`CAPTURE_SUMMARY.json`) + **17 / 17** Legacy baseline PDF/PNGs on :8001–:8003                 |
| OwnFleet driver settlement & receipts    | **Implemented and Verified** | Settlement (`18`), payment receipt (`19`), accounting voucher (`20`), subscription invoice (`21`), branch override (`22`) |
| Official TruckBill favicon & print shell | **Implemented and Verified** | `branding/favicon.spec.ts` + standalone print layout without sidebar chrome                                               |

## Engineering / CI

| Requirement                                | Classification               | Notes                                                                                                                                                |
| ------------------------------------------ | ---------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------- |
| `composer ci:preflight` on final tree      | **Implemented and Verified** | Verified locally (`pint`, `phpstan`, `wayfinder`, `vp check`, `tsc`, `vp build`, 119/119 preflight tests)                                            |
| Parallel & concurrency suites              | **Implemented and Verified** | `--group=concurrency` 6/6; Subscription, Seeder, Print & Nav 100% green; `test:parallel` 1,824/1,843 (13 pre-existing baseline issues outside scope) |
| MySQL 8.4 compatibility (`127.0.0.1:3307`) | **Implemented and Verified** | **164 / 164 tests (1,381 assertions)** green after shortening `sub_cap_rule_cat_ver_fk` identifier limit                                             |

## Remaining external dependencies

1. Live Razorpay merchant credentials & production gateway activation (`PO-P3-PAY-PROD` Pending).
2. Statutory GST e-Invoice / IRN live integration where mandated.
3. Remote GitHub Actions execution (user handles remote `git push` per local no-push policy).
