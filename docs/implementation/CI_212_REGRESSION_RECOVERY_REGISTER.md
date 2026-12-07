# CI #212 Regression Recovery Register

**Remote baseline HEAD:** `fc6212cbcd96141e14ee70f7fa05ea08ffaa4ed9`  
**Actions:** https://github.com/taldartech/truckbill_nexus/actions/runs/47909951551  
**Date opened:** 8 December 2026  
**Status:** Local corrective verification complete (awaiting remote Actions after PO push)

**composer ci:preflight:** exit 0 (Pint, Larastan 0, Wayfinder, vp check, tsc/build, unit, no-db, focused certification parallel). Final Git tip recorded in the PO acceptance report (avoid self-referential SHA churn in this file).

## PostgreSQL failures (8) — root cause and correction

| #   | Test                                                     | Symptom                                             | Root cause                                                                                     | Correction                                                                                                                                                              | Commit     |
| --- | -------------------------------------------------------- | --------------------------------------------------- | ---------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------- |
| 1   | `OwnFleetEndToEndParityTest` FTL invoice payment journey | Broker Invoice add-on required                      | Settlement routes/middleware + `assertBrokerEntitled` / payments index gated on Broker Invoice | Source-workflow auth via `FtlInvoiceAccess`; OR capability middleware `broker.invoices+customer_invoices`; OwnFleet-sourced BrokerInvoicePayment rows on payments index | `101778a4` |
| 2   | `DynamicBillingPeriodsAndCapacityTest` capacity          | `This email already exists.`                        | Pre-create User then `provision()` same email                                                  | Provisioning creates user; retrieve from result                                                                                                                         | `993f41c5` |
| 3–4 | `CustomerPermissionCatalogueCoverageTest`                | catalogue / role inventories missing `support.*`    | New Support permissions                                                                        | Reconcile catalogue + default role expectations                                                                                                                         | `6315c245` |
| 5–6 | `DatabaseSeederTest`                                     | Internal roles 3→5; missing `SupportCategorySeeder` | Support Manager/Executive + category seeder                                                    | Exact role slug inventory + seeder list                                                                                                                                 | `40f42e1d` |
| 7   | `TripExpensesWorkspaceTest`                              | old trip-invoice create URL                         | Unified FTL navigation                                                                         | Assert `branch.ftl-invoices.create?customer_id=`                                                                                                                        | `70e743fc` |
| 8   | `CrmSupportTicketTest` dashboard metrics                 | `tickets_open` false                                | Dual CRM vs platform ticket models                                                             | Platform authoritative; CRM façade `crm_compat` + backfill                                                                                                              | `ef8eb2f7` |

## MySQL / Phase 10

Preserve green MySQL stages and Phase 10 Playwright navigation/transactions. Do not disable gates.

## Additional confirmed defects (corrected locally)

| Defect                                                | Correction                                                       | Commit          |
| ----------------------------------------------------- | ---------------------------------------------------------------- | --------------- |
| Razorpay order response currency not validated        | Validate provider currency + unexpected status                   | `7bccbe3e`      |
| Support status transitions race / stale status        | `lockForUpdate` + revalidate in transaction; notify after commit | `28578705`      |
| Internal reply no idempotency; weak activity tracking | Idempotency keys; last_activity / unread / resolution history    | `28578705`      |
| Support reports under-authorized; SLA when disabled   | Reports permission gate; `sla_enabled` honour                    | security commit |
| Focused preflight missed CI #212 files                | Extended `phpunit.certification-focused.xml`                     | `e89e5ffa`      |

## Potential risks investigated

| Risk                                 | Finding                                                        |
| ------------------------------------ | -------------------------------------------------------------- |
| Laravel `                            | ` in capability middleware                                     | `   | `stacks middleware aliases — used`+` OR separator instead |
| FakePaymentGateway restore           | Disproved / not restored — credential-driven Razorpay retained |
| Delete CRM ticket tables immediately | Deferred — legacy retained until PO confirms backfill          |

## Browser / Playwright

- SUP-01…04 exist in `tests/e2e/support/support-tickets.spec.ts`.
- SUP-05…09 and skip remediation in progress.
- Skip inventory: `docs/implementation/PLAYWRIGHT_SKIP_REMEDIATION_REGISTER.md` (83 static sites).

## Commits (local, no push)

See `git log fc6212cb..HEAD --oneline`.

## Remaining before acceptance

- SUP-05…09 browser execution evidence
- Independently fixable Playwright skip remediation
- Full `composer ci:preflight` exit 0
- Disposable PG/MySQL focused suites + concurrency + seeders
- Final documentation certification pack
