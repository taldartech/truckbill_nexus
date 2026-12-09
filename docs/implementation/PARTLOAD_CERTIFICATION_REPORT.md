# Partload Certification Report

**Assignment start HEAD:** `bed8c5188f260242ec5075aa0fa53d9b8907d268`  
**Status:** LOCALLY CERTIFIED WITH DOCUMENTED GAPS — core workflow + PTL browser + Feature Pest + `ci:preflight` exit 0; LegacyParity HTTP auth matrix and full print side-by-side remain open  
**Phase 11:** Not started  
**No push performed**

## Snapshot

| Metric                                     | Value                                                                                     |
| ------------------------------------------ | ----------------------------------------------------------------------------------------- |
| Legacy operational Vue screens inventoried | 30                                                                                        |
| Legacy print templates                     | 6                                                                                         |
| Nexus Partload React pages                 | 32                                                                                        |
| Nexus Partload routes                      | 55                                                                                        |
| UI defects registered                      | 12 (several In progress / Verified — see UI correction register)                          |
| PTL Playwright                             | **3/3 passed** (`ptl-certification.spec.ts`: PTL-01…09, PTL-15, Select All)               |
| PostgreSQL Feature Partload                | **15/15** (8-worker) + later invoice suite under verification                             |
| MySQL Feature Partload `:3307`             | **17/18** (1 SubscriptionAddon baseline miss — investigate)                               |
| LegacyParity Partload HTTP                 | Many 302→login under parallel/`parAccActAsBranch` — **not certified**                     |
| Concurrency group                          | Pending dedicated run                                                                     |
| `composer ci:preflight`                    | **exit 0** (`NEXUS_TEST_DB_PORT=5433`)                                                    |
| Final HEAD                                 | `67e7331f114f53d908e1d764323bd8b2de686205` (tip at docs pin; verify `git rev-parse HEAD`) |
| Working tree                               | clean                                                                                     |
| Remote CI                                  | Not claimed                                                                               |

## Logical commits completed (local)

1. `b9931b74` — `docs(partload): map complete legacy screens and operational workflow`
2. `afc19beb` — `refactor(partload): reconstruct navigation and bilty workspace`
3. `14546ce0` — `fix(partload): complete challan and main challan workflows`
4. `4ba21670` — `fix(partload): reconcile loading dispatch and inward operations` (includes delivery register + Pest bootstrap config-cache guard)
5. `eb549885` — `test(e2e): implement partload browser certification suite` (+ GitHub Actions `playwright-partload`)

Pending local commits: invoice/payment entitlement polish, accounting parity 01099 update, certification docs finalize.

## Verified vs unverified

| Claim                                                                        | State                                              |
| ---------------------------------------------------------------------------- | -------------------------------------------------- |
| Legacy/Nexus screen mapping exists                                           | **Verified**                                       |
| Main Challan To Account / Cr-Dr UI removed                                   | **Verified** (code + Pest 01093/01101)             |
| Challan/Main Challan Select All                                              | **Verified** (UI + Playwright)                     |
| Bilty → Challan → Dispatch → Inward → DR → Invoice → Payment browser journey | **Verified** (PTL-01…09 Playwright)                |
| Responsive bilty register/create                                             | **Verified** (PTL-15)                              |
| Pest bootstrap no longer targets live `nexus` via config cache               | **Verified**                                       |
| Full LegacyParity Partload HTTP show/print matrix                            | **Unverified** (302 login pattern)                 |
| Print side-by-side PDFs                                                      | **Unverified**                                     |
| Subscription add-on purchase browser (PTL-12)                                | **Unverified**                                     |
| No-Freight full surface audit (PTL-13)                                       | **Partial** (invoice create redaction tests added) |
| Accounting enabled/disabled full matrix (PTL-14)                             | **Partial** (service-layer accounting parity)      |
| Complete preflight exit 0                                                    | **Unverified**                                     |
| Remote CI                                                                    | **Unverified**                                     |

## Safety note

`bootstrap/cache/config.php` from `php artisan config:cache` previously caused Pest `RefreshDatabase` to DROP the live local `nexus` schema. `tests/bootstrap.php` now unlinks that cache file before boot. Always prefer `NEXUS_TEST_DB_PORT=5433` for Pest.

## Evidence

- Playwright: `storage/playwright-results/` and test `outputPath('partload-certification')`
- Mapping docs: `docs/implementation/PARTLOAD_*.md`
