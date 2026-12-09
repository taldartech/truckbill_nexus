# Partload Operational Workflow

**Baseline HEAD:** `bed8c5188f260242ec5075aa0fa53d9b8907d268`  
**Authority:** Legacy Partload app + Nexus Rules/PRD; Partload remains a **separate** workflow from Broker FTL and OwnFleet Trip.

## 1. Separate architecture

| Concern                   | Partload                                       | Must not force into               |
| ------------------------- | ---------------------------------------------- | --------------------------------- |
| Consignment               | Partload Bilty (`workflow_context = partload`) | FTL Bilty create                  |
| Hire / market vehicle pay | Not Partload core                              | Broker Lorry Hire / voucher       |
| Line haul                 | Challan / Main Challan                         | OwnFleet Trip                     |
| Delivery                  | Delivery Receipt + To Pay collection           | Broker Memo/POD-only path         |
| Invoice                   | Partload Invoice                               | Broker Invoice entitlement checks |

Shared infrastructure reused: parties, stations, catalogues, vehicles, bank/cash, GST engine, document numbering, audit, print templates, accounting posting bridges (when enabled).

## 2. Canonical lifecycle

1. **Bilty** — create with parties, stations, goods rows, payment term (Paid / To Pay / To Be Billed / FOC where entitled).
2. **Pending Loading** — eligible unallocated Bilties.
3. **Challan** — select eligible Bilties (and inward lines where combined selection applies); compute packages/weight/freight buckets server-side.
4. **Main Challan** (optional) — consolidate Draft Challans; vehicle/driver; **no To (Account) / Total Balance Amt UI**.
5. **Dispatch** — Challan or Main Challan; status cascade; no double dispatch.
6. **In Transit** — dispatched not yet inwarded.
7. **Inward** — receiving branch GR; mandatory fields; partial/discrepancy per domain rules.
8. **Pending Delivery** — inward lines awaiting DR.
9. **Delivery Receipt** — delivery + To Pay collection where applicable; partial delivery where supported.
10. **Invoice** — eligible billed freight; GST via shared tax services; no duplicate invoice.
11. **Payment** — partial/final/reversal; receipt print; outstanding reconciliation.
12. **Accounting** (optional) — balanced, idempotent postings; operations usable when ACC disabled.

## 3. Payment term effects

| Term         | Freight treatment   | Collection                          | Invoice                                      |
| ------------ | ------------------- | ----------------------------------- | -------------------------------------------- |
| Paid         | Prepaid at origin   | Not collected at delivery as To Pay | Generally not TBB-invoice                    |
| To Pay       | Collect at delivery | DR collection + bank/cash           | Not ordinary credit invoice for same freight |
| To Be Billed | Credit to customer  | Via Partload Invoice + receipts     | Eligible when delivered/rules allow          |
| FOC          | Zero freight        | N/A                                 | N/A                                          |

Exact eligibility remains server-side (`Partload*Service` + entitlement gates).

## 4. Subscription matrix (commercial)

| Subscription          | Base Partload | Challan / Main | Inward / DR |
| --------------------- | ------------- | -------------- | ----------- |
| Partload only         | Allowed       | Restricted     | Restricted  |
| + Challan/Main add-on | Allowed       | Allowed        | Restricted  |
| + Inward/DR add-on    | Allowed       | Restricted     | Allowed     |
| + both                | Allowed       | Allowed        | Allowed     |

Base-plan users must complete included Bilty functionality without purchasing add-ons.

## 5. Multi-branch

Origin Branch creates Bilty → Challan → Dispatch.  
Receiving Branch performs Inward → Delivery.  
Unauthorized branch access must 403.

## 6. Invariants

- No incorrect double allocation / dispatch / invoice / collection.
- Received ≤ eligible dispatched; delivered ≤ eligible available.
- Cancellation cannot orphan financial or operational links.
- Audit entries atomic with mutations.
- Concurrent unique numbering and allocation protected.
