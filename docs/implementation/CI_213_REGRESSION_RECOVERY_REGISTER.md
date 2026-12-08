# CI #213 Regression Recovery Register

**Status:** In progress  
**Baseline remote HEAD:** `f4f3dda706eedc593fa6b60a9ef02cce504e5824`  
**GitHub Actions:** https://github.com/taldartech/truckbill_nexus/actions/runs/47959060353  
**Started:** 8 December 2026

## Verified remote results (run 47959060353)

| Stage | Result |
| --- | --- |
| PostgreSQL Unit / Non-DB / Parallel / Concurrency | Passed (prior CI #212 corrections preserved) |
| MySQL | Passed |
| Fresh seed + idempotency | Passed |
| Phase 10 Playwright | Passed |
| Login Playwright | Passed |
| Direct Payment Playwright | **Failed** — Broker portal scenario timeout |
| Support Ticket Playwright | Not reached (blocked by Direct Payment step) |

## Root cause — Direct Payment browser timeout

**Failing test:** `tests/e2e/subscription-activation-broker-portal.spec.ts:423`  
**Helper:** `tests/e2e/fixtures/direct-payment.ts:56`  
**Error:** `TimeoutError: locator.click` waiting for `button` matching `/Broker/i`

**Actual UI:** Direct Payment create renders non-interactive module headings with plan **checkboxes** inside `<label>` cards (`resources/js/pages/admin/direct-payments/create.tsx`). Owner purchase uses plan buttons; the helper incorrectly assumed the same pattern.

**Classification:** Obsolete locator / UI–helper mismatch (not missing catalogue, auth, or company context — page heading and create URL already loaded).

## Corrections

| ID | Correction | Status |
| --- | --- | --- |
| CI213-01 | Rewrite Direct Payment helper to select plan/add-on checkboxes with hard assertions | In progress |
| CI213-02 | Add `data-testid` / `data-module` markers on Direct Payment create | In progress |
| CI213-03 | Pass explicit `planLabel: Broker Micro` from Broker portal scenario | In progress |
| CI213-04 | Release-oriented Playwright preflight script (Direct Payment + Support) | Pending |
| CI213-05 | Re-run Direct Payment + Support e2e on disposable PostgreSQL | Pending |

## Open PR inventory (refreshed)

| PR | Title | Author | Branch |
| --- | --- | --- | --- |
| #1 | chore(deps): bump actions/cache from 4 to 6 | dependabot | `dependabot/github_actions/github-actions-6d1c06d137` |
| #3 | remove status from good hire info | charujain123-web | `good_hire_info_status_remove` |
| #4 | Lable alignment | charujain123-web | `lable_alignment` |
| #5 | feat(broker): pump vendor party selector for Paid to Pump | TTC-Rohit | `voucher_pump_dropdown` |

## Standing constraints

- Absolute no-push.
- Do not start Phase 11.
- Preserve CI #212 corrections.
- FakePaymentGateway / Test-Live simulate routes remain removed.
