# TruckBill Nexus — Enquiry Module Reconstruction & Simplified Booking Workflow

**Status:** Complete & Certified Locally (PostgreSQL `:5433`, MySQL 8.4 `:3307`, Chromium E2E)  
**Date:** 4 December 2026  
**Starting Baseline:** `16dc2674304326f9cb6a64f5530f4cd64a253794` (GitHub Actions #195 — PostgreSQL & MySQL passed)  
**Superseding ADR:** `docs/architecture-decisions/ADR-016-enquiry-broker-combined-conversion.md` (partially superseding `ADR-014` for Broker enquiries)  
**Constraint preserved:** Phase 10 has **not** been started; zero remote pushes/deployments performed.

---

## 1. Purpose & Approved Business Workflow

Per the Product Owner directive prior to Phase 10, the Enquiry module was reconstructed into a clean, compact, single-workspace booking experience executing:

`API / Manual Enquiry → Request Transporter Quotations → Manually Record Quotations → Finalize Transporter → Request Pending Booking Details → Complete Details → Create Bilty & Lorry Hire (Atomically)`

Unnecessary intermediate tabs, speculative conversion forms, redundant Payee selectors, "Broadcast / Preferred" jargon, and two-step Broker conversion detours were eliminated while preserving existing API contracts, OwnFleet/Partload rules, Phase 9 communications, financial/TDS calculations, tenant isolation, and RBAC enforcement.

---

## 2. Simplified Enquiry Lifecycle

### 2.1 Customer-Facing Lifecycle States (`EnquiryStatus`)

| Order | Customer-Facing Label     | Persisted Value           | Trigger / Resolution Rule                                                         |
| ----- | ------------------------- | ------------------------- | --------------------------------------------------------------------------------- |
| 1     | `New`                     | `new`                     | Received via `/api/v1/enquiries` webhook or created manually in Branch Panel.     |
| 2     | `Quotation Requested`     | `quotation_requested`     | At least one valid quotation communication request has been initiated.            |
| 3     | `Quotations Received`     | `quotations_received`     | At least one manual transporter quotation has been recorded.                      |
| 4     | `Transporter Finalized`   | `selected`                | Operator selected and confirmed the agreed transporter quotation (`preferred`).   |
| 5     | `Booking Details Pending` | `booking_details_pending` | Transporter finalized, pending-detail request sent or required booking info open. |
| 6     | `Converted`               | `converted`               | Both required Broker operational records (**Bilty + Lorry Hire**) exist in DB.    |

Exceptional statuses preserved: `On Hold` (`on_hold`), `Cancelled` (`cancelled`), `Rejected` (`rejected`). Legacy `under_review` remains readable for historical records.

### 2.2 Automatic Transitions & Delivery Separation

- `EnquiryService`, `EnquiryQuotationService`, `EnquiryBookingDetailsService`, and `EnquiryConversionService` advance status automatically as business milestones complete without requiring manual intermediate status steps.
- Delivery tracking on `EnquiryCommunicationLink` (`CommunicationDeliveryRequest` / `CommunicationDeliveryAttempt`) remains independent of Enquiry status: queued/failed messages reflect true provider state (`Queued`, `Accepted`, `Delivered`, `Failed`) and never fabricate delivery success.
- Converting a Broker enquiry strictly refuses `Converted` unless both `LorryReceipt` and `LorryHire` creation succeed inside the database transaction.

---

## 3. API Compatibility & Customer Resolution

- Existing `/api/v1/enquiries` (`EnquiryV1ApiController`) and webhook endpoints (`EnquiryWebhookController` / `EnquiryWebhookIntakeService`) retain backward compatibility for bearer token auth, HMAC/replay checks, duplicate `external_reference` detection, company/branch resolution, and preliminary transportation intake fields.
- Customer resolution links authorized existing Customer Master records when reliably matched and otherwise retains submitted contact details without auto-creating duplicate Customer Master records (`pending_master_resolution` / operator selection or Quick Add prior to conversion).

---

## 4. Clean Register & Single Operational Workspace

- **Register (`resources/js/pages/branch/enquiries/index.tsx`):** Compact 11-column table (`Enq #`, `Date`, `Customer`, `From`, `To`, `Vehicle`, `Weight`, `Quotes`, `Transporter`, `Status`, `Actions`), contextual single CTA per status (`Request Quotations`, `Record Quotation`, `Finalize Transporter`, `Complete Booking Details`, `View Booking`), remote Customer selector, date/status/station/source/assignee filters, and server pagination.
- **Single Detail Workspace (`resources/js/pages/branch/enquiries/show.tsx`):**
    1. Compact header (`Enquiry #`, received timestamp, source, status pill, single primary CTA).
    2. **Enquiry Details** (2-column compact summary + audited Edit modal requiring remark).
    3. **Transporter Quotations** (`Requested Transporters` history with delivery & quote state + `Resend` / `Record Quotation`, and `Quotation Comparison` highlighting **Lowest Comparable** via `EnquiryQuotationComparisonService` without auto-selecting).
    4. **Booking Details** (shown only after Transporter Finalization until conversion; prefilled from Enquiry, Customer, Finalized Quotation & defaults; readiness badges across Customer & Goods, Vehicle & Driver, Bilty Freight, Lorry Hire Freight; Request Pending Details action; Live Financial Summary masked for No-Freight Viewers).
    5. **Linked Operational Booking** (shown after Conversion with Bilty Number, View Bilty, Lorry Hire Number, View Lorry Hire, preserving all enquiry & quotation history).
    6. Collapsible secondary **Activity & Communication History** accordion.
- Existing two-level sidebar IA preserved (`Operations — FTL → Enquiry`); zero extra sidebar entries added.

---

## 5. Domain Modules & Database Changes

### Schema (`database/migrations/2026_12_04_100000_reconstruct_enquiry_booking_workflow.php`)

- `enquiries`: `pending_master_resolution`, `special_requirements`, `booking_details` JSON draft, `booking_details_completed_at`, `pending_details_requested_at`.
- `enquiry_quotations`: `agreed_freight`, `rate_semantics`, `source`, `finalized_at`, `finalized_by_user_id`, `revision_count`.
- `enquiry_quotation_revisions`: append-only revision audit trail (`revision_number`, `previous_snapshot`, `new_snapshot`, `remark`, `actor_user_id`, `revised_at`).
- `enquiry_communication_links`: links quotation requests & pending-details requests to `communication_delivery_requests` (`request_kind`, `requested_fields`, `message_preview`, `parent_link_id`, `requested_at`).
- `enquiry_conversion_lorry_receipts`: adds nullable `lorry_hire_id` FK (`restrictOnDelete`) + unique index `ecl_lorry_hire_unique` so each Broker conversion links both Bilty and Lorry Hire uniquely.

### Services & Controllers

- `EnquiryQuotationService`: Active Transporter-role eligibility filtering (`PartyRoleType::Transporter`), confidential-field-free quotation request templates, explicit selection (never auto-selecting transporters or lowest quote), manual entry with or without prior request, audited revisions, single active finalization with optional negotiated `agreed_freight` (preserving `quoted_freight`), and audited `changeFinalizedTransporter` which clears stale vehicle/driver/transporter draft lines while keeping Customer/Goods/Bilty freight.
- `EnquiryQuotationComparisonService`: Computes comparable totals using `FreightCalculator` when `Fixed`, `Per Actual Weight`, `Per Charged Weight`, or `Per Package/Unit` inputs are complete; refuses naive raw comparison when units differ without authoritative inputs.
- `EnquiryBookingDetailsService`: Evaluates Bilty + Lorry Hire readiness independently from `LorryReceiptService` / `LorryHireService` rules; sends confidential-safe missing-details requests (`truck_number`, `driver_name`, `driver_mobile`, `vehicle_rc`, `reporting_eta`, `supporting_documents`) via Phase 9 channels; enforces freight separation and `platform.view_freight` redaction.
- `EnquiryConversionService`: Row-locked transactional Broker conversion inside `AuditedTransaction`, validating Broker entitlement, dual permissions (`lorry_receipts.create` + `broker.lorry_hire.create` + `enquiry.convert`), readiness, and finalized quotation; delegates to `LorryReceiptService::create` and `LorryHireService::createForLorryReceipt` with inherited Agency Payee (`intended_payee_type = agency`, `intended_payee_party_id = finalized.transporter_party_id`); preserves OwnFleet/Partload conversion paths and idempotency keys (`enquiry_conversions`).
- `EnquiryController`: Rebuilt register/detail/modal actions + named `PartyOptionQuery::forRoles(..., selectedId: ...)` prefill lookup + normalized delivery statuses (`Accepted` / `Delivered` / `Failed` / `Queued`) and error reporting (`last_error_message ?? error_code`).
- `CaseInsensitiveLike`: Registered Enquiry searchable/station columns for PostgreSQL (`ILIKE`) and MySQL 8.4 (`LOWER(...) LIKE`).

---

## 6. Verification Evidence Summary

- **Preflight (`NEXUS_TEST_DB_PORT=5433 composer ci:preflight`):** Passed (`pint --parallel --test`, `phpstan`, `wayfinder:generate --with-form`, `npm run check`, `npm run types:check`, `npm run build`, Unit 45/45, `no-db` 22/22, `certification-focused` 8-worker PG 86/86, accounting/ownfleet focused suites).
- **Focused Backend Feature Suite (PostgreSQL `:5433`, 8 parallel workers):** `tests/Feature/Phase4` — **102 passed, 713 assertions** (`EnquiryBookingWorkflowTest`, `EnquiryReconstructionTest`, `EnquiryNoFreightViewTest`, `Phase4BatchBEnquiryTest`, `Phase4BatchBWebhookTest`, `Phase4BatchCdfEnquiryTest`, `LrWorkflowContextResolutionTest`, `LorryReceiptServiceTest`, `PartyRoleAttributesTest`, `Phase4BatchAFoundationTest`).
- **Concurrency & Impacted Integration Suites (PostgreSQL `:5433`):** `--group=concurrency` **6 passed, 11 assertions**; `Phase9OperationalIntegrationTest` + `TwoLevelSidebarNavigationTest` + `PartySelectorEligibilityTest` + `LocalDemoWorkspaceSeederTest` **18 passed, 339 assertions**; `OperationalGapClosureTest` **4 passed, 25 assertions**.
- **MySQL 8.4 (`:3307`, `truckbill_mysql_test`):** **29 passed, 238 assertions** across `EnquiryBookingWorkflowTest`, `EnquiryReconstructionTest`, `EnquiryNoFreightViewTest`, `Phase4BatchCdfEnquiryTest`, and `OperationalGapClosureTest`.
- **Playwright Real Chromium E2E (`127.0.0.1:8011` + `nexus_e2e` PG `:5433`):** **3/3 specs passed**:
    - `tests/e2e/branch/enquiry-customer-selector.spec.ts`
    - `tests/e2e/enquiry/enquiry-to-booking.spec.ts` (API intake → Register → Detail → Transporter multi-select & WhatsApp Sandbox `Accepted` → 3 manual quotes + Lowest Comparable highlight → Finalize with negotiated freight → Pending Details request → Complete Vehicle/Driver/Customer Freight → Combined confirmation → Atomic Bilty & Lorry Hire → Operational continuation through Voucher Payment → Delivery → Invoice → Customer Payment → Direct manual quote & Transporter change reset → Browser RBAC operator guard).
- **Screenshots:** `storage/visual-certification/enquiry-reconstruction/01-enquiry-register.png` through `11-created-lorry-hire.png`.
