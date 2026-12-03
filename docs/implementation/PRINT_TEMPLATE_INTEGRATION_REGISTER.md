# Print template integration register

**Verified baseline:** local HEAD `d1f3d5a5` (assignment) + prior `fix(ci-181)` / `feat(printing): complete document variants…`  
**Browser/PDF evidence (Nexus):** `docs/implementation/evidence/print-parity/` — see `CAPTURE_MANIFEST.md` (15 / 15 OK in `CAPTURE_SUMMARY.json`)

| Document type                                | Resolver wired | Browser print | Branch override | Notes                                              |
| -------------------------------------------- | -------------- | ------------- | --------------- | -------------------------------------------------- |
| Bilty (branch LR)                            | Yes            | Yes           | Yes             | `layout_variant` on LR print shell; evidence `01-bilty-standard` |
| Partload bilty                               | Yes            | Yes           | Yes             | Shares LR print component; evidence `10-partload-bilty` |
| Lorry hire                                   | Yes            | Yes           | Yes             | evidence `05-lorry-hire-detailed`                  |
| Memo/POD                                     | Yes            | Yes           | Yes             | Memo print uses dedicated fallback page; evidence `09-memo` |
| Voucher payment                              | Yes            | Yes           | Yes             | evidence `04-voucher`                              |
| Customer invoice (broker)                    | Yes            | Yes           | Yes             | Standard variant evidence `06-invoice-standard`    |
| Customer invoice (broker) — modern           | Yes            | Yes           | Yes             | Variant key wired; evidence `07-invoice-modern`    |
| Customer invoice (broker) — compact          | Yes            | Yes           | Yes             | Variant key wired; evidence `08-invoice-compact`   |
| Customer invoice (partload)                  | Yes            | Yes           | Yes             | System default key `partload` on partload endpoint; evidence `14-partload-invoice` |
| Trip invoice                                 | Yes            | Yes           | Yes             | Covered by broker invoice capture set (standard/modern/compact) |
| Challan / main challan / DR / loading report | Yes            | Yes           | Yes             | evidence `11`–`13`, `15`                           |
| Accounting voucher                           | Yes            | Partial       | Yes             | `printTemplate` on voucher show — **not** in 15-format parity set |
| Payment receipt / driver settlement PDFs     | Partial        | Pending       | —               | No dedicated print endpoints yet                   |

Resolution hierarchy: branch override → company default → system default (`PrintTemplateResolver`).

## Preview and company / workspace context

| Check | Status | Evidence |
| ----- | ------ | -------- |
| Print preview renders in browser (demo workspace) | **Verified (Nexus)** | Each manifest row includes `*-nexus-preview.png` |
| Modern / compact invoice templates selectable and render | **Verified (Nexus)** | `07-invoice-modern`, `08-invoice-compact` captures |
| Owner Panel sessionless company selection for print configuration | **Implemented — browser evidence pending** | Phase 9 plan item; not part of `print-parity` capture pass |
| Legacy preview / company parity | **Not verified** | Legacy login only (`00-legacy-*-login.png`); no matching Legacy PDFs |

Captures were taken against the local demo workspace seeded for broker/partload print routes; they establish Nexus template resolution and preview/PDF generation, not Owner multi-company picker certification.

## Subscription-aware owner configuration

| Surface                       | Status                                                                |
| ----------------------------- | --------------------------------------------------------------------- |
| Document visibility by module | **Implemented** — `config/print_template_entitlements.php`            |
| Template variant filtering    | **Implemented** — e.g. partload/legacy bilty variants                 |
| Owner save guard              | **Implemented** — `PrintTemplateConfigurationService::save()`         |
| Runtime resolution fallback   | **Implemented** — `PrintTemplateResolver` drops ineligible saved keys |
| Regression                    | `tests/Feature/Print/PrintTemplateSubscriptionEntitlementTest.php`    |