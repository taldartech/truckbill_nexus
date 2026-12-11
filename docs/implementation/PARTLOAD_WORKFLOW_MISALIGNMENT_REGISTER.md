# Partload — Workflow Misalignment Register

**Legacy authority:** `PARTLOAD_AUTHORITATIVE_LEGACY_WORKFLOW.md`  
**Nexus baseline:** `a1cd0bf344dead1d845fdf4d02b82761f3be66aa`  
**Status values:** Open | In Progress | Corrected | Verified | Deferred (PO) | Approved enhancement

| ID | Legacy behaviour | Current Nexus behaviour | Classification | Business impact | Required correction | Status |
|---|---|---|---|---|---|---|
| PL-WF-001 | Loading Report under OPERATIONS | Under Reports in `branch-nav.ts` | Incorrect workflow | Operators miss loading print step | Move Loading Report into Partload operations group | Open |
| PL-WF-002 | TRANSACTIONS group separate from OPERATIONS | Inward/DR mixed into ops; invoices only under Billing | Incorrect workflow | Wrong operational IA | Split Partload ops vs transactions categories (2-level nav) | Open |
| PL-WF-003 | Challan **save** → bilty In Transit | Bilty stays Pending until separate Dispatch | Incorrect status | Draft challan without transit state | Auto-dispatch on challan create (legacy save semantics); keep explicit dispatch for remaining drafts | Open |
| PL-WF-004 | Main Challan link → challan In Progress | Child challan stays Draft | Incorrect status | MC lists diverge | When linking MC, treat child as in-progress (dispatch via MC path already exists — ensure UX) | Open |
| PL-WF-005 | Manual inward with typed challan_number/date | Inward requires `partload_challan_id` only | Incorrect document relationship | Cannot receive external/typed challans | Add manual inward path + nullable electronic link | Open |
| PL-WF-006 | Disposition by line to_station vs **branch station** | Disposition vs challan header to_station | Incorrect workflow | Wrong delivery/forward split | Resolve disposition against receiving branch station set (city-matched stations) | Open |
| PL-WF-007 | Inward at receiving branch | Eligible challans filtered to **origin** `challan.branch_id` | Incorrect workflow | Hub cannot inward inbound trucks | Eligible = company dispatched without inward where origin branch **or** to_station in receiving branch stations | Open |
| PL-WF-008 | DR does not set bilty Delivered | DR sets Delivered + delivered_at | Incorrect status | Invents delivery state legacy never wrote | Stop mutating LR Delivered on DR; invoice TBB independent of Delivered | Open |
| PL-WF-009 | DR only from delivery+pending inward GR | Also origin Pending bilties without inward | Incorrect workflow | Skips gate-pass/inward path | Remove local-pending LR sources from `grSources` | Open |
| PL-WF-010 | Forward inward → status challaned | No challaned line status | Missing | Pool semantics differ | Track allocation via challan lines (acceptable equivalent) **or** add status | Deferred (equivalent query OK) |
| PL-WF-011 | TBB invoice keyed by **consignor** | Eligibility filters `billing_customer_party_id` | Incorrect financial | Missed TBB bilties | Partload TBB match consignor **or** billing customer = party | Open |
| PL-WF-012 | TBB not gated on Delivered | CTA requires `delivered_at`; eligibility allows pre-delivery | Incorrect workflow | Toolbar vs backend mismatch | Align CTA with TBB eligibility; do not require Delivered | Open |
| PL-WF-013 | Primary actions are menu-driven; multiple valid next steps | `PartloadPrimaryOperationResolver` forces single linear CTA | Incorrect workflow | Hides legitimate alternatives | Return multi-action list / stop forcing MC-before-dispatch | Open |
| PL-WF-014 | TBB payer = consignor | UI defaults incomplete for TBB | Incorrect financial | Wrong bill-to | Default TBB billing customer = consignor (server + UI) | Open |
| PL-WF-015 | Challan Delivery At field | Missing on Nexus challan | Missing | Print/ops metadata | Add delivery_at (agent/text) when schema allows | Open |
| PL-WF-016 | Partload Invoices menu | Unified `/invoices` | Approved Nexus enhancement | Label/discoverability | Keep unified storage; surface under Partload transactions nav | Open |
| PL-WF-017 | MC To Account / Total Balance | Removed on MC | Approved Nexus enhancement | — | Preserve removal | Verified |
| PL-WF-018 | Loading Report print-only | Print-only controller | Aligned | — | — | Verified |
| PL-WF-019 | Main Challan optional | Optional | Aligned | — | — | Verified |
| PL-WF-020 | Bilty/Challan section structure | Largely matched | Aligned | — | — | Verified |
| PL-WF-021 | No Pending Loading/In Transit/Pending Delivery top items | Extra pool registers in ops nav | Unnecessary / enhancement | Nav noise | Demote pools below primary legacy items | Open |
| PL-WF-022 | Bilty status labels In Transit | Nexus `InProgress` | Naming | Training | Map labels to “In Transit” in Partload UI where shown | Open |

## Priority order for this assignment

1. PL-WF-003, PL-WF-007, PL-WF-006, PL-WF-009, PL-WF-008  
2. PL-WF-011, PL-WF-012, PL-WF-014  
3. PL-WF-001, PL-WF-002, PL-WF-016, PL-WF-021, PL-WF-013  
4. PL-WF-005, PL-WF-015 (larger schema/UI)
