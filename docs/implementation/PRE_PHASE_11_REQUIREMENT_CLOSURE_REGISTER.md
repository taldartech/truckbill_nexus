# Pre-Phase 11 Requirement Closure Register

**Assignment:** Pre-Phase 11 Closure, Feature Freeze & Release Readiness Assessment  
**Baseline remote HEAD:** `42a8405ade9fc0d9c21d428aa0f4b8e8ea804799`  
**CI #251:** https://github.com/taldartech/truckbill_nexus/actions/runs/49132190702 — all jobs Passed  
**Feature freeze:** Effective — no new product functionality except defect closure, approved incomplete requirements, security, financial integrity, legacy parity, or production-readiness blockers.  
**Phase 11:** Not started.

## Method

1. Review governing docs (`Rules.md`, `PRD.md`, `Architecture.md`, `Design.md`, `Phases.md`, `Memory.md`).
2. Reconcile prior certification / production-readiness / Partload reconstruction / Global UX / Accounting / Audit registers.
3. Spot-check runtime code (Draft Challan absence, Accounting entitlement, subscription alerts, Partload FOC/cancel).
4. Close independently implementable High/Medium gaps in this pass.
5. Leave external credentials, statutory validation, and PO policy cells as gates — not Phase 11 dumping grounds for engineering defects.

## A. Phase readiness summary

| Phase                                | Implementation                                  | Verification                                               | Remaining internal gaps                                                                                               | External gates                                             | Readiness verdict                   |
| ------------------------------------ | ----------------------------------------------- | ---------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------- | ----------------------------------- |
| 1 Engineering foundation             | Implemented                                     | CI green on baseline                                       | None material                                                                                                         | `PO-P1-DEPLOY` Deferred; production malware scanner        | Ready with external/ops gates       |
| 2 Identity / company / access        | Formally accepted with exceptions               | Pest + CI                                                  | Dead unrouted Owner dashboard copy (Low)                                                                              | `AUD-CON-006` fine-grained cells Pending                   | Ready with documented exceptions    |
| 2A Internal CRM                      | Implemented under fullstack auth                | Support + CRM Pest/Playwright                              | Governing footer stale (docs)                                                                                         | Shared Phase 3 payment gates                               | Ready with docs sync                |
| 3 Masters / documents / subscription | Formally accepted with exceptions               | CI + Direct Payment / Support e2e                          | Mandatory in-app grace/fail alerts **resolved this pass**                                                             | EX-01…EX-04; paid reminder Option D Deferred; PDF Deferred | Ready with external gates           |
| 4 Enquiry / unified LR               | Implemented (design/cardinality later Approved) | Pest LegacyParity Broker/OwnFleet                          | Memory current-status stale                                                                                           | `PO-P10-ENQ-MV-FREIGHT`                                    | Ready with PO policy residual       |
| 5 OwnFleet operations                | Implemented                                     | OwnFleet Playwright + LegacyParity                         | Residual float helpers (Low)                                                                                          | Statutory posting validation                               | Ready with external gates           |
| 6 Broker / market-hired              | Implemented                                     | Broker LegacyParity + e2e suite                            | Residual float helpers (Low)                                                                                          | TB-TAX-001 issuer/GST                                      | Ready with external gates           |
| 7 Partload                           | Six modules reconstructed Complete              | Partload Playwright CI #251 green; LegacyParity accounting | FOC/cancel/decimal **resolved this pass**; QR/Exchange blocked on PO; UX ledger stale vs Partload rewrite             | Print visual PO sign-off; `AUD-GAP-006`                    | Ready with PO acceptance + external |
| 8 Accounting                         | Stages 1–7 local                                | Accounting Pest + Stage 7 reconciliation                   | Manual voucher allocation Broker-invoice-centric (Medium — PO deferral candidate); `view_financial` seeder-only (Low) | Statutory GST/TDS filing validation                        | Ready with external + PO deferral   |
| 9 Notifications                      | Implemented                                     | Catalog + Pest                                             | Production SMS/WhatsApp/Email credentials                                                                             | EXT-004…006                                                | Ready with external gates           |
| 10 OwnFleet assets                   | Locally certified                               | Fleet Phase 10 Playwright CI #251 green                    | Depreciation policy out of directive                                                                                  | `PO-P10-ENQ-MV-FREIGHT`; capitalization                    | Ready with PO residuals             |

## B. Outstanding / resolved internal items

| ID           | Requirement / ref                                 | Severity | Status                           | Correction                                                                                 | Verification                          |
| ------------ | ------------------------------------------------- | -------- | -------------------------------- | ------------------------------------------------------------------------------------------ | ------------------------------------- |
| INT-PTL-001  | Cancel while challan occupies bilty               | High     | **Resolved** `6802aa1c`          | `PartloadChallanLrDependencyGuard`                                                         | Pest cancel occupancy cases           |
| INT-PTL-002  | FOC zero freight/charges/advance                  | High     | **Resolved** `6802aa1c`          | Server reject non-zero FOC + UI guard                                                      | Pest FOC create/update                |
| INT-PTL-003  | Challan totals decimal arithmetic                 | Medium   | **Resolved** `6802aa1c`          | `PartloadChallanTotals` → DecimalMoney                                                     | Pest totals                           |
| INT-PTL-005  | “Draft challan” test wording                      | Low      | **Resolved** `6802aa1c`          | Comments → Created                                                                         | File review                           |
| INT-P9-001   | Mandatory in-app grace / fail / restricted        | Medium   | **Resolved** `4ea4e647`          | Catalog + lifecycle dispatch                                                               | `SubscriptionMandatoryInAppAlertTest` |
| INT-ACC-001  | Manual voucher allocation beyond Broker invoice   | Medium   | **Open — PO deferral candidate** | Broker-invoice allocation works; OwnFleet/Partload bill-wise on manual vouchers incomplete | Feature test if expanded              |
| INT-UX-001   | Global UX ledger vs Partload rewrite              | Medium   | **Open**                         | Regenerate 215-screen ledger; re-review changed Partload pages                             | Inventory regen + matrix              |
| INT-DOC-001  | Memory/Phases current-status vs later Approvals   | Medium   | **Open this docs pass**          | Align current-status paragraphs                                                            | Doc review                            |
| INT-PTL-004  | Partload docs still say Draft/Dispatched/Received | Medium   | **Open this docs pass**          | Point agents to reconstruction register + runtime enums                                    | Doc search                            |
| INT-FIN-002  | Residual `(float)` money helpers                  | Low      | Open                             | DecimalMoney per path                                                                      | Path tests                            |
| INT-AUD-001  | Audit browser journeys AUD-01…10                  | Low      | Open                             | Browser evidence                                                                           | Screenshots / Playwright              |
| INT-ACC-002  | `view_financial` migration grant                  | Low      | Open                             | Data migration or documented re-seed                                                       | Migrate-only DB                       |
| INT-DEAD-001 | Unrouted Owner dashboard Phase-2 copy             | Low      | Open                             | Remove or rewire                                                                           | Route list                            |
| INT-AUD-002  | Audit matrix ADR-010 Pending claim                | Low      | Open                             | Correct matrix                                                                             | Doc                                   |
| INT-UX-002   | Remaining admin `PageShell` indexes               | Low      | Open / YAGNI unless touched      | `AppIndexPage` when edited                                                                 | Screen review                         |

## C. External / Product Owner gates (not engineering dump)

| ID                              | Item                                             | Type                 | Impact                                         |
| ------------------------------- | ------------------------------------------------ | -------------------- | ---------------------------------------------- |
| EX-01 / AUD-CON-006             | Fine-grained trial/grace/restricted action cells | PO policy            | Uniform Branch mutation block already enforced |
| EX-02 / G-PAY                   | Razorpay Dashboard → app webhook e2e evidence    | External evidence    | Local webhook handling exists                  |
| EX-03 / PO-P3-PAY-PROD          | Live Razorpay merchant settlement                | External credentials | Fail-closed without credentials                |
| EX-04 / TB-TAX-001              | Statutory tax-invoice issuer/GST validation      | External advisor     | SAMPLE removed from issued ops invoices        |
| EX-05 residual                  | Statutory GST/TDS filing vs posting maps         | External advisor     | ADR-010 local posting Accepted                 |
| EXT-002                         | e-Invoice / IRN GSP                              | External             | Layout only                                    |
| EXT-003                         | E-Way Bill / ULIP live                           | External             | Local capture/print                            |
| EXT-004…006                     | Production Email / SMS / WhatsApp                | External credentials | Adapters fail closed                           |
| EXT-007                         | Production malware scanner                       | External             | Factory bound; production scanner Pending      |
| AUD-GAP-006 / TB-PTL-005        | QR/Exchange Code parameters                      | PO policy            | Do not build public fetch until decided        |
| PO-P10-ENQ-MV-FREIGHT           | Multi-vehicle hire allocation policy             | PO policy            | Even-split default in code                     |
| Partload print visual           | Seven populated formats PO sign-off              | PO review            | Mapping exists; visual Pending                 |
| Partload operational acceptance | Screen-by-screen PO package                      | PO review            | Reconstruction Complete; formal accept Pending |
| EX-06                           | Paid renewal reminder windows                    | Deferred Option D    | Trial reminders exist                          |

## D. Explicitly deferred / out of Phase 1–10 closure

| Item                                                                     | Disposition                     |
| ------------------------------------------------------------------------ | ------------------------------- |
| Phase 11 reports, 5k concurrent load, AWS staging, DR drills, legacy ETL | Phase 11 scope                  |
| Partload Expense Management                                              | DEC-005 excluded                |
| Sanctum / mobile tokens                                                  | ADR-006 web-only                |
| `PO-P1-DEPLOY` production deployment                                     | Deferred                        |
| Paid renewal reminder windows                                            | Option D Deferred               |
| Binary PDF composer for accounting reports                               | Deferred                        |
| Historical Nexus production customer migration                           | N/A — no active Nexus customers |
| Legacy Broker/OwnFleet/Partload customer migration                       | Phase 11 strategy               |

## E. Draft Challan absence (runtime)

| Check                                | Result                                                        |
| ------------------------------------ | ------------------------------------------------------------- |
| `PartloadChallanStatus`              | `created`, `in_progress`, `completed`, `cancelled` — no Draft |
| `PartloadMainChallanStatus`          | `created`, `dispatched`, `cancelled` — no Draft               |
| Partload domain / challan UI `draft` | No runtime matches                                            |
| Migration remap                      | Historical `draft` → `created` only                           |
| CI Partload Playwright               | Passed on baseline                                            |

## F. Responsive UX reconciliation

| Metric                               | At inventory `1e474806` | Current assessment                        |
| ------------------------------------ | ----------------------- | ----------------------------------------- |
| Product screen ledger                | 215                     | Stale vs Partload rewrite (+ inward edit) |
| Static review                        | 215/215                 | Needs regen (INT-UX-001)                  |
| Full 10-viewport ResponsiveCertified | 6                       | 209 lacking full matrix                   |
| LayoutSweep (3 viewports)            | 148 paths               | Partial                                   |
| High-frequency 10-viewport           | 6/6 pass (11 Dec)       | Evidence local                            |
| CI Partload / Fleet                  | Green #251              | Preserved                                 |

Full matrix completion for all product screens remains an engineering certification gap (not a new feature). Prioritize after ledger regen; do not redesign compliant screens.

## G. This-pass corrective commits

| SHA        | Closing                                            |
| ---------- | -------------------------------------------------- |
| `6802aa1c` | INT-PTL-001, INT-PTL-002, INT-PTL-003, INT-PTL-005 |
| `4ea4e647` | INT-P9-001                                         |

## H. Classification counts (Phases 1–10 approved surface)

Approximate roll-up from governing + implementation registers after this pass (not a line-item of every PRD cell):

| Classification                                                |                                                                Approx. count |
| ------------------------------------------------------------- | ---------------------------------------------------------------------------: |
| Implemented and verified (code + Pest/CI/e2e evidence)        |                                  Majority of Phases 1–10 operational surface |
| Implemented but not fully verified (browser/matrix/PO visual) |     Responsive matrix remainder; Audit browser AUD-01…10; Partload PO visual |
| Partially implemented                                         |                         INT-ACC-001 bill-wise; QR/Exchange absent pending PO |
| Not implemented (approved but blocked on PO/external)         |                                   Live IRN, ULIP, live Razorpay, QR/Exchange |
| External dependency pending                                   |                                                     EX-02…EX-05, EXT-002…007 |
| Product Owner decision pending                                |             AUD-CON-006, AUD-GAP-006, PO-P10-ENQ-MV-FREIGHT, Partload accept |
| Superseded                                                    | ADR-010 Pending→Accepted; several stale “CI pending push” notes on `42a8405` |
| Explicitly deferred                                           |                                   Phase 11 scope; DEC-005; Option D; Sanctum |

Exact per-requirement enumeration continues in linked phase acceptance records; this register is the closure control document for Pre-Phase 11.
