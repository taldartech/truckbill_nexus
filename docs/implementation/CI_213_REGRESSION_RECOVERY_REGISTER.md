# CI #213 Regression Recovery Register

**Status:** Complete (local) — remote GitHub Actions success pending publication  
**Baseline remote HEAD:** `f4f3dda706eedc593fa6b60a9ef02cce504e5824`  
**GitHub Actions:** https://github.com/taldartech/truckbill_nexus/actions/runs/47959060353  
**Completed:** 8 December 2026

## Verified remote results (run 47959060353)

| Stage                                             | Result                                      |
| ------------------------------------------------- | ------------------------------------------- |
| PostgreSQL Unit / Non-DB / Parallel / Concurrency | Passed (CI #212 corrections preserved)      |
| MySQL                                             | Passed                                      |
| Fresh seed + idempotency                          | Passed                                      |
| Phase 10 Playwright                               | Passed                                      |
| Login Playwright                                  | Passed                                      |
| Direct Payment Playwright                         | **Failed** — Broker portal scenario timeout |
| Support Ticket Playwright                         | Not reached                                 |

## Root cause — Direct Payment browser timeout

**Failing test:** `tests/e2e/subscription-activation-broker-portal.spec.ts` (owner purchases broker…)  
**Helper:** `tests/e2e/fixtures/direct-payment.ts`  
**Error:** `TimeoutError: locator.click` waiting for `button` matching `/Broker/i`

**Actual UI:** Direct Payment create renders non-interactive module headings with plan **checkboxes** inside `<label>` cards. Owner purchase uses plan buttons; the helper incorrectly assumed the same pattern.

**Classification:** Obsolete locator / UI–helper mismatch (not missing catalogue, auth, or company context).

## Corrections

| ID       | Correction                                                                                | Status |
| -------- | ----------------------------------------------------------------------------------------- | ------ |
| CI213-01 | Rewrite Direct Payment helper for plan/add-on checkboxes + hard assertions                | Done   |
| CI213-02 | Add `data-testid` / `data-module` markers + confirm dialog test id                        | Done   |
| CI213-03 | Explicit `planLabel: Broker Micro`; Partload seed includes `challan_main_challan`         | Done   |
| CI213-04 | Accounting nav assertions honour Broker Micro (no hire without add-on)                    | Done   |
| CI213-05 | Release Playwright preflight scripts (`test:e2e:release[:local]`, `ci:preflight:release`) | Done   |
| CI213-06 | Playwright webServer port follows `PLAYWRIGHT_BASE_URL`; never reuse for `nexus_test`     | Done   |
| CI213-07 | SLA resume casts fractional Carbon seconds to integer (`sla_waiting_seconds`)             | Done   |

## Local browser certification evidence

| Suite                                      | Result        |
| ------------------------------------------ | ------------- |
| Direct Payment (`test:e2e:direct-payment`) | **5 passed**  |
| Support Tickets SUP-01…SUP-10              | **10 passed** |

Disposable PostgreSQL `nexus_test` on port **5433**, dedicated Playwright webServer on **8010**, system Chrome.

## Open PR integration (local main)

| PR                          | Verdict                                                           | Merge / corrective                          |
| --------------------------- | ----------------------------------------------------------------- | ------------------------------------------- |
| #1 actions/cache v6         | Approved and Integrated                                           | `0977ae49`                                  |
| #3 Goods Hire status        | Approved and Integrated                                           | `cba3e34e`                                  |
| #4 OwnFleet label alignment | Approved and Integrated                                           | `d80b5da4`                                  |
| #5 Pump Vendor Paid to Pump | Changes Requested — removed from local main (developer ownership) | PR branch `voucher_pump_dropdown` unchanged |

Reports: `docs/PRs/`.

## Standing constraints

- Absolute no-push.
- Phase 11 not started.
- FakePaymentGateway / Test-Live simulate routes remain removed.
- Remote CI green only after Product Owner publishes this tip.
