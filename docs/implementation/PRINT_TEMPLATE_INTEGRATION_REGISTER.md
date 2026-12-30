# Print Template Integration Register

**Verified update:** 2026-12-28 — customer invoice headers print phone and email independently: invoice-print contacts override branch then company contacts. Terms & Conditions print without those contact lines. Client Reference Number remains under each Bilty number when present. Commit: `f2faa592`.

**Verified update:** 2026-12-28 — customer invoices print optional invoice-print phone and email under Terms & Conditions, and show a snapshotted Client Reference Number under each Bilty number when present. Commit: `7443cbd7`.

**Verified update:** 2026-12-24 — customer invoices print optional company Terms & Conditions below totals. Issued invoices use the snapshot captured at issue time. Subscription invoices use Platform Billing Profile terms. Commit: `87d1f4c1`.

**Verified update:** 2026-12-24 — subscription invoice PDF download and email attachments use the approved HTML layout rendered by Headless Chrome. Chrome failure returns HTTP 503 and does not fall back to the Unified PDF layout.

**Verified update:** 2026-12-24 — print and PDF weights use dynamic KG/MT formatting (`a4b76066`). Values below 1 MT print in KG; 1 MT and above print in MT. Storage units, freight, and interactive screens are unchanged.

**Verified update:** 2026-12-04  
**Browser/PDF evidence (Nexus + Legacy):** `docs/implementation/evidence/print-parity/` — `CAPTURE_SUMMARY.json` (**22 / 22 OK**), `CAPTURE_MANIFEST.md`, plus **17 / 17** Legacy PDF & PNG baselines via `tests/e2e/certification/legacy-print-access.spec.ts`.

| Document type                                       | Resolver wired | Browser print | Branch override | Notes                                                                                                                                                                     |
| --------------------------------------------------- | -------------- | ------------- | --------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Bilty (branch LR — Broker & OwnFleet)               | Yes            | Yes           | Yes             | `standard`, `compact`, `legacy_modern_a`, `legacy_modern_c`; evidence `01`–`03`, `16`, `22` (`branch_override`)                                                           |
| Partload bilty                                      | Yes            | Yes           | Yes             | Preserves `partload/bilties/print` wrapper + `legacy_partload`; evidence `10-partload-bilty`                                                                              |
| Lorry hire                                          | Yes            | Yes           | Yes             | `standard`, `detailed` (Form B `CHALLAN`); evidence `05-lorry-hire-detailed`                                                                                              |
| Memo / POD                                          | Yes            | Yes           | Yes             | `broker_classic` + `standard` + `pod`; Memo Copy report PDF redirects to `/print/memo_pod/{id}/pdf` so company Print Configuration selects the layout; evidence `09-memo` |
| Voucher payment                                     | Yes            | Yes           | Yes             | `standard` + `with_memo`; evidence `04-voucher`                                                                                                                           |
| Customer invoice (broker) — standard/modern/compact | Yes            | Yes           | Yes             | `standard`, `legacy_modern`, `legacy_compact`; evidence `06`–`08`                                                                                                         |
| Customer invoice (partload)                         | Yes            | Yes           | Yes             | Preserves `branch/partload/invoices/print`; CGST/SGST/IGST + Terms + Bank; evidence `14-partload-invoice`                                                                 |
| Trip invoice (OwnFleet)                             | Yes            | Yes           | Yes             | `standard` + `gst` prominence; no `Print sample` on finalized invoices; evidence `17-ownfleet-invoice`                                                                    |
| Payment receipt (Broker / OwnFleet / Partload)      | Yes            | Yes           | Yes             | Dedicated routes on all 3 modules (`standard`, `compact`, `delivery`); evidence `19-payment-receipt`                                                                      |
| Challan / main challan / DR / loading report        | Yes            | Yes           | Yes             | `summary`, `manifest`, `signature` + Gate Pass, `truck` POST print; evidence `11`–`13`, `15`                                                                              |
| Driver settlement (OwnFleet)                        | Yes            | Yes           | Company-wide    | `standard` + `detailed` + Indian amount-in-words; evidence `18-ownfleet-driver-settlement`                                                                                |
| Accounting voucher                                  | Yes            | Yes           | Yes             | `standard` (`print`) + `compact` (`print_compact`); `@media print` hides nav chrome; evidence `20`                                                                        |
| Subscription tax invoice                            | N/A (HTML/PDF) | Yes           | Platform GST    | Fixed `OwnerSubscriptionController` parameter binding; evidence `21-subscription-invoice`                                                                                 |

Resolution hierarchy: **branch override → company default → system default** (`PrintTemplateResolver`), with subscription entitlement checks before rendering and saving.

## Consistency Across Print Preview, Browser Print, PDF, Email & WhatsApp

| Channel / Action              | Implementation & Verification                                                                                                                                                                                  | Evidence / Tests                                                                  |
| ----------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------- |
| Print Preview & Browser Print | Standalone Inertia print shell + `PrintToolbar` (`Print` button + template badge) + `@media print` rules                                                                                                       | `tests/e2e/certification/print-parity-nexus-capture.spec.ts` (22 / 22)            |
| Dynamic weight display        | Print/PDF weights below 1 MT show KG; 1 MT and above show MT. Totals use original numeric values before formatting.                                                                                            | `PrintWeightFormattingTest.php`; `DisplayNumberFormatterTest.php`                 |
| Invoice Terms & Conditions    | Optional company terms print below invoice totals when enabled and non-empty. Issued invoices keep the snapshot.                                                                                               | `InvoicePrintTermsTest.php`                                                       |
| Invoice print phone and email | Header phone and email resolve independently: invoice-print contacts, then branch, then company. Empty values are hidden. Terms print without contact lines. Issued invoices keep snapshotted custom contacts. | `InvoicePrintTermsTest.php`                                                       |
| Invoice Bilty reference       | Client Reference Number prints under the matching Bilty number when present. Issued invoices keep the line snapshot.                                                                                           | `BiltyClientReferenceNumberTest.php`                                              |
| PDF Download                  | Chromium A4 PDF export (`printBackground: true`) + deterministic server `%PDF-1.4` attachment generator                                                                                                        | `docs/implementation/evidence/print-parity/*/*.pdf`                               |
| Email Attachment              | `DocumentPrintAttachmentService` resolves active branch/company template; `OperationalCommunicationMail` attaches `%PDF-1.4`                                                                                   | `tests/Feature/Print/DocumentPrintFormatsAndAttachmentsTest.php` (`Mail::fake()`) |
| WhatsApp Attachment (Sandbox) | `SandboxWhatsAppCommunicationProvider` resolves PDF attachment metadata deterministically without live sends                                                                                                   | `tests/Feature/Print/DocumentPrintFormatsAndAttachmentsTest.php`                  |
| Finalized Invoice Safeguards  | Zero `SAMPLE`, `NON-PRODUCTION`, or `not a legally operative tax invoice` on finalized issued invoices                                                                                                         | `CustomerTaxInvoicePresentationTest.php` + E2E DOM assertion                      |

## Subscription-aware Owner Configuration

| Surface                       | Status                                                                                                                                  |
| ----------------------------- | --------------------------------------------------------------------------------------------------------------------------------------- |
| Document visibility by module | **Verified** — `config/print_template_entitlements.php`                                                                                 |
| Template variant filtering    | **Verified** — ineligible variants hidden and blocked on save                                                                           |
| Owner save & reset guards     | **Verified** — `PrintTemplateConfigurationService::save()` & `reset()`                                                                  |
| Runtime resolution fallback   | **Verified** — `PrintTemplateResolver` drops ineligible keys safely                                                                     |
| Regressions                   | `PrintTemplateSubscriptionEntitlementTest.php`, `OwnerPrintTemplateConfigurationTest.php`, `DocumentPrintFormatsAndAttachmentsTest.php` |
