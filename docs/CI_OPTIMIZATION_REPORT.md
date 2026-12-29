# CI Optimization Report

Date: 27 December 2026  
Branch: `development`  
HEAD at local optimization verification: `189f9d54651cc387a311d46c50ee3bfe22d1d64e`  
Report commit: `3e5b6b4fd8a979f79c9b1d29b1b5d7a70448add5`  
Remote run after push: [52101957671](https://github.com/taldartech/truckbill_nexus/actions/runs/52101957671) on `cce6fe9363a1b0bbd5496b9db54a0b035bafb3dd`  
Remote GitHub Actions certification: not complete. Five independent jobs passed. The PostgreSQL backend job failed one test, and the result job failed because backend failed.

This report uses measured local timings and the first remote run of the optimized workflows. All seven GitHub Actions jobs must be green before CI is declared fully passed.

## Measured results

| Metric                         | Before                                                                                                                                                                                                  | After                                                                                                                                                                                                                                                                                                                                                            | Improvement                                                                                                                                        |
| ------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------- |
| Backend test duration          | Remote Pest parallel step on `11435837`: 415.80s, 3 failed, 3 skipped, 2759 passed. Local parallel suite on the final tree: 1116s, 2769 passed, 3 skipped, 4 processes.                                 | Same local primary suite result. Concurrency group: 19 passed in 76.53s on PostgreSQL.                                                                                                                                                                                                                                                                           | Failure fixed. No second full local suite was required after the passing run.                                                                      |
| Frontend verification duration | Remote `ci` job ran check, types, and build sequentially inside the backend job. Successful remote `ci` job on 21 December 2026: 10m47s including backend tests.                                        | Local `npm run check` 5s, `npm run types:check` 28s, production build 38s. Check and types ran concurrently.                                                                                                                                                                                                                                                     | Frontend checks no longer wait behind backend tests in CI.                                                                                         |
| Static analysis duration       | Remote `ci` job ran Pint and Larastan after the frontend build. Separate before-step times were not recorded.                                                                                           | Local Pint 16s. PHPStan cached run 4.07s; uncached debug analysis 209.31s. Both passed.                                                                                                                                                                                                                                                                          | Quality checks now run in their own CI job and concurrently in local verification.                                                                 |
| Playwright duration            | Successful remote Playwright job on 21 December 2026: 2m38s. Latest remote run on `11435837`: 2m53s, success. Local full suite on 27 December 2026: 263 passed, 2 failed, 24 skipped, 1.2h.             | Remaining local coverage plus CI login smoke: 103 passed, 6 skipped, 32.6m. Earlier local run had already passed tests 1–181.                                                                                                                                                                                                                                    | Workers remain 1. Full local browser time is still dominated by serial shared-database journeys.                                                   |
| Database verification duration | Successful remote MySQL job on 21 December 2026: 11m23s. Latest remote MySQL job on `11435837`: 11m4s, success. Six sequential MySQL path durations on that run totalled about 446s before concurrency. | Local MySQL compatibility filter: 58 passed in 825.86s. MySQL concurrency: 19 passed in 111.40s. Disposable PostgreSQL `migrate:fresh --seed` 13.53s and repeat seed 1.31s. Disposable MySQL `migrate:fresh --seed` 67.77s.                                                                                                                                      | One MySQL compatibility process replaces six process starts. Local MySQL remains slow because each parallel worker migrates the disposable schema. |
| Total verification time        | Last successful remote `tests` workflow on 21 December 2026: 11m27s, gated by MySQL. Latest remote run on `11435837`: 11m8s, failed in `ci`.                                                            | Local required checks passed. Concurrent quality finished with TypeScript as the slowest check at 28s. Primary Pest, MySQL, seeds, and Playwright were then recorded separately. A single combined local wall clock was not retained after the first MySQL command failed and was corrected. First optimized remote run `52101957671`: 6m37s, failed in backend. | Optimized remote wall clock is no longer gated by a serial backend job. The first remote run is not a green certification.                         |
| Number of CI jobs              | 3: `ci`, `playwright`, `mysql`                                                                                                                                                                          | 7: `security`, `quality`, `frontend`, `backend`, `playwright`, `mysql`, `result`                                                                                                                                                                                                                                                                                 | Independent checks can fail and finish without waiting for unrelated setup.                                                                        |
| Duplicate checks removed       | Backend job installed Node and repeated frontend audit/check/types/build. MySQL started Pest once per path. MySQL job reseeded `TdsReferenceRulesSeeder` after `DatabaseSeeder`.                        | Backend job no longer installs Node or rebuilds frontend assets. MySQL compatibility uses one filtered parallel process. Redundant TDS seed step removed.                                                                                                                                                                                                        | Setup and process-start duplication removed without dropping PostgreSQL or MySQL coverage.                                                         |

## Original bottlenecks

- The remote `tests` workflow already ran `ci`, `playwright`, and `mysql` concurrently. Wall clock was gated by the MySQL job, about 11.4 minutes on the last successful run.
- The `ci` job serialized Composer, Node, audits, frontend checks, build, Pint, Larastan, Pest, and seed verification.
- MySQL compatibility started a separate Pest process for each path.
- Local verification ran the same checks one after another.
- Local Playwright uses one worker because many specs mutate one shared database and several specs call `migrate:fresh`.
- The latest remote Pest failure was PDF text extraction. CI lacked a working `pypdf` extraction path, and the old extractor returned empty text.

## Workflow changes

`.github/workflows/tests.yml` now runs security, PHP quality, frontend, PostgreSQL backend, Playwright smoke, and MySQL compatibility concurrently. The `result` job fails unless every required job succeeded.

Both `tests.yml` and `regression.yml` cancel obsolete runs for the same workflow and ref.

Job timeouts:

- security 15 minutes
- quality 20 minutes
- frontend 20 minutes
- backend 30 minutes
- playwright 25 minutes
- mysql 30 minutes
- result 5 minutes
- regression MySQL 45 minutes
- regression Playwright 40 minutes

Actions remain pinned to commit SHAs.

## Parallel execution and worker allocation

Local verification is `scripts/verify-local.sh`.

- Detects CPU count and memory.
- Runs quality, audit, Pint, PHPStan, frontend check, and TypeScript concurrently.
- Then runs the production build, PostgreSQL Pest, and MySQL compatibility concurrently.
- Caps Pest processes at 4 when memory is 8 GB or less and groups overlap.
- Writes a log, exit code, and duration for each command.
- Treats a non-zero, timed-out, or unfinished command as a failure.
- Unsets leaked Playwright `DB_*` variables and points Pest at disposable PostgreSQL port 5433.

`php artisan test --parallel` is the backend default. ParaTest accepts one path, so the MySQL compatibility set is selected with one filter. The manual MySQL regression workflow still runs one path per parallel process.

Playwright workers stay at 1. Owner and Branch sessions remain isolated by the existing serial shared-database suite. Raising workers would collide on that database.

## Cache improvements

CI caches:

- Composer downloads keyed by `composer.lock`
- npm downloads through `actions/setup-node`
- Playwright Chromium keyed by `package-lock.json`
- PHPStan results in `/tmp/nexus-phpstan`, keyed by `composer.lock` and `phpstan.neon`

Caches do not include `.env` or secrets. Frontend assets for Playwright are built in the Playwright job. The backend job no longer builds them.

## Tests consolidated

No product tests were deleted.

The MySQL compatibility command now selects these existing classes in one process:

- `DatabaseDialectCompatibilityTest`
- `TransporterTdsCalculationTest`
- `TaxMasterTest`
- `PartyRoleAttributesTest`
- `FinancialInvariantsTest`
- `FinancialIntegrityAuditRegressionTest`

The filter listed exactly those 58 tests. Full operational, LegacyParity, and OwnFleet coverage remains on PostgreSQL and the manual regression workflow.

## Errors corrected

- PDF extraction now fails loudly, and CI installs `pypdf==6.21.4`. The three remote PDF failures were invoice-number assertions against empty extracted text.
- `AccountingActivationLifecycleService::money()` is documented as returning `numeric-string`, which cleared Larastan without changing the formatted value.
- Frontend formatting failures in four source files were corrected.
- The combined MySQL `php artisan test --parallel` path list failed immediately with `Too many arguments, expected arguments "path".` The compatibility job now uses one filter. The regression workflow uses one path per process.
- Accidental screenshot churn from browser runs was restored and not committed.

## Verification recorded on the final tree

| Check                                                                   | Result                                                                                                        |
| ----------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------- |
| Composer validate, Composer audit, Composer audit `--no-dev`, npm audit | Passed                                                                                                        |
| Pint                                                                    | Passed in 16s                                                                                                 |
| PHPStan / Larastan                                                      | Passed, 0 errors                                                                                              |
| `npm run check`                                                         | Passed in 5s                                                                                                  |
| `npm run types:check`                                                   | Passed in 28s                                                                                                 |
| `npm run build`                                                         | Passed in 38s                                                                                                 |
| PostgreSQL Pest `--parallel --exclude-group=concurrency`                | 2769 passed, 3 skipped, 1116s, exit 0                                                                         |
| PostgreSQL concurrency group                                            | 19 passed, 76.53s, exit 0                                                                                     |
| MySQL compatibility                                                     | 58 passed, 445 assertions, 825.86s, exit 0                                                                    |
| MySQL concurrency group                                                 | 19 passed, 111.40s, exit 0                                                                                    |
| PostgreSQL disposable migrate and seed, then repeat seed                | Exit 0                                                                                                        |
| MySQL disposable migrate and seed                                       | Exit 0                                                                                                        |
| Playwright CI login smoke plus remaining local specs                    | 103 passed, 6 skipped, 32.6m, exit 0                                                                          |
| Earlier local Playwright tests 1–181                                    | Passed or skipped before the remaining run; company-creation specs skip unless `E2E_REQUIRE_COMPANY_CREATE=1` |
| Workflow YAML parse                                                     | `tests.yml` and `regression.yml` parsed                                                                       |

Developer database `nexus` on port 5432 was not migrated or seeded. Verification used disposable PostgreSQL ports 5433 and 5434 and disposable MySQL port 3307.

## First remote run of the optimized workflows

Push of `development` at `cce6fe9363a1b0bbd5496b9db54a0b035bafb3dd` ran [GitHub Actions 52101957671](https://github.com/taldartech/truckbill_nexus/actions/runs/52101957671) from 11:30:51Z to 11:37:28Z.

| Job        | Result  |
| ---------- | ------- |
| security   | success |
| quality    | success |
| frontend   | success |
| playwright | success |
| mysql      | success |
| backend    | failure |
| result     | failure |

The backend PostgreSQL parallel suite finished in 337.02s with 1 failed, 3 skipped, and 2768 passed, using 4 processes. Because that step failed, the PostgreSQL financial concurrency group, fresh seeding, and seeding idempotency steps were skipped.

The failing test was `LEG-PAR-01093` … `main challan settlement lifecycle` in `tests/LegacyParity/Partload/LegacyPartloadAccountingParityTest.php`. HTTP store succeeded. The assertion at the original line 1501 failed with `Failed asserting that null is identical to '3bdefe2f-87e1-40a5-b689-0bbe44b4e284'`.

## Main Challan parity failure

Root cause: the test created several Main Challans in one request cycle, then identified the HTTP-created record with `PartloadMainChallan::query()->latest('created_at')->firstOrFail()`. `partload_main_challans.created_at` is `timestamp(0) without time zone`, so records created in the same second share one timestamp and `latest('created_at')` has no stable tie-break. One earlier Main Challan in the same test has a null settlement party. CI selected that record. Production persistence was not the defect: `PartloadMainChallanController::store()` validates `to_account_party_id`, `PartloadMainChallanService::create()` writes it, attaches the child Challan through `partload_main_challan_id`, and redirects to `branch.partload.main-challans.show`.

Correction: the test now refreshes the child Challan, loads the Main Challan from `partload_main_challan_id`, asserts the redirect target, and keeps the settlement-party assertion. It also asserts company ownership, branch ownership, and the child linkage. No delay or timestamp change was added.

Identical-timestamp reproduction used `freezeTime()` only as a local probe and was not committed. Five Main Challans shared `created_at` `2026-12-27 12:26:26`, including one null settlement. `latest('created_at')` selected a different Main Challan from the HTTP child link. The corrected lookup selected the linked record and the settlement test passed with 47 assertions.

## Similar timestamp-selection review

The test suite was searched for `latest('created_at')->first()`, `latest('created_at')->firstOrFail()`, and `latest()->first()`.

`tests/Feature/Partload/PartloadMainChallanServiceTest.php` still uses `latest('created_at')` after HTTP Main Challan store. That test creates only one Main Challan, so the lookup is unique.

Other reviewed lookups create one successful record of the queried type, scope the query to a parent that has one matching row, or select any existing printable record rather than a specific newly created identity. No other test had the same multi-record identical-timestamp ambiguity as the Main Challan settlement lifecycle. Those lookups were left unchanged. Production queries were not modified.

## Targeted verification after the correction

| Check                                                                                 | Result                             |
| ------------------------------------------------------------------------------------- | ---------------------------------- |
| Frozen identical-timestamp settlement reproduction                                    | Passed, 47 assertions              |
| Unfrozen settlement lifecycle test                                                    | Passed, 47 assertions, 28.96s      |
| `php artisan test tests/LegacyParity/Partload/LegacyPartloadAccountingParityTest.php` | 16 passed, 494 assertions, 127.50s |
| `LegacyPartloadAccountingParityTest.php` parallel                                     | 16 passed, 494 assertions, 127.34s |
| `PartloadMainChallanServiceTest.php` parallel                                         | 5 passed, 52 assertions, 36.77s    |
| `LegacyPartloadOperationsParityTest.php` parallel                                     | 65 passed, 960 assertions, 258.96s |
| `PartloadChallanPrimaryOperationTest.php` parallel                                    | 4 passed, 48 assertions, 32.24s    |

The full local suite was not rerun. CI optimization, caches, MySQL selection, Playwright configuration, PDF extraction, and `scripts/verify-local.sh` were left unchanged.

## Remaining limitations

- The first optimized remote run is not fully green. Backend concurrency and seeding were skipped after the Pest failure. A later push is required before all seven jobs can be certified.
- Local MySQL compatibility took 825.86s with automatic process detection. The local script now caps MySQL workers the same way as PostgreSQL workers; that capped run was not repeated after the passing uncapped measurement.
- Playwright remains serial locally. CI still runs the smoke subset, not the full local browser suite.
- Full local Playwright evidence is the earlier pass of tests 1–181 plus the later pass of the remaining specs and login smoke. It was not one uninterrupted rerun after the final CI-only commit.
- Company-creation browser specs remain skipped unless their dedicated seed flag is set.
- PHPStan’s 4.07s measurement is a warm result cache after the 209.31s uncached analysis.

## Commits

- `7bd7f8cf5e2101125c8f8022d2de197c0a4a45a6` fix: resolve pre-push accounting, panel, and browser regression failures
- `74e86c65707cbc193fc75772dbc4f977bdc9e458` ci: run independent checks concurrently and fail PDF extraction loudly
- `6c3e5302d5141d3fe3721aeb480e5207adad17a0` fix: restore numeric money typing and format pre-push source files
- `189f9d54651cc387a311d46c50ee3bfe22d1d64e` fix: select MySQL parallel tests with one ParaTest-compatible filter
- `3e5b6b4fd8a979f79c9b1d29b1b5d7a70448add5` docs: record CI optimization and verification results
- `cce6fe9363a1b0bbd5496b9db54a0b035bafb3dd` docs: add the CI optimization report commit reference

`main` remains `c61fbc6df4ffe2cb93ffe80c1563d9efd34e3a8a`. The Main Challan parity correction is a later local commit on `development` and has not been pushed.
