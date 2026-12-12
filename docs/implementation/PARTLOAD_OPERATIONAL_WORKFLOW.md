# Partload Operational Workflow

**Baseline HEAD:** `dbee74d516a7a0d57a2d9ba82e3ceda28efd1b35`  
**Authority:** Legacy Partload app + Nexus domain services; Partload remains a **separate** workflow from Broker FTL and OwnFleet Trip.  
**Deep dives:** `PARTLOAD_PAYMENT_TERM_MATRIX.md`, `PARTLOAD_STATUS_TRANSITION_MATRIX.md`

## 1. Separate architecture

| Concern                   | Partload                                       | Must not force into               |
| ------------------------- | ---------------------------------------------- | --------------------------------- |
| Consignment               | Partload Bilty (`workflow_context = partload`) | FTL Bilty create                  |
| Hire / market vehicle pay | Not Partload core                              | Broker Lorry Hire / voucher       |
| Line haul                 | Challan / Main Challan                         | OwnFleet Trip                     |
| Delivery                  | Delivery Receipt + To Pay collection           | Broker Memo/POD-only path         |
| Invoice                   | Partload Invoice                               | Broker Invoice entitlement checks |

Shared infrastructure reused: parties, stations, catalogues, vehicles, bank/cash, GST engine, document numbering, audit, print templates, accounting posting bridges (when enabled).

## 2. Hub model (stations) — Main Challan optional

Partload follows a **hub-and-spoke station graph**, not a single mandatory pipeline (legacy + `PARTLOAD_LEGACY_RECONSTRUCTION_REGISTER.md`):

- **Origin branch** books **Bilties** (`from_station` → `to_station`).
- **Challans** move freight between stations; they may load **origin Pending bilties** and/or **transshipment** bilties after an inward **`disposition = forward`** at a hub branch (`PartloadChallanService::eligibleBilties`, `isTransshippableAtBranch`).
- **Main Challan** is **optional** line-haul: it only batches **Draft** child challans and dispatches them together (`PartloadMainChallanService`). A consignment may never touch a Main Challan.
- **Inward** records goods receipt for a **Dispatched** challan at a **receiving branch**; per-bilty lines are **`delivery`** (local delivery pool) or **`forward`** (next hop).
- **Delivery Receipt** proves delivery and collects **To Pay** freight where applicable; **TBB** credit billing uses the **unified FTL customer invoice** and may proceed **without** DR when eligibility rules allow (`FtlInvoiceEligibility`).

**Linear Bilty → Challan → Main Challan → Dispatch → Inward → DR → Invoice → Payment is not mandatory** for every consignment. Valid alternatives implemented in domain code:

| Pattern                       | Sketch                                                                                                                                                     |
| ----------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Direct line-haul**          | Bilty → Challan → Dispatch → Inward (`delivery`) → DR — **no Main Challan**.                                                                               |
| **Hub consolidation**         | Bilty → Challan → **Main Challan** → Dispatch → Inward → DR.                                                                                               |
| **Transship / forward**       | … → Inward (`forward`) → Challan from hub → … → Inward (`delivery`) → DR.                                                                                  |
| **Origin-local delivery**     | Bilty (`Pending` at origin branch) → DR **without** inward line when acting branch is the bilty branch (`PartloadDeliveryReceiptService::create`).         |
| **TBB bill on movement**      | TBB Bilty on **dispatched/received** challan (or on draft challan tied to a non-cancelled Main Challan) → **Customer Invoice** without requiring DR first. |
| **Bilty-only (subscription)** | Base Partload plan may stop at Bilty create/print per add-on matrix (§4); no forced challan/inward purchase.                                               |

Reports such as **Pending Loading**, **In Transit**, and **Pending Delivery** are **pools** derived from status and relationships — not extra document types.

## 3. Reference lifecycle (full path)

Use this as a **maximal** path when every stage applies; skip stages per §2.

1. **Bilty** — parties, stations, goods, `PartloadFreightPaymentTerm`.
2. **Pending Loading** — unallocated eligible bilties.
3. **Challan** — server-side packages/weight/freight buckets (`to_pay_amount` / `paid_amount` from line terms).
4. **Main Challan** (optional) — batch draft challans; dispatch cascades to children.
5. **Dispatch** — child challan or main; bilty `Pending` → `InProgress` when applicable.
6. **In Transit** — dispatched challan, no inward yet.
7. **Inward** — challan `Dispatched` → `Received`; line disposition delivery/forward.
8. **Pending Delivery** — inward delivery lines without DR.
9. **Delivery Receipt** — To Pay collection modes; marks bilty `Delivered`.
10. **Invoice** — TBB only via `FtlInvoiceService` / unified invoice UI.
11. **Payment** — `BrokerInvoice` receipts; outstanding on `balance_due`.
12. **Accounting** (optional) — `OperationalAccountingPoster` bridges; ops work when ACC off.

## 4. Payment term effects

| Term         | Freight treatment   | Collection                          | Invoice                                      |
| ------------ | ------------------- | ----------------------------------- | -------------------------------------------- |
| Paid         | Prepaid at origin   | Not collected at delivery as To Pay | Generally not TBB-invoice                    |
| To Pay       | Collect at delivery | DR collection + bank/cash           | Not ordinary credit invoice for same freight |
| To Be Billed | Credit to customer  | Via Partload Invoice + receipts     | Eligible when delivered/rules allow          |
| FOC          | Zero freight        | N/A                                 | N/A                                          |

Authoritative matrix: `PARTLOAD_PAYMENT_TERM_MATRIX.md` (`FtlInvoiceEligibility`, challan aggregates, DR paths).

## 5. Subscription matrix (commercial)

| Subscription          | Base Partload | Challan / Main | Inward / DR |
| --------------------- | ------------- | -------------- | ----------- |
| Partload only         | Allowed       | Restricted     | Restricted  |
| + Challan/Main add-on | Allowed       | Allowed        | Restricted  |
| + Inward/DR add-on    | Allowed       | Restricted     | Allowed     |
| + both                | Allowed       | Allowed        | Allowed     |

Base-plan users must complete included Bilty functionality without purchasing add-ons.

## 6. Multi-branch

Origin Branch creates Bilty → Challan → Dispatch.  
Receiving Branch performs Inward → Delivery.  
Unauthorized branch access must 403.

## 7. Invariants

- No incorrect double allocation / dispatch / invoice / collection.
- Received ≤ eligible dispatched; delivered ≤ eligible available.
- Cancellation cannot orphan financial or operational links.
- Audit entries atomic with mutations.
- Concurrent unique numbering and allocation protected.
