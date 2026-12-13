# CI Remediation Register

Outstanding and resolved CI / quality-gate items under the revised 10 December 2026 policy.

## Integration-branch preflight (unified invoice)

**`NEXUS_TEST_DB_PORT=5433 composer ci:preflight`:** exit **0** on `feature/unified-invoice-architecture` after PR #6/#8 completion (Pint, Phpstan, build, no-db, certification-focused suites).

## Resolved during PR #6 / #8 reviewer-led integration

| Origin | Item                                                                                  | Correction                                                | Commit                  | Status       |
| ------ | ------------------------------------------------------------------------------------- | --------------------------------------------------------- | ----------------------- | ------------ |
| 5      | `VoucherPaymentHttpTest` hire_ids / role_user / PLATFORM_CREATE                       | `hire_ids` array; RolePermission deactivate + Cache flush | `025891fe`              | **Resolved** |
| 5      | Pint / ordered imports on voucher test                                                | Pint `--dirty`                                            | `025891fe` / `cc0c8c06` | **Resolved** |
| 8      | Duplicate `use` imports after FTL test migration                                      | Deduped imports                                           | `2d2c9f36`, `6d42e18d`  | **Resolved** |
| 8      | `branch.trip-invoices.index` / `branch.partload.invoices.index` in capability catalog | Map `branch.ftl-invoices.create` → `customer_invoices`    | `5f88800f`              | **Resolved** |
| 8      | Phpstan unread facade properties                                                      | Removed unused ctor deps                                  | `cc0c8c06`              | **Resolved** |
| 9      | `vp check` class order on linked-bilty / lr-form                                      | Formatter applied                                         | `cc0c8c06`              | **Resolved** |

## Resolved during PR #10 + UX continuation (local)

| Origin | Item                                                        | Correction                                                    | Status       |
| ------ | ----------------------------------------------------------- | ------------------------------------------------------------- | ------------ |
| Main   | `LegacyOwnFleetInvoicingParityTest` soft-delete not latest  | Stabilize invoice `created_at` between creates                | **Resolved** |
| Main   | `OwnerBranchNavigationShellTest` / `TechnicalUiShellTest`   | Assert `use-app-navigation` + `branch-nav` / `admin-nav`      | **Resolved** |
| Main   | Playwright Partload missing from FTL eligible list          | PR #10 To-Be-Billed eligibility (workflows already set `tbb`) | **Resolved** |
| Main   | Playwright `Add from station`                               | `aria-label={`Add ${label}`}` on combobox Quick Add           | **Resolved** |
| PR #10 | `FinancialIntegrityAuditRegressionTest` To Pay + FTL create | Scenario uses To-Be-Billed                                    | **Resolved** |

## Main-branch baseline (may still appear independently)

| Test                                                                    | Observed failure                            | Notes                                                               |
| ----------------------------------------------------------------------- | ------------------------------------------- | ------------------------------------------------------------------- |
| `Phase3MastersUiTest` — station create owner-only                       | `canManageOwnerStations` expectation        | Pre-existing baseline                                               |
| `ComprehensiveSecurityAuditRegressionTest` — Partload freight redaction | Missing `mainChallan.net_settlement_amount` | Pre-existing baseline                                               |
| `LegacyOwnFleetMastersAndDriversParityTest` — vehicle master            | Expected `MasterDomainException`            | Pre-existing baseline                                               |
| Playwright Partload (`tests/e2e/partload`)                              | Visibility / inputValue timeouts on main    | Outstanding after PR #14 integration; not caused by setup-node bump |

## 13 December 2026 — open PR CI notes

| Origin  | Item                                         | Classification           | Action                                             |
| ------- | -------------------------------------------- | ------------------------ | -------------------------------------------------- |
| #14     | ci/mysql red on Dependabot head              | Stale base vs `714ee010` | Integrated locally `61553a30`; follow current main |
| #14     | playwright-partload                          | Baseline outstanding     | Tracked above; do not block setup-node bump        |
| #11/#12 | Wayfinder / seeder on stale heads            | Unrelated to PR diffs    | Developers rebase onto main                        |
| #13     | Fuel unique key + unformatted screens        | Genuine / formatting     | Keep open for TTC-Rohit                            |
| #15     | Format + merge conflicts with Partload print | Genuine + CI             | Keep open for TTC-Rohit                            |

## Policy

Do not delete, skip, or weaken CI gates to manufacture green results. Absolute no-push remains unless the Product Owner pushes.
