# Comprehensive Source Code Audit Register — TruckBill Nexus

**Audit Baseline HEAD:** `9bb8b510e268e1c52910a7fb63370a153037b733`  
**Audit Date:** 2026-12-04  
**Scope:** Complete repository audit across `app/`, `bootstrap/`, `config/`, `database/` (`migrations/`, `factories/`, `seeders/`), `resources/` (`js/`, `css/`, `views/`), `routes/`, `tests/`, `.github/workflows/`, `composer.json`, `package.json`, `.env.example`, and deployment configuration (`docs/implementation/PRODUCTION_DEPLOYMENT_RUNBOOK.md`). Generated build/vendor outputs (`vendor/`, `node_modules/`, `public/build/`, `bootstrap/cache/`) excluded from manual line review and checked via build/dependency verification.

---

## 1. Repository Source Inventory Summary

| Area                                                                            | File Count | Verification Coverage                                                                          |
| ------------------------------------------------------------------------------- | ---------: | ---------------------------------------------------------------------------------------------- |
| `app/` (Controllers, Domains, Models, Jobs, Providers, Console, Rules, Support) |       660+ | Audited execution paths, controllers, domain services, jobs, commands, and models              |
| `bootstrap/`, `config/`, `routes/`, `.github/workflows/`                        |         38 | Audited middleware, CSRF exemptions, session/cookie/file/mail/queue configs, schedules, CI     |
| `database/` (`migrations/`, `factories/`, `seeders/`)                           |        177 | Audited tenant FKs, unique/check constraints, PgSQL/MySQL dialect compatibility, seeders       |
| `resources/` (`js/`, `css/`, `views/`)                                          |        538 | Audited navigation, forms, print layouts, Inertia props, Blade exports/emails, Vite/TS config  |
| `tests/` (Unit, Feature, LegacyParity, E2E)                                     |       200+ | Audited test coverage, concurrency tests, onboarding E2E (`create-company.spec.ts`), CI parity |

---

## 2. Audit Findings Register

> Status values: `Open` | `In Progress` | `Corrected & Verified` | `External Dependency / PO Gate`

### P0 — Critical Production Safety & Security

#### PAY-001 — Fail-Open Fallback to `FakePaymentGateway` Outside Testing / Local

- **Severity:** P0
- **Domain:** Subscription / Payments
- **File & Line Reference:** `app/Domains/Subscription/Payments/Gateway/PaymentGatewayAuthorization.php:77-90,124-130`; `app/Providers/AppServiceProvider.php:78-83`; `app/Domains/Subscription/Payments/Gateway/FakePaymentGateway.php:15-17`; `app/Domains/Subscription/Payments/CheckoutVerificationService.php`; `app/Domains/Subscription/Payments/PaymentEventProcessor.php:142-145,333-341`; `app/Http/Controllers/Owner/OwnerSubscriptionController.php:175,322,367-376,984-1003`
- **Actual Implementation:** `PaymentGatewayAuthorization::selectedGateway()` falls back to `'fake'` whenever Razorpay Test Mode credentials are absent, regardless of `APP_ENV` (`production` or `staging`). `assertGatewayAllowed('fake')` returns without environment checks. `CheckoutVerificationService` and `PaymentEventProcessor` do not verify `$intent->gateway === $gateway->name()` or reject previously `cancelled`/`failed` intents. Legacy `OwnerSubscriptionController::checkout()` charges `discounted_annual_total` directly without authoritative quote recalculation.
- **Expected Implementation:** Environment-safe fail-closed gateway selection: allow deterministic `fake` only in `testing` or explicitly authorized `local` (`SUBSCRIPTION_ALLOW_FAKE_GATEWAY=true`); allow `razorpay_test` only in non-production with valid `rzp_test_*` credentials; allow production gateway only when explicitly PO-authorized (`PO-P3-PAY-PROD`) and configured; otherwise bind `DisabledPaymentGateway` which blocks order creation, browser callback verification, fake checkout simulation, and webhook realization while rendering a disabled-checkout message in the Owner UI. Enforce intent-gateway match, order/payment/amount/currency/company/quote verification, and replay/terminal-state rejection.
- **Reproduction Procedure:** Set `APP_ENV=production` with empty `RAZORPAY_KEY_ID` and resolve `app(PaymentGateway::class)` or call `PaymentGatewayAuthorization::selectedGateway()` → resolves `'fake'` / `FakePaymentGateway` with deterministic test webhook secret `'test-webhook-secret-not-for-production'`.
- **Security / Business Impact:** Simulated orders, checkout callbacks, or webhook calls signed with the hardcoded test secret could activate paid subscriptions in production/staging with zero real payment realization.
- **Root Cause:** Default fallback branch in `selectedGateway()` and `resolveBindingClass()` lacked environment restriction and a fail-closed `DisabledPaymentGateway` state.
- **Proposed Correction:** Introduce `DisabledPaymentGateway`, restrict `fake` to `testing` (or `local` with explicit config flag), restrict `staging` to authorized non-prod gateway, fail closed in `production` until PO authorization + live credentials exist, enforce gateway & intent/quote consistency across all payment entry points, and disable checkout actions cleanly in UI.
- **Implementation Commit:** `Pending`
- **Regression Test:** `tests/Feature/Subscription/ProductionPaymentSafetyTest.php`
- **Browser Evidence:** Verified Owner subscription checkout disabled banner when gateway unavailable
- **Final Verification Status:** `Open`

#### COM-001 — Unauthenticated Communication Provider Webhook Callback & Uncontrolled State Machine

- **Severity:** P0
- **Domain:** Communications / Webhooks
- **File & Line Reference:** `app/Http/Controllers/CommunicationCallbackController.php:19-54`; `routes/web.php:128-130`; `bootstrap/app.php:36`; `app/Domains/Communications/Enums/CommunicationDeliveryStatus.php:7-26`
- **Actual Implementation:** `POST /webhooks/communications/{provider}` is CSRF-exempt (`bootstrap/app.php:36`) and bypasses session policy, yet `CommunicationCallbackController::handle()` performs zero signature/secret verification, accepts arbitrary `provider` strings, defaults missing `status` to `Delivered`, accepts unvalidated status values, queries `CommunicationDeliveryAttempt` globally by `provider_reference` with no provider/account/company isolation, and permits status regression (`read -> sent`, `failed -> delivered`) without timestamp/replay checks or credit reconciliation.
- **Expected Implementation:** Provider-specific callback authenticator validating authorized provider, HMAC/secret signature over raw request payload, payload schema, timestamp freshness window, and replay protection; resolve attempts strictly scoped by `(provider, provider_account_ref, provider_reference, company_id, delivery_request_id)`; validate allowed transitions via an authoritative delivery state machine preventing backward regression or terminal-state mutation; trigger idempotent credit consumption/release reconciliation.
- **Reproduction Procedure:** Send an unauthenticated `POST /webhooks/communications/any-string` with JSON `{"provider_reference": "<ref>"}` (no signature, no `status`) → controller returns `200` and marks the matching delivery `delivered` regardless of provider or company.
- **Security / Business Impact:** Unauthenticated attackers can forge delivery receipts, flip failed/cancelled deliveries to delivered, collide across providers/customer WhatsApp accounts, and corrupt billing credit accounting.
- **Root Cause:** Stub callback handler lacked signature middleware/verification, provider-account scoping, and state-transition validation.
- **Proposed Correction:** Build `CommunicationCallbackVerificationService` + `CommunicationDeliveryStateMachine` + `CommunicationWebhookEvent` replay table/guard; enforce provider/account/company scoping and exact state transitions.
- **Implementation Commit:** `Pending`
- **Regression Test:** `tests/Feature/Communications/CommunicationCallbackSecurityTest.php`
- **Browser Evidence:** N/A (webhook ingress)
- **Final Verification Status:** `Open`

#### COM-002 — Production Sandbox Communication Fallback & Missing Provider Configuration

- **Severity:** P0
- **Domain:** Communications / Providers
- **File & Line Reference:** `app/Domains/Communications/CommunicationProviderRegistry.php:19-39`; `app/Domains/Communications/Providers/SandboxSmsCommunicationProvider.php`; `app/Domains/Communications/Providers/SandboxWhatsAppCommunicationProvider.php`; `app/Domains/Communications/Providers/EmailCommunicationProvider.php`
- **Actual Implementation:** `CommunicationProviderRegistry` unconditionally binds `SandboxSmsCommunicationProvider` and `SandboxWhatsAppCommunicationProvider` across all environments including `production`. In production without real SMS/WhatsApp credentials, customer messages are marked `accepted` with `sandbox-sms:*` / `sandbox-wa:*` IDs and customer communication credits are deducted despite zero actual dispatch. No Internal Admin provider configuration persistence/UI or live HTTP SMS/Meta WhatsApp Cloud API adapters exist.
- **Expected Implementation:** Environment-aware registry permitting sandbox adapters strictly in `testing` or explicitly authorized non-production environments; real HTTP SMS and Meta WhatsApp Cloud API adapters + Laravel Mail email provider driven by secure configuration; fail closed (`UnavailableCommunicationProvider`) in production/unconfigured channels without falsely reporting delivery or deducting credits; Internal Admin provider configuration surface (availability, provider account ref, sender ID, channels, capabilities, credential status without exposing secrets, health status).
- **Reproduction Procedure:** Resolve `app(CommunicationProviderRegistry::class)` with `APP_ENV=production` → `forChannel('sms')` returns `SandboxSmsCommunicationProvider` and `forChannel('whatsapp')` returns `SandboxWhatsAppCommunicationProvider`.
- **Security / Business Impact:** Production customers would be charged credits and shown false `Accepted` deliveries while SMS/WhatsApp messages are silently discarded.
- **Root Cause:** Hardcoded sandbox array in `CommunicationProviderRegistry::__construct()` without environment gating, live adapters, or provider configuration table.
- **Proposed Correction:** Add `communication_provider_configs` table (encrypted secret storage, redacted Inertia props/logs), `HttpSmsCommunicationProvider`, `MetaWhatsAppCommunicationProvider`, `UnavailableCommunicationProvider`, environment-aware `CommunicationProviderRegistry`, and Admin provider management UI/endpoints.
- **Implementation Commit:** `Pending`
- **Regression Test:** `tests/Feature/Communications/EnvironmentProviderRegistryTest.php`
- **Browser Evidence:** Verified Admin provider configuration status UI & Owner disabled-channel UX
- **Final Verification Status:** `Open`

#### COM-003 — Communication Job Non-Atomic Claim, Missing Dispatch-Time Consent Check & Credit Settlement Races

- **Severity:** P0
- **Domain:** Communications / Queue, Consent & Credits
- **File & Line Reference:** `app/Jobs/ProcessCommunicationDeliveryJob.php:30-116`; `app/Domains/Communications/CommunicationDispatchService.php:40-100`; `app/Domains/Communications/CommunicationCreditService.php:18-134`; `app/Domains/Communications/CommunicationConsentService.php:14-45`; `database/migrations/2026_12_02_174505_create_communications_notification_foundation_tables.php:95-108,125-138`
- **Actual Implementation:** (1) `ProcessCommunicationDeliveryJob` performs non-atomic read then `update(['status' => 'processing'])` and calculates `attempt_number` via `max() + 1` without DB uniqueness; (2) `CommunicationDispatchService` passes up to 191-char `dedupe_key` into `communication_credit_ledger_entries.reference_id` (`VARCHAR(36)`), causing SQL truncation on keys > 36 chars; (3) `CommunicationCreditService::reserve()` sums ledger entries without locking the company row, enabling concurrent overdrafts; (4) `markReservationConsumed()` and `releaseReservation()` lack idempotency guards (allowing double settlement); (5) `ProcessCommunicationDeliveryJob` does not revalidate recipient consent/revocation, channel availability, company status, entitlement, or preferences before calling the provider, immediately marks `Accepted` as `Consumed`, catches all `Throwable` blindly, and lacks stale `Processing` recovery, backoff, and transient/permanent error classification.
- **Expected Implementation:** Atomic conditional `UPDATE` claim with `execution_token` and `processing_started_at` (plus stale-lock recovery), unique `(delivery_request_id, attempt_number)` constraint, 36-char UUID `delivery_request_id` as credit `reference_id` + idempotency key constraint preventing duplicate consumption/release, locked `reserve()` balance check, dispatch-time revalidation of consent/preferences/entitlement/company/channel, transient vs permanent vs ambiguous failure classification, exponential backoff + max attempts, and authorized manual retry/reconciliation without blind retry on ambiguous provider outcomes.
- **Reproduction Procedure:** Queue a delivery with `dedupeKey: 'bilty-created:11111111-1111-1111-1111-111111111111'` (> 36 chars) and `creditMicros: 1` → SQL truncation error on `communication_credit_ledger_entries.reference_id`; or revoke consent between `queue()` and job execution → message still dispatches.
- **Security / Business Impact:** Duplicate external sends, double credit release/consumption, credit overdrafts, sending messages after user opt-out, and crashes on standard dedupe keys.
- **Root Cause:** Missing atomic claim tokens, missing DB uniqueness/row locks, missing dispatch-time gate, and length mismatch on `reference_id`.
- **Proposed Correction:** Forward migration adding `execution_token`, `processing_started_at`, `provider_key`, `provider_account_ref`, `error_code`, `is_transient`, unique `(delivery_request_id, attempt_number)`, and unique credit settlement idempotency; refactor `ProcessCommunicationDeliveryJob`, `CommunicationDispatchService`, `CommunicationCreditService`, and `CommunicationConsentService`.
- **Implementation Commit:** `Pending`
- **Regression Test:** `tests/Feature/Communications/CommunicationConcurrencyAndCreditTest.php`
- **Browser Evidence:** N/A (queue/concurrency)
- **Final Verification Status:** `Open`

---

### P1 — High Commercial, Print, Security & Financial Integrity Findings

#### SUB-001 — Inconsistent Effective-Date Catalogue Resolution & Publication Concurrency

- **Severity:** P1
- **Domain:** Subscription / Commercial Catalogue
- **File & Line Reference:** `app/Domains/Subscription/Capacity/CompanyCapacityService.php:256-259`; `app/Http/Controllers/Owner/OwnerSubscriptionController.php:1033-1038`; `app/Domains/Subscription/Catalogue/CommercialVersioningService.php:61-74,241-246,374-406`; `app/Console/Commands/E2eSeedCompanyCreateCommand.php:208`; `database/seeders/LocalDemoWorkspaceSeeder.php:1912`
- **Actual Implementation:** `CompanyCapacityService::resolveCatalogueForSubscription()` and `OwnerSubscriptionController::activeCatalogue()` select `where('is_active', true)->orderByDesc('effective_from')->first()` without `status = 'published'` and `effective_from <= now()`, while `CommercialVersioningService::publish()` sets `is_active = true` immediately on future-scheduled publications. Furthermore, immediate publication archives all `is_active = true` rows — silently destroying already-scheduled future versions. `createDraftFromActive()` and `publish()` validate draft state outside database transactions/locks.
- **Expected Implementation:** One authoritative `EffectiveCatalogueResolver` resolving live effective published catalogue (`status = 'published' AND is_active = true AND (effective_from IS NULL OR effective_from <= now())` ordered deterministically), future scheduled catalogues, draft catalogue, archived catalogues, and historical contracted catalogues; transactional locking + DB guard preventing concurrent drafts and concurrent publication; immediate publication archives only previously effective live versions while explicitly handling/preserving scheduled future versions.
- **Reproduction Procedure:** Publish a draft scheduled for `+7 days` → `OwnerSubscriptionController::activeCatalogue()` immediately returns the future catalogue to customers before `effective_from`.
- **Security / Business Impact:** Customers are billed under unlaunched future tariffs prematurely; immediate hotfixes silently delete scheduled future price launches; concurrent admin clicks create duplicate drafts.
- **Root Cause:** Fragmented catalogue queries lacking effective-date filters and unguarded publish/draft transitions.
- **Proposed Correction:** Create `EffectiveCatalogueResolver`, replace all ad-hoc `where('is_active', true)` queries, fix `publish()` archival criteria and transactional locking, and add comprehensive effective-date & concurrency tests.
- **Implementation Commit:** `Pending`
- **Regression Test:** `tests/Feature/Subscription/EffectiveCatalogueResolutionTest.php`
- **Browser Evidence:** Verified Admin Catalogue `Live` vs `Scheduled` indicators & Owner checkout tariff matching
- **Final Verification Status:** `Open`

#### SUB-002 — Mutable Live Catalogue & Policy Leakage Into Active Contracts + Shallow Impact Preview

- **Severity:** P1
- **Domain:** Subscription / Contract Protection
- **File & Line Reference:** `app/Domains/Subscription/Capacity/CompanyCapacityService.php:66-106,159`; `app/Domains/Subscription/Catalogue/CommercialCatalogueConfigService.php:141-687`; `app/Domains/Subscription/Catalogue/SubscriptionCatalogueAdminService.php:419`; `app/Domains/Subscription/Contract/CompanySubscriptionContractService.php`; `app/Domains/Subscription/Catalogue/CommercialVersioningService.php:225-363`
- **Actual Implementation:** `CompanyCapacityService` computes branch, seat, vehicle, storage, and credit entitlements from mutable live `SubscriptionIncludedCapacityRule` rows, live `SubscriptionAddon::storage_bytes_per_unit`, and live `SubscriptionLifecyclePolicy::ownerIsBillableSeat()`. `CommercialCatalogueConfigService` updates period definitions, period prices, capacity rules, discount rules, pricing policies, and lifecycle policies in place without pinning contracted entitlements on `CompanySubscription`. `previewImpact()` checks only annual base prices, discount values, 3 yearly quotes, and raw active subscription counts.
- **Expected Implementation:** Persist comprehensive immutable contracted entitlement/pricing/period/grace snapshots (`contract_snapshot` + `CompanySubscriptionSnapshot`) at checkout/activation/upgrade/renewal; evaluate capacity, grace days, owner billable-seat rules, and renewal terms from the contract's pinned snapshot rather than mutable live rules; enforce draft-workflow governance for commercial catalogue rules while distinguishing operational platform policies; expand `previewImpact()` across billing periods, period overrides, add-on dependencies, included capacities, stacking rules, upgrade/renewal quotes, and actual contract snapshot protection verification.
- **Reproduction Procedure:** Activate a subscription with 2 included branches, then edit the active catalogue's `branches` capacity rule from `2` to `1` → existing paid customer immediately loses branch creation capacity.
- **Security / Business Impact:** Retroactive silent reduction of customer purchased capacity, billing period duration changes altering existing terms, and inaccurate admin impact analysis.
- **Root Cause:** Lack of persisted capacity/period/lifecycle contract snapshots on `CompanySubscription` and direct mutation of active catalogue rules.
- **Proposed Correction:** Add `contract_snapshot` JSON persistence (and backward-compatible migration/hydration for existing records) in `CompanySubscriptionContractService` & `SubscriptionPurchaseService`, read contracted snapshot in `CompanyCapacityService` & `SubscriptionLifecycleService`, protect published catalogue edits vs draft workflow, and expand `previewImpact()`.
- **Implementation Commit:** `Pending`
- **Regression Test:** `tests/Feature/Subscription/ContractProtectionSnapshotTest.php`
- **Browser Evidence:** Verified Admin Impact Preview & Owner subscription capacity display
- **Final Verification Status:** `Open`

#### SUB-003 — Dynamic Billing Period Fallbacks, Pricing Edge Cases, Quote Binding & Parent Dependencies

- **Severity:** P1
- **Domain:** Subscription / Pricing & Quotes
- **File & Line Reference:** `app/Domains/Subscription/Catalogue/BillingPeriodService.php:85-88`; `app/Domains/Subscription/Purchase/SubscriptionPurchaseService.php:327-351,997,1140`; `app/Domains/Subscription/Quota/QuotaAllocationService.php:31-38`; `app/Domains/Subscription/Pricing/SubscriptionPricingCalculator.php:185-225`
- **Actual Implementation:** `BillingPeriodService::toEnumOrDefault()` maps custom/day-based periods to `SubscriptionTenure::Yearly`; `SubscriptionPurchaseService::initiateCheckout()` passes that `Yearly` fallback enum into `createDraftContract()` (creating a `draft_created` snapshot with Yearly math before overwriting `discounted_annual_total` with `total_payable`), and allows empty `quote_token` fallback; `QuotaAllocationService::prorateIncludedUnits()` uses `effectiveMonths()` which treats `'day'` periods as `1` full month (`1/12` instead of `duration_days / 365`); `quoteMidTermUpgrade()` hardcodes `extra_rule_monetary_applied => '0.00'`; `quoteRenewal()` passes `alreadySubscribedAddonCodes: []` when validating parent-dependent add-ons.
- **Expected Implementation:** Eliminate silent `Yearly` fallback on dynamic periods across contract drafts, activation, renewal, quota proration (`duration_days / 365`), invoice descriptions, and labels; enforce `quote_token` binding (authorized company, modules, add-ons, quantities, billing period, catalogue version, pricing policy, discounts, tax, payable amount, expiry, flow mode) blocking cross-company replay, draft/scheduled tampering, or quote-intent mismatch; validate full parent-dependent add-on dependency graph across initial, upgrade, renewal, and parent expiry; fix mid-term extra rule monetary calculation.
- **Reproduction Procedure:** Configure a `14_days` (`14 day`) billing period with `1000` LR monthly credits → `prorateIncludedUnits` yields `83.33` credits (`1/12` year) instead of `38.36` (`14/365` year), and `createDraftContract` records a Yearly snapshot on the contract.
- **Security / Business Impact:** Incorrect quota allocation, inaccurate custom-period contracts/invoices, bypassed upgrade discount rules, and potential quote parameter mismatch.
- **Root Cause:** Legacy reliance on fixed 6-case `SubscriptionTenure` enum alongside newer dynamic `SubscriptionBillingPeriod` records.
- **Proposed Correction:** Update `BillingPeriodService`, `CompanySubscriptionContractService`, `SubscriptionPurchaseService`, `QuotaAllocationService`, and `SubscriptionLifecycleService` to operate natively on `SubscriptionBillingPeriod` definitions and strict `SubscriptionQuote` validation.
- **Implementation Commit:** `Pending`
- **Regression Test:** `tests/Feature/Subscription/DynamicBillingPeriodAndQuoteIntegrityTest.php`
- **Browser Evidence:** Verified custom billing period & parent-dependent add-on checkout journey
- **Final Verification Status:** `Open`

#### PRINT-001 — Simplified Minimal PDF Generator & Mismatched Attachment Rendering

- **Severity:** P1
- **Domain:** Print / Document Attachments
- **File & Line Reference:** `app/Domains/Print/DocumentPrintAttachmentService.php:35-353`; `app/Http/Controllers/Branch/BrokerInvoiceController.php:325-350`; `app/Http/Controllers/Branch/TripInvoiceController.php:315-336`; `app/Http/Controllers/Branch/PartloadInvoiceController.php:333-358`
- **Actual Implementation:** `DocumentPrintAttachmentService` uses `renderMinimalPdf()` which emits a single-page Helvetica text dump, strips all non-ASCII characters (corrupting Hindi/Unicode customer names/addresses), omits `memo_pod`, `payment_receipt`, `driver_settlement`, `accounting_voucher`, `subscription_invoice`, uses incomplete stubs for `partload_bilty`, falls back to `'Document Ref: <id>'` on unresolved records, ignores template variants (`legacy_modern_a`, `legacy_modern_c`, `gst`, `compact`, etc.), paper sizes, orientations, multi-copy Bilties, and company logos/signatures. Issued operational invoices read live mutable `Company` profile attributes instead of immutable issuance snapshots.
- **Expected Implementation:** Unified `DocumentPrintDataProvider` + shared Blade HTML templates matching all 15 Legacy-equivalent document formats/variants + dual-mode `UnifiedPdfRenderer` (Headless Chromium where available + pure-PHP UTF-8 TrueType/multi-page/image PDF renderer for zero-dependency MySQL/CI safety) powering Browser Print, Print Preview, PDF Download, Email Attachment, and WhatsApp Attachment; explicit failure when a subject cannot be resolved or authorized; No-Freight redaction on rendered documents; full supplier/bank snapshot preservation on issued customer tax invoices.
- **Reproduction Procedure:** Share a Bilty with Hindi consignor name `श्रीराम ट्रांसपोर्ट` and `legacy_modern_a` template via email → attachment PDF strips the Hindi name to blank, omits table grids, goods rows, E-Way Bills, GST summary, copies, and logo.
- **Security / Business Impact:** Customer-facing email/WhatsApp attachments fail to match printed tax invoices/Bilties, drop Unicode names, and could leak blank stubs or unredacted freight.
- **Root Cause:** Minimal placeholder PDF helper created during initial Phase 9 scaffolding without connecting to a unified document data/template renderer.
- **Proposed Correction:** Implement `DocumentPrintDataProvider`, unified HTML/Blade templates for all 15 document types, `PurePhpUnicodePdfRenderer` + optional Chromium PDF driver, PDF download endpoint, and snapshot supplier/bank fields on issued invoices.
- **Implementation Commit:** `Pending`
- **Regression Test:** `tests/Feature/Print/UnifiedDocumentRenderingAndAttachmentTest.php`
- **Browser Evidence:** Verified print preview, PDF download, and email/WhatsApp attachment parity
- **Final Verification Status:** `Open`

#### COM-004 — Incomplete Phase 9 Operational Event Wiring, Template Preview, Sharing & History UI

- **Severity:** P1
- **Domain:** Communications / Phase 9 Completion
- **File & Line Reference:** `app/Domains/Communications/OperationalNotificationBridge.php:20-47`; `app/Http/Controllers/Branch/DocumentCommunicationController.php:26-123`; `app/Http/Controllers/Admin/CommunicationTemplateController.php`; `app/Http/Controllers/Owner/OwnerCommunicationSettingsController.php`; `routes/web.php:420-421`; `database/seeders/CommunicationFoundationSeeder.php`
- **Actual Implementation:** Only `biltyCreated()` is wired in `OperationalNotificationBridge`; `POST /communications/share` & `POST /communications/consent` are gated under `company.capability:lr.unified` (blocking Partload/Accounting companies); `DocumentCommunicationController::share()` lacks document-type RBAC/branch/No-Freight authorization; sharing dialog & per-document communication history are absent from most document screens; Admin template management lacks language/preview/version view and Owner communication settings lacks company/branch preferences, usage/credit ledger, pending/failed/reconciliation queues, and authorized retry.
- **Expected Implementation:** Complete approved Phase 9 event catalog across Enquiry, Broker, OwnFleet, Partload, and Administration emitted after transaction commit; safe template variable substitution & preview (no arbitrary execution); reusable `DocumentShareDialog` + per-document communication history & retry across operational document views; full session-independent Owner communication & usage/failure management; full Internal Admin template + provider configuration views.
- **Reproduction Procedure:** Log into a Partload-only company and attempt to share a Partload Challan → `403` from `company.capability:lr.unified`.
- **Security / Business Impact:** Approved Phase 9 capabilities are unusable across Partload, OwnFleet, Accounting, Enquiry, and Owner/Admin operational workflows.
- **Root Cause:** Phase 9 landed only initial foundation + `biltyCreated` stub.
- **Proposed Correction:** Expand `CommunicationFoundationSeeder`, `OperationalNotificationBridge`, domain event hooks, `DocumentCommunicationController`, `CommunicationTemplateController`, `OwnerCommunicationSettingsController`, and shared React components (`DocumentShareDialog`, `DocumentCommunicationHistory`).
- **Implementation Commit:** `Pending`
- **Regression Test:** `tests/Feature/Communications/Phase9OperationalIntegrationTest.php`
- **Browser Evidence:** Verified Notification Centre, Document Share Dialog, Communication History, Owner/Admin views
- **Final Verification Status:** `Open`

#### SEC-001 — Missing Server-Side No-Freight Redaction in Partload Challan, Main Challan & Delivery Receipt Endpoints

- **Severity:** P1
- **Domain:** Security / RBAC (`No-Freight View`)
- **File & Line Reference:** `app/Http/Controllers/Branch/PartloadChallanController.php:382-420,522-572`; `app/Http/Controllers/Branch/PartloadMainChallanController.php:387-439,515-575`; `app/Http/Controllers/Branch/PartloadDeliveryReceiptController.php:321-359,416-491`
- **Actual Implementation:** `PartloadChallanController`, `PartloadMainChallanController`, and `PartloadDeliveryReceiptController` return `truck_freight`, `to_pay_amount`, `paid_amount`, `crossing_freight`, `gst_amount`, `total_amount`, `net_settlement_amount`, and `final_amount` in Inertia props on `index`/`show`/`print` without calling `FreightAmountPresentation::viewerMaySeeFreight()`.
- **Expected Implementation:** Apply `FreightAmountPresentation` server-side across `index`, `show`, `print`, and `DocumentPrintDataProvider` whenever the user lacks `PLATFORM_VIEW_FREIGHT`.
- **Reproduction Procedure:** Assign `customer.viewer_no_freight` with `partload.challan.view` and request `GET /branch/partload/challans/{challan}/print` → Inertia JSON payload exposes full `truck_freight`, `to_pay_amount`, `total_amount`.
- **Security / Business Impact:** Restricted `No-Freight View` operators/viewers can inspect confidential freight and settlement figures in Inertia responses.
- **Root Cause:** `FreightAmountPresentation` was wired into `PartloadBiltyController`, `PartloadInvoiceController`, and `PartloadReportController`, but omitted from Challan, Main Challan, and Delivery Receipt controllers.
- **Proposed Correction:** Inject `FreightAmountPresentation` into all three controllers and redact monetary fields when `!$maySeeFreight`.
- **Implementation Commit:** `Pending`
- **Regression Test:** `tests/Feature/Security/NoFreightAndTenantIsolationTest.php`
- **Browser Evidence:** Verified No-Freight redaction on operational views
- **Final Verification Status:** `Open`

#### SEC-002 — Spreadsheet Formula Injection Risk in Accounting & Treasury CSV/XLS Exports

- **Severity:** P1
- **Domain:** Security / Output Encoding
- **File & Line Reference:** `app/Domains/Accounting/Reporting/AccountingReportExporter.php:112-135,244-247`; `app/Domains/Broker/Voucher/VoucherPayoutExportService.php:56-75,130-177`
- **Actual Implementation:** `AccountingReportExporter::csv()` & `excel()` and `VoucherPayoutExportService::streamCsv()` write unsanitized database strings (party names, ledger names, narrations, cash references, remarks) directly to CSV / SpreadsheetML string cells.
- **Expected Implementation:** Prefix non-numeric string cells beginning with `=`, `+`, `-`, `@`, `\t`, or `\r` with a single quote (`'`) via a shared `SpreadsheetFormulaGuard`.
- **Reproduction Procedure:** Create a Party named `=CMD|' /C calc'!A0` or a voucher remark `+HYPERLINK(...)` and export Trial Balance CSV or Bank Payout CSV → formula cell is emitted verbatim.
- **Security / Business Impact:** Spreadsheet formula execution on finance/accounting operator workstations opening exported CSV/XLS files.
- **Root Cause:** `BrokerOperationalReportService` and `PartloadOperationalReportService` implemented `csvCell()`, while `AccountingReportExporter` and `VoucherPayoutExportService` did not.
- **Proposed Correction:** Introduce shared `App\Support\Security\SpreadsheetFormulaGuard` and apply across `AccountingReportExporter` (`csv` + `excel` string cells) and `VoucherPayoutExportService`.
- **Implementation Commit:** `Pending`
- **Regression Test:** `tests/Feature/Security/ExportFormulaInjectionTest.php`
- **Browser Evidence:** N/A (file download)
- **Final Verification Status:** `Open`

#### SEC-003 — Communication Share Authorization & Route Capability Mismatch

- **Severity:** P1
- **Domain:** Security / Authorization & Capabilities
- **File & Line Reference:** `routes/web.php:420-421,805-806`; `app/Http/Controllers/Branch/DocumentCommunicationController.php:26-123`
- **Actual Implementation:** `branch.communications.share` and `branch.communications.consent` are enclosed in `company.capability:lr.unified`, blocking Partload/Accounting companies from sharing documents, while `DocumentCommunicationController::share()` accepts any `subject_type`/`subject_id` without verifying document existence, branch membership, module capability, user `VIEW` permission, or `No-Freight` financial visibility. `branch.catalogues.update`/`destroy` sit outside route-level capability middleware (guarded in controller).
- **Expected Implementation:** Place branch document communication endpoints under `branch.workspace` auth, authorize per-document-type module capability + user RBAC permission + tenant/branch record ownership + No-Freight visibility in `DocumentCommunicationController` and `DocumentPrintDataProvider`, and reject unverified/non-existent/cross-branch subjects explicitly.
- **Reproduction Procedure:** Call `POST /branch/communications/share` as a `viewer_no_freight` user for a `broker_invoice` or with a cross-branch `subject_id` → request queues delivery without checking `BROKER_INVOICE_VIEW` or `PLATFORM_VIEW_FREIGHT` or verifying branch ownership of `subject_id`.
- **Security / Business Impact:** Unauthorized users could externally share invoices/documents containing confidential freight amounts or access documents from another branch; Partload-only/Accounting-only companies are blocked by wrong capability middleware.
- **Root Cause:** Prototype share endpoint bound under `lr.unified` without per-document policy resolution.
- **Proposed Correction:** Centralize per-document authorization in `DocumentPrintDataProvider` / `OperationalDocumentAuthorizer` and invoke on both `share()`, `history()`, and `print/pdf` routes.
- **Implementation Commit:** `Pending`
- **Regression Test:** `tests/Feature/Security/DocumentCommunicationAuthorizationTest.php`
- **Browser Evidence:** Verified Document Share & History permissions
- **Final Verification Status:** `Open`

#### FIN-001 — Binary Float Money Calculations & Legacy Checkout Amount Mismatch

- **Severity:** P1
- **Domain:** Financial Integrity
- **File & Line Reference:** `app/Domains/Partload/Reports/PartloadOperationalReportService.php:174`; `app/Domains/Broker/Reports/BrokerOperationalReportService.php:1046`; `app/Http/Controllers/Branch/PartloadMainChallanController.php:394-402`; `app/Http/Controllers/Branch/LorryHireController.php:920-923`; `app/Http/Controllers/Branch/PartloadInvoiceController.php:398-404`; `app/Http/Controllers/Branch/TripInvoiceController.php:388-392`; `app/Http/Controllers/Owner/OwnerSubscriptionController.php:367-376`
- **Actual Implementation:** Multiple operational report & print settlement paths cast money columns to `(float)` for addition/subtraction (`PartloadOperationalReportService`, `PartloadMainChallanController::print`, `LorryHireController::printMemo`, `PartloadInvoiceController::printPaymentReceipt`, `TripInvoiceController::printPaymentReceipt`, `BrokerOperationalReportService::money()`). Additionally, legacy `OwnerSubscriptionController::checkout()` creates a `PaymentIntent` from raw `discounted_annual_total` without period/GST quote validation.
- **Expected Implementation:** Use exact `bcmath` / `DecimalMath` string arithmetic (`scale = 2`) for all monetary totals, deductions, and settlements; route legacy checkout through authoritative quote/tax calculation or redirect safely to verified purchase checkout.
- **Reproduction Procedure:** Pass large decimal amounts with `.01` / `.99` paise combinations through `PartloadMainChallanController::print()` or `PartloadOperationalReportService` → float rounding risk; post directly to `owner.companies.subscription.checkout` for a `draft_created` contract → charges pre-GST annual figure instead of period+GST total.
- **Security / Business Impact:** Financial rounding discrepancies on settlements/reports and under/over-charging on legacy checkout route.
- **Root Cause:** Legacy-ported controller math using PHP `(float)` and pre-Phase-3 legacy checkout endpoint left alongside `storePurchase()`.
- **Proposed Correction:** Replace all listed `(float)` money casts/computations with `DecimalMath` / `bcmath`, and update `OwnerSubscriptionController::checkout()` to compute authoritative period + GST quote & enforce active gateway authorization.
- **Implementation Commit:** `Pending`
- **Regression Test:** `tests/Feature/Financial/FinancialPrecisionAndCheckoutIntegrityTest.php`
- **Browser Evidence:** Verified Partload & Broker settlements
- **Final Verification Status:** `Open`

#### E2E-001 — Outdated Company Creation E2E Journey & Legacy Subscription Link Fallback

- **Severity:** P1
- **Domain:** Frontend & Browser Onboarding E2E
- **File & Line Reference:** `tests/e2e/company/create-company.spec.ts:1-130`; `tests/e2e/fixtures/company-create.ts:1-84`; `resources/js/pages/owner/branches/create.tsx:335`
- **Actual Implementation:** `create-company.spec.ts` asserts removed `companySwitcherTrigger` and pre-confirmation submit behavior, omitting the `Confirm New Company` dialog and omitting Branch creation → Subscription → User creation → Branch access → Workspace entry; `branches/create.tsx:335` falls back to `/management/subscription`.
- **Expected Implementation:** Update `branches/create.tsx` fallback URL to `/management/companies/${company.id}/subscription/purchase`, rewrite `create-company.spec.ts` to execute the full session-independent Owner onboarding journey end-to-end against real PostgreSQL/Chrome, and confirm persistence of Company, Branch, Subscription, User, and Branch Workspace access.
- **Reproduction Procedure:** Run `E2E_REQUIRE_COMPANY_CREATE=1 PLAYWRIGHT_USE_SYSTEM_CHROME=1 npx playwright test tests/e2e/company/create-company.spec.ts` on current HEAD → fails waiting for removed company switcher & confirmation modal.
- **Security / Business Impact:** Core Owner onboarding & multi-step workspace setup lacks passing browser regression coverage.
- **Root Cause:** Test suite was not updated when Owner Panel switched to session-independent explicit `{company}` routing and added confirmation modals.
- **Proposed Correction:** Update `branches/create.tsx`, `tests/e2e/fixtures/company-create.ts`, and `tests/e2e/company/create-company.spec.ts`, then run and capture verification evidence.
- **Implementation Commit:** `Pending`
- **Regression Test:** `tests/e2e/company/create-company.spec.ts`
- **Browser Evidence:** Playwright Chromium execution + trace/screenshots
- **Final Verification Status:** `Open`

---

### P2 — Medium Production Config, Performance & UI Hygiene Findings

#### PROD-001 — Production Session Cookie Default & Scheduler Overlap Guards

- **Severity:** P2
- **Domain:** Production Configuration & Operations
- **File & Line Reference:** `config/session.php:172`; `routes/console.php:12-15`; `.env.example`; `docs/implementation/PRODUCTION_DEPLOYMENT_RUNBOOK.md`
- **Actual Implementation:** `SESSION_SECURE_COOKIE` defaults to `null` in `config/session.php` (not true in production HTTPS unless manually set); recurring scheduled commands (`subscription:dispatch-trial-reminders`, `subscription:evaluate-lifecycle`, `subscription:apply-scheduled-changes`, `subscription:retry-invoice-emails`) lack `->withoutOverlapping()`; `.env.example` omits `SESSION_SECURE_COOKIE`, communication provider config, and print PDF driver vars.
- **Expected Implementation:** Safe HTTPS/production default for `session.secure`, `->withoutOverlapping()` on all scheduled Artisan jobs, complete `.env.example` and `PRODUCTION_DEPLOYMENT_RUNBOOK.md` documentation.
- **Implementation Commit:** `Pending`
- **Regression Test:** `tests/Feature/ProductionConfigHardeningTest.php`
- **Final Verification Status:** `Open`

#### PERF-001 — Redundant DB Queries in Print Template Resolution & Owner Branch Company Selector

- **Severity:** P2
- **Domain:** Performance / Database Queries
- **File & Line Reference:** `app/Domains/Print/PrintTemplateResolver.php:78-129`; `app/Http/Controllers/Owner/OwnerBranchesController.php:563-581`; `database/migrations/2026_12_02_174505_create_communications_notification_foundation_tables.php`
- **Actual Implementation:** `PrintTemplateResolver::resolve()` executes `resolveTemplateKey()` (2 queries) and `resolutionSource()` (up to 2 duplicate `exists()` queries for the same row); `OwnerBranchesController::eligibleCompanyOptions()` runs `capacitySnapshot()` per company in a loop; `CommunicationDeliveryAttempt` lacks a unique index on `(delivery_request_id, attempt_number)`.
- **Expected Implementation:** Single-pass query in `PrintTemplateResolver` returning both key and resolution source; add missing uniqueness/lookup indexes safely in a forward migration; optimize batch lookups where needed.
- **Implementation Commit:** `Pending`
- **Regression Test:** Covered under Print & Communication tests + query count assertions
- **Final Verification Status:** `Open`

#### UI-001 — Owner Checkout Unavailable Gateway State & Legacy Path Cleanup

- **Severity:** P2
- **Domain:** Frontend / UI
- **File & Line Reference:** `resources/js/pages/owner/subscription/checkout.tsx`; `resources/js/pages/owner/subscription/purchase.tsx`; `resources/js/pages/owner/branches/create.tsx:335`; `resources/js/pages/owner/subscription/overview.tsx:213`
- **Actual Implementation:** Checkout/Purchase UI assumes `razorpay_test` or `testing` simulation and displays hardcoded `"Checkout uses Razorpay Test Mode..."` note; `branches/create.tsx` uses legacy `/management/subscription` fallback.
- **Expected Implementation:** Render clear disabled-online-checkout banner and blocked checkout buttons when gateway mode is `'disabled'` (production/staging without live credentials), update legacy route fallbacks, and verify TypeScript & Vite build.
- **Implementation Commit:** `Pending`
- **Final Verification Status:** `Open`

---

## 3. External Dependencies & Product Owner Decisions (Non-Code Blockers)

| ID          | Integration / Topic                       | Status                                           | Exact Blocker / Notes                                                                                                                                                                                   |
| ----------- | ----------------------------------------- | ------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **EXT-001** | Razorpay Live Production Payments         | **Live Credentials & PO Gate Pending**           | `PO-P3-PAY-PROD` Pending; live `rzp_live_*` credentials and merchant onboarding must be authorized before enabling production online payments. Test Mode (`rzp_test_*`) and fake test harness verified. |
| **EXT-002** | GST e-Invoice / IRN                       | **Missing External GSP / Statutory Credentials** | Statutory GSP integration & NIC credentials not authorized/configured; local tax snapshot + invoice numbering implemented.                                                                              |
| **EXT-003** | E-Way Bill / ULIP                         | **Missing External API Credentials**             | Local EWB number/expiry tracking & validation implemented; NIC/ULIP live API sync requires government/GSP credentials.                                                                                  |
| **EXT-004** | Transactional Email (Production SMTP/SES) | **Live Credentials Pending**                     | Laravel Mail provider implemented & contract-tested; production SMTP/SES/Postmark/Resend credentials required in environment.                                                                           |
| **EXT-005** | SMS (DLT / Gateway Adapter)               | **Live Credentials & DLT Approval Pending**      | HTTP adapter + Admin config implemented & contract-tested; live DLT sender ID, PE ID, template IDs, and provider API credentials required for production.                                               |
| **EXT-006** | WhatsApp (Meta Cloud API)                 | **Live Credentials & Template Approval Pending** | Meta Cloud API adapter + signed webhook verifier implemented & contract-tested; production Business Phone Number ID, access token, app secret, and Meta-approved templates required.                    |
| **EXT-007** | Production Malware Scanner                | **Live Scanner Driver Pending**                  | Fail-closed `MalwareScannerFactory` enforced in production (`PO-P1-DEPS`); ClamAV / cloud AV integration needed in runtime infra.                                                                       |

---

## 4. Verification Tracking (Populated Upon Stage Completion)

- Detailed PostgreSQL 8-worker, MySQL 8.4, concurrency, Playwright Chromium, PDF verification, and `composer ci:preflight` results will be recorded here at final verification (Stage 16).
