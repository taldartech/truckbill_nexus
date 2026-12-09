# Partload Print Format Mapping

**Baseline HEAD:** `bed8c5188f260242ec5075aa0fa53d9b8907d268`  
**Final UI correction note (Dec 2026):** Print routes/templates unchanged by the visual layout pass. Side-by-side populated PDF parity remains **Open** (see `PARTLOAD_CERTIFICATION_REPORT.md`).

| Legacy Blade                                               | Nexus route / page                                             | Configurable template       | Status                             | Evidence              |
| ---------------------------------------------------------- | -------------------------------------------------------------- | --------------------------- | ---------------------------------- | --------------------- |
| `prints/bilty.blade.php` + `partials/bilty-copy.blade.php` | `branch.partload.bilties.print` → `partload/bilties/print.tsx` | Yes (Print Template system) | Partial                            | Pending populated PDF |
| `prints/challan.blade.php`                                 | `branch.partload.challans.print`                               | Yes                         | Partial                            | Pending               |
| `prints/main_challan.blade.php`                            | `branch.partload.main-challans.print`                          | Yes                         | Partial — strip To Account display | Pending               |
| `prints/loading_report.blade.php`                          | `branch.partload.loading-reports.print`                        | Yes                         | Partial                            | Pending               |
| `prints/delivery_receipt.blade.php`                        | `branch.partload.delivery-receipts.print`                      | Yes                         | Partial                            | Pending               |
| `prints/invoice.blade.php`                                 | `branch.partload.invoices.print`                               | Yes                         | Partial                            | Pending               |
| Payment receipt (legacy voucher/invoice path)              | `branch.partload.invoices.payments.print`                      | Yes                         | Partial                            | Pending               |

## Verification checklist (each format)

- [ ] Company / branch / GST header
- [ ] Document number + date
- [ ] Parties / stations / vehicle as applicable
- [ ] Packages, weight (MT), freight (if authorized)
- [ ] Totals match server computation
- [ ] Signature / page-break behaviour
- [ ] Preview + direct print + PDF
- [ ] Side-by-side legacy vs Nexus screenshot/PDF under `storage/app/e2e/partload-certification/prints/`
