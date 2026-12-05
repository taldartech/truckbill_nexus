# Phase 10 — Weighted-Average Inventory Valuation & Stock Ledger Specification

**Valuation Method:** Moving Weighted-Average Cost (Deterministic `bcmath` Decimal Arithmetic, §88–§95).  
**Internal Cost Precision:** 6 decimal places (`decimal(16,6)`).  
**Monetary Value Precision:** 2 decimal places (`decimal(16,2)`), rounded deterministically with residual reconciliation.  
**Quantity Precision:** 4 decimal places (`decimal(14,4)`) internally; integer-only enforcement (`scale = 0`) for individually serialized assets (`serialized_asset`, `tyre`, `battery`).

---

## 1. Authoritative Ledger Architecture

- `stock_movements` is strictly **append-only** (no updates or silent overwrites).
- `store_stock_balances` maintains the concurrency-locked balance (`SELECT ... FOR UPDATE`) per `(company_id, store_id, spare_part_id)`:
    - `quantity_on_hand`: physical stock currently in store.
    - `quantity_reserved`: active reservations (`stock_reservations` for pending Job Cards / maintenance).
    - `available_quantity`: `quantity_on_hand - quantity_reserved`.
    - `quantity_in_transit`: stock dispatched in `stock_transfers` awaiting destination receipt.
    - `average_unit_cost` (6 dp) and `total_stock_value` (2 dp).

---

## 2. Deterministic Valuation Formulas

### 2.1 Receipt / Opening Stock / Positive Adjustment

1. Incoming total value \(V_{\text{in}} = \text{round}(\text{qty}_{\text{in}} \times \text{effective\_unit\_cost}, 2)\) (plus allocated non-recoverable acquisition charges, excluding recoverable Input GST).
2. New quantity \(Q_{\text{new}} = Q_{\text{old}} + \text{qty}_{\text{in}}\).
3. New total stock value \(V_{\text{new}} = V_{\text{old}} + V_{\text{in}}\).
4. New moving weighted-average unit cost:
   \[
   \text{AvgCost}_{\text{new}} = \frac{V_{\text{new}}}{Q_{\text{new}}} \quad (\text{scale } 6\text{ dp via } \texttt{bcdiv})
   \]

### 2.2 Issue / Transfer Out / Negative Adjustment

1. Snapshot unit cost at issue = \(\text{AvgCost}_{\text{old}}\).
2. Issued value \(V_{\text{out}} = \text{round}(\text{qty}_{\text{out}} \times \text{AvgCost}_{\text{old}}, 2)\).
    - If \(\text{qty}_{\text{out}} = Q_{\text{old}}\) (full stock depletion), \(V_{\text{out}} = V_{\text{old}}\) so closing value reaches **exact ₹0.00** with zero penny drift!
3. Closing quantity \(Q_{\text{new}} = Q_{\text{old}} - \text{qty}_{\text{out}}\) (must never be `< 0`).
4. Closing value \(V_{\text{new}} = V_{\text{old}} - V_{\text{out}}\).
5. Closing average unit cost remains \(\text{AvgCost}_{\text{old}}\) if \(Q_{\text{new}} > 0\), else `0.000000`.

### 2.3 Job Card / Maintenance Unused Parts Return

- Returns are valued at the **persisted original issue unit cost** snapshot from the originating `stock_movements` issue row (`reversed_movement_id` / issue reference), never at an arbitrary latest purchase price, and recompute the Store's moving weighted average cleanly:
  \[
  Q_{\text{new}} = Q_{\text{old}} + \text{qty}_{\text{ret}}, \quad V_{\text{new}} = V_{\text{old}} + \text{round}(\text{qty}_{\text{ret}} \times \text{IssueUnitCost}, 2)
  \]

### 2.4 Purchase Return

- Returns against a specific `InventoryPurchase` item validate `returned_quantity + return_qty <= purchased_quantity` AND `return_qty <= store available_quantity`.
- Reduces inventory by the original purchase net acquisition cost (or remaining available stock value when full stock is returned) and reverses proportional GST / Vendor Payable or records Vendor Refund.

### 2.5 Store-to-Store Transfer

- Dispatch moves stock out of Source Store at Source Store's current `average_unit_cost` into `in_transit` (`Store Transfer Out`), preserving exact `unit_cost` and `total_value` on the transfer item.
- Destination Receipt locks the transfer row (`status = in_transit`), verifies it has never been received before (duplicate receipt prevention), adds `Store Transfer In` into Destination Store using the **preserved transfer cost**, and updates Destination Store weighted average.

---

## 3. Backdated Transaction & Period Lock Rules (§93)

- When Accounting is enabled, inventory/purchase/consumption/adjustment transactions respect closed `AccountingPeriod` boundaries (rejected if falling inside a closed period unless explicitly posted into an open adjustment period via reversal/correction).
- Backdated operational inventory transactions cannot silently alter already-posted historical consumption valuations or create negative intermediate stock balances; movements strictly validate against closed periods and current locked stock availability.

---

## 4. Concurrency Safeguards (§95)

- Every mutation acquires `lockForUpdate()` in deterministic order:
    1. Target source document (`InventoryPurchase` / `JobCard` / `StockTransfer` / `Tyre` / `Battery`).
    2. `StoreStockBalance` row(s) ordered by `(store_id, spare_part_id)` to avoid deadlocks.
- Verified with concurrent PostgreSQL `:5433` worker tests in Stage 11.

## Corrective pass (post CI #196)

- Stock date/backdate revalidated under balance lock; reservation consumption bound to owning Job Card / maintenance source.
- Transfer receipt preserves dispatched `total_value_snapshot`; receipt cannot precede dispatch.
