# Partload Delivery Receipt — Workflow Verification

**Date:** 2026-12-14  
**Status:** Partial — Index/Create/Edit/Show reconstructed; Haste→Consignee; GST Pay By hide at 0%; formal Playwright/print PO Pending  
**Do not declare complete / migration-ready while gaps remain.**

## Legacy vs rebuilt

| Area                 | Legacy                                                                             | Nexus                                                                              |
| -------------------- | ---------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------- |
| Index columns        | Receipt No., Date, GR/Bilty No., Consignee, Mode of Payment, Final Amount, Actions | Aligned; searchable Consignee; Print/Edit/Delete                                   |
| Create §1            | Receipt No, Date, GR No, Mode, Consignee RO, Haste                                 | Same; Receipt No auto on save; Cash/Bank need bank-cash account (Nexus accounting) |
| Create §2            | Freight…Carriage; Sub Total RO                                                     | Same labels; Carriage Charge maps to `cartage_charge`                              |
| Create §3            | GST On (total/delivery only), GST%, GST Pay By, Less, FINAL AMOUNT                 | Same; GST Pay By hidden when rate 0 / exempt                                       |
| Haste default        | Legacy lookup used `private_marka`                                                 | **Approved:** defaults to Consignee name (editable free text)                      |
| Freight Paid/TBB/FOC | Legacy always populated inward freight                                             | Zero + non-collectable — no duplicate collection (approved)                        |
| Eligibility          | delivery + pending inward only                                                     | Same; Forward / delivered / duplicate blocked                                      |
| TOTAL formula        | `GstCalculator::forDeliveryReceipt`                                                | `normalizeChargesAndGst` + FE `computeDeliveryCharges`                             |

## Verified formulas

**Legacy sources:** `DeliveryReceipts/Create.vue` `calculateTotals`; `App\Support\GstCalculator::forDeliveryReceipt`

```
subTotal = freight + handling + delivery + stationery + demurrage + other + carriage
gstBase  = gst_on === 'delivery_charge' ? max(subTotal - freight, 0) : subTotal
gstAmount = round(gstBase * rate / 100, 2)  // rate 0 if Exempted or base ≤ exemption
gstInTotal = gst_pay_by === 'Transporter' ? gstAmount : 0
FINAL = subTotal + gstInTotal - less
```

Home Delivery from Inward → Delivery Charge on lookup (not double-counted as freight).

## Browser verification (2026-12-14)

- Create: three sections; GR select; Consignee RO; Haste = Consignee; TBB freight readonly 0; Carriage Charge; FINAL AMOUNT.
- Index: legacy columns + searchable Consignee + Delete.
- Show: Receipt / GR & Consignee / Payment / Charges / GST & Final; Back/Edit/Print/Delete.
- Formal screenshots / Playwright: **Pending**.

## Automated tests

```
php artisan test --compact --filter='DeliveryReceipt'
```

Plus LEG-PAR inward→DR settlement case.

## Remaining gaps

1. Formal screenshot packaging and Playwright e2e.
2. Print visual PO (already Certified populated historically — reconfirm after UI labels).
3. Cash account required for Cash (Nexus) vs legacy Cash without account selector — keep for GL posting.
4. ADR-010 full ledger polish Pending.

## Commit hashes

| Milestone             | SHA         |
| --------------------- | ----------- |
| Register + view       | _(pending)_ |
| Create/edit forms     | _(pending)_ |
| Haste / charges / GST | _(pending)_ |
| Tests                 | _(pending)_ |
| Docs / matrix         | _(pending)_ |
