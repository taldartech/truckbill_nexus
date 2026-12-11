# Partload — Workflow Misalignment Register

**Legacy authority:** `PARTLOAD_AUTHORITATIVE_LEGACY_WORKFLOW.md`  
**Nexus baseline:** `a1cd0bf344dead1d845fdf4d02b82761f3be66aa`  
**Status values:** Open | In Progress | Corrected | Verified | Deferred (PO) | Approved enhancement

| ID | Legacy behaviour | Current Nexus behaviour | Classification | Business impact | Required correction | Status |
|---|---|---|---|---|---|---|
| PL-WF-001 | Loading Report under OPERATIONS | Was under Reports | Incorrect workflow | Operators miss loading print step | Move Loading Report into Partload operations group | Corrected |
| PL-WF-002 | TRANSACTIONS group separate from OPERATIONS | Was mixed into ops | Incorrect workflow | Wrong operational IA | Split Partload ops vs transactions categories (2-level nav) | Corrected |
| PL-WF-003 | Challan **save** → bilty In Transit | Required separate Dispatch | Incorrect status | Draft challan without transit state | Default `dispatch=true` on create; UI defaults dispatch on save | Corrected |
| PL-WF-004 | Main Challan link → challan In Progress | Child challan stays Draft until MC dispatch | Incorrect status | MC lists diverge | Draft retention for MC consolidation remains intentional; cascade dispatch on MC dispatch verified | Deferred (PO) |
| PL-WF-005 | Manual inward with typed challan_number/date | Inward requires `partload_challan_id` only | Incorrect document relationship | Cannot receive external/typed challans | Add manual inward path + nullable electronic link | Open |
| PL-WF-006 | Disposition by line to_station vs **branch station** | Disposition vs challan header to_station | Incorrect workflow | Wrong delivery/forward split | Resolve vs receiving branch city-matched stations | Corrected |
| PL-WF-007 | Inward at receiving branch | Eligible challans filtered to origin branch only | Incorrect workflow | Hub cannot inward inbound trucks | Eligible origin branch **or** to_station in receiving stations | Corrected |
| PL-WF-008 | DR does not set bilty Delivered | DR set Delivered + delivered_at | Incorrect status | Invents delivery state legacy never wrote | Stopped LR Delivered mutation on DR | Corrected |
| PL-WF-009 | DR only from delivery+pending inward GR | Also origin Pending bilties without inward | Incorrect workflow | Skips gate-pass/inward path | Removed local-pending LR sources; inward line required | Corrected |
| PL-WF-010 | Forward inward → status challaned | No challaned line status | Missing | Pool semantics differ | Track allocation via challan lines (acceptable equivalent) | Deferred (equivalent query OK) |
| PL-WF-011 | TBB invoice keyed by **consignor** | Eligibility filtered billing_customer only | Incorrect financial | Missed TBB bilties | Partload TBB matches consignor **or** billing customer | Corrected |
| PL-WF-012 | TBB not gated on Delivered | CTA required `delivered_at` | Incorrect workflow | Toolbar vs backend mismatch | Invoice CTA no longer requires Delivered | Corrected |
| PL-WF-013 | Primary actions are menu-driven; multiple valid next steps | Single CTA still used as hint | Incorrect workflow | Hides legitimate alternatives | Ops CTAs prioritized over invoice; multi-action UI still Open | Partial |
| PL-WF-014 | TBB payer = consignor | UI defaulted FOC to consignee | Incorrect financial | Wrong bill-to | TBB/Paid/FOC → consignor; To Pay → consignee | Corrected |
| PL-WF-015 | Challan Delivery At field | Missing on Nexus challan | Missing | Print/ops metadata | Add delivery_at (agent/text) when schema allows | Open |
| PL-WF-016 | Partload Invoices menu | Unified `/invoices` | Approved Nexus enhancement | Label/discoverability | Surfaced under Transactions — Partload → Invoices | Corrected |
| PL-WF-017 | MC To Account / Total Balance | Removed on MC | Approved Nexus enhancement | — | Preserve removal | Verified |
| PL-WF-018 | Loading Report print-only | Print-only controller | Aligned | — | — | Verified |
| PL-WF-019 | Main Challan optional | Optional | Aligned | — | — | Verified |
| PL-WF-020 | Bilty/Challan section structure | Largely matched | Aligned | — | — | Verified |
| PL-WF-021 | No Pending Loading/In Transit/Pending Delivery top items | Extra pool registers | Unnecessary / enhancement | Nav noise | Demoted below primary legacy ops items | Corrected |
| PL-WF-022 | Bilty status labels In Transit | Nexus `InProgress` | Naming | Training | Map labels to “In Transit” in Partload UI where shown | Open |

## Priority order for this assignment

1. PL-WF-003, PL-WF-007, PL-WF-006, PL-WF-009, PL-WF-008  
2. PL-WF-011, PL-WF-012, PL-WF-014  
3. PL-WF-001, PL-WF-002, PL-WF-016, PL-WF-021, PL-WF-013  
4. PL-WF-005, PL-WF-015 (larger schema/UI)
