# Partload Module Reconstruction Register

**Directive:** Complete Partload/Parchun workflow replacement from legacy source.  
**Legacy (read-only):** `/Users/ttc/Sites/truckbill/_legacy_refs/truckbill_partload`  
**Evidence:** `storage/app/e2e/partload-module-reconstruction/`  
**Initial HEAD:** `2a7f5d12c95213dc841861803c886e7b7338f172`  
**Order:** Bilty → Loading Report → Challan → Main Challan → Inward → Delivery Receipt

Do **not** treat existing Nexus Partload code or tests as source of truth.

| Module           | Legacy Analysis | Workflow | UI     | Browser | Financial | Responsive | Print   | Commit     | Status      |
| ---------------- | --------------- | -------- | ------ | ------- | --------- | ---------- | ------- | ---------- | ----------- |
| Bilty            | Actual          | Actual   | Actual | Actual  | Actual    | Actual     | Actual  | `a8b50f8f` | Complete    |
| Loading Report   | Actual          | Actual   | Actual | Actual  | N/A       | Actual     | Actual  | `65fe4632` | Complete    |
| Challan          | Actual          | Actual   | Actual | Pending | Actual    | Pending    | Pending | —          | In progress |
| Main Challan     | Actual          | Actual   | Actual | Pending | Actual    | Pending    | Actual  | —          | In progress |
| Inward           | Actual          | Actual   | Actual | Pending | Actual    | Pending    | N/A     | —          | In progress |
| Delivery Receipt | Actual          | Actual   | Actual | Pending | Actual    | Pending    | Actual  | —          | In progress |

## Draft Challan removal (Stage 3 gate)

**Runtime status:** Draft removed from Partload Challan / Main Challan enums and services.

Legacy Challan statuses applied: **Created → In Progress → Completed → Cancelled**.

- Save Challan → `created` + Bilty `In Transit` (no Draft record)
- Main Challan save → children `in_progress`
- Inward completion → challan `completed`
- Migration `2026_12_11_174500_remap_partload_challan_statuses.php` remaps historical draft/dispatched/received rows

## Main Challan (Stage 4)

Create, edit, show, register, and print follow the legacy section order: route and vehicle, Created Challans, derived totals plus editable charges, remark.

Preserved removals: Total Balance Amt (Cr/Dr) and To (Account). Broker Lorry Hire is not on this screen. Select All stays; there is no Add More prompt.

New Main Challans are Created. Saving moves selected Challans to In Progress. Crossing, cartage, and GST are summed from those Challans. TOTAL = To Pay + Crossing − Labour − Kat − Home Delivery − Truck Freight + Cash Paid − Cash Received.

Browser and responsive checks remain Pending. Commit stays — until the parent commits.

## Inward (Stage 5)

Register, create, show, and edit follow the legacy goods-receipt shape: inward date, route, challan number and date, truck, driver, then GR lines (number, date, parties, goods, basis, freight, agent) with received packages and weight.

Eligible electronic documents are **In Progress** Challans only. Saving completes that Challan. Created, Completed, and Cancelled Challans are not offered. Manual inward still types the challan number and date and requires the same GR fields from the selected Bilty, plus driver.

Disposition is Delivery when the line’s To station is a receiving station for the active branch, otherwise Forward. The operator can override it. Delivery freight is the sum of Delivery lines; crossing freight is the sum of Forward lines. Shortage and damage stay editable up to the dispatched quantity.

A Forward line stays **Pending** until an onward Challan at that branch holds it, then becomes **Challaned**. Cancelling or removing it from that Challan returns it to Pending. The inbound Challan that was received does not count as the onward allocation. Delivery Receipts and Pending Delivery list only Pending Delivery lines.

Edit uses the inward create permission. A Challaned line, or a line that already has a Delivery Receipt, cannot change quantity, damage, or disposition.

Browser and responsive checks remain Pending. Commit stays — until the parent commits. Inward has no legacy print document; print stays N/A.

## Delivery Receipt (Stage 6)

Register, create, edit, show, and print follow the legacy receipt: GR from a pending Delivery inward line, consignee taken from that GR, received packages and weight, haste, then charges and GST. The same print carries the Gate Pass (gate pass number is the receipt number).

Eligible lines are inward disposition Delivery and status Pending, with no existing Delivery Receipt. Forward lines stay on the next Challan. Created, In Progress, Completed, and Cancelled describe Challans, not the receipt. A saved receipt is Posted. Saving does not mark the Bilty Delivered.

Freight collection follows the bilty term. To Pay is collected here by Cash, Bank, or Due. Paid freight stays at booking. To Be Billed freight stays on the unified customer invoice. FOC freight is not collected. Delivery charges such as demurrage can still be collected. Cash requires a cash account and Bank requires a bank account.

GST is calculated on the total charge or on charges excluding freight. It is added to the payable total only when GST Pay By is Transporter. The receipt number is company-allocated on save.

Browser and responsive checks remain Pending. Commit stays — until the parent commits. Broker POD and Memo were not added.

## Commit sequence (planned)

1. `refactor(partload): reconstruct bilty from legacy` — **done** (`a8b50f8f`)
2. `refactor(partload): reconstruct loading report from legacy` — **done** (`65fe4632`)
3. `refactor(partload): remove draft and reconstruct challan`
4. `refactor(partload): reconstruct main challan from legacy`
5. `refactor(partload): reconstruct inward from legacy`
6. `refactor(partload): reconstruct delivery receipt from legacy`
7. `test(partload): certify complete legacy operational workflows`
8. `docs(partload): record module-level reconstruction acceptance`
