# TruckBill Platform — Full Design Specification

**Status:** Approved by Product Owner — Phase 0 governing baseline.  
**Approval date:** 21 November 2026 | **Approval scope:** Phase 0 governing baseline.  
**Approval subject to:** Accepted Pending, Deferred and Proposed exceptions (PO-EXCEPT-001). Design artefacts in `PHASE_0_DELIVERABLES.md` remain Not Started and are still required before product-specific Phase 1 UI (Design Deliverables Gate).

## 1. Brand and experience

Light-first professional logistics SaaS. TruckBill gradient #2FB36F→#2D8CFF; supporting #4CAF50, #81C784, #388E3C, #2196F3, #FFC107, #F8F9FA, #F5F7FA, #212529. Avoid dark full-page backgrounds. Use official logo.  
**Typography (DEC-007):** Use **Poppins** consistently as the TruckBill product UI font, aligned with the brand design direction. Marketing surfaces also use Poppins. Status never indicated by colour alone.

## 2. Application shell and navigation

Owner Panel (Company Owner only): company switcher, company/branch/user management, company settings, subscription, billing, invoices, credits, capacity, usage, storage and company audit. **Company deactivation (DEC-002)** is distinct from Owner identity deactivation: Branch Panel remains blocked for that company; Owner Panel remains accessible for an active Owner for company-level administrative and billing information; exhaustive permitted actions remain Pending. Do not implement product Owner/Branch screens before the Design Deliverables Gate.  
Owner can return to Owner Panel without new login. Navigation hides inaccessible items but server-side authorization remains authoritative.

**Authoritative sidebar IA (Global Sidebar Navigation Reconstruction):** configs live under `resources/js/navigation/` (`branch-nav`, `owner-nav`, `admin-nav`) and render through collapsible accordion categories in `NavMain` (max two expandable levels; Dashboard pinned; empty categories omitted; categories collapsed by default; only one main category and one nested subcategory open at a time; the active route auto-expands its category/subcategory; workspace/company switches reset accordion state). Visual hierarchy is centralized in `nav-styles.ts`: category parents use 14px/600 with 18px icons; children are indented with a guide line at 13px; nested items are further indented at 12px; active children use the TruckBill light-green accent with a green inset indicator while the parent category only gains stronger text emphasis. Sidebar visibility is entitlement- and permission-filtered from `workspace.navigation` / internal permissions and never replaces server-side authorization.

- **Branch Panel categories:** Dashboard; Operations — FTL (Enquiry, unified Bilty, Lorry Hire, Voucher Payments, Memo / POD — no separate Broker/OwnFleet Bilty or Trip Create/Register/Active Trips); Operations — Partload (independent sequence: Bilty → Pending Loading → Challan → Main Challan → In Transit → Inward → Pending Delivery → Delivery Receipt); Billing & Payments (Customer Invoice / Receipts, Transporter Book Balance, Daily Payments, Partload Invoice when entitled); Fleet Management (implemented items only, e.g. Driver Assignment); Accounting (add-on only); Masters (Party / Vehicle / Operational / Financial / Supporting subcategories; unified Party Master); Reports (existing tabbed workspaces — no duplicate routes); Settings (Branch Profile — no Owner-exclusive admin).
- **Owner Panel categories:** Overview; Organization; Subscription & Billing; Configuration (when company context active); Administration (Audit Logs). Preserve Owner↔Branch workspace entry/exit.
- **Internal Admin categories:** Overview; CRM; Customer Management; Billing & Finance; System Configuration; Administration — implemented and authorized items only.

Unfinished Fleet/report placeholders are not shown. Manage Expenses for trips remains reachable from Bilty (sidebar highlights Bilty).  
**Pending:** Phase 0 design deliverables register inventory formalization where still outstanding.

## 3. Shared page/table patterns

Page title/context, primary action, search/filter, server-side pagination, accessible status, loading/empty/error/permission states, confirmation for irreversible action, mandatory remark dialog for edit/delete/cancel. Detail tabs as relevant: Overview, Goods/Operations, Documents, Financials, History, Audit. Export only with permission and audit. Bulk actions validate records individually and report partial failures. Financial bulk actions require per-record amount preview.

### Global Confirmation Dialog Standard

Business rules: `Rules.md` §49. Every confirmation is built from the shared foundation in `resources/js/components/form-confirmation/`:

- **Shell** `ConfirmationDialog`: tone accent bar and icon, compact header and footer, scrollable body slot, error slot, optional mandatory remark, loading and duplicate-submit guard, and focus handling (initial focus on the remark, the dismiss action for destructive tones, otherwise the confirm action).
- **Layout** (`confirmation-layout.tsx`): `ConfirmationSection` (semantic tints: business, route, financial, success, warning, destructive), `ConfirmationInfoGrid` (1–4 columns), `ConfirmationRoute`, `ConfirmationNotice`, `ConfirmationStatusChange`, `ConfirmationEditRemark` and `ConfirmationErrorSummary`.
- **Financials** (`confirmation-financials.tsx`, `financial-role.ts`): `FinancialValue` and `ConfirmationSummaryCards` colour values by financial role (customer freight, TDS, GST, total, net payable, book balance, profit/loss and others) and format them through `resources/js/lib/display-format.ts`.
- **Badges** (`confirmation-badges.tsx`): `ConfirmationBadge`, `PanStatusBadge` and `DeclarationBadge`, each pairing an icon and text with colour.
- **Tables:** `ChangeComparisonTable` (Field | Previous | Revised) for edits and `ConfirmationDataTable` (typed columns, in-review pagination) for line items.

Layouts are workflow-specific rather than generic field lists. The Bilty reference (`resources/js/components/lorry-receipts/bilty-confirmation-dialog.tsx`) gives Broker a Vehicle & Payee panel (Pay To, Payee, TDS, PAN, declaration), while OwnFleet uses `resources/js/components/ownfleet/ownfleet-confirmation-dialog.tsx` on the shared `ConfirmationDialog` foundation (`size="xl"`, blue **Confirm & Create**, amber **Confirm & Update** with Field | Previous | Revised comparison, **Save & Manage Expenses** shortcut) with dedicated layouts for **One Way**, **Round Trip** (sequential outward/intermediate/return legs), and **Multi-Point** (pickups, deliveries, generated sibling Bilties) plus a Trip Planning summary badged **Planned — not posted**. All fit standard viewports (`1280×800`, `1366×768`, `1440×900`) without scrolling.

### Searchable Select + Quick Add Field Header (10 Dec 2026)

Applicable Selects use shared `SearchableCombobox` / party / vehicle / station wrappers: search + select, mount-time initial option preload, no Searching flicker on open when options are warm, server-side search for large masters. Quick Add for a field is a green `+ Add` text action on the **label header row** (right), with the full-width control below — never a bordered Add button beside the input. See `docs/implementation/GLOBAL_SEARCHABLE_SELECT_STANDARD.md` and `SELECT_OPTION_PRELOAD_ARCHITECTURE.md`.

### Action-oriented Branch Dashboard + Numeric amounts (10 Dec 2026)

Branch Dashboard attention metrics are clickable (`MetricCard` `href`) into filtered registers (awaiting hire, open hires, OwnFleet pending/in-progress). Duplicate Shortcuts grid removed; Ctrl/Cmd+K navigation palette remains in the topbar. Monetary amount fields adopt shared `NumericInput` incrementally (no spinner; blur decimals) without changing freight/tax/TDS services — see `docs/implementation/GLOBAL_UI_COMPONENT_STANDARD.md` and `UX_WORKFLOW_SIMPLIFICATION_REGISTER.md`.

### Quick Add Form Standard

Business rules: `Rules.md` §50. Every Quick Add sheet is built from `resources/js/components/quick-add-sheet.tsx`:

- **Shell** `QuickAddSheet`: right-side sheet with a compact header (title and one-line description), a scrollable field area with the form error at the top, and a sticky footer with **Cancel** and the operation-specific action. It blocks duplicate submits while processing, never submits the parent form, and returns focus to the element that opened it.
- **Widths** (`size`): `compact` 440px for simple masters (State, City, Station, catalogue items, Ledger); `standard` 600px for Bank / Cash Account and Tyre Layout; `driver` 680px; `truck` 720px; `party` 860px. Small screens use the full width.
- **Layout primitives:** `QuickAddSection` (small uppercase heading), `QuickAddGrid` (1–3 columns sized by the sheet's own width through container queries, so a narrow sheet never squeezes three columns) and `QuickAddField` (label with required asterisk and optional inline **+ Add** action, the control, then its error). Long fields use `col-span-full`. Native selects use `QUICK_ADD_SELECT_CLASS` to match the input height.
- Verified without overflow at 1280×800, 1366×768 and 1440×900 (`tests/e2e/broker/quick-add-form-layout.spec.ts`).

## 4. Form standards

Group by business meaning; required labels; searchable dropdowns; conditional workflow fields; preserve values on validation error; formula and inputs visible for calculated values; server validation authoritative; duplicate-submit prevention; financial preview before posting. Date/time fields use company timezone and explain defaults.  
Self-service email change and self-service account deletion must not appear in product settings (DEC-006, DEC-009).

## 5. Enquiry screens

- **Compact Register (`/branch/enquiries`):** 11 operational columns (`Enquiry #`, `Received Date`, `Customer`, `From`, `To`, `Vehicle`, `Weight`, `Quotes`, `Transporter`, `Status`, `Action`), contextual single CTA per status (`Request Quotations`, `Record Quotation`, `Finalize Transporter`, `Complete Booking Details`, `View Booking`), remote Customer selector, date/status/station/source/assignee filters, and server pagination.
- **Single Operational Booking Workspace (`/branch/enquiries/{enquiry}`):** Compact header (`Enquiry #`, received date, source, status, single primary CTA), two-column **Enquiry Details** with audited edit dialog, **Transporter Quotations** (requested history + delivery status + resend/record + comparison highlighting **Lowest Comparable** without auto-select + Finalize Transporter with negotiated freight), progressive **Booking Details** panel shown only after transporter finalization (prefilled defaults, readiness indicators, confidential-safe `Request Pending Details` dialog, freight-separated live Financial Summary masked for No-Freight Viewers, combined confirmation dialog), post-conversion **Linked Operational Booking** panel (`View Bilty` & `View Lorry Hire`), and collapsible secondary **Activity & Communication History** accordion. Sidebar IA retains `Operations — FTL → Enquiry` within the two-level standard.

## 6. Unified LR (Bilty) and operational screens

**Product Owner UX decisions (24 November 2026 — Bilty operational workflow remediation):**

- The **Bilty Register** is the primary operational workspace for OwnFleet and Broker.
- Standalone **OwnFleet Trips** navigation is removed from normal menus; Trips remain an internal entity managed through the related Bilty.
- Bilty creation uses a single **Bilty No.** field (blank = auto; entered = manual). No Number Mode dropdown.
- Route labels are **Loading Station** / **Unloading Station** (not From/To Text).
- New goods rows default to **Per MT** rate type. **Wt./Unit** assists Actual Weight calculation on the client; Charged Weight stays independent.
- Compact full-width goods table, E-Way Bill and Additional Charges layouts for daily transport-office entry.
- Register rows expose ownership-specific actions: Own → **Manage Expenses**; Market → **Manage Lorry Hire**.

**Authoritative Operational Reconstruction UI Standards:**

- **Vehicle-first Bilty entry:** `/lorry-receipts/create` keeps Receipt Details (Bilty Number, Bilty Date, Billing Customer, Truck, Driver) first and unchanged. Selecting an Own Vehicle exposes **One Way | Round Trip | Multi-Point** (`OwnFleetDriverTripTypePanel`) and rebuilds everything after Receipt Details from the legacy Trip Create/Edit experience: sequential **One Way** Origin→stops→Destination and **Round Trip** Origin→stops→Origin (Destination derived from Origin; per-segment Billing Customer → sibling Bilties) via `OwnFleetRoundTripSection`, Multi-Point allocations via `OwnFleetMultiPointSection`, and Trip Planning that uses **Bilty Date as Trip Start Date** with only **Expected End Date** (no start/end times). Switching Trip Type confirms before clearing incompatible route/allocation state.
- **Unified FTL Bilty Register (`/lorry-receipts`):** Single FTL register with no standalone Trip Create, Start Trip, or Active Trips navigation; OwnFleet transitions (`Pending → In Progress → Delivered → Invoiced`, with `Invoiced` automated via invoice creation) and **Manage Expenses** launch directly from Bilty Register / Bilty View.
- **Unified FTL invoice (`/invoices/ftl/create`, `/invoices/ftl/{invoice}/edit`):** Customer first (searchable selector, then a card with name, city, GSTIN and phone); Delivered Bilties grouped by Memo / POD (Memo No., Memo Date, Bilty count, group freight, tri-state Select All) with NO POD last; columns Bilty No, Bilty Date, Truck No, From, To, Goods, Charged Weight, Freight Rate, Bilty Amount, Additional Charges, Deductions, Net Billable ("Multiple" expands the goods breakdown); Invoice Details and the live summary (prominent Final Invoice Amount) appear after a selection; the blue invoice confirmation shows Invoice Information, Financial Summary and the selected Bilties by memo, and on edit a Previous | Revised comparison with added and removed Bilties and a mandatory Edit Remark.
- **Independent Partload (`/partload/*`):** Dedicated Booking/Bilty (`/partload/bilties`), Pending Loading, Loading Report, Challan, Main Challan, In Transit, Inward Register, Pending Delivery, Delivery Receipt, Customer Billing/Invoices, and Partload Reports — strictly isolated from FTL Bilty.
- **Global numeric precision:** Editable inputs and read-only displays enforce max 2 decimals for Amount/Rate/Percentage, max 3 decimals for Weight/Weight per Unit, and integer Units (no raw 4-decimal rate strings).

Context-aware Bilty form with common goods grid (`Per Charged Weight` default → `Per Actual Weight` → `Fixed` → `Per Unit`), EWB, numbering and workflow panels. Show Loading/Unloading Station and party requirements by workflow. OwnFleet Trip detail (opened from Bilty): vehicle/driver, multi-point route/allocation, dispatch/completion odometer, expenses, POD/docs, invoice, financial summary and history. Broker Lorry Hire detail (opened from Bilty): transporter freight, TDS basis, vouchers, outstanding, adjustments, POD/Memo and invoice. Partload screens: Bilty, Loading Report, Challan, Main Challan, Inward Register, DR, Invoices, Reports. Print-friendly operational documents. Challan computed fields and manual overrides visibly differentiated. QR/Exchange Code data preview before inward creation.  
**Partload legacy reconstruction (Dec 2026, factual — not a new design approval):** hub-and-spoke station workflow, optional Main Challan, and legacy-numbered bilty section layout are tracked in `docs/implementation/PARTLOAD_LEGACY_RECONSTRUCTION_REGISTER.md` with certification status in `PARTLOAD_CERTIFICATION_REPORT.md`.  
Partload Expense Management UI is out of scope (DEC-005).

## 7. Accounting UI

Tally-inspired keyboard-friendly voucher entry. Ledger autocomplete, debit/credit columns, running totals, balance validation, draft/posted status, source record, voucher preview/print, ledger drill-down and reversal relationship. Screens for Day Book, account/party ledger, Trial Balance, P&L, Balance Sheet, Cash Book, Bank Book and reconciliation.

## 8. Subscription UI

Owner Panel shows active modules/add-ons, contract, common renewal date, capacity, upgrade/downgrade/removal, renewal quote, discount breakdown, coupon, Razorpay checkout, payment history, invoice number approval, Broker/Partload credits, usage-service credits and storage. Display list price, agreed base, each discount, taxable amount, GST and payable distinctly. Show trial/grace/expiry/suspension/deactivation-related states as applicable.  
Do not imply auto-renewal for the **initial manual renewal delivery (Phase 3 per Phases.md)**.

## 9. Notification centre

Bell/unread count, recent dropdown, dedicated centre, category/date/read filters, mark individual/all, authorized deep links. Do not leak protected record data in previews. Mandatory subscription notifications cannot be disabled.

## 10. Communications UI

Provider/channel configuration by authorized role. Template registry with variable validation, preview and approval. Message history: masked recipient, channel, template/version, provider reference/status, normalized status, credit impact. Usage: purchased, reserved, consumed, remaining. Clearly distinguish Submitted, Sent, Delivered, Read, Failed.

## 11. Asset management UI

Vehicle document expiry dashboard and history. Tyre inventory and vehicle layout positions; installation/removal timeline and mileage. Battery inventory/lifecycle. Maintenance calendar and due reminders. Spare parts stock/reorder/movement ledger. Job Card board and detail with labour, parts, docs, status, downtime and cost. Asset history remains accessible after vehicle retirement.

## 12. Documents

Drag/drop and browse. Display 2 MB cap and allowed formats. Upload progress and malware scan state. Failed scan/validation means unavailable. Authorized preview/download. Replace/delete requires permission and remark. Show version history. No public S3 links.

## 13. Print and accessibility

Print-friendly LR, invoice, Loading Report, Challan, Main Challan, DR and accounting vouchers. Use company logo/signature only if configured. Correct company/branch and numbering scope.
Keyboard navigation, visible focus, labels, contrast, text status, responsive desktop/tablet and critical mobile workflows, consistent date/currency/weight formatting. Avoid dense ungrouped forms.

## 14. Design deliverables and gates

Tracked in `docs/implementation/PHASE_0_DELIVERABLES.md`. Current artefact status: **Not Started** unless an artefact exists and has been reviewed. Do not treat missing design artefacts as complete.

### Phase 0 approval vs Design Deliverables Gate

- **Phase 0 formal approval** covers the six governing documents and supporting control artefacts. Completing design artefacts is **not** mandatory to approve Phase 0.
- **Design Deliverables Gate** (before product-specific UI in Phase 1): required design artefacts for a given product surface must be produced and reviewed before that product-specific screen is implemented.
- Phase 1 may still build a **technical UI shell** (layouts, tokens, non-product scaffolding) after Phase 0 approval, without implementing product workflows early (`Phases.md` Phase 1).

### Deliverables to produce

- Navigation map
- Owner Panel / Branch Panel / Internal Team information architecture
- Screen inventory
- Role access map
- Workflow wireframes
- Field specs
- Table columns/filters
- Empty/loading/error states
- Print layouts
- Responsive rules
- Reusable component catalogue
- Design tokens and typography (Poppins)
- Accessibility requirements
