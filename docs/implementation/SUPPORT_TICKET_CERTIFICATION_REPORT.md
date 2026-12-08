# Support Ticket + Razorpay Credential-Driven Certification Report

**Date:** 8 December 2026  
**Reported prior baseline:** `0a4fac61930f00f099041390ba367e824380c7f1`  
**Assignment:** Razorpay credential-driven simplification + complete platform Support Ticket system

## Razorpay

- Removed application Test/Live / `rzp_*` prefix / PO-P3-PAY-PROD **credential-type** runtime gates.
- Single gateway: Administration enablement + complete credentials (`payment_gateway_configs`, env fallback).
- Admin UI: `/admin/payment-gateway/razorpay` (secrets masked; never in Inertia/audit).
- Credential fingerprint protects pending orders after rotation.
- Direct Payment unchanged and independent of Razorpay enablement.
- Focused Pest PG `:5433` + MySQL `:3307`: `ProductionPaymentProvidersTest`, `ProductionPaymentSafetyTest`, `RazorpayCredentialDrivenConfigTest` — **passed**.
- Certification-focused suite includes Razorpay + production payment safety files — **178/178** with Support included.

Genuine remaining external dependency: merchant onboarding / live settlement evidence (not claimed).

## Support Tickets

- Platform module `App\Domains\Support` with `TB-SUP-######` numbering.
- Owner `/management/support/tickets*`, Branch `/support/tickets*`, Admin `/admin/support/*`.
- Internal notes isolated from customer Inertia/API surfaces; CRM workspace summaries + create-on-behalf (`customer_company`).
- Expired subscription retains `platform.support` capability (Pest covered).
- `PlatformSupportTicketTest` **7/7** on PG `:5433` and MySQL `:3307`.
- `SupportTicketConcurrencyTest` numbering uniqueness — **passed**.

### Attachment + SLA gap closure (this batch)

| Capability                                                                         | Status      | Evidence                                                                                  |
| ---------------------------------------------------------------------------------- | ----------- | ----------------------------------------------------------------------------------------- |
| Attachment upload UI (Owner/Branch create + reply; Internal reply + private notes) | Implemented | React `SupportAttachmentField`; multipart controllers                                     |
| Authorized downloads + private-note isolation                                      | Implemented | Owner/Branch/Admin attachment download routes; Pest deny customer on internal attachments |
| `waiting_for_customer` SLA pause / resume / deadline extension                     | Implemented | `SupportSlaService` + `support_ticket_sla_events`; Pest pause/resume                      |
| SLA breach scheduler (approaching / overdue / escalate)                            | Implemented | `support:check-sla` every 5m `withoutOverlapping`; Pest idempotency + overlap lock        |
| CRM nav consolidation into Support workspace                                       | Implemented | Admin nav removes CRM Support Tickets duplicate; `crm_compat` routes retained             |

Focused Pest: `tests/Feature/Support/SupportAttachmentAndSlaAdvancedTest.php` (added to `phpunit.certification-focused.xml`).

## Browser

| Journey                                        | Result                                      |
| ---------------------------------------------- | ------------------------------------------- |
| SUP-01 Owner raise ticket                      | passed                                      |
| SUP-02 Branch raise ticket                     | passed                                      |
| SUP-03 Internal assign / note / reply / status | passed                                      |
| SUP-04 Customer cannot see internal notes      | passed                                      |
| SUP-05 Expired subscription support flow       | passed                                      |
| SUP-06 CRM integration / metrics reconcile     | passed                                      |
| SUP-07 Resolve → reopen → close lifecycle      | passed                                      |
| SUP-08 Cross-tenant + internal note isolation  | passed                                      |
| SUP-09 Configurable SLA enable/first-response  | passed                                      |
| SUP-10 Owner attachment upload on create       | added (run with `npm run test:e2e:support`) |

**Chromium full support spec:** prior baseline 9 passed; SUP-10 extends attachment coverage without flaky sleeps.

Evidence: `storage/app/e2e/support-tickets/` (`sup-01-*.png` … `sup-10-*.png` when e2e run).

`e2e:ensure-auth-smoke` now also provisions expired-subscription and tenant-B personas. `forceFreshLogin` clears cookies before persona switches.

## CI #212 recovery additions

- CRM → platform Support consolidation + legacy backfill (`ef8eb2f7`).
- Lifecycle concurrency / idempotency / resolution history (`28578705`).
- Security + SLA enablement gates (`1255caff`).
- Focused certification expanded for CI #212 cross-domain files (`e89e5ffa`).

## Preflight

```bash
NEXUS_TEST_DB_PORT=5433 composer ci:preflight
```

**Exit 0** — Pint, Larastan 0 errors, Wayfinder, `npm run check`, TypeScript, production build, unit/non-DB, certification-focused parallel suite, and targeted preflight Pest slices.

## CI wiring

- `npm run test:e2e:support` added; `tests.yml` runs Support journeys after Direct Payment.
- `phpunit.certification-focused.xml` includes Support + Razorpay regression files (including attachment/SLA advanced tests).

## Auth smoke isolation

`php artisan e2e:ensure-auth-smoke` upserts `e2e.superadmin@truckbill.test` / owner / branch personas → `storage/app/e2e/auth-smoke.json`. Playwright global setup strips disposable Pest DB env (`NEXUS_TEST_DB_PORT`).

## Remaining Support gaps

- Optional CRM ticket UI redirect to `/admin/support/tickets/{id}` after PO design approval.
- Legacy `crm_support_tickets` table retained until PO verifies backfill in shared environments.
- Phase 11 not started.

## Commits (local, no push)

See final acceptance report for the complete SHA sequence and final HEAD.
