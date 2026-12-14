# Partload Challan — Workflow Verification

**Date:** 2026-12-14  
**Status:** Partial — UI/calculation alignment improved; formal screenshots/Playwright and PO print sign-off Pending  
**Do not declare complete / migration-ready while gaps remain.**

## Legacy vs rebuilt (summary)

| Area          | Legacy                                                                                       | Nexus                                                                                       |
| ------------- | -------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------- |
| Index         | Number link, route, vehicle/driver, total, status, print/edit/delete                         | Number → show; searchable filters; Print/Edit; **Cancel** (not hard delete)                 |
| Create §1     | Challan No, Date, From, To, Truck, Driver                                                    | Auto number + Date + searchable From/To/Truck/Driver                                        |
| Create §2     | Add For (ALL + stations) + line picker; Booking vs Crossing                                  | Same; unified pool (internal bilty + Forward inward)                                        |
| Charges left  | Weight, Nugs, To Pay, Paid/Adv, Crossing, Cartage/Dalali/PF, GST                             | Read-only; Crossing/Cartage/GST auto from lines                                             |
| Charges right | Labour, Kat, Home Delivery, Truck Freight, Cash Receive/Paid, TOTAL, To Account, Delivery At | Same sequence; TOTAL read-only                                                              |
| Balance Cr/Dr | UI-only Dr/Cr label                                                                          | **Not reintroduced** (PO `PARTLOAD_LEGACY_SCREEN_MAPPING` §2.3)                             |
| Weights       | Numeric (kg convention)                                                                      | Explicit **KG**                                                                             |
| Accounting    | `challan.agent_settlement` when agent set                                                    | `postPartloadChallanDispatched` / cancel reverse (ADR-010 still Pending for full ledger PO) |

## Verified TOTAL formula

**Source (legacy):** `Create.vue` / `Edit.vue` `calculateTotal`  
**Source (nexus):** `App\Domains\Partload\Challan\PartloadChallanTotals::computeTotal`

```
TOTAL = toPayAmount + crossingFreight
      - labour - kat - homeDelivery - truckFreight
      + cashPayment - cashReceived
```

Cartage/Dalali/PF and GST are **displayed** and stored but **not** included in TOTAL (legacy-matched).

### Line aggregates (legacy + nexus)

| Field                 | Rule                                  | Legacy source                                            |
| --------------------- | ------------------------------------- | -------------------------------------------------------- |
| Total Nugs / packages | Σ line packages                       | Create.vue totals                                        |
| Total Weight (KG)     | Σ line weight_kg                      | Create.vue / `effectiveLoadingQuantities`                |
| To Pay Amount         | Σ bilty freight where B.O.B. = To Pay | Create.vue                                               |
| Paid Amt / Adv. Rec.  | Σ bilty freight where Paid **or TBB** | Create.vue                                               |
| Crossing Freight      | Σ inward / crossing-line freight      | Create.vue; server `sumCrossingFreightFromLineSnapshots` |
| Cartage / Dalali / PF | Σ bilty cartage (inward = 0)          | Create.vue; form auto-sum                                |
| GST Tax               | Σ bilty line GST                      | Create.vue; form auto-sum                                |

## Browser verification (2026-12-14)

- Create (owner.alpha, Mumbai HO): Auto challan number; Add For + ALL; GR table with Weight (KG); Charges left/right sequence; Remark; Review & Save.
- Formal before/after packaging / Playwright: **Pending**.

## Automated tests

```
php artisan test --compact --filter='Challan'
```

Includes UI payload, Delivery At, service TOTAL, external forward inward lines, Main Challan / accounting adjustments for authoritative crossing.

## Remaining gaps / blockers

1. Formal screenshot set and Playwright e2e for create/edit/print/cancel.
2. Print visual PO sign-off (matrix Partial).
3. Index Cancel dialog optional (Cancel remains on show with remark).
4. Edit-time line freight still may refresh from live LR for unchanged lines — tighten snapshot immutability if PO requires.
5. Full agent-settlement ledger parity under ADR-010 Pending.
6. Do **not** reintroduce Total Balance Amt. Cr/Dr without PO revision of mapping.

## Commit hashes

| Commit   | Message                                                                |
| -------- | ---------------------------------------------------------------------- |
| d79fd308 | refactor(partload): align challan register and view with legacy        |
| 55646293 | feat(partload): restore legacy challan charges layout and auto rollups |
| 901b8535 | fix(partload): derive challan crossing freight from line snapshots     |
| 59b001dc | test(partload): verify challan UI payloads and crossing freight        |

| 568f7f79 | docs(partload): update challan legacy parity evidence |

Local only — no push.
