# Legacy Print Format Parity Register

**Inventory date:** 2026-12-03  
**Legacy refs (read-only):** `/Users/ttc/Sites/truckbill/_legacy_refs/truckbill_{broker,ownfleet,partload}`  
**Nexus registry:** `config/print_templates.php`  
**Assignment HEAD baseline:** `56717bdc` → ongoing

## Summary counts

| Metric                                                         |  Count |
| -------------------------------------------------------------- | -----: |
| Total inventoried Blade files (incl. partials)                 | **42** |
| Broker                                                         |     19 |
| OwnFleet                                                       |     16 |
| Partload                                                       |      7 |
| Distinct applicable print/PDF formats (deduped)                | **15** |
| Shared partials / supporting / obsolete / cross-app duplicates | **27** |

### Distinct applicable formats (15)

| #   | Format                       | Legacy primary                      | Nexus surface                            | Status                                |
| --- | ---------------------------- | ----------------------------------- | ---------------------------------------- | ------------------------------------- |
| 1   | Bilty / LR classic           | `lr_copy.blade.php`                 | `branch/lorry-receipts/print` `standard` | Partial                               |
| 2   | Bilty / LR Modern A          | `lr-copy-modern-a.blade.php`        | `legacy_modern_a`                        | **Implemented — browser/PDF pending** |
| 3   | Bilty / LR Modern C          | `lr-copy-modern-c.blade.php`        | `legacy_modern_c`                        | **Implemented — browser/PDF pending** |
| 4   | Freight challan classic      | `voucher-receipt.blade.php`         | `broker/vouchers/print`                  | Partial                               |
| 5   | Freight challan Form B       | `freight-challan-form-b.blade.php`  | `broker/lorry-hires/print` `detailed`    | Partial                               |
| 6   | Customer invoice PDF default | `party-bill-pdf.blade.php`          | broker/trip invoice prints               | Partial                               |
| 7   | Customer invoice PDF modern  | `party-bill-pdf-modern.blade.php`   | same pages                               | Partial (variant key gap)             |
| 8   | Customer invoice PDF compact | `party-bill-pdf-compact.blade.php`  | same pages                               | Partial (variant key gap)             |
| 9   | Memo / hire memo PDF         | `memo-copy-pdf.blade.php`           | `broker/deliveries/memo-print`           | Partial                               |
| 10  | Partload bilty               | `prints/bilty.blade.php`            | `partload/bilties/print`                 | Partial                               |
| 11  | Partload challan             | `prints/challan.blade.php`          | `partload/challans/print`                | Partial                               |
| 12  | Partload main challan        | `prints/main_challan.blade.php`     | `partload/main-challans/print`           | Partial                               |
| 13  | Partload delivery receipt    | `prints/delivery_receipt.blade.php` | `partload/delivery-receipts/print`       | Partial                               |
| 14  | Partload customer invoice    | `prints/invoice.blade.php`          | `branch/partload/invoices/print`         | Partial                               |
| 15  | Partload loading report      | `prints/loading_report.blade.php`   | `partload/loading-reports/print`         | Partial                               |

### Excluded / non-selectable (representative)

| Classification           | Examples                                                       | Reason                                                       |
| ------------------------ | -------------------------------------------------------------- | ------------------------------------------------------------ |
| `shared_partial`         | `lr-copy-bilty-block`, `bilty-copy`, logo/signature slots      | Included fragments                                           |
| `obsolete` (export-only) | `dispatch.blade.php`, `party-ledger*`, `party-pending-invoice` | Excel/HTML operational exports — not product print templates |
| `duplicate_of`           | OwnFleet copies of broker memo-pdf / logo / header strip       | Cross-app identical                                          |

## OwnFleet-specific Nexus documents (not in the 15 Blade formats above)

| Document          | Nexus                                  | Status                                                                                                        |
| ----------------- | -------------------------------------- | ------------------------------------------------------------------------------------------------------------- |
| Driver settlement | `branch/trips/driver-settlement-print` | Improved layout + PrintDocumentShell; Legacy blade was voucher/party-bill adjacent — **PDF evidence pending** |

## Verification evidence

Evidence root (to be populated by browser/PDF certification commits):

`docs/implementation/evidence/print-parity/`

**Rule:** No format is marked **VERIFIED** without rendered screenshot + PDF paths recorded here.

## Related

- `PRINT_TEMPLATE_INTEGRATION_REGISTER.md`
- `FINAL_PRODUCTION_COMPLETION_REGISTER.md`
