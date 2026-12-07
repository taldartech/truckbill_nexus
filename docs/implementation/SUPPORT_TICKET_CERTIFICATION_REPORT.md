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

## Browser

| Journey                                        | Result                |
| ---------------------------------------------- | --------------------- |
| Login smoke (`e2e:ensure-auth-smoke`)          | 3 passed, 1 demo skip |
| SUP-01 Owner raise ticket                      | passed                |
| SUP-02 Branch raise ticket                     | passed                |
| SUP-03 Internal assign / note / reply / status | passed                |
| SUP-04 Customer cannot see internal notes      | passed                |

Evidence: `storage/app/e2e/support-tickets/` (`sup-01-*.png` … `sup-04-*.png`).

`forceFreshLogin` clears cookies before persona switches.

## Preflight

```bash
NEXUS_TEST_DB_PORT=5433 composer ci:preflight
```

**Exit 0** — Pint, Larastan 0 errors, Wayfinder, `npm run check`, TypeScript, production build, unit/non-DB, certification-focused parallel suite, and targeted preflight Pest slices.

## CI wiring

- `npm run test:e2e:support` added; `tests.yml` runs Support journeys after Direct Payment.
- `phpunit.certification-focused.xml` includes Support + Razorpay regression files.

## Auth smoke isolation

`php artisan e2e:ensure-auth-smoke` upserts `e2e.superadmin@truckbill.test` / owner / branch personas → `storage/app/e2e/auth-smoke.json`. Playwright global setup strips disposable Pest DB env (`NEXUS_TEST_DB_PORT`).

## Commits (local, no push)

See final acceptance report for the complete SHA sequence and final HEAD.
