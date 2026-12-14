# Partload Main Challan — Workflow Verification

**Date:** 2026-12-14  
**Status:** Partial — To Account restored; register/show/charges aligned; formal Playwright/print PO Pending  
**Do not declare complete / migration-ready while gaps remain.**

## PO §25 conflict (documented)

`PARTLOAD_LEGACY_SCREEN_MAPPING.md` §2.3–2.4 previously directed removal of **To (Account)** from Main Challan UI.  
This reconstruction batch follows the dedicated Main Challan approved requirements and **restores To (Account)** on create/edit/show/confirm/HTTP.

- **Print** still omits To Account / Balance Cr-Dr lines (print PO Pending).
- Challan UI still omits Balance Cr/Dr per mapping.
- Main Challan shows **TOTAL** read-only with **Dr/Cr** label from sign (not a separate editable Balance amount).

## Legacy vs rebuilt

| Area          | Legacy                                                                         | Nexus                                                    |
| ------------- | ------------------------------------------------------------------------------ | -------------------------------------------------------- |
| Index         | Number, date, route, vehicle/driver, amount, print/edit/delete                 | Number → show; searchable filters; Print/Edit/Cancel     |
| Create §1     | Number, Date, From, To, Truck, Driver                                          | Auto number on save; searchable selects                  |
| Create §2     | Add Challan table (nugs, weight, to pay, paid, crossing, cartage, labour)      | Same columns; Weight (KG); no bilty/inward direct select |
| Charges       | Left aggregates; right editable labour…cash; TOTAL; To Account; no Delivery At | Same; TOTAL + Dr/Cr; To Account restored                 |
| Child status  | Linked → In Progress; unlink/delete → Created                                  | Cancel restores Created                                  |
| TOTAL formula | toPay + crossing − labour − kat − HD − truck + cashPaid − cashReceived         | `PartloadChallanTotals` (same structure)                 |
| Weights       | Numeric                                                                        | Explicit KG                                              |

## Verified TOTAL formula

**Legacy:** `MainChallans/Create.vue` `calculateTotal`  
**Nexus:** `PartloadChallanTotals::computeTotal` + form `netTotal`

```
TOTAL = toPayAmount + crossingFreight
      - labour - kat - homeDelivery - truckFreight
      + cashPaid - cashReceived
```

Cartage/GST/Paid are consolidated for display/storage but **not** in TOTAL.

Crossing aggregation: child header `crossing_freight`, with fallback via `PartloadChallanService::resolvedCrossingFreight()`.

## Browser verification (2026-12-14)

- Create: Route & Vehicle, Linked Challans, Charges (left/right + TOTAL Dr + To Account), Remark.
- Formal screenshots / Playwright: **Pending**.

## Automated tests

```
php artisan test --compact --filter='MainChallan'
```

Plus LEG-PAR HTTP To Account acceptance where updated; print omission tests remain.

## Remaining gaps

1. Formal screenshot packaging and Playwright e2e.
2. Print visual PO (To Account / Dr-Cr on print still omitted).
3. Linked-challan show rows may reflect live child state vs frozen snapshot.
4. Explicit PO amendment of §25 mapping recommended to close documentation conflict.
5. Full agent-settlement ledger under ADR-010 Pending.

## Commit hashes

| Milestone                      | SHA             |
| ------------------------------ | --------------- |
| Register + view                | `08d5f370`      |
| Create/edit forms + To Account | `af7d3382`      |
| Crossing consolidation + calcs | `6d50d366`      |
| Tests                          | `a04697ff`      |
| Docs / matrix                  | _(this commit)_ |
