# Partload Print Format Mapping

**Reconstruction baseline HEAD:** `dbee74d516a7a0d57a2d9ba82e3ceda28efd1b35`  
**Status (reconstruction batch, Dec 2026):** Legacy→Nexus **template and route mapping** below may already be implemented via the Print Template system and Inertia print pages; this batch did **not** produce **populated** print PDFs or side-by-side legacy comparisons. **Populated print evidence: Pending** (`storage/app/e2e/partload-legacy-reconstruction/` empty at doc pass). Verdict: `PARTLOAD_CERTIFICATION_REPORT.md` (**LOCALLY PARTIAL**).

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
