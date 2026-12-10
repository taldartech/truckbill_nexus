# CI Remediation Register

Outstanding CI / quality-gate items that **do not independently block** Product Owner–approved integrations under the revised 10 December 2026 policy.

Recorded against local `main` after selective merges of PRs #7, #9, and #5.

**Post-merge `composer ci:preflight` (`NEXUS_TEST_DB_PORT=5433`):** exit **1** at `@lint:check` — Pint `fully_qualified_strict_types` / `ordered_imports` on `tests/Feature/VoucherPaymentHttpTest.php` (origin PR #5). Remaining preflight stages not reached in that run. Phpstan separately passed (`errors: 0`).

## Main branch failure baseline (independent of open PRs)

Verified on pre-integration `main` (`782e4795`) with `NEXUS_TEST_DB_PORT=5433`:

| Test                                                                            | Observed failure                                  | Owner / notes                                         |
| ------------------------------------------------------------------------------- | ------------------------------------------------- | ----------------------------------------------------- |
| `Phase3MastersUiTest` — station create owner-only                               | `canManageOwnerStations` expected false, got true | Pre-existing on main — **not** assigned to PR authors |
| `ComprehensiveSecurityAuditRegressionTest` — SEC-001 Partload freight redaction | Missing `mainChallan.net_settlement_amount`       | Pre-existing on main                                  |
| `LegacyOwnFleetMastersAndDriversParityTest` — LEG_OWN vehicle master            | Expected `MasterDomainException` not thrown       | Pre-existing on main; also seen on PR #9 mysql job    |

Playwright Partload workspace-smoke visibility failures have also appeared on PR tips and must be triaged against main before assignment to a PR author.

## Integrated PR — outstanding CI-only debt

| Origin PR | Item                                                                          | Classification       | Notes                                                            |
| --------: | ----------------------------------------------------------------------------- | -------------------- | ---------------------------------------------------------------- |
|         5 | Obsolete test `paid to pump requires the pump name` expects free-text message | CI-Only              | App correctly returns Pump Vendor required — update/delete test  |
|         5 | Tests calling `seedBrokerLorryHireContext()`                                  | CI-Only              | Undefined helper — use `brokerWorkspace()`                       |
|         5 | Wrong `PartyService::create` argument order in new tests                      | CI-Only              | Match production signature                                       |
|         5 | Pint on `VoucherPaymentHttpTest.php`                                          | CI-Only              | Format with project Pint                                         |
|         5 | Thin combined Paid-to-Pump HTTP coverage                                      | Optional improvement | Not a proven product defect                                      |
|         9 | `vp check` formatting: `linked-bilty-form.tsx`, `lr-form.tsx`                 | CI-Only              | Run `npx vp check --fix` (author or follow-up formatting commit) |
|         9 | Playwright partload / mysql job red on PR tip                                 | CI-Only / baseline   | Correlate with main baseline before blaming #9                   |

## Open PRs — non-blocking CI notes (still blocked for other reasons)

|  PR | CI note                                                                                             |
| --: | --------------------------------------------------------------------------------------------------- |
|   6 | Red CI non-blocking; **blocked** on genuine eligibility/visibility defects + merge conflict         |
|   8 | No Actions checks; **blocked** on semantic conflicts + inherited delete defects + verification gaps |

## Policy

Do not delete, skip, or weaken CI gates to manufacture green results. Remediate items with focused fixes and evidence. Absolute no-push remains for this agent workflow unless the Product Owner pushes.
