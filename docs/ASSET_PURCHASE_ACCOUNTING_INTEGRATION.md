# Asset Purchase Accounting Integration

This document records the common truck-asset purchase workflow that connects Stores & Inventory, Fleet Assets, and Accounting in TruckBill Nexus.

## Existing implementation gaps

The Phase 10 Purchase Register already received spare-part stock, computed GST, recorded vendor payments, posted inventory (not expense) on receipt, and reversed stock on cancel. The following gaps remained:

- Tyres and batteries were registered operationally, often with a separate store receipt, so purchase cost was not the single source of stocked assets.
- Supplier invoice number and date were mandatory, with no GSTIN, place of supply, ITC, inclusive/exclusive, round-off, or historical tax snapshots.
- Serialized units were stored on purchase lines but did not create in-stock tyre or battery records.
- Purchase posting always claimed Input GST and ignored round-off.
- Cancel deleted vendor payments without reversing the related payment vouchers.
- Dedicated create/view/edit/print pages and purchase-specific operational reports were missing.
- Purchase UI used a modal with a hardcoded 18% GST preview.

These gaps were closed by extending `InventoryPurchase`. A second purchase system was not introduced.

## Purchase workflow

1. User opens **Stores → Purchase Register** and creates one purchase for tyres, batteries, spare parts, or other stocked items.
2. Supplier is selected from Party Master. GSTIN is taken from the supplier. GST type is auto-resolved from supplier and company/branch GST configuration unless the user sets it explicitly.
3. Each line uses the spare-part master for brand, model, HSN, unit, and GST rate. Serialized classifications require one serial record per unit.
4. Totals are calculated on the server: gross, discount, taxable, CGST/SGST or IGST, additional charges, round-off, invoice total, paid, and outstanding.
5. On save, the purchase, stock receipt, serialized assets, optional payment, attachment, audit row, and accounting vouchers are written in one database transaction.
6. Purchased serialized assets remain **In Stock**. Installation uses the existing tyre/battery install workflow.

Purchase number is generated when left blank. Supplier invoice number is optional; uniqueness applies only when an invoice number is present, and cancelled/soft-deleted rows are excluded.

## Asset lifecycle

Purchase → Available in Stock → Installation on Vehicle → Removal → Reuse / Repair / Replacement → Disposal

Purchased assets are not auto-installed. First installation deducts store stock and recognizes the original purchase cost once through the existing serialized-install posting (`initial_cost_recognized`). Later movement, rotation, or reinstall does not re-expense the purchase.

## GST treatment

GST uses `EffectiveGstConfigurationResolver` and the purchase snapshot stored on the header and lines.

| Condition                                                                      | Treatment                                                       |
| ------------------------------------------------------------------------------ | --------------------------------------------------------------- |
| Supplier GST not applicable and no GSTIN                                       | GST type `none`; no tax                                         |
| Explicit GST type supplied                                                     | Honoured, except unregistered suppliers still resolve to `none` |
| Buyer and supplier state / GSTIN state codes match                             | Intra-state CGST + SGST                                         |
| State codes differ                                                             | Inter-state IGST                                                |
| Rates marked inclusive                                                         | Taxable amount is extracted; GST is the residual                |
| Buyer Regular, or registration not yet configured, and supplier GST applicable | ITC eligible; GST posts to Input CGST/SGST/IGST                 |
| Buyer Composition / Unregistered, or supplier not GST applicable               | ITC ineligible; GST is capitalized into inventory cost          |

GST rates come from the item master or the line override. Historical purchases keep supplier GSTIN, buyer GSTIN, place of supply, ITC flag, and item HSN/name/brand snapshots. Later master changes do not rewrite posted purchases.

Statutory GST return filing remains outside this workflow.

## Accounting entry examples

Purchase posting always credits **Vendor Payables**. Cash, bank, and partial settlement then post a Payment voucher: Debit Vendor Payables, Credit Cash/Bank. This reuses `VendorExpensePayment` and `OperationalAccountingPoster::postVendorExpensePayment`.

### Credit purchase, ITC eligible, intra-state

Taxable 10,000 + CGST 900 + SGST 900 = 11,800

- Debit Spare Parts Inventory 10,000
- Debit Input CGST 900
- Debit Input SGST 900
- Credit Vendor Payables 11,800

### Cash / bank purchase

Same purchase voucher as above, then:

- Debit Vendor Payables 11,800
- Credit Cash or Bank 11,800

### Partial payment

Purchase voucher for the full invoice, then a payment voucher for the paid amount. Outstanding remains on Vendor Payables.

### ITC ineligible

- Debit Spare Parts Inventory 11,800
- Credit Vendor Payables 11,800

### Round-off

Positive round-off debits Round Off; negative round-off credits Round Off. The payable equals the rounded invoice total.

### First installation

- Debit Vehicle Maintenance Expense
- Credit Spare Parts Inventory

The original purchase voucher is not posted again.

### Cancel unused purchase

Payment vouchers are reversed first, then the purchase voucher. Stock is reversed. In-stock purchased serials are soft-deleted. Posted vouchers are reversed, not overwritten.

## Ledger mappings

| Event                            | Debit                                 | Credit                           |
| -------------------------------- | ------------------------------------- | -------------------------------- |
| Stocked purchase, ITC eligible   | Spare Parts Inventory; Input GST      | Vendor Payables                  |
| Stocked purchase, ITC ineligible | Spare Parts Inventory (including GST) | Vendor Payables                  |
| Vendor payment                   | Vendor Payables                       | Cash / Bank                      |
| Purchase return, ITC eligible    | Vendor Payables                       | Spare Parts Inventory; Input GST |
| First install / consumption      | Vehicle Maintenance Expense           | Spare Parts Inventory            |
| Disposal recovery                | Cash / Bank / Receivable              | Asset Disposal & Scrap Recovery  |

Tyres, batteries, and spare parts share **Spare Parts Inventory**. They are not auto-classified as fixed assets. Consumption and first installation follow the Phase 10 inventory-then-expense rule.

## Inventory integration

- Purchase receipt increases store quantity and weighted-average cost.
- Serialized tyre/battery records are created against the purchase, store, supplier, date, and unit cost.
- Duplicate active serials are rejected within the company.
- Installation and stock issue use existing Fleet Assets / inventory services.
- Cancel is blocked when purchased serials are no longer in stock, or when purchased quantity is no longer available in the store.

## Accounting issues identified and corrected

Review of Chart of Accounts, operational posting, vouchers, GST, inventory, expenses, invoices, hire, and financial reports found the purchase bridge was the material gap for this batch. Existing accounting reports and voucher engines were reused.

Corrected purchase-related issues:

1. Purchase posting always claimed Input GST, including ineligible purchases.
2. Round-off was not posted.
3. Inclusive GST inventory value used gross minus discount instead of snapshotted taxable amount.
4. Purchase cancel deleted payments without reversing payment vouchers.
5. Returns reversed Input GST even when the original purchase capitalized GST.
6. Company-level stores with a null branch could fail voucher posting.

No redesign of the Accounting module was required. Customer invoices, trip expenses, general expenses, lorry hire, receipts, journals, contra, opening balances, and financial-year locks continue to post through `OperationalAccountingPoster` and `VoucherPostingService`.

## Enhancements implemented

- Common Purchase Register create, view, metadata edit, print, pay, return, and cancel.
- GST snapshots, optional invoice, inclusive tax, ITC flag, and round-off.
- In-stock tyre and battery creation from the same purchase.
- Cancel restrictions for installed or consumed purchases.
- Purchase reports: register, supplier-wise, item-wise, outstanding, tyre history, battery history, GST purchase summary. Inventory valuation and vehicle operating cost reports remain on the existing fleet report framework.
- Inclusive GST header discounts are applied on the exclusive taxable amount.
- Purchase returns reverse the snapshotted taxable and GST amounts for the returned quantity.

## Accounting review

Reviewed Chart of Accounts, party ledgers, purchase/sales, cash/bank, receipt/payment/journal/contra vouchers, general and trip expenses, customer invoices, lorry hire, inventory, opening balances, GST/TDS, and financial-year locks.

Operational modules already post through `OperationalAccountingPoster` and `VoucherPostingService` with idempotent `accounting_posting_links`. Purchase receipt, vendor payment, inventory consumption, first install, and disposal recovery post through `FleetAssetAccountingPoster`. No duplicate purchase-system posting path was introduced.

Corrected purchase-related gaps are listed above. Broader report engines (Day Book, Cash Book, Bank Book, General Ledger, Trial Balance, P&L, Balance Sheet) were reused; this batch did not redesign them.

## Test results

Focused PostgreSQL `:5433` parallel run:

```
php artisan test --parallel --compact tests/Feature/OwnFleetAssets --filter='AssetPurchaseWorkflowTest|InventoryPurchasingTest|FleetAssetAccountingTest|FleetAssetReportsAndRemindersTest|PurchaseReturnValuationAndTransferTest'
```

**20/20 passed** (244 assertions). Coverage includes cash/bank/due/partial settlement, serialized tyre and battery stock, inclusive GST with header discount, ITC-ineligible unregistered suppliers, install-without-duplicate-purchase posting, cancel reversal, HTTP pages, reports, trial-balance debit/credit totals, and company isolation.

`npm run types:check`, `npm run check`, `npm run build`, Pint, and Larastan on the changed PHP files also passed.

Local commits: `6ff3966fbfa4a5adc41d7924d214c7091035906b` (purchase, inventory and accounting), `4a387838fdeb796f200e6a1ec777c1599b70da28` (reports and tests). No push.

## Remaining limitations

- Financial amounts, GST snapshots, items, and stocked assets are immutable after posting. Edit is limited to invoice metadata, place of supply, remarks, and attachment, with a mandatory remark.
- Cash and bank purchases still post Vendor Payables first, then a payment voucher. This preserves the existing settlement model.
- Accounting vouchers post only when Accounting is entitled and the operational date is on or after cutover.
- Statutory GSTR filing, live tax-portal validation, and PDF tax-invoice packages remain pending existing product gates.
- Composition / unregistered buyer ITC treatment is configuration-driven; companies without a stored GST registration continue to follow the previous Input GST posting path so historical tests and workspaces stay consistent.
- Create-form GST preview follows supplier GST applicability and buyer/supplier state. Local demo vendors currently have no GSTIN and `is_gst_applicable=false`, so preview and posting both resolve to No GST.
