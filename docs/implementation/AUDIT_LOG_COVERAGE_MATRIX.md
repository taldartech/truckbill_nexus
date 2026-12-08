# Audit Log Coverage Matrix

**Honest inventory** — this does **not** claim 100% of every file writes audit rows.

| Domain / surface                               | Subject types commonly written                                                                                | Module (catalog)                     | Owner visible when company-scoped | Notes                                                 |
| ---------------------------------------------- | ------------------------------------------------------------------------------------------------------------- | ------------------------------------ | --------------------------------- | ----------------------------------------------------- |
| Broker LR / Bilty                              | `lorry_receipt`, `LorryReceipt`, `partload_bilty`                                                             | broker / partload                    | Yes                               | Deep-link on LR show                                  |
| Lorry Hire                                     | `lorry_hire`, `LorryHire`, `freight_booking`                                                                  | broker                               | Yes                               |                                                       |
| Transporter voucher                            | `transporter_voucher`, `TransporterVoucher`                                                                   | broker                               | Yes                               | Deep-link on voucher show                             |
| Broker invoice                                 | `broker_invoice`, `BrokerInvoice`                                                                             | broker                               | Yes                               |                                                       |
| Enquiry                                        | `enquiry`                                                                                                     | broker                               | Yes                               |                                                       |
| Party master                                   | `Party`                                                                                                       | masters                              | Yes                               | Deep-link on party show                               |
| Vehicle / fleet assets                         | `Vehicle`, `Tyre`, `Battery`, stock/inventory classes                                                         | masters / fleet                      | Yes when company-scoped           | Coverage depends on service call sites                |
| Partload challan / inward / delivery / invoice | string subject types                                                                                          | partload                             | Yes                               |                                                       |
| Subscription / payments                        | `payment_intent`, `subscription_invoice`, `company_subscription`, `direct_payment_receipt`, catalogue classes | subscription / platform              | Mixed                             | Platform rows more relevant to Internal               |
| RBAC roles                                     | `Role`                                                                                                        | platform                             | Internal                          |                                                       |
| Support tickets                                | support services                                                                                              | support                              | Mixed                             |                                                       |
| Audit harness                                  | `AuditHarnessRecord`                                                                                          | harness                              | Test/local only                   | Not a product module                                  |
| Unmapped subjects                              | any other `subject_type`                                                                                      | guessed `general` / heuristic module | Yes if company owned              | Catalog falls back without inventing business meaning |

## Explicit non-claims

- Not every mutation in the codebase is audited; coverage follows existing `AuditWriter` call sites.
- Historical rows written before enrichment migration keep nullable module/submodule/record_number empty until new writes occur.
- Accounting posting architecture (ADR-010) remains Pending — no claim of ledger-posting audit completeness.
- Browser journeys AUD-01…AUD-10 are **pending** parent certification (see certification report).
