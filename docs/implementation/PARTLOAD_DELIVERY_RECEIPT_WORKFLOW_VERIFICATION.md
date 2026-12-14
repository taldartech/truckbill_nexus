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

### Print panel split (legacy `prints/delivery_receipt.blade.php`)

```
thella / carriage = cartage_charge
DR panel TOTAL     = max(final_amount − carriage, 0)   // carriage omitted from DR charge list
Gate Pass Freight  = same DR panel TOTAL
Gate Pass Carriage = cartage_charge
Gate Pass Grand    = final_amount
```

Nexus print now mirrors this split (`delivery-receipts/print.tsx`).

## Legacy audit cross-check

Confirmed against `_legacy_refs/truckbill_partload` audit: Cash mode has no bank selector (Nexus still requires a cash account for GL); inward status is not flipped on DR save (eligibility = live DR presence); soft-delete frees the GR.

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

## Nexus audit follow-up (closed vs open)

Closed after [Nexus DR audit](cd0ab767-369c-43af-bfcf-5a2733f3c97c) snapshot:
sectioned forms, Sub Total, Carriage label, index Delete, searchable Consignee, Haste→Consignee, GST On legacy options, print carriage/TOTAL split, **nullable `lorry_receipt_id` HTTP store**, **external GR update**, searchable GST Pay By, delete→eligibility test, stale Delivered docblock.

## Remaining gaps

1. Formal screenshot packaging and Playwright e2e.
2. Print visual PO (carriage/TOTAL split restored — formal PO still Pending).
3. Cash account required for Cash (Nexus) vs legacy Cash without account selector — keep for GL posting.
4. ADR-010 full ledger polish Pending.
5. Intentional no-Delivered write remains (PL-WF-008); governing Rules wording still conflicts.

## Commit hashes

| Milestone             | SHA        |
| --------------------- | ---------- |
| Register + view       | `a3ac7af8` |
| Create/edit forms     | `6f3817f2` |
| Haste / charges / GST | `f7cef591` |
| Tests                 | `4758ea46` |
| Docs / matrix         | `3a2412ba` |
| Print carriage split  | `2763e4ea` |
