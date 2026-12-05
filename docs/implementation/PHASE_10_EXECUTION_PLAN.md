# Phase 10 — OwnFleet Assets, Maintenance, Workshop & Inventory Management Execution Plan

**Authorization:** Product Owner Directive — Complete Phase 10 Single-Assignment Execution (Parts A–W, §§1–154), recorded 5 December 2026.  
**Starting Local Baseline:** `b4b65971dab843eadb50a21d28614b4f5321769d` (Enquiry Reconstruction complete ahead of `origin/main` `16dc2674304326f9cb6a64f5530f4cd64a253794`, GitHub Actions #195).  
**Final Local HEAD:** `a77d013a6ce5a0e4dbaa36f02a9033c04900367e` (Stages 1–11 + docs registers committed locally; no push).  
**Status:** Complete for independently implementable Phase 10 scope — see `PHASE_10_CERTIFICATION_REPORT.md`.  
**Governing Authorities:** `docs/governing/Phases.md`, `PRD.md`, `Rules.md`, `Architecture.md`, `Design.md`, `Memory.md`, `CODING_STANDARDS.md`, `FULLSTACK_DELIVERY_STANDARD.md`.

---

## 1. Scope & Delivery Principles

Phase 10 delivers a fully integrated, tenant-isolated, full-stack OwnFleet Asset, Maintenance, Workshop, Spare Parts & Inventory solution within the existing TruckBill Nexus modular monolith:

1. **Architecture & Entitlements (Stage 1):**
    - Subscription add-on capabilities (`vehicle_documents`, `tyre`, `battery`, `vehicle_maintenance`, `spare_parts_store`, `workshop_job_cards`) strictly parent-bound to `ownfleet`.
    - Zero hardcoded subscription prices and zero auto-charging / auto-granting to existing non-subscribed OwnFleet customers.
    - 22 granular permissions integrated into `PermissionCodes` & `RbacSeeder`, preserving Owner, Admin, Operator, Viewer, and No-Freight restrictions.
    - Strict 2-level sidebar navigation (`Fleet Assets`, `Maintenance`, `Stores & Inventory`, `Fleet Reports`).
    - Authoritative `Vehicle` operational availability (`available`, `under_maintenance`, `under_breakdown`, `awaiting_parts`, `returned_to_service`) and `vehicle_odometer_logs` audit trail.
2. **Vehicle Document Management (Stage 2):**
    - Configurable Document Types (with/without expiry, number requirement, attachment requirement, configurable reminder windows, compliance warning/blocking policy).
    - Document registration via `PrivateFileService` / `DocumentAttachmentService` (malware scan, 2 MB, storage quota) + non-destructive **Renew Document** versioning + automatic statuses (`Valid`, `Expiring Soon`, `Expired`, `Renewal Pending`, `Superseded`) + configurable reminders + operational compliance warnings.
3. **Inventory Foundation & Weighted-Average Valuation (Stage 3):**
    - Spare Parts Master (classifications: consumable, non-consumable, serialized_asset, tyre, battery; configurable UOMs & precision; HSN/GST; vehicle compatibility; reorder/min/max levels).
    - Multi-Store Master (Branch/Company isolated).
    - Append-only `stock_movements` ledger + locked `store_stock_balances` cache with deterministic `bcmath` 6-decimal internal weighted-average unit cost, zero negative stock, reservations, Store-to-Store transfers (in-transit tracking), and Physical Stock Verification adjustments.
4. **Purchasing & Vendor Integration (Stage 4):**
    - Direct Purchase Entry & Receipt (multi-line, discount, GST, allocated acquisition charges, supplier invoice uniqueness, atomic stock & serialized asset creation).
    - Partial/complete Purchase Returns preserving valuation and vendor credit/refund.
    - Unified Vendor Outstanding & Payment reconciliation reusing Nexus `Party` (`GeneralVendor`) and `VendorExpensePayment` patterns.
5. **Tyre Management (Stage 5):**
    - Configurable Tyre Catalogues (brands, models, sizes, types, conditions, retread types, removal/disposal reasons).
    - Individual Tyre lifecycle identity (`internal_tyre_number`, `serial_number`, warranty, tread depth, expected km) + integration with `OwnerTyreLayoutPosition` chassis mapping.
    - Full lifecycle: Stock → Install → Rotate (atomic swap) → Remove → Replace (atomic) → Inter-Vehicle Transfer → Retread (send/receive preserving original tyre identity & incrementing `retread_count`) → Repair / Warranty Claim → Scrap / Sale / Disposal.
    - Odometer-snapshot km tracking; Cost/km (`null` / unavailable at 0 km).
    - Extended Vehicle Asset Workspace (`Overview`, `Documents`, `Tyres`, `Batteries`, `Maintenance`, `Service History`, `Expenses`, `Asset History` timeline).
6. **Battery Management (Stage 6):**
    - Multi-battery per vehicle support (`battery_slot_count`, slot keys `BAT-1`, `BAT-2`, etc.).
    - Individual Battery lifecycle: Stock → Install → Periodic Inspection → Charging / Repair / Warranty Claim / Replacement / Transfer / Scrap / Sale / Disposal.
7. **Maintenance & Next Service Scheduling (Stage 7):**
    - Maintenance Categories & Reusable Task Masters.
    - Quick Maintenance Entry (single streamlined workflow without mandatory Job Card complexity).
    - Preventive Schedules (`date`, `kilometres`, `both`, `first_of`), Corrective Fault Reports, Breakdown Management (links active Trip without auto-cancelling it), Vehicle Availability transitions.
    - Mandatory **Next Service Scheduling** prompt inside maintenance & Job Card completion with automatic next date/odometer calculation and independent per-task schedules (`Upcoming`, `Due`, `Overdue`, `Completed`, `Cancelled`).
8. **Workshop & Job Cards (Stage 8):**
    - Internal Workshops (linked to Store) & External Workshops (linked to `Party` `GeneralVendor`).
    - Concise Job Card lifecycle (`Pending → In Progress → Completed`, plus `Awaiting Parts`, `On Hold`, `Cancelled`).
    - Single-workspace Job Card detail: Vehicle/Details, Maintenance Tasks, Direct Spare Parts Issue/Return (weighted-average cost), embedded Tyre & Battery operations (reusing authoritative services with zero duplicate transactions), Internal/External Labour & Vendor Service Charges, Consolidated Completion & Next Service prompt, Safe Cancellation with inventory/accounting reversal, and real Print/PDF templates (`UnifiedPdfRenderer`).
9. **Financial & Accounting Integration (Stage 9):**
    - **Zero duplicate expense recognition** invariant across Inventory Purchase vs Consumption, Serialized Tyre/Battery initial recognition vs subsequent fitments, Job Cards vs Vendor Invoices, Trip Attribution (`Trip` Cost Centre), Driver-Paid Maintenance (`DriverAdvanceEntry`), and Disposal Recovery.
    - Complete operational parity when Accounting add-on is disabled; balanced, idempotent, source-linked double-entry vouchers & Tally Export compatibility when Accounting is enabled.
10. **Reports & Phase 9 Communications (Stage 10):**
    - Comprehensive Document, Tyre, Battery, Maintenance, Inventory, and Vehicle Operating Cost Analysis reports with server-side pagination and full-dataset Excel/CSV/PDF/Print exports (formula-sanitized).
    - Phase 9 `CommunicationEventCatalog`, `OperationalNotificationBridge`, recipient preferences, Notification Centre, and idempotent scheduled reminder command (`fleet:dispatch-asset-reminders`).
11. **Full Certification (Stage 11):**
    - Pest Unit, Feature, Financial Invariant, Weighted-Average, Dual-DB (PostgreSQL `:5433` + MySQL 8.4 `:3307`), Concurrency, Security/RBAC/Subscription matrix, and Playwright Chromium E2E journeys with screenshots and PDF verification across Scenarios P10-01 through P10-15.

---

## 2. Explicit Policy & External Dependency Boundaries

- **Live Razorpay / Production PDF / Statutory Filing:** Remains governed by existing Phase 3 / ADR-010 Pending gates (`PO-P3-PAY-PROD`, statutory GST/TDS filing external validation).
- **Fixed-Asset Capitalization & Tax Depreciation Policy:** Tyres and batteries are tracked individually with full lifecycle cost; inventory receipt recognizes inventory asset and initial fitment/consumption recognizes maintenance expense without duplicate recognition. Formal statutory capitalization/depreciation schedules remain outside unapproved policy invention.
- **Tally Export Binary / Cloud Deployment:** Reuses existing `UnifiedPdfRenderer` (pure-PHP binary PDF-1.4 with FreeSans Unicode) and existing `TallyExportService` XML/SpreadsheetML exporters without adding unauthorized Composer packages.
- **No Phase 11 Work:** Broader cross-platform executive MIS reporting (Phase 11) is strictly excluded.

---

## 3. Logical Implementation & Commit Sequence

1. Stage 1: `feat(ownfleet-assets): establish phase ten asset architecture and entitlements`
2. Stage 2: `feat(vehicle-documents): implement complete document lifecycle and reminders`
3. Stage 3: `feat(inventory): implement stores stock ledger and weighted-average valuation`
4. Stage 4: `feat(purchasing): implement spare parts purchasing and vendor integration`
5. Stage 5: `feat(tyres): implement complete tyre lifecycle management`
6. Stage 6: `feat(batteries): implement complete battery lifecycle management`
7. Stage 7: `feat(maintenance): implement preventive corrective and quick maintenance`
8. Stage 8: `feat(workshop): implement job cards and spare parts consumption`
9. Stage 9: `feat(accounting): integrate fleet assets inventory and maintenance expenses`
10. Stage 10: `feat(fleet-reports): implement asset maintenance and stock reports` & `feat(communications): integrate fleet asset events and reminders`
11. Stage 11: `test(certification): verify complete phase ten workflows` & `docs(phase10): complete implementation and acceptance registers`
