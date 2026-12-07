# Production Readiness Register

**Initial HEAD (this pass):** `d1f3d5a5`  
**Last updated:** 2026-12-08  
**CI #212 local recovery:** complete on branch tip (see acceptance report SHA)  
**Assignment:** Commercial subscription configurability, navigation/branding polish, legacy print parity, multi-DB/browser certification, plus CI #212 Support/invoice recovery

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

| Requirement                                | Classification                       | Notes                                                                                                                                                                                                                                                                                      |
| ------------------------------------------ | ------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `composer ci:preflight` on final tree      | **Implemented and Verified**         | Verified locally (`pint`, `phpstan`, `wayfinder`, `vp check`, `tsc`, `vp build`, 119/119 preflight tests)                                                                                                                                                                                  |
| Parallel & concurrency suites              | **Implemented and Verified (local)** | Local PostgreSQL `test:parallel` (8 workers): **1,844 tests, 1,841 passed, 3 skipped, 0 failed, 18,623 assertions**; `--group=concurrency` 6/6. All 11 GitHub Actions #192 PostgreSQL failures corrected (see below). Remote certification **Pending** until a pushed HEAD passes Actions. |
| MySQL 8.4 compatibility (`127.0.0.1:3307`) | **Implemented and Verified**         | **164 / 164 tests (1,381 assertions)** green after shortening `sub_cap_rule_cat_ver_fk` identifier limit                                                                                                                                                                                   |

## CI #192 regression stabilization (baseline `e9ce1d66`)

GitHub Actions #192: MySQL passed; PostgreSQL failed 11 tests. All 11 were regressions in tests/fixtures (no product defect) and are corrected; none is classified as an accepted baseline issue.

| #    | Failure                                                         | Root cause                                                                                                                                               | Corrective commit |
| ---- | --------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------- |
| 1    | `OperationalAccountingReconciliationStage7Test` STAGE7-ACCT-004 | Undefined `$ctx`; business dates used UTC `now()` instead of the company-timezone helper                                                                 | `8863ced0`        |
| 2    | `UnifiedBiltyReconstructionTest` atomic trip planning           | Hard-coded bilty dates made the expected end precede the trip start; validation correctly rejected the request and the test masked it                    | `5b26dba5`        |
| 3-11 | Nine Owner tests in seven files                                 | Asserted session-dependent legacy `/management/company/*` and `/management/subscription*` URLs; Owner Panel is sessionless (explicit `{company}` routes) | `26275847`        |

Browser journeys (`tests/e2e/owner/*`) carried the same obsolete expectations plus stale fixtures (capacity, entitlement, CSRF, confirmation dialogs); corrected in `b5a17839`. The nine regression files are now registered in `phpunit.certification-focused.xml` (`7efa3c08`).

Legitimate skips on PostgreSQL (not failures): MySQL-only legacy index repair (`BrokerAdjustmentActiveUniquenessMigrationTest`) and the two complementary Fortify two-factor security-page tests (`SecurityTest`), which skip depending on whether the feature is enabled.

Known unverified journey: `tests/e2e/company/create-company.spec.ts` still expects the removed company switcher and a pre-confirmation create flow; it is not part of CI (CI runs `auth/login.smoke.spec.ts`) and was not exercised as certification evidence.

## Phase 10 corrective certification (post CI #196)

Local corrective pass against baseline `811623cf` completed (vehicle operating cost, branch/store auth, job-card concurrency/cancel, stock date/reservation, purchase-return/transfer valuation, scalable exports, accounting cutover gate, enquiry multi-vehicle freight, operational Playwright + CI workflow stages). See `PHASE_10_FINAL_CORRECTIVE_ACCEPTANCE.md`.

Remaining for Phase 10 remote close-out: Product Owner push to run Actions MySQL OwnFleetAssets + Playwright transaction jobs.

## CI #212 regression recovery (local)

Baseline remote HEAD `fc6212cb` / Actions #212: 8 PostgreSQL failures. All eight corrected locally with Support consolidation, lifecycle integrity, Razorpay currency validation, SUP-01…09 Chromium certification, and focused preflight expansion. See `CI_212_REGRESSION_RECOVERY_REGISTER.md`.

| Gate                                                | Local result        |
| --------------------------------------------------- | ------------------- |
| Eight previously failing PG files                   | 29/29 passed        |
| Support + Razorpay MySQL `:3307` focused            | 44/44 passed        |
| `--group=concurrency` PG                            | 19/19 passed        |
| `composer ci:preflight` (`NEXUS_TEST_DB_PORT=5433`) | exit 0              |
| Support Playwright Chromium                         | 9/9 passed          |
| Remote GitHub Actions on this HEAD                  | **Pending PO push** |

## Remaining external dependencies

1. Live Razorpay merchant credentials & production gateway activation (`PO-P3-PAY-PROD` Pending) — application remains credential-driven without Test/Live restore.
2. Statutory GST e-Invoice / IRN live integration where mandated.
3. Remote GitHub Actions execution (user handles remote `git push` per local no-push policy).
4. **PO-P10-ENQ-MV-FREIGHT** — multi-vehicle transporter hire allocation policy (even split vs mandatory per-vehicle).
5. Support attachment upload HTTP UI (schema present; browser isolation certified at ticket/message level).
6. SLA waiting-for-customer clock pause / breach scheduler (documented gaps; first-response semantics verified).
