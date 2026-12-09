# TruckBill Platform — Full Delivery Phases

**Status:** Approved by Product Owner — Phase 0 governing baseline.  
**Approval date:** 21 November 2026 | **Approval scope:** Phase 0 governing baseline.  
**Approval subject to:** Accepted Pending, Deferred and Proposed exceptions (PO-EXCEPT-001).  
**DEC-004:** Phase 0 formal approval prerequisite is **satisfied** (PO-APPROVE-001). Implementation must still follow this document’s phase sequencing. **PO-P1-AUTH APPROVED** (21 November 2026) authorizes Phase 1 Engineering Foundation under `docs/implementation/PHASE_1_EXECUTION_PLAN.md`. **PO-P2-AUTH APPROVED** (22 November 2026) authorizes Phase 2 Identity / Company / Access under `docs/implementation/PHASE_2_EXECUTION_PLAN.md`. **PO-P2-FINAL-ACCEPT APPROVED WITH DOCUMENTED EXCEPTIONS** (22 November 2026): Phase 2 formally closed. **PO-P3-AUTH APPROVED** (22 November 2026) authorized Phase 3 under `docs/implementation/PHASE_3_EXECUTION_PLAN.md`. **PO-P3-FINAL-ACCEPT APPROVED — OPTION A** (22 November 2026): Phase 3 **FORMALLY ACCEPTED WITH DOCUMENTED EXCEPTIONS** against baseline `68d11b1ecc267e91d3adb37825d94def71334a3a` (Actions #60 SUCCESS) — see `docs/implementation/PHASE_3_ACCEPTANCE_RECORD.md`. Phase 0–3 closure alone does not authorize later phases; **Phase 4+ requires separate Product Owner authorization**. Deferred Phase 3 gates remain open (AUD-CON-006, G-PAY webhook evidence, PO-P3-PAY-PROD, issuer/GST, paid renewal reminders Option D Deferred, production PDF). ADR-010 local posting was later Accepted (PO-ERP-001); statutory GST/TDS filing remains Pending external validation.  
**Phase numbering authority:** This document is the single authoritative source for delivery phase numbers (DEC-001 / ADR-011). Do not overload “Phase 1” to mean subscription billing.

## Principles

Independent codebase. Legacy app reserved for later migration only. Modular monolith. Vertical slices with tests. Reports deferred until source workflows work. Every phase enforces tenant, permission, audit, accounting and subscription rules.

## Phase 0 — Documentation

Finalize and obtain formal approval of PRD, Architecture, Rules, Design, Phases, Memory. Expand traceability matrix, ADR/change-control, risk register and test strategy. Maintain the design deliverables register (`docs/implementation/PHASE_0_DELIVERABLES.md`) with accurate Not Started / Pending / Completed status.  
**Design deliverables are not a mandatory Phase 0 approval exit criterion.** Missing design artefacts may remain Not Started at Phase 0 approval.  
Exit: all six governing documents formally approved by the product owner; critical conflicts resolved or explicitly deferred; Phase 0 finalization / consistency reports accepted for review outcomes.

**Phase 0 closure (recorded):** Formally approved and closed on **21 November 2026** (PO-APPROVE-001). Exceptions accepted under PO-EXCEPT-001. Historical discussion residual risk accepted under PO-HIST-001 (no additional sampling review required). The six governing documents and supporting Phase 0 engineering package are the approved implementation baseline, subject to those exceptions.

## Phase 1 — Engineering foundation

Repository, Laravel 13/React/Inertia/PostgreSQL, macOS/Linux/Windows setup, CI, static analysis, Pest, frontend tests, tenant context, audit, file service/S3/malware scanning, outbox, idempotency, queues, observability, and a **technical UI shell**. Exit: CI green; tenant isolation, audit atomicity, upload and queue reliability tested; non-production deployment.  
**Note:** Phase 1 does **not** include Razorpay subscription billing. Billing is Phase 3.

### Phase 1 technical UI shell vs product UI (Design Deliverables Gate)

Phase 0 approval satisfies the DEC-004 approval prerequisite. Phase 1 implementation, including the technical UI shell, requires separate explicit Product Owner authorization. When so authorized, Phase 1 may implement a **technical UI shell** only: application chrome/layouts, shared non-product scaffolding, auth surfaces already in the starter (aligned to DEC-006/009), design-token plumbing, and empty/placeholder shells needed to prove tenant/authz wiring.

**Design Deliverables Gate (separate from Phase 0 approval):** Product-specific screens — including Owner Panel / Branch Panel product information architecture, operational workflows, billing product UI, and other product module screens — must not be implemented until the required design artefacts for those screens are produced and reviewed (`Design.md` §14; `PHASE_0_DELIVERABLES.md`). Do not treat “UI shell” as permission to build product workflows early.

## Phase 2 — Identity/company/access

Global identity, internal/customer separation, auth, customer single session, company/branch, Owner/Branch Panels, membership, branch roles, Permission Masters, ownership transfer, deactivation/suspension, dashboards. Exit: cross-company/branch negative tests, Owner isolation, session revocation, immediate permission invalidation.

## Phase 2A — Internal CRM & Customer Onboarding

**Status:** Authorized — `PO-P2A-AUTH` / `PO-P2A-DESIGN-FORMAL` approved via `PO-P1-P5-FULLSTACK-AUTH` (23 November 2026). Implementation in progress.

**Purpose:** Manage TruckBill's internal sales, customer onboarding and support operations. Internal CRM is distinct from Phase 4 logistics Enquiry Management.

### Scope

**Lead Management**

- Lead creation and capture from approved sources.
- Lead status, source and interested products (multi-select Broker / OwnFleet / Partload; invitation requires ≥1).
- Lead assignment to Sales Executives.
- Qualification, follow-ups and activity history.
- Lead conversion tracking and duplicate prevention.

**Customer Onboarding**

- Convert qualified leads into Customer identities.
- Reuse existing identities without overwriting credentials.
- Create and associate companies through approved Company Management services.
- Integrate company onboarding with subscription and trial eligibility.

**Sales Management**

- Sales pipeline and conversion tracking.
- Assigned leads and scheduled follow-ups.
- Sales activities and performance dashboards.

**Support Management**

- Support tickets with category, priority, status and assignee.
- Ticket lifecycle, overdue tracking and resolution history.
- Assigned-to-me and team-level support views.

**Internal CRM Dashboards**

Follow PRD §6 role-specific visibility:

- Total Leads and breakdowns by Status, Source and Product: all Internal roles.
- Sales Conversion and follow-ups: Super Admin, Admin and Sales.
- Recent Activities: all Internal roles.
- Subscription Revenue and Financial Performance: Super Admin and Admin.
- Support Statistics: Super Admin, Admin and Support.
- Internal User Management: Super Admin only.

Dashboard permissions must remain separate from ticket permissions.

### Dependencies

- Phase 2 Identity, Company and RBAC foundations.
- Approved Phase 2 company-creation decisions.
- Phase 3 subscription data for authorized reporting.
- Approved CRM lead, conversion and support lifecycle rules.

### Implementation Requirements

Deliver complete Laravel backend, React/Inertia UI, PostgreSQL persistence, permissions, audit history and automated tests together.

Use Pest, Playwright and applicable k6 performance testing after tooling authorization.

### Exit Criteria

- Complete authorized lead-to-customer onboarding workflow.
- Secure role-specific dashboards.
- Complete approved sales and support workflows.
- Verified duplicate-conversion prevention.
- Internal/Customer authorization boundaries.
- Full-stack functional and security testing.
- Browser and performance certification evidence.

### Authorization

**PO-P2A-AUTH: Pending**  
**PO-P2A-DESIGN-FORMAL: Pending**

Adding this phase does not authorize its implementation, reopen accepted Phases 2–3 or change the numbering of Phases 3–11.

## Phase 3 — Masters/documents/subscription

Party/Vehicle/Bank/Station/other masters; GST/TDS masters; common document service; catalogue, contracts, entitlements, trial, capacity, quotas, credits, **initial manual Razorpay renewals** (no auto-renew), invoice-number approval, Owner billing. Exit: pricing calculation, webhook idempotency, entitlement, storage/credit reconciliation, immutable contracts.

**Phase 3 closure (recorded):** **FORMALLY ACCEPTED WITH DOCUMENTED EXCEPTIONS** on **22 November 2026** (**PO-P3-FINAL-ACCEPT**, Option A). Accepted baseline `68d11b1ecc267e91d3adb37825d94def71334a3a` (Actions #60 SUCCESS). Exceptions EX-01…EX-07 remain open gates as recorded on that date (AUD-CON-006 Pending; G-PAY webhook evidence Open; PO-P3-PAY-PROD Pending; issuer/GST Pending; ADR-010 Pending at acceptance; paid renewal reminders Option D Deferred; production PDF Deferred). Production deployment is **not** approved by Phase 3 acceptance. Record: `docs/implementation/PHASE_3_ACCEPTANCE_RECORD.md`. PO-ERP-001 (26 November 2026) later Accepted ADR-010 for local posting. Statutory GST/TDS filing remains Pending external validation. The other Phase 3 exceptions are unchanged.

## Phase 4 — Enquiry and unified LR

Website webhook, manual enquiry, assignment, follow-up, quotation broadcast/entry/selection, whole conversion, unified LR, goods/EWB/numbering. Exit: duplicate conversion prevention, scope, numbering concurrency, edit/cancel/delete dependency tests.  
**Kickoff package (22 November 2026):** Planning artefacts under `docs/implementation/PHASE_4_*.md`. Kickoff tip `193e6dc68b2509e90de4aa2990b1136260e80746`.  
**Authorization status:** **PO-P4-AUTH APPROVED**; **PO-P4-BATCH-B-AUTH APPROVED** (23 November 2026) — see `PHASE_4_AUTHORIZATION_RECORD.md`. Batch A complete; Batch B backend authorized. **PO-P4-DESIGN-FORMAL** and **PO-P4-CNV-CARDINALITY** remain **Pending**. No product UI until design formal approval.

## Phase 5 — OwnFleet operations

Trip from LR, multi-point allocations, dispatch/completion, odometer, expenses/diesel, POD/docs, invoice/payments. Exit: allocation, odometer, profit, invoice and accounting tests.  
**Note:** OwnFleet expense management remains in scope. Partload Expense Management remains excluded (DEC-005).

## Phase 6 — Broker/Market-Hired

Lorry Hire, TDS engine, transporter vouchers, bulk payment, POD/Memo, delivery adjustments, invoice, Linked Bilty/group payment. Exit: TDS snapshots, balances, voucher allocation, cancellation dependencies and accounting reconciliation.

## Phase 7 — Partload

Bilty/payment types, Loading Report, Challan/Main Challan, Inward, QR/Exchange Code, forwarding, DR, bulk invoice. **Partload Expense Management is out of scope.** Exit: exact formula, unique DR/GR, forwarding chain, cash/bank/party ledger and accounting reconciliation.

## Phase 8 — Accounting completion

Chart of Accounts, ledgers, voucher UI, auto-posting coverage, opening balances, bank reconciliation, Trial Balance, P&L, Balance Sheet and other reports. Exit: debit=credit, reversals, closed periods, source reconciliation. Accounting mappings remain subject to accountant/tax-advisor validation.

Local Accounting Stages 1–7 are implemented and recorded in `docs/implementation/ACCOUNTING_STAGE7_ACCEPTANCE_REPORT.md`. That record is not a formal Phase 8 closure and does not validate statutory GST/TDS filing.

## Phase 9 — Notifications and communications

In-app centre, recipient rules, templates, SMS/WhatsApp/Email adapters, callbacks, service credits, usage and failure queues. Exit: deduplicated delivery, accurate provider states, consent and credit reservation tests.

## Phase 10 — OwnFleet assets

Vehicle Documents, Tyres, Batteries, Maintenance, Spare Parts/Store, Workshop/Job Cards, uploads, inventory and accounting. Exit: lifecycle history, weighted-average valuation, stock reconciliation, no duplicate expenses.

**Local implementation status (5 December 2026):** Complete under Product Owner single-assignment directive — see `docs/implementation/PHASE_10_CERTIFICATION_REPORT.md` (final HEAD `aec6371f`). Remote CI certification remains pending Product Owner push. Phase 11 not started.

## Phase 11 — Reports, migration and certification

Operational, financial, subscription, usage and audit reports. Legacy data migration only after new platform ready. Security, load, backup/restore, recovery and release certification. Exit: migration reconciliation signoff; tenant tests; financial reconciliation; 5,000 concurrent workload with documented RPS/latency; restore drill; no unresolved critical/high security issues; rollback/support runbooks.

## Gates for every phase

Traceability; unit/feature/integration tests; tenant/authorization; audit/deletion; idempotency/retry; accounting; entitlement; accessibility; observability; documentation and runbooks.

## Change control

Identify impacted requirements/modules, explain consequences, update governing documents, create ADR for architecture, update Memory with implemented facts, add tests, and obtain approval for material policy/customer/financial/irreversible changes.
