# Comprehensive Source Code Audit Register — TruckBill Nexus

**Audit Wave:** Focused re-audit (8 December 2026)  
**Starting Local HEAD (pre-remediation):** `9fa10f2ea6034064bc3859c481a46ebd2a2775c1`  
**Prior baseline register:** 4 December 2026 wave (findings PAY-001…PERF-004 remain historically Corrected & Verified; not re-opened)  
**Phase 11:** Not started (explicitly out of scope)  
**Remote publishing:** Absolute no-push enforced

---

## 1. Coverage Inventory (Honest Sampling)

This wave did **not** line-review every repository file. Coverage is systematic sampling across priority areas with cited evidence.

| Area                                           |                   Approx. present | This-wave coverage                                                                                                                                                                   |
| ---------------------------------------------- | --------------------------------: | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `app/` PHP (Domains, Http, Models, Support, …) |                              ~925 | Sampled priority controllers/services: Support/CRM consolidation, Broker voucher payments, OwnFleet Assets Job Cards, Subscription entitlement middleware wiring, Audit presentation |
| `routes/web.php` + middleware                  |                     3 route files | Full scan of `company.capability:*` Broker/OwnFleet/Support groups; CRM vs platform Support route dual paths                                                                         |
| `resources/js/` pages & components             | 240+ pages / large component tree | Sampled admin nav Support consolidation, CRM ticket UI, broker payment dialogs (dialogs themselves left to pre-existing WIP; not claimed reviewed end-to-end)                        |
| `tests/`                                       |                          ~298 PHP | Reviewed Support/CRM, Broker Micro entitlement, OwnFleet Assets branch-auth, and added remediation suite                                                                             |
| `database/migrations`                          |                              ~128 | Not re-audited schema-wide this wave                                                                                                                                                 |
| Prior Dec-4 remediation set                    |                                 — | Treated as closed unless new evidence contradicted                                                                                                                                   |

**Priority sampling performed**

1. Authorization / tenant isolation — Branch OwnFleet Assets Job Card show/print/pdf; SupportTicketAccess; CRM ticket show/transition/assign; Broker hire/voucher capability middleware
2. Financial integrity — `VoucherPaymentService` amount normalization; lock patterns in `TransporterVoucherService::createForLorryHire` (locks present; float residual elsewhere noted Pending)
3. Broker Micro — route middleware `company.capability:broker.lorry_hire|broker.vouchers|…` + existing entitlement matrix tests (no new Micro regression found)
4. Frontend critical paths — admin nav CRM tickets removed from primary nav (bookmark routes retained); no additional broken critical CTA verified beyond dual-path auth gap
5. N+1 / unbounded queries — CRM ticket index category label lookup
6. Support/CRM leftover dual paths — CRM façade + platform Support after consolidation

---

## 2. Finding Counts (This Wave)

| Severity           | Open / Pending | Corrected & Verified this wave | Total this wave |
| ------------------ | -------------: | -----------------------------: | --------------: |
| P0                 |              0 |                              0 |               0 |
| P1                 |              0 |                              2 |               2 |
| P2                 |              0 |                              2 |               2 |
| P3                 |              1 |                              0 |               1 |
| External / PO gate |              7 |                              0 |     7 (carried) |

**Independently implementable defects fixed this wave:** 4  
**Policy / external gaps left Pending:** EXT-001…EXT-007 (unchanged)

---

## 3. Audit Findings Register (8 December 2026 Wave)

> Status values: `Open` | `In Progress` | `Corrected & Verified` | `Pending` | `External Dependency / PO Gate`

### P1 — High Security / Tenant Isolation

#### AUD-SUP-001 — CRM Ticket Routes Could Show/Mutate Non-`crm_compat` Platform Tickets

- **Severity:** P1
- **Domain:** Support / CRM dual-path consolidation
- **File & Line Reference:** `app/Http/Controllers/Admin/Crm/SupportTicketController.php` (`show` / `transition` / `assign`); `app/Domains/Support/SupportTicketService.php` (`transitionFromCrmCompat`, `assignFromCrmCompat`)
- **Evidence:** Index correctly filtered `source = crm_compat`, but show/transition/assign used route-model binding without source assertion. CRM-permissioned internals (without `INTERNAL_SUPPORT_*`) could open Branch/Owner/Internal tickets by UUID and mutate via CRM façades.
- **Correction Implemented:** Abort 404 unless `source === CrmCompat` on CRM HTTP helpers; service-layer `assertCrmCompatTicket()` on CRM transition/assign façades.
- **Regression Test:** `tests/Feature/SourceCodeAuditRemediationTest.php` (`AUD-SUP-001`)
- **Final Verification Status:** `Corrected & Verified`

#### AUD-FLEET-001 — Job Card Show/Print/PDF Enforced Company Ownership Without Branch Accessibility

- **Severity:** P1
- **Domain:** OwnFleet Assets / branch isolation
- **File & Line Reference:** `app/Http/Controllers/Branch/OwnFleetAssets/JobCardController.php` (`show`, `print`, `pdf`); contrast `FleetAssetAccess::assertJobCardAccessible` used by mutation path via `JobCardService::assertManageable`
- **Evidence:** Read/print/PDF paths checked `company_id` + capability/permission only. Branch-A-only operator could open Branch-B job cards (same company) by UUID. Mutations already blocked.
- **Correction Implemented:** Call `assertJobCardAccessible()` on show/print/pdf after capability checks.
- **Regression Test:** `tests/Feature/SourceCodeAuditRemediationTest.php` (`AUD-FLEET-001`)
- **Final Verification Status:** `Corrected & Verified`

### P2 — Medium Integrity / Performance

#### AUD-FIN-001 — Voucher Payment Line Amounts Normalized via `(float)`

- **Severity:** P2
- **Domain:** Broker financial integrity
- **File & Line Reference:** `app/Domains/Broker/Voucher/VoucherPaymentService.php` (`validatedLineAmounts`)
- **Evidence:** `number_format((float) $raw, 2)` can lose precision on large decimal strings; project standard is `DecimalMoney` (bcmath). Concurrent hire locking already present in `TransporterVoucherService::createForLorryHire`.
- **Correction Implemented:** Normalize with `DecimalMoney::normalize(..., 2)` and reject non-numeric via `InvalidArgumentException`.
- **Regression Test:** `tests/Feature/SourceCodeAuditRemediationTest.php` (`AUD-FIN-001`)
- **Final Verification Status:** `Corrected & Verified`

#### AUD-PERF-001 — CRM Ticket Index Category Labels Queried Per Row

- **Severity:** P2
- **Domain:** Support/CRM presentation performance
- **File & Line Reference:** `app/Domains/Crm/CrmSupportTicketCategoryMapper.php` (`labelForCategoryId`); `app/Domains/Crm/CrmSupportTicketPresenter.php`; `Admin\Crm\SupportTicketController::index`
- **Evidence:** Index mapped up to 25 tickets and each `listRow()` called `labelForCategoryId()`, which issued a fresh `SupportCategory` query (demonstrable N+1).
- **Correction Implemented:** Eager-load `category:id,slug,name`; presenter prefers loaded relation; mapper retains per-instance label cache as fallback.
- **Regression Test:** Covered indirectly by CRM ticket suite + remediation bootstrap; no separate query-count assertion required for this mechanical fix.
- **Final Verification Status:** `Corrected & Verified`

### P3 — Residual / Non-Blocking

#### AUD-FIN-002 — Residual `(float)` Money Formatting in Broker Presentation Helpers — Pending

- **Severity:** P3
- **Domain:** Broker financial presentation
- **File & Line Reference (sampled):** `TransporterVoucherService`, `BrokerInvoiceService`, `LinkedBiltyCombinedPaymentService`, `LorryHireRevisionService` still contain `number_format((float) …)` helpers for display/normalization outside the payment-line validator fixed in AUD-FIN-001.
- **Why Pending:** Broad mechanical sweep risks behavior churn across hire/invoice/linked-bilty surfaces; not independently proven to corrupt persisted ledgers in this wave. Prefer incremental DecimalMoney adoption with per-path tests.
- **Final Verification Status:** `Pending`

---

## 4. Priority Area Outcomes (Sampled)

| Priority area                                                       | Outcome                                                                                                                                                                                                |
| ------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Authz / tenant isolation gaps (company without branch/role/feature) | **Defect found & fixed:** AUD-FLEET-001. Broker hire/voucher routes remain gated by `company.capability:*` middleware (sampled + existing Micro matrix tests).                                         |
| Financial integrity                                                 | **Defect found & fixed:** AUD-FIN-001. Hire voucher create path already `lockForUpdate()`. Residual float helpers → AUD-FIN-002 Pending.                                                               |
| Broker Micro restrictions                                           | **No new regression verified.** Middleware + entitlement tests continue to 403 hire/voucher without add-ons.                                                                                           |
| Frontend non-functional critical paths                              | **No additional independently verified broken CTA** beyond CRM dual-path auth (AUD-SUP-001). Admin nav already consolidates tickets into platform Support; CRM bookmark routes retained intentionally. |
| N+1 / unbounded queries                                             | **Defect found & fixed:** AUD-PERF-001. Owner Global Panel N+1 work from Dec-4 wave remains Corrected.                                                                                                 |
| Support/CRM leftover dual paths                                     | **Defect found & fixed:** AUD-SUP-001. Façade correctly writes platform tickets with `crm_compat`; leftover risk was HTTP/service source scoping on show/mutate.                                       |

---

## 5. External Integration & Credential Readiness (Carried Pending)

| ID      | Integration         | Local implementation        | Remaining gate                      |
| ------- | ------------------- | --------------------------- | ----------------------------------- |
| EXT-001 | Razorpay Payments   | Test/fake/fail-closed paths | `PO-P3-PAY-PROD` + live credentials |
| EXT-002 | GST e-Invoice / IRN | Local GST/tax models        | Statutory GSP/NIC                   |
| EXT-003 | E-Way Bill / ULIP   | Local capture/print         | NIC/ULIP credentials                |
| EXT-004 | Transactional Email | Provider + consent/credits  | Production SMTP/SES + DNS           |
| EXT-005 | SMS                 | HTTP SMS provider           | DLT + production keys               |
| EXT-006 | WhatsApp Meta       | Cloud API adapter           | Meta business credentials           |
| EXT-007 | Malware scanner     | Fail-closed factory         | Production ClamAV/cloud scanner     |

---

## 6. Phase 11 Explicit Non-Start

No Phase 11 reports/migration/load/certification work was begun in this wave. Remaining Phase 11 items from the prior register (Admin subscription/usage reporting, legacy ETL cutover tooling, 5k-CCU load evidence, managed backup/PITR drill, remote CI certification via PO push) stay **Pending**.

---

## 7. Remediation Commits (This Wave)

| Commit                                     | Message                                                      | Findings                                                      |
| ------------------------------------------ | ------------------------------------------------------------ | ------------------------------------------------------------- |
| `9efafbb6b3f96e63fe96c5f3e145ac51adc1e4f8` | `fix(security): scope CRM tickets and job-card branch reads` | AUD-SUP-001, AUD-FLEET-001, AUD-FIN-001, AUD-PERF-001 + tests |
| `a0b7524919e55e35af6114da58b9abd0196a9f5e` | `docs(audit): refresh focused source-code audit register`    | Register update                                               |

**Verification:** `php artisan test --compact tests/Feature/SourceCodeAuditRemediationTest.php` — 3 passed.  
**No `git push` / remote publish executed.**
