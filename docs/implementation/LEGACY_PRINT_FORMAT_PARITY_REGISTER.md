# Legacy Print Format Parity Register

**Inventory date:** 2026-12-03  
**Legacy refs (read-only):** `_legacy_refs/truckbill_{broker,ownfleet,partload}`  
**Nexus registry:** `config/print_templates.php`

## Summary counts

| Legacy app | Discovered export/print blades | Nexus document types (config) |
| ---------- | -----------------------------: | ----------------------------: |
| Broker     |                             15 |          13 (shared + broker) |
| OwnFleet   |                             14 |             shared + ownfleet |
| Partload   |                 6 (+ partials) |             partload-specific |

## Broker inventory

| Document         | Legacy template   | Legacy source                                      | Nexus template key   | UI parity            | Financial parity   | PDF verified | Status          |
| ---------------- | ----------------- | -------------------------------------------------- | -------------------- | -------------------- | ------------------ | ------------ | --------------- |
| Bilty / LR       | Modern A          | `reports/exports/lr-copy-modern-a.blade.php`       | `legacy_modern_a`    | Partial (ribbon/CSS) | Pending            | Pending      | **In progress** |
| Bilty / LR       | Modern C          | `reports/exports/lr-copy-modern-c.blade.php`       | `legacy_modern_c`    | Partial              | Pending            | Pending      | **In progress** |
| Bilty / LR       | Classic           | `reports/exports/lr_copy.blade.php`                | `standard`           | Partial              | Pending            | Pending      | Partial         |
| Lorry Hire       | Form B            | `reports/exports/freight-challan-form-b.blade.php` | `detailed` (hire)    | Pending              | Pending            | Pending      | Pending         |
| Voucher receipt  | Standard          | `reports/exports/voucher-receipt.blade.php`        | `standard` (voucher) | Partial              | Pending            | Pending      | Partial         |
| Memo/POD         | Memo copy         | `reports/exports/memo-copy*.blade.php`             | `memo`/`pod`         | Partial              | Pending            | Pending      | Partial         |
| Customer invoice | Party bill modern | `party-bill-pdf-modern.blade.php`                  | `standard` (invoice) | Partial              | Verified snapshots | Pending      | Partial         |
| Party ledger     | Party ledger      | `party-ledger.blade.php`                           | —                    | —                    | —                  | —            | **Missing**     |

## OwnFleet inventory

| Document          | Legacy template     | Legacy source                         | Nexus                      | Status                            |
| ----------------- | ------------------- | ------------------------------------- | -------------------------- | --------------------------------- |
| Bilty             | lr-copy-modern-a/c  | same as broker exports                | `legacy_modern_*`          | In progress                       |
| Driver settlement | (trip/expense PDFs) | voucher-receipt / party-bill variants | `driver-settlement-print`  | Partial (template resolver wired) |
| Customer invoice  | party-bill*         | exports                               | trip/broker invoice prints | Partial                           |

## Partload inventory

| Document         | Legacy template            | Legacy source                       | Nexus page                         | Status  |
| ---------------- | -------------------------- | ----------------------------------- | ---------------------------------- | ------- |
| Bilty            | bilty.blade.php            | `prints/bilty.blade.php`            | `partload/bilties/print`           | Partial |
| Challan          | challan.blade.php          | `prints/challan.blade.php`          | `partload/challans/print`          | Partial |
| Main challan     | main_challan.blade.php     | `prints/main_challan.blade.php`     | `partload/main-challans/print`     | Partial |
| Delivery receipt | delivery_receipt.blade.php | `prints/delivery_receipt.blade.php` | `partload/delivery-receipts/print` | Partial |
| Customer invoice | invoice.blade.php          | `prints/invoice.blade.php`          | `branch/partload/invoices/print`   | Partial |
| Loading report   | loading_report.blade.php   | `prints/loading_report.blade.php`   | `partload/loading-reports/print`   | Partial |

## Verification evidence

Side-by-side browser captures and PDF paths are recorded in certification commits after each module batch. **No template is marked Complete without rendered PDF evidence** (PO directive).
