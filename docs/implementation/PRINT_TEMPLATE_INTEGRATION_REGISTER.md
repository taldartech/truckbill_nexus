# Print template integration register

**Verified baseline:** local HEAD after `fix(ci-181)` + `feat(printing): complete document variants…`.

| Document type                                | Resolver wired | Browser print | Branch override | Notes                                              |
| -------------------------------------------- | -------------- | ------------- | --------------- | -------------------------------------------------- |
| Bilty (branch LR)                            | Yes            | Yes           | Yes             | `layout_variant` on LR print shell                 |
| Partload bilty                               | Yes            | Yes           | Yes             | Shares LR print component                          |
| Lorry hire                                   | Yes            | Yes           | Yes             |                                                    |
| Memo/POD                                     | Yes            | Yes           | Yes             | Memo print uses dedicated fallback page            |
| Voucher payment                              | Yes            | Yes           | Yes             |                                                    |
| Customer invoice (broker)                    | Yes            | Yes           | Yes             |                                                    |
| Customer invoice (partload)                  | Yes            | Yes           | Yes             | System default key `partload` on partload endpoint |
| Trip invoice                                 | Yes            | Yes           | Yes             |                                                    |
| Challan / main challan / DR / loading report | Yes            | Yes           | Yes             |                                                    |
| Accounting voucher                           | Yes            | Partial       | Yes             | `printTemplate` on voucher show                    |
| Payment receipt / driver settlement PDFs     | Partial        | Pending       | —               | No dedicated print endpoints yet                   |

Resolution hierarchy: branch override → company default → system default (`PrintTemplateResolver`).

## Subscription-aware owner configuration

| Surface                       | Status                                                                |
| ----------------------------- | --------------------------------------------------------------------- |
| Document visibility by module | **Implemented** — `config/print_template_entitlements.php`            |
| Template variant filtering    | **Implemented** — e.g. partload/legacy bilty variants                 |
| Owner save guard              | **Implemented** — `PrintTemplateConfigurationService::save()`         |
| Runtime resolution fallback   | **Implemented** — `PrintTemplateResolver` drops ineligible saved keys |
| Regression                    | `tests/Feature/Print/PrintTemplateSubscriptionEntitlementTest.php`    |
