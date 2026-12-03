# Legacy Print Format Parity Register

**Inventory date:** 2026-12-03  
**Verified update:** 2026-12-04  
**Legacy refs (read-only):** `/Users/ttc/Sites/truckbill/_legacy_refs/truckbill_{broker,ownfleet,partload}`  
**Nexus registry:** `config/print_templates.php`  
**Legacy disposable runtimes:** `nexus-legacy-broker` (`127.0.0.1:8001`), `nexus-legacy-ownfleet` (`127.0.0.1:8002`), `nexus-legacy-partload` (`127.0.0.1:8003`)

## Summary counts

| Metric                                                         |       Count |
| -------------------------------------------------------------- | ----------: |
| Total inventoried Blade files (incl. partials)                 |      **42** |
| Broker                                                         |          19 |
| OwnFleet                                                       |          16 |
| Partload                                                       |           7 |
| Distinct Legacy applicable print/PDF formats (deduped)         |      **15** |
| Shared partials / supporting / obsolete / cross-app duplicates |      **27** |
| Legacy PDF + preview PNG baselines captured                    | **17 / 17** |
| Nexus browser + PDF captures (`CAPTURE_SUMMARY.json`)          | **22 / 22** |

## Distinct applicable Legacy parity formats (15) + OwnFleet, Accounting & Subscription operational prints

| #   | Format                       | Legacy primary (`_legacy_refs`)     | Nexus surface (`inertia_page` / route)            | Legacy baseline (preview \| PDF)                                                           | Nexus evidence (preview \| PDF)                                                                                | Status                              |
| --- | ---------------------------- | ----------------------------------- | ------------------------------------------------- | ------------------------------------------------------------------------------------------ | -------------------------------------------------------------------------------------------------------------- | ----------------------------------- |
| 1   | Bilty / LR classic           | `lr_copy.blade.php`                 | `branch/lorry-receipts/print` `standard`          | `broker/01-bilty-standard-legacy-preview.png` \| `broker/01-bilty-standard-legacy.pdf`     | `broker/01-bilty-standard-nexus-preview.png` \| `broker/01-bilty-standard-nexus.pdf`                           | **Verified (Legacy + Nexus + PDF)** |
| 2   | Bilty / LR Modern A          | `lr-copy-modern-a.blade.php`        | `branch/lorry-receipts/print` `legacy_modern_a`   | `broker/02-bilty-modern-a-legacy-preview.png` \| `broker/02-bilty-modern-a-legacy.pdf`     | `broker/02-bilty-modern-a-nexus-preview.png` \| `broker/02-bilty-modern-a-nexus.pdf`                           | **Verified (Legacy + Nexus + PDF)** |
| 3   | Bilty / LR Modern C          | `lr-copy-modern-c.blade.php`        | `branch/lorry-receipts/print` `legacy_modern_c`   | `broker/03-bilty-modern-c-legacy-preview.png` \| `broker/03-bilty-modern-c-legacy.pdf`     | `broker/03-bilty-modern-c-nexus-preview.png` \| `broker/03-bilty-modern-c-nexus.pdf`                           | **Verified (Legacy + Nexus + PDF)** |
| 4   | Freight challan / voucher    | `voucher-receipt.blade.php`         | `broker/vouchers/print`                           | `broker/04-voucher-legacy-preview.png` \| `broker/04-voucher-legacy.pdf`                   | `broker/04-voucher-nexus-preview.png` \| `broker/04-voucher-nexus.pdf`                                         | **Verified (Legacy + Nexus + PDF)** |
| 5   | Freight challan Form B       | `freight-challan-form-b.blade.php`  | `broker/lorry-hires/print` `detailed`             | `broker/05-lorry-hire-detailed-legacy-preview.png` \| `...legacy.pdf`                      | `broker/05-lorry-hire-detailed-nexus-preview.png` \| `broker/05-lorry-hire-detailed-nexus.pdf`                 | **Verified (Legacy + Nexus + PDF)** |
| 6   | Customer invoice PDF default | `party-bill-pdf.blade.php`          | `broker/invoices/print` `standard`                | `broker/06-invoice-standard-legacy-preview.png` \| `...legacy.pdf`                         | `broker/06-invoice-standard-nexus-preview.png` \| `broker/06-invoice-standard-nexus.pdf`                       | **Verified (Legacy + Nexus + PDF)** |
| 7   | Customer invoice PDF modern  | `party-bill-pdf-modern.blade.php`   | `broker/invoices/print` `legacy_modern`           | `broker/07-invoice-modern-legacy-preview.png` \| `...legacy.pdf`                           | `broker/07-invoice-modern-nexus-preview.png` \| `broker/07-invoice-modern-nexus.pdf`                           | **Verified (Legacy + Nexus + PDF)** |
| 8   | Customer invoice PDF compact | `party-bill-pdf-compact.blade.php`  | `broker/invoices/print` `legacy_compact`          | `broker/08-invoice-compact-legacy-preview.png` \| `...legacy.pdf`                          | `broker/08-invoice-compact-nexus-preview.png` \| `broker/08-invoice-compact-nexus.pdf`                         | **Verified (Legacy + Nexus + PDF)** |
| 9   | Memo / hire memo PDF         | `memo-copy-pdf.blade.php`           | `broker/deliveries/memo-print`                    | `broker/09-memo-legacy-preview.png` \| `broker/09-memo-legacy.pdf`                         | `broker/09-memo-nexus-preview.png` \| `broker/09-memo-nexus.pdf`                                               | **Verified (Legacy + Nexus + PDF)** |
| 10  | Partload bilty               | `prints/bilty.blade.php`            | `partload/bilties/print`                          | `partload/10-partload-bilty-legacy-preview.png` \| `...legacy.pdf`                         | `partload/10-partload-bilty-nexus-preview.png` \| `partload/10-partload-bilty-nexus.pdf`                       | **Verified (Legacy + Nexus + PDF)** |
| 11  | Partload challan             | `prints/challan.blade.php`          | `partload/challans/print`                         | `partload/11-partload-challan-legacy-preview.png` \| `...legacy.pdf`                       | `partload/11-partload-challan-nexus-preview.png` \| `partload/11-partload-challan-nexus.pdf`                   | **Verified (Legacy + Nexus + PDF)** |
| 12  | Partload main challan        | `prints/main_challan.blade.php`     | `partload/main-challans/print`                    | `partload/12-partload-main-challan-legacy-preview.png` \| `...legacy.pdf`                  | `partload/12-partload-main-challan-nexus-preview.png` \| `partload/12-partload-main-challan-nexus.pdf`         | **Verified (Legacy + Nexus + PDF)** |
| 13  | Partload delivery receipt    | `prints/delivery_receipt.blade.php` | `partload/delivery-receipts/print`                | `partload/13-partload-delivery-receipt-legacy-preview.png` \| `...legacy.pdf`              | `partload/13-partload-delivery-receipt-nexus-preview.png` \| `partload/13-partload-delivery-receipt-nexus.pdf` | **Verified (Legacy + Nexus + PDF)** |
| 14  | Partload customer invoice    | `prints/invoice.blade.php`          | `branch/partload/invoices/print`                  | `partload/14-partload-invoice-legacy-preview.png` \| `...legacy.pdf`                       | `partload/14-partload-invoice-nexus-preview.png` \| `partload/14-partload-invoice-nexus.pdf`                   | **Verified (Legacy + Nexus + PDF)** |
| 15  | Partload loading report      | `prints/loading_report.blade.php`   | `partload/loading-reports/print` (POST)           | `partload/15-partload-loading-report-legacy-preview.png` \| `...legacy.pdf`                | `partload/15-partload-loading-report-nexus-preview.png` \| `partload/15-partload-loading-report-nexus.pdf`     | **Verified (Legacy + Nexus + PDF)** |
| 16  | OwnFleet Bilty / LR          | OwnFleet `bilty.blade.php`          | `branch/lorry-receipts/print`                     | `ownfleet/16-ownfleet-bilty-legacy-preview.png` \| `ownfleet/16-ownfleet-bilty-legacy.pdf` | `ownfleet/16-ownfleet-bilty-nexus-preview.png` \| `ownfleet/16-ownfleet-bilty-nexus.pdf`                       | **Verified (Legacy + Nexus + PDF)** |
| 17  | OwnFleet Trip Tax Invoice    | OwnFleet `invoice.blade.php`        | `branch/trip-invoices/print`                      | `ownfleet/17-ownfleet-invoice-legacy-preview.png` \| `...legacy.pdf`                       | `ownfleet/17-ownfleet-invoice-nexus-preview.png` \| `ownfleet/17-ownfleet-invoice-nexus.pdf`                   | **Verified (Legacy + Nexus + PDF)** |
| 18  | OwnFleet Driver Settlement   | OwnFleet settlement export          | `branch/trips/driver-settlement-print`            | `settlement-sheet/export` xlsx verified                                                    | `ownfleet/18-ownfleet-driver-settlement-nexus-preview.png` \| `...nexus.pdf`                                   | **Verified (Nexus + PDF)**          |
| 19  | Customer Payment Receipt     | Shared receipt/settlement copy      | `broker/invoices/payment-receipt-print`           | Covered via Broker/OwnFleet/Partload receipt workflows                                     | `broker/19-payment-receipt-nexus-preview.png` \| `broker/19-payment-receipt-nexus.pdf`                         | **Verified (Nexus + PDF)**          |
| 20  | Accounting Voucher Print     | Nexus double-entry ledger           | `accounting/vouchers/show`                        | Nexus-only financial subsystem                                                             | `accounting/20-accounting-voucher-nexus-preview.png` \| `accounting/20-accounting-voucher-nexus.pdf`           | **Verified (Nexus + PDF)**          |
| 21  | Subscription Tax Invoice     | Nexus SaaS GST billing              | `owner.companies.subscription.invoices.download`  | Nexus-only SaaS billing                                                                    | `subscription/21-subscription-invoice-nexus-preview.png` \| `subscription/21-subscription-invoice-nexus.pdf`   | **Verified (Nexus + PDF)**          |
| 22  | Branch Override Resolution   | N/A                                 | `branch/lorry-receipts/print` (`legacy_modern_c`) | —                                                                                          | `broker/22-branch-override-bilty-nexus-preview.png` \| `broker/22-branch-override-bilty-nexus.pdf`             | **Verified (Branch Override)**      |

All paths are relative to `docs/implementation/evidence/print-parity/`. Authoritative manifest: `CAPTURE_MANIFEST.md`.

### Key Parity Corrections Applied

1. **Standalone Print Shell (`resources/js/app.tsx`) & Chrome Suppression (`print:hidden`):** Removed app sidebar and header chrome from standalone `*/print` and `*-print` pages and suppressed navigation during `window.print()` / PDF generation on in-layout printable pages (`accounting/vouchers/show`).
2. **Memo/POD Template Fix (`config/print_templates.php`):** Corrected `PrintDocumentType::MemoPod` `'inertia_page'` from `'broker/lorry-hires/print'` to `'broker/deliveries/memo-print'` and preserved fallback inertia pages on module-specific controllers (`ResolvesBranchPrintTemplate`).
3. **Full Legacy Layouts + Indian Amount in Words (`IndianAmountInWords`, `formatAmountInWords`):** Implemented exact `TRANSPORTATION BILL`, green-band `TAX INVOICE`, compact gradient border, Form B `CHALLAN`, `MEMO COPY` with GST RCM declaration, `GATE PASS (GODOWN COPY)`, OwnFleet `TAX INVOICE`, and dedicated Payment Receipt print routes for Broker, OwnFleet, and Partload.
4. **Finalized Production Invoices:** Verified zero `SAMPLE`, `NON-PRODUCTION`, `Demo-only`, `Print sample`, or `not a legally operative tax invoice` wording on finalized Broker, OwnFleet, Partload, and approved Subscription Tax Invoices, while keeping legitimate `PREVIEW_BANNER`, `CANCELLED_BANNER`, and incomplete GST warnings intact.
5. **Owner Route Binding Fix (`OwnerSubscriptionController`):** Resolved positional route parameter collision across `invoiceShow`, `invoiceDownload`, `invoiceEmail`, `checkout`, `verifyCheckout`, and `simulateCheckout` for explicit company-scoped vs `management.company` session routes.

### Excluded / Non-Selectable Legacy Files (27)

| Classification           | Examples                                                       | Reason                                                     |
| ------------------------ | -------------------------------------------------------------- | ---------------------------------------------------------- |
| `shared_partial`         | `lr-copy-bilty-block`, `bilty-copy`, logo/signature slots      | Included Blade fragments                                   |
| `obsolete` (export-only) | `dispatch.blade.php`, `party-ledger*`, `party-pending-invoice` | Excel/HTML tabular exports — handled via reporting exports |
| `duplicate_of`           | OwnFleet copies of broker memo-pdf / logo / header strip       | Cross-app identical                                        |

## Related

- `PRINT_TEMPLATE_INTEGRATION_REGISTER.md`
- `FINAL_PRODUCTION_COMPLETION_REGISTER.md`
