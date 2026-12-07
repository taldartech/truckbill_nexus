# Support Ticket + Razorpay Credential-Driven Certification Report

**Date:** 8 December 2026  
**Initial HEAD:** `e4bd2541`  
**Assignment:** Razorpay credential-driven simplification + complete platform Support Ticket system  

## Razorpay

- Removed application Test/Live / `rzp_*` prefix / PO-P3-PAY-PROD runtime credential gates.
- Single gateway: enablement + complete credentials (Administration DB preferred; env fallback).
- Admin UI: `/admin/payment-gateway/razorpay` (secrets masked; never in Inertia/audit).
- Credential fingerprint protects pending orders after rotation.
- Direct Payment unchanged and independent.
- Focused Pest: `ProductionPaymentProvidersTest`, `ProductionPaymentSafetyTest`, `RazorpayCredentialDrivenConfigTest` — **passed** (PG `:5433`).

Genuine remaining external dependency: merchant onboarding / live settlement evidence (not claimed here).

## Support Tickets

- Platform module `App\Domains\Support` with `TB-SUP-######` numbering.
- Owner `/management/support/tickets*`, Branch `/support/tickets*`, Admin `/admin/support/*`.
- Internal notes isolated; CRM lead workspace shows open/waiting counts + create-on-behalf (`customer_company`).
- Expired subscription retains `platform.support` capability.
- Feature tests: `PlatformSupportTicketTest` — **7/7 passed** (PG `:5433`).

## Browser

| Journey | Result |
| --- | --- |
| Login smoke (isolated `e2e:ensure-auth-smoke`) | 3 passed, 1 demo skip |
| SUP-01 Owner raise ticket | passed |
| SUP-02 Branch raise ticket | passed |

Command pattern:

```bash
PLAYWRIGHT_USE_SYSTEM_CHROME=1 E2E_DEV_DATABASE=nexus E2E_DB_PORT=5432 \
  npx playwright test tests/e2e/auth/login.smoke.spec.ts tests/e2e/support/support-tickets.spec.ts
```

## Auth smoke isolation

`php artisan e2e:ensure-auth-smoke` upserts dedicated `e2e.superadmin@truckbill.test` / owner / branch personas and writes `storage/app/e2e/auth-smoke.json`. Playwright global setup invokes it and strips disposable Pest DB env (`NEXUS_TEST_DB_PORT`) so serve targets the application database.

## Commits (local, no push)

See final acceptance report for the complete SHA sequence.
