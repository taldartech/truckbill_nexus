# Legacy Print Format Parity Register

**Inventory date:** 2026-12-03  
**Legacy refs (read-only):** `/Users/ttc/Sites/truckbill/_legacy_refs/truckbill_{broker,ownfleet,partload}`  
**Nexus registry:** `config/print_templates.php`  
**Assignment HEAD baseline:** `d1f3d5a5` → ongoing (evidence paths below reflect tree at documentation update; no commit SHA invented for uncommitted doc edits)

## Summary counts

| Metric                                                         |  Count |
| -------------------------------------------------------------- | -----: |
| Total inventoried Blade files (incl. partials)                 | **42** |
| Broker                                                         |     19 |
| OwnFleet                                                       |     16 |
| Partload                                                       |      7 |
| Distinct applicable print/PDF formats (deduped)                | **15** |
| Shared partials / supporting / obsolete / cross-app duplicates | **27** |
| Nexus browser + PDF captures (`CAPTURE_SUMMARY.json`)          | **15 / 15 OK** |
| Legacy side-by-side PDF pairs (same seeded transaction)        | **0 / 15** (blocked — see below) |

### Distinct applicable formats (15)

Status key:

- **Nexus verified** — preview PNG + PDF on disk; `ok: true` in `CAPTURE_SUMMARY.json`.
- **Legacy side-by-side** — pending until matching Legacy PDFs exist for the same demo transactions (not login-only).

| #   | Format                       | Legacy primary                      | Nexus surface                            | Nexus evidence (preview \| PDF)                                                                 | Legacy side-by-side | Status                                      |
| --- | ---------------------------- | ----------------------------------- | ---------------------------------------- | ----------------------------------------------------------------------------------------------- | ------------------- | ------------------------------------------- |
| 1   | Bilty / LR classic           | `lr_copy.blade.php`                 | `branch/lorry-receipts/print` `standard` | `broker/01-bilty-standard-nexus-preview.png` \| `broker/01-bilty-standard-nexus.pdf`          | Not captured        | Nexus verified — Legacy PDF pending         |
| 2   | Bilty / LR Modern A          | `lr-copy-modern-a.blade.php`        | `legacy_modern_a`                        | `broker/02-bilty-modern-a-nexus-preview.png` \| `broker/02-bilty-modern-a-nexus.pdf`            | Not captured        | Nexus verified — Legacy PDF pending         |
| 3   | Bilty / LR Modern C          | `lr-copy-modern-c.blade.php`        | `legacy_modern_c`                        | `broker/03-bilty-modern-c-nexus-preview.png` \| `broker/03-bilty-modern-c-nexus.pdf`            | Not captured        | Nexus verified — Legacy PDF pending         |
| 4   | Freight challan classic      | `voucher-receipt.blade.php`         | `broker/vouchers/print`                  | `broker/04-voucher-nexus-preview.png` \| `broker/04-voucher-nexus.pdf`                          | Not captured        | Nexus verified — Legacy PDF pending         |
| 5   | Freight challan Form B       | `freight-challan-form-b.blade.php`  | `broker/lorry-hires/print` `detailed`    | `broker/05-lorry-hire-detailed-nexus-preview.png` \| `broker/05-lorry-hire-detailed-nexus.pdf`  | Not captured        | Nexus verified — Legacy PDF pending         |
| 6   | Customer invoice PDF default | `party-bill-pdf.blade.php`          | broker/trip invoice prints               | `broker/06-invoice-standard-nexus-preview.png` \| `broker/06-invoice-standard-nexus.pdf`        | Not captured        | Nexus verified — Legacy PDF pending         |
| 7   | Customer invoice PDF modern  | `party-bill-pdf-modern.blade.php`   | same pages                               | `broker/07-invoice-modern-nexus-preview.png` \| `broker/07-invoice-modern-nexus.pdf`            | Not captured        | Nexus verified — Legacy PDF pending         |
| 8   | Customer invoice PDF compact | `party-bill-pdf-compact.blade.php`  | same pages                               | `broker/08-invoice-compact-nexus-preview.png` \| `broker/08-invoice-compact-nexus.pdf`          | Not captured        | Nexus verified — Legacy PDF pending         |
| 9   | Memo / hire memo PDF         | `memo-copy-pdf.blade.php`           | `broker/deliveries/memo-print`           | `broker/09-memo-nexus-preview.png` \| `broker/09-memo-nexus.pdf`                                | Not captured        | Nexus verified — Legacy PDF pending         |
| 10  | Partload bilty               | `prints/bilty.blade.php`            | `partload/bilties/print`                 | `partload/10-partload-bilty-nexus-preview.png` \| `partload/10-partload-bilty-nexus.pdf`        | Not captured        | Nexus verified — Legacy PDF pending         |
| 11  | Partload challan             | `prints/challan.blade.php`          | `partload/challans/print`                | `partload/11-partload-challan-nexus-preview.png` \| `partload/11-partload-challan-nexus.pdf`    | Not captured        | Nexus verified — Legacy PDF pending         |
| 12  | Partload main challan        | `prints/main_challan.blade.php`     | `partload/main-challans/print`           | `partload/12-partload-main-challan-nexus-preview.png` \| `partload/12-partload-main-challan-nexus.pdf` | Not captured   | Nexus verified — Legacy PDF pending         |
| 13  | Partload delivery receipt    | `prints/delivery_receipt.blade.php` | `partload/delivery-receipts/print`       | `partload/13-partload-delivery-receipt-nexus-preview.png` \| `partload/13-partload-delivery-receipt-nexus.pdf` | Not captured | Nexus verified — Legacy PDF pending |
| 14  | Partload customer invoice    | `prints/invoice.blade.php`          | `branch/partload/invoices/print`         | `partload/14-partload-invoice-nexus-preview.png` \| `partload/14-partload-invoice-nexus.pdf`    | Not captured        | Nexus verified — Legacy PDF pending         |
| 15  | Partload loading report      | `prints/loading_report.blade.php`   | `partload/loading-reports/print`         | `partload/15-partload-loading-report-nexus-preview.png` \| `partload/15-partload-loading-report-nexus.pdf` | Not captured | Nexus verified — Legacy PDF pending |

All Nexus paths are relative to `docs/implementation/evidence/print-parity/`. Authoritative manifest: `CAPTURE_MANIFEST.md`.

### Excluded / non-selectable (representative)

| Classification           | Examples                                                       | Reason                                                       |
| ------------------------ | -------------------------------------------------------------- | ------------------------------------------------------------ |
| `shared_partial`         | `lr-copy-bilty-block`, `bilty-copy`, logo/signature slots      | Included fragments                                           |
| `obsolete` (export-only) | `dispatch.blade.php`, `party-ledger*`, `party-pending-invoice` | Excel/HTML operational exports — not product print templates |
| `duplicate_of`           | OwnFleet copies of broker memo-pdf / logo / header strip       | Cross-app identical                                          |

## OwnFleet-specific Nexus documents (not in the 15 Blade formats above)

| Document          | Nexus                                  | Status                                                                                                        |
| ----------------- | -------------------------------------- | ------------------------------------------------------------------------------------------------------------- |
| Driver settlement | `branch/trips/driver-settlement-print` | Improved layout + PrintDocumentShell; Legacy blade was voucher/party-bill adjacent — **Nexus PDF evidence pending** (not in 15-format capture set) |

## Verification evidence

Evidence root:

`docs/implementation/evidence/print-parity/`

| Evidence type | Location / notes |
| ------------- | ---------------- |
| Nexus capture summary | `CAPTURE_SUMMARY.json` — **15 / 15** entries with `"ok": true` |
| Nexus path manifest | `CAPTURE_MANIFEST.md` — timestamps 2026-12-03 UTC |
| Legacy app reachability (disposable Docker) | Login screenshots only: `broker/00-legacy-broker-login.png` (:8001), `ownfleet/00-legacy-ownfleet-login.png` (:8002), `partload/00-legacy-partload-login.png` (:8003) |
| Legacy print PDFs for seeded demo transactions | **Not captured** — side-by-side comparison **incomplete / blocked** until Legacy stacks expose the same document numbers and print routes against shared demo data |

**Rule:** No format is marked **full parity VERIFIED** without Legacy + Nexus PDFs for the **same** business document. Nexus-only certification is recorded as **Nexus verified** above.

### Legacy side-by-side blockers (honest)

1. Full seeded print transactions are not yet exercised end-to-end on all three Legacy disposable instances with exports stored beside Nexus PDFs.
2. Font/rendering stack differences (Legacy DejaVu vs browser PDF) remain a known pixel-parity risk — visual diff not claimed.
3. OwnFleet driver settlement is outside the 15-format inventory row set.

## Related

- `PRINT_TEMPLATE_INTEGRATION_REGISTER.md`
- `FINAL_PRODUCTION_COMPLETION_REGISTER.md`