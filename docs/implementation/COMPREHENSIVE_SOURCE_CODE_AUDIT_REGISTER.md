# Comprehensive Source Code Audit Register — TruckBill Nexus

**Starting Remote Baseline HEAD:** `9bb8b510e268e1c52910a7fb63370a153037b733`  
**Audit Remediation Tip (prior to final doc commit):** `60c49bb1`  
**Audit Date:** 2026-12-04  
**Scope:** Complete repository audit across `app/`, `bootstrap/`, `config/`, `database/` (`migrations/`, `factories/`, `seeders/`), `resources/` (`js/`, `css/`, `views/`, `fonts/`), `routes/`, `tests/`, `.github/workflows/`, `composer.json`, `package.json`, `.env.example`, and deployment configuration (`docs/implementation/PRODUCTION_DEPLOYMENT_RUNBOOK.md`). Generated build/vendor outputs (`vendor/`, `node_modules/`, `public/build/`, `bootstrap/cache/`) excluded from manual line review and verified via build/type/CI gates.

---

## 1. Repository Source Inventory Summary

| Area                                                                            | File Count | Verification Coverage                                                                         |
| ------------------------------------------------------------------------------- | ---------: | --------------------------------------------------------------------------------------------- |
| `app/` (Controllers, Domains, Models, Jobs, Providers, Console, Rules, Support) |       680+ | Audited execution paths, controllers, domain services, jobs, commands, and models             |
| `bootstrap/`, `config/`, `routes/`, `.github/workflows/`                        |         38 | Audited middleware, CSRF exemptions, session/cookie/file/mail/queue configs, schedules, CI    |
| `database/` (`migrations/`, `factories/`, `seeders/`)                           |        181 | Audited tenant FKs, unique/check constraints, PgSQL/MySQL dialect compatibility, seeders      |
| `resources/` (`js/`, `css/`, `views/`, `fonts/`)                                |        540 | Audited navigation, forms, print layouts, Inertia props, Blade exports/emails, Vite/TS config |
| `tests/` (Unit, Feature, LegacyParity, E2E)                                     |       210+ | Audited test coverage, concurrency tests, E2E browser journeys, PG + MySQL 8.4 execution      |

---

## 2. Audit Findings Register

> Status values: `Open` | `In Progress` | `Corrected & Verified` | `External Dependency / PO Gate`

### P0 — Critical Production Safety & Security

#### PAY-001 — Fail-Open Fallback to `FakePaymentGateway` Outside Testing / Local

- **Severity:** P0
- **Domain:** Subscription / Payments
- **File & Line Reference:** `app/Domains/Subscription/Payments/Gateway/PaymentGatewayAuthorization.php`; `app/Domains/Subscription/Payments/Gateway/DisabledPaymentGateway.php`; `app/Providers/AppServiceProvider.php`; `app/Domains/Subscription/Payments/CheckoutVerificationService.php`; `app/Domains/Subscription/Payments/PaymentEventProcessor.php`; `app/Domains/Subscription/Payments/PaymentIntentService.php`; `app/Http/Controllers/Owner/OwnerSubscriptionController.php`; `config/subscription.php`; `resources/js/pages/owner/subscription/checkout.tsx`; `resources/js/pages/owner/subscription/purchase.tsx`
- **Root Cause:** Default fallback branch in `selectedGateway()` and `resolveBindingClass()` allowed `FakePaymentGateway` when Razorpay Test credentials were missing regardless of `APP_ENV`, and checkout verification/event processing did not reject gateway mismatches or terminal intent states.
- **Correction Implemented:** Introduced fail-closed `DisabledPaymentGateway`; restricted `fake` exclusively to `testing` (or `local` with explicit `SUBSCRIPTION_ALLOW_FAKE_GATEWAY=true`); restricted `razorpay_test` to non-production; enforced gateway, intent state, quote, and amount/currency verification across `PaymentIntentService`, `CheckoutVerificationService`, `PaymentEventProcessor`, and `OwnerSubscriptionController`; updated purchase/checkout React UI with explicit gateway-unavailable state.
- **Implementation Commit:** `707172fa`
- **Regression Test:** `tests/Feature/Subscription/ProductionPaymentSafetyTest.php`, `tests/Feature/Phase3BatchFRazorpayTestModeTest.php`
- **Browser Evidence:** Verified Owner subscription checkout disabled state when gateway unavailable and full checkout simulation in testing mode
- **Final Verification Status:** `Corrected & Verified`

#### COM-001 — Unauthenticated Communication Provider Webhook Callback & Uncontrolled State Machine

- **Severity:** P0
- **Domain:** Communications / Webhooks
- **File & Line Reference:** `app/Domains/Communications/Webhooks/CommunicationCallbackAuthenticator.php`; `app/Domains/Communications/Webhooks/CommunicationCallbackProcessor.php`; `app/Domains/Communications/CommunicationDeliveryStateMachine.php`; `app/Models/CommunicationWebhookReceipt.php`; `app/Http/Controllers/CommunicationCallbackController.php`; `config/communications.php`; `database/migrations/*_add_communication_callback_security_columns.php`
- **Root Cause:** CSRF-exempt callback endpoint lacked HMAC/signature authentication, timestamp freshness checks, replay protection, provider/account/company scoping, and forward-only delivery status transitions.
- **Correction Implemented:** Built `CommunicationCallbackAuthenticator` (provider verification, raw-body HMAC/secret verification, skew window, replay guard via `CommunicationWebhookReceipt`), `CommunicationCallbackProcessor` scoped by `(provider, provider_account_ref, provider_reference, company_id, delivery_request_id)`, and `CommunicationDeliveryStateMachine` blocking status regression and terminal-state mutation.
- **Implementation Commit:** `db2694d3`
- **Regression Test:** `tests/Feature/Communications/CommunicationCallbackSecurityTest.php`
- **Browser Evidence:** N/A (webhook ingress)
- **Final Verification Status:** `Corrected & Verified`

#### COM-002 — Production Sandbox Communication Fallback & Missing Provider Configuration

- **Severity:** P0
- **Domain:** Communications / Providers
- **File & Line Reference:** `app/Domains/Communications/CommunicationProviderRegistry.php`; `app/Domains/Communications/Providers/HttpSmsCommunicationProvider.php`; `app/Domains/Communications/Providers/MetaWhatsAppCommunicationProvider.php`; `app/Domains/Communications/Providers/UnavailableCommunicationProvider.php`; `app/Http/Controllers/Admin/CommunicationProviderController.php`; `app/Models/CommunicationProviderConfig.php`; `database/migrations/*_create_communication_provider_configs_table.php`; `resources/js/pages/admin/communication-providers/index.tsx`
- **Root Cause:** `CommunicationProviderRegistry` bound sandbox SMS/WhatsApp adapters across all environments including production, allowing simulated deliveries and credit deductions without live dispatch.
- **Correction Implemented:** Added `communication_provider_configs` persistence (encrypted credential storage with secret redaction), `HttpSmsCommunicationProvider`, `MetaWhatsAppCommunicationProvider`, fail-closed `UnavailableCommunicationProvider`, environment-aware `CommunicationProviderRegistry` gating sandbox strictly to `testing`/authorized non-prod, and Internal Admin provider configuration + health UI.
- **Implementation Commit:** `9d7e78c9`
- **Regression Test:** `tests/Feature/Communications/EnvironmentProviderRegistryTest.php`
- **Browser Evidence:** Verified in `tests/e2e/communications/notifications-and-sharing.spec.ts` (Admin Providers page)
- **Final Verification Status:** `Corrected & Verified`

#### COM-003 — Communication Job Non-Atomic Claim, Missing Dispatch-Time Consent Check & Credit Settlement Races

- **Severity:** P0
- **Domain:** Communications / Queue, Consent & Credits
- **File & Line Reference:** `app/Domains/Communications/CommunicationDeliveryExecutor.php`; `app/Domains/Communications/CommunicationRecoveryService.php`; `app/Console/Commands/RecoverStaleCommunicationDeliveriesCommand.php`; `app/Domains/Communications/CommunicationCreditService.php`; `app/Domains/Communications/CommunicationDispatchService.php`; `app/Jobs/ProcessCommunicationDeliveryJob.php`; `database/migrations/*_harden_communication_concurrency_and_credits.php`
- **Root Cause:** Non-atomic `Processing` claim, SQL `VARCHAR(36)` truncation when storing long dedupe keys in `reference_id`, unlocked credit balance sum allowing concurrent overdraft, double settlement on retry/callback, and missing dispatch-time revalidation of recipient consent/preferences/entitlements.
- **Correction Implemented:** Added `execution_token`, `processing_started_at`, unique `(delivery_request_id, attempt_number)`, idempotent credit settlement keys, 36-char UUID `delivery_request_id` credit references, row-locked `CommunicationCreditService::reserve()`, atomic claim + stale-processing recovery (`communications:recover-stale-processing`), dispatch-time consent/company/channel/entitlement gate, and transient/permanent/ambiguous failure classification.
- **Implementation Commit:** `84a8da9b`
- **Regression Test:** `tests/Feature/Communications/CommunicationConcurrencyAndCreditTest.php`
- **Browser Evidence:** N/A (queue/concurrency)
- **Final Verification Status:** `Corrected & Verified`

---

### P1 — High Commercial, Print, Security & Financial Integrity Findings

#### SUB-001 — Inconsistent Effective-Date Catalogue Resolution & Publication Concurrency

- **Severity:** P1
- **Domain:** Subscription / Commercial Catalogue
- **File & Line Reference:** `app/Domains/Subscription/Catalogue/EffectiveCatalogueResolver.php`; `app/Domains/Subscription/Catalogue/CommercialVersioningService.php`; `app/Domains/Subscription/Capacity/CompanyCapacityService.php`; `app/Http/Controllers/Owner/OwnerSubscriptionController.php`; `database/migrations/*_enforce_single_draft_catalogue_and_indexes.php`
- **Root Cause:** Ad-hoc `where('is_active', true)` queries ignored `status = 'published'` and `effective_from <= now()`, and unguarded draft creation/publication risked concurrent drafts or destroying scheduled future catalogues.
- **Correction Implemented:** Created `EffectiveCatalogueResolver` separating live published, future scheduled, draft, archived, and historical contracted catalogues; added transactional locking and single-draft DB guard; preserved scheduled versions during immediate publication.
- **Implementation Commit:** `7f97ccb0`
- **Regression Test:** `tests/Feature/Subscription/EffectiveCatalogueResolutionTest.php`
- **Browser Evidence:** Verified in `tests/e2e/subscription/commercial-configuration-and-checkout.spec.ts`
- **Final Verification Status:** `Corrected & Verified`

#### SUB-002 — Mutable Live Catalogue & Policy Leakage Into Active Contracts + Shallow Impact Preview

- **Severity:** P1
- **Domain:** Subscription / Contract Protection
- **File & Line Reference:** `app/Domains/Subscription/Contract/ContractSnapshotService.php`; `app/Domains/Subscription/Contract/CompanySubscriptionContractService.php`; `app/Domains/Subscription/Capacity/CompanyCapacityService.php`; `app/Domains/Subscription/Catalogue/CommercialVersioningService.php`; `app/Domains/Subscription/Lifecycle/SubscriptionLifecycleService.php`; `database/migrations/*_add_contract_snapshot_to_company_subscriptions.php`
- **Root Cause:** Live mutable rules (`SubscriptionIncludedCapacityRule`, `SubscriptionAddon`, `SubscriptionLifecyclePolicy`) were queried directly for active contracts instead of preserving immutable contracted capacity/lifecycle terms at purchase/activation/upgrade/renewal.
- **Correction Implemented:** Added persisted `contract_snapshot` JSON + `ContractSnapshotService`; updated `CompanyCapacityService`, `CoreModuleEntitlementResolver`, and `SubscriptionLifecycleService` to honor contracted snapshots; expanded `CommercialVersioningService::previewImpact()` across billing periods, period overrides, add-ons, capacity rules, and discount traces.
- **Implementation Commit:** `633847f7`
- **Regression Test:** `tests/Feature/Subscription/ContractProtectionSnapshotTest.php`
- **Browser Evidence:** Verified in `tests/e2e/subscription/commercial-configuration-and-checkout.spec.ts` (Admin draft impact preview + publish)
- **Final Verification Status:** `Corrected & Verified`

#### SUB-003 — Dynamic Billing Period Fallbacks, Pricing Edge Cases, Quote Binding & Parent Dependencies

- **Severity:** P1
- **Domain:** Subscription / Pricing & Quotes
- **File & Line Reference:** `app/Domains/Subscription/Catalogue/BillingPeriodService.php`; `app/Domains/Subscription/Purchase/SubscriptionPurchaseService.php`; `app/Domains/Subscription/Quota/QuotaAllocationService.php`; `app/Domains/Subscription/Contract/CompanySubscriptionContractService.php`; `app/Domains/Subscription/Catalogue/AddonDependencyResolver.php`
- **Root Cause:** Custom/day-based billing periods fell back to `SubscriptionTenure::Yearly` on contract drafts and used `1` month (`1/12`) instead of `duration_days / 365` in quota proration; mid-term upgrades dropped extra monetary rule deductions and renewal validation dropped parent add-on checks.
- **Correction Implemented:** Operated natively on `SubscriptionBillingPeriod` across contract creation, proration (`duration_days / 365`), invoices, and labels; enforced strict `quote_token` binding (company, items, quantities, billing period, catalogue version, totals, expiry, flow mode); verified dependency graphs across initial, upgrade, and renewal quotes.
- **Implementation Commit:** `bc191ce7`
- **Regression Test:** `tests/Feature/Subscription/DynamicBillingPeriodAndQuoteIntegrityTest.php`
- **Browser Evidence:** Verified custom 45-day (`sprint_45` / `45-Day Sprint (45 days)`) purchase E2E in `tests/e2e/subscription/commercial-configuration-and-checkout.spec.ts`
- **Final Verification Status:** `Corrected & Verified`

#### PRINT-001 — Simplified Minimal PDF Generator & Mismatched Attachment Rendering

- **Severity:** P1
- **Domain:** Print / Document Attachments
- **File & Line Reference:** `app/Domains/Print/DocumentPrintDataProvider.php`; `app/Domains/Print/Pdf/UnifiedPdfRenderer.php`; `app/Domains/Print/Pdf/TrueTypeUnicodeFont.php`; `app/Domains/Print/DocumentPrintAttachmentService.php`; `app/Domains/Print/PrintTemplateResolver.php`; `app/Http/Controllers/Branch/DocumentPdfController.php`; `resources/fonts/FreeSans.ttf`; `resources/fonts/FreeSansBold.ttf`; `docs/implementation/evidence/print-parity/*`
- **Root Cause:** Minimal placeholder PDF emitter dropped Unicode characters, omitted major document types, ignored template variants/copies/logos/overrides, and lacked unified data resolution with browser print views.
- **Correction Implemented:** Built unified `DocumentPrintDataProvider`, `UnifiedPdfRenderer` + `TrueTypeUnicodeFont` (`FreeSans`), `DocumentPdfController`, single-pass `PrintTemplateResolver`, immutable invoice supplier/bank snapshots, strict subject/No-Freight authorization, and refreshed all 22/22 browser print + PDF parity captures.
- **Implementation Commit:** `edda695b`, `624b0bd7`
- **Regression Test:** `tests/Feature/Print/UnifiedDocumentRenderingAndAttachmentTest.php`, `tests/Feature/Print/DocumentPrintFormatsAndAttachmentsTest.php`, `tests/e2e/print/print-parity-nexus-capture.spec.ts`
- **Browser Evidence:** 22/22 PDF + PNG preview captures verified under `docs/implementation/evidence/print-parity/CAPTURE_MANIFEST.md`
- **Final Verification Status:** `Corrected & Verified`

#### COM-004 — Incomplete Phase 9 Operational Event Wiring, Template Preview, Sharing & History UI

- **Severity:** P1
- **Domain:** Communications / Phase 9 Completion
- **File & Line Reference:** `app/Domains/Communications/CommunicationEventCatalog.php`; `app/Domains/Communications/OperationalNotificationBridge.php`; `app/Domains/Communications/CommunicationRecipientResolver.php`; `app/Domains/Communications/CommunicationTemplateRenderer.php`; `app/Domains/Communications/DocumentCommunicationSummaryService.php`; `app/Http/Controllers/Admin/CommunicationDeliveryController.php`; `app/Http/Controllers/Owner/OwnerCommunicationSettingsController.php`; `resources/js/components/communications/document-share-dialog.tsx`; `resources/js/components/communications/document-communication-history.tsx`
- **Root Cause:** Phase 9 foundation wired only `biltyCreated` and gated sharing routes under `lr.unified`, leaving Partload/OwnFleet/Accounting/Enquiry events, template previews, document history panels, and Owner/Admin delivery controls incomplete.
- **Correction Implemented:** Completed approved Phase 9 event catalog after transaction commit across Enquiry, Broker, OwnFleet, Partload, and Admin; implemented safe template preview/versioning, per-document share dialog + history + retry across all document screens, Owner communication preferences/credits/failure queues, and Admin deliveries/reconciliation UI.
- **Implementation Commit:** `b73f7a0a`
- **Regression Test:** `tests/Feature/Communications/Phase9OperationalIntegrationTest.php`
- **Browser Evidence:** Verified in `tests/e2e/communications/notifications-and-sharing.spec.ts` (2/2 Playwright Chrome journeys)
- **Final Verification Status:** `Corrected & Verified`

#### SEC-001 — Missing Server-Side No-Freight Redaction in Partload Challan, Main Challan, Delivery Receipt & Reports

- **Severity:** P1
- **Domain:** Security / RBAC (`No-Freight View`)
- **File & Line Reference:** `app/Http/Controllers/Branch/PartloadChallanController.php`; `app/Http/Controllers/Branch/PartloadMainChallanController.php`; `app/Http/Controllers/Branch/PartloadDeliveryReceiptController.php`; `app/Http/Controllers/Branch/PartloadInTransitController.php`; `app/Http/Controllers/Branch/PartloadPendingLoadingController.php`; `app/Domains/Partload/Reports/PartloadInTransitService.php`; `app/Domains/Partload/Reports/PartloadPendingLoadingService.php`
- **Root Cause:** Monetary freight/settlement columns were serialized in Inertia/report responses without enforcing `FreightAmountPresentation` / `PLATFORM_VIEW_FREIGHT`.
- **Correction Implemented:** Applied server-side `FreightAmountPresentation` / `PLATFORM_VIEW_FREIGHT` redaction across all Partload Challan, Main Challan, Delivery Receipt, Pending Loading, In-Transit controllers/services, and matching React pages.
- **Implementation Commit:** `17c459e5`
- **Regression Test:** `tests/Feature/Security/ComprehensiveSecurityAuditRegressionTest.php` (`SEC-001`)
- **Browser Evidence:** Verified No-Freight redaction on branch operations
- **Final Verification Status:** `Corrected & Verified`

#### SEC-002 — Spreadsheet Formula Injection (`CWE-1236`) in Accounting, Tally & Payout Exports

- **Severity:** P1
- **Domain:** Security / Output Encoding
- **File & Line Reference:** `app/Support/Export/SpreadsheetFormulaSanitizer.php`; `app/Domains/Accounting/Reporting/AccountingReportExporter.php`; `app/Domains/Accounting/Tally/TallySpreadsheetSanitizer.php`; `app/Domains/Broker/Voucher/VoucherPayoutExportService.php`; `app/Domains/Broker/Reports/BrokerOperationalReportService.php`; `app/Domains/Partload/Reports/PartloadOperationalReportService.php`
- **Root Cause:** Unsanitized string cells starting with `=`, `+`, `-`, `@`, `\t`, or `\r` could execute spreadsheet formulas upon CSV/XLS open; payout exports also lacked `PLATFORM_VIEW_FREIGHT` checks.
- **Correction Implemented:** Introduced shared `SpreadsheetFormulaSanitizer` and enforced across Accounting, Tally, Broker, Partload, and Voucher Payout CSV/SpreadsheetML exports, plus `PLATFORM_VIEW_FREIGHT` gate on payout exports.
- **Implementation Commit:** `17c459e5`
- **Regression Test:** `tests/Feature/Security/ComprehensiveSecurityAuditRegressionTest.php` (`SEC-002`)
- **Browser Evidence:** N/A (export downloads)
- **Final Verification Status:** `Corrected & Verified`

#### SEC-003 — Customer Web Session Test-Claim Guard (`EnforceWebSessionPolicy`)

- **Severity:** P1
- **Domain:** Security / Session Integrity
- **File & Line Reference:** `app/Http/Middleware/EnforceWebSessionPolicy.php`
- **Root Cause:** Ensured single-session test-claim bypass configuration can never bypass session token checks outside `testing`.
- **Correction Implemented:** Hardened `EnforceWebSessionPolicy` so test-claim bypass is strictly ignored outside `app()->environment('testing')`.
- **Implementation Commit:** `17c459e5`
- **Regression Test:** `tests/Feature/Security/ComprehensiveSecurityAuditRegressionTest.php` (`SEC-003`)
- **Browser Evidence:** Verified across multi-user Playwright E2E logins
- **Final Verification Status:** `Corrected & Verified`

#### SEC-004 & SEC-005 — Cross-Branch Document Isolation, Consent/Share Scoping & Cross-Engine Search Safety

- **Severity:** P1
- **Domain:** Security / Tenant Isolation & SQL Safety
- **File & Line Reference:** `app/Domains/Document/DocumentParentAccess.php`; `app/Domains/Document/DocumentAttachmentService.php`; `app/Http/Controllers/Branch/DocumentAttachmentController.php`; `app/Http/Controllers/Branch/DocumentCommunicationController.php`; `app/Http/Controllers/Branch/PartloadLoadingReportController.php`; `app/Domains/Company/OwnerGlobalPanelService.php`
- **Root Cause:** Document attachment/share/consent/loading-report paths lacked unified parent branch/module/permission checks (`DocumentParentAccess`), and `OwnerGlobalPanelService` had dialect-sensitive search predicates.
- **Correction Implemented:** Added `DocumentParentAccess`, strict per-document/branch/capability/permission enforcement on attachments, sharing, consent, and loading reports, and PostgreSQL/MySQL-safe case-insensitive search via `CaseInsensitiveLike`.
- **Implementation Commit:** `17c459e5`
- **Regression Test:** `tests/Feature/Security/ComprehensiveSecurityAuditRegressionTest.php` (`SEC-004`, `SEC-005`)
- **Browser Evidence:** Verified in `tests/e2e/communications/notifications-and-sharing.spec.ts`
- **Final Verification Status:** `Corrected & Verified`

#### SEC-006 — Vehicle Mutating Endpoints Ran Request Validation Before Ownership & RBAC Authorization

- **Severity:** P1
- **Domain:** Security / Authorization & Capability Boundaries
- **File & Line Reference:** `app/Http/Controllers/Branch/VehicleController.php:203-214,410-423,468-482,584-610`
- **Root Cause:** `VehicleController::store()`, `update()`, and `destroy()` invoked `$request->validate(...)` before checking branch RBAC (`can_create`, `can_edit`, `can_delete`) and company subscription vehicle ownership (`allowsVehicleOwnership`), returning `422` instead of `403` on forged unauthorized requests with invalid field values (discovered during E2E test `entitlements-drivers-portal.spec.ts`).
- **Correction Implemented:** Extracted `authorizeVehicleMutation()` and executed it prior to `$request->validate(...)` across `store()`, `update()`, and `destroy()`.
- **Implementation Commit:** `f0b90dde`
- **Regression Test:** `tests/Feature/Phase5/VehicleOwnershipClassificationTest.php`
- **Browser Evidence:** `tests/e2e/entitlements-drivers-portal.spec.ts` (`forgedStatus === 403`)
- **Final Verification Status:** `Corrected & Verified`

#### FIN-001, FIN-002 & FIN-003 — Company-Timezone Business Dates, Exact `DecimalMoney` Math & Row-Locked Financial Concurrency

- **Severity:** P1
- **Domain:** Financial Integrity
- **File & Line Reference:** `app/Support/Money/DecimalMoney.php`; `app/Support/Time/CompanyBusinessClock.php`; `app/Domains/Accounting/OperationalAccountingPoster.php`; `app/Domains/Broker/LorryHire/LorryHireAmountVerifier.php`; `app/Domains/Broker/LorryHire/LorryHireNegativeBalanceService.php`; `app/Domains/Consignment/BiltyPrintConfig.php`; `app/Domains/Partload/Delivery/PartloadDeliveryReceiptService.php`; `app/Domains/Partload/Challan/PartloadChallanService.php`; `app/Domains/Partload/Invoice/PartloadInvoiceService.php`; `app/Domains/OwnFleet/Trip/TripService.php`; `app/Domains/OwnFleet/Invoice/TripInvoicePaymentService.php`; `app/Http/Controllers/Branch/*`
- **Root Cause:** Operational default dates fell back to UTC `now()` across IST midnight boundaries; `(float)` casts introduced binary precision drift across DR GST, print config, hire amount verification, and proportional negative balance allocation; concurrent duplicate DR/LorryHire/Trip/allocation/invoice payments lacked pessimistic locking.
- **Correction Implemented:** Added `CompanyBusinessClock` and `DecimalMoney` (`bcmath` exact scale-2 arithmetic + largest-remainder proportional split), replaced float money casts across services/controllers, and added pessimistic `lockForUpdate()` guards for duplicate DRs, lorry hires, trips, allocations, and invoice overpayments.
- **Implementation Commit:** `077ef777`
- **Regression Test:** `tests/Feature/Finance/ComprehensiveFinancialIntegrityRegressionTest.php`
- **Browser Evidence:** Verified across Broker, OwnFleet, Partload & Accounting E2E suites
- **Final Verification Status:** `Corrected & Verified`

#### E2E-001 / UI-001..UI-003 — Company Onboarding 9-Step E2E, Owner Navigation Links & Sidebar React Key Fix

- **Severity:** P1
- **Domain:** Frontend & Browser E2E
- **File & Line Reference:** `resources/js/components/app-sidebar.tsx`; `resources/js/pages/owner/branches/create.tsx`; `resources/js/pages/owner/dashboard.tsx`; `app/Http/Controllers/Owner/OwnerBranchesController.php`; `app/Console/Commands/E2eSeedCompanyCreateCommand.php`; `tests/e2e/fixtures/auth.ts`; `tests/e2e/company/create-company.spec.ts`; `tests/e2e/communications/notifications-and-sharing.spec.ts`; `tests/e2e/subscription/commercial-configuration-and-checkout.spec.ts`; `tests/e2e/subscription-activation-broker-portal.spec.ts`; `tests/e2e/branch/*.spec.ts`; `tests/e2e/entitlements-drivers-portal.spec.ts`
- **Root Cause:** Legacy `/management/subscription` and `/owner/companies` links caused broken fallback navigation; switching panels toggled `<Link prefetch>` without a key triggering React `useEffect` hook-dependency size warning; `loginAs()` cached stale session cookies across DB resets; E2E specs used pre-redesign selectors and lacked communications/45-day coverage.
- **Correction Implemented:** Fixed fallback URLs and breadcrumbs, added mode-scoped `key` on `<Link prefetch>` in `app-sidebar.tsx`, updated `loginAs()` session email validation, added `notifications-and-sharing.spec.ts` and custom 45-day billing period checkout E2E, and rewrote/certified `create-company.spec.ts` and all branch/portal E2E suites.
- **Implementation Commit:** `c3bd7976`
- **Regression Test:** Playwright Chromium E2E specs (`create-company`, `notifications-and-sharing`, `commercial-configuration-and-checkout`, `subscription-activation-broker-portal`, `broker/complete-workflow`, `ownfleet/complete-workflow`, `partload/complete-workflow`, `entitlements-drivers-portal`, `branch/*`, `accounting/workspace-smoke`, `print-parity-nexus-capture`, `sidebar-two-levels`, `global-panel`, `enter-branch`, `create-branch-session-independence`)
- **Browser Evidence:** Executed against live isolated Laravel server + PostgreSQL `5433` in headless Chromium
- **Final Verification Status:** `Corrected & Verified`

---

### P2 — Medium Production Config & Query Performance Findings

#### PROD-001 — Production Session Cookie Security, Scheduler Overlap Guards & HTTPS Defaults

- **Severity:** P2
- **Domain:** Production Configuration & Operations
- **File & Line Reference:** `config/session.php`; `routes/console.php`; `app/Providers/AppServiceProvider.php`; `.env.example`; `docs/implementation/PRODUCTION_DEPLOYMENT_RUNBOOK.md`
- **Root Cause:** `SESSION_SECURE_COOKIE` previously defaulted to `null`; scheduled commands lacked `withoutOverlapping()`; `AppServiceProvider` did not enforce `URL::forceScheme('https')` for HTTPS `APP_URL` in production; `.env.example` contained duplicate CRM webhook lines and omitted fail-closed communication/payment flags.
- **Correction Implemented:** Set HTTPS-aware `SESSION_SECURE_COOKIE` default (`http_only=true`, `same_site=lax`), added `->withoutOverlapping()` across all scheduled jobs in `routes/console.php`, added `URL::forceScheme('https')` when `app()->isProduction()` and `APP_URL` uses `https://`, cleaned `.env.example`, and aligned `PRODUCTION_DEPLOYMENT_RUNBOOK.md`.
- **Implementation Commit:** `17c459e5`, `60c49bb1`
- **Regression Test:** `composer ci:preflight`, `tests/Feature/ProductionConfig*` / unit & feature checks
- **Final Verification Status:** `Corrected & Verified`

#### PERF-001..PERF-004 — Owner Global Panel N+1 Elimination, Batch Capacity & Single-Query Aggregates

- **Severity:** P2
- **Domain:** Performance / Database Queries & Cache Isolation
- **File & Line Reference:** `app/Models/CompanyMembership.php`; `app/Domains/Company/OwnerGlobalPanelService.php`; `app/Domains/Subscription/Lifecycle/SubscriptionStatusEvaluator.php`; `app/Domains/Subscription/Capacity/CompanyCapacityService.php`; `app/Domains/Company/OwnerUserProvisioningService.php`; `app/Domains/Company/OwnerBranchAdministrationService.php`; `app/Http/Controllers/Owner/OwnerCompaniesController.php`; `app/Http/Controllers/Owner/OwnerSubscriptionsController.php`; `app/Http/Controllers/Owner/OwnerGlobalUsersController.php`; `app/Http/Controllers/Owner/OwnerBranchesController.php`
- **Root Cause:** `OwnerGlobalPanelService` ran per-membership `BranchRoleAssignment` queries (`PERF-001`) and `2N` per-company subscription queries (`PERF-002`); `OwnerGlobalUsersController` and `OwnerBranchesController` queried branches and capacity snapshots inside company loops (`PERF-003`); `CompanyCapacityService::evaluate()` looped over every company membership with per-row `BranchAssignment::exists()` queries plus two separate `Vehicle` count queries (`PERF-004`).
- **Correction Implemented:** Added `CompanyMembership::roleAssignments()` eager loading (0 N+1 on membership rows), `SubscriptionStatusEvaluator::evaluateBatch()` + `OwnerGlobalPanelService::presentCompanyRows()` / `presentSubscriptionRows()`, `CompanyCapacityService::evaluateBatch()` + shared `purchasedCapacityFromSubscription()`, single-query `whereHas('branchAssignments', ...)` billable seat count, and combined `Vehicle` `COUNT(*) + SUM(CASE WHEN ownership = 'own' ...)` aggregate. Verified strict per-company/branch capability and permission cache isolation.
- **Implementation Commit:** `4d588b06`
- **Regression Test:** `tests/Feature/Performance/OwnerAndCapacityQueryPerformanceTest.php` (verified on both PostgreSQL 5433 and MySQL 3307)
- **Final Verification Status:** `Corrected & Verified`

---

## 3. External Integration & Credential Readiness Register (§76)

| ID          | Integration / Provider               | Implemented & Verified Locally                                                                                                              | External Dependency / Gate Remaining                                                                                   |
| ----------- | ------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------- |
| **EXT-001** | **Razorpay Payments**                | Official SDK Test Mode (`rzp_test_*`), signed webhook idempotency, fake testing gateway, fail-closed `DisabledPaymentGateway` in production | `PO-P3-PAY-PROD` formal authorization + production merchant `rzp_live_*` credentials & webhook secret                  |
| **EXT-002** | **GST e-Invoice / IRN**              | GST registration/tax liability models, CGST/SGST/IGST splits, immutable invoice snapshots, non-SAMPLE finalized tax invoices                | Statutory GSP API authorization, NIC credentials, and live IRN/QR generation integration                               |
| **EXT-003** | **E-Way Bill / ULIP**                | Local EWB number/date/expiry capture, validation, print rendering across LRs and OwnFleet allocations                                       | External NIC/ULIP API credentials, GSP contract, and automated sync authorization                                      |
| **EXT-004** | **Transactional Email (SMTP / SES)** | `EmailCommunicationProvider`, Laravel Mail, PDF attachments, signed webhook callback processor, consent & credits                           | Production SMTP / SES / Postmark / Resend credentials, SPF/DKIM/DMARC domain verification, and provider webhook secret |
| **EXT-005** | **SMS (DLT / HTTP Gateway)**         | `HttpSmsCommunicationProvider`, encrypted Admin provider config UI, callback HMAC verifier, credit ledger                                   | Production SMS provider API key/endpoint, TRAI DLT Entity ID, Sender ID, and approved DLT template IDs                 |
| **EXT-006** | **WhatsApp (Meta Cloud API)**        | `MetaWhatsAppCommunicationProvider`, attachment support, callback signature verification, opt-in consent enforcement                        | Meta Business Phone Number ID, Business Account ID, permanent access token, App Secret, and approved template names    |
| **EXT-007** | **Malware Scanner (Uploads)**        | Fail-closed `MalwareScannerFactory` in production (`PO-P1-DEPS`)                                                                            | Runtime ClamAV daemon or approved cloud malware-scanning service configured on production workers                      |

---

## 4. Phase 10 Readiness Assessment — OwnFleet Assets (§77)

Verified against `app/` and `docs/governing/Phases.md` (no Phase 10 features were speculatively added):

- **Implemented Prerequisites Only:**
    - `OwnerTyreLayout` / `TyreLayoutService` / `TyreLayoutController` (structural vehicle tyre-layout master + vehicle linkage)
    - Generic `DocumentAttachmentService` (`document_attachments` polymorphic file vault with private storage and scanning hook)
    - OwnFleet operational trip/diesel/expense spine (`Phase 5`, completed)
- **Not Implemented (Remains Out of Scope Until `PO-P10-AUTH`):**
    - Vehicle statutory document expiry/renewal tracking (Insurance, PUC, Fitness, National Permit, Road Tax reminders)
    - Tyre inventory, serial tracking, fitting/removal/rotation/retreading, and tyre cost-per-km lifecycle
    - Battery lifecycle tracking & warranty claims
    - Preventive maintenance schedules, service logs, and compliance alerts
    - Spare parts store, stock receipts/issues, and weighted-average stock valuation
    - Workshop job cards, mechanic allocation, and automated accounting expense reconciliation
    - Driver attendance & payroll modules
- **Readiness Verdict:** Phase 10 foundations (Vehicle master, `OwnerTyreLayout`, `DocumentAttachmentService`, `CostCentreProvisioningService`, `OperationalAccountingPoster`, and `OperationalNotificationBridge`) are stable and tenant-isolated; Phase 10 implementation should only start upon formal PO authorization and design approval.

---

## 5. Phase 11 Readiness Assessment — Reports, Migration & Certification (§78)

Verified against `app/`, `routes/web.php`, and `docs/governing/Phases.md`:

- **Already Implemented:**
    - Branch Operational Reports & Exports: `BrokerReportController` / `BrokerOperationalReportService`, `PartloadReportController` / `PartloadOperationalReportService`, `PartloadLoadingReportController` (formula-sanitized CSV/export + No-Freight redaction)
    - Accounting Financial Statements & Exports: `AccountingReportController`, `AccountingReportExportController` (Trial Balance, P&L, Balance Sheet, Cash/Funds Flow, Cash/Bank Books, Bank Reconciliation, Outstanding, Tax Summary, Ledger Reconciliation; CSV + SpreadsheetML)
    - Internal CRM Summary Dashboard: `SummaryDashboardController`
- **Remaining / Pending Before Phase 11 Closure:**
    - **Platform Admin Subscription, Usage & Audit Reporting:** Dedicated Admin subscription revenue/cohort, storage/quota/credit consumption, and platform audit export dashboards (beyond per-table index listings)
    - **Legacy Data Migration ETL & Cutover Verification:** Approved migration scripts, staging deduplication, parallel-run balance/LR/hire/trip/invoice reconciliation tooling (`docs/implementation/LEGACY_MIGRATION_READINESS_ASSESSMENT.md`)
    - **5,000-CCU Load & Performance Certification:** k6/load test execution with recorded RPS, p95/p99 latency, queue throughput, and Redis/PostgreSQL pool saturation evidence
    - **Managed Infrastructure Backup / PITR Restore Drill:** Executed restore drill + documented RTO/RPO evidence on staging/production PostgreSQL & S3 infrastructure
    - **Remote CI Certification:** PO-handled `git push` to run GitHub Actions against the pushed tip

---

## 6. Final Verification Gate Results (Stage 16)

| Gate / Environment                                                         | Command                                                                                                                                                                    | Result                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                         |
| -------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Preflight (`composer ci:preflight`) — PostgreSQL `127.0.0.1:5433`**      | `NEXUS_TEST_DB_PORT=5433 composer ci:preflight`                                                                                                                            | **PASS (Exit 0):** Pint clean; Larastan 0 errors; Wayfinder clean; `vp check` (870 files formatted, 530 lint-clean); `tsc` 0 errors; `vp build` green; Unit 45/45; `--group=no-db` 22/22; `certification-focused` 86/86 (1,283 assertions); targeted financial/Tally/OwnFleet suites 19/19                                                                                                                                                                                                                                                                                                     |
| **Concurrency Suite — PostgreSQL `127.0.0.1:5433`**                        | `NEXUS_TEST_DB_PORT=5433 php artisan test --group=concurrency --compact`                                                                                                   | **PASS:** 6 / 6 passed (11 assertions)                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                         |
| **Full 8-Worker Parallel Suite — PostgreSQL `127.0.0.1:5433`**             | `NEXUS_TEST_DB_PORT=5433 composer test:parallel`                                                                                                                           | **PASS:** 1,900 tests — **1,897 passed, 3 skipped (documented MySQL-only/Fortify-conditional skips), 0 failed** (19,629 assertions)                                                                                                                                                                                                                                                                                                                                                                                                                                                            |
| **Focused Audit & Feature Suite — MySQL 8.4 (`127.0.0.1:3307`)**           | `DB_CONNECTION=mysql DB_PORT=3307 ... php artisan test --compact` across all 13 remediated subscription, comms, print, security, finance, vehicle & performance test files | **PASS:** 63 / 63 passed (1,013 assertions)                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                    |
| **Browser E2E & Print Parity — Playwright Chromium (`:8011` + PG `5433`)** | Targeted Playwright specs across onboarding, comms, subscriptions, Broker, OwnFleet, Partload, Accounting, RBAC & print parity                                             | **PASS:** Verified `create-company` (3/3), `notifications-and-sharing` (2/2), `commercial-configuration-and-checkout` (4/4), `subscription-activation-broker-portal` (4/4), `branch/party-tds` (1/1), `branch/lr-context-and-party` (2/2), `entitlements-drivers-portal` (3/3), `broker/complete-workflow` (1/1), `ownfleet/complete-workflow` (5/5), `partload/complete-workflow` (1/1), `accounting/workspace-smoke` (2/2), `print-parity-nexus-capture` (22/22 PDF+PNG), `sidebar-two-levels` (2/2), `global-panel` (2/2), `enter-branch` (1/1), `create-branch-session-independence` (1/1) |
| **Remote Push Policy**                                                     | Repository policy                                                                                                                                                          | **Enforced:** All commits remain local on `main`; zero `git push` or remote publishing executed                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                |
