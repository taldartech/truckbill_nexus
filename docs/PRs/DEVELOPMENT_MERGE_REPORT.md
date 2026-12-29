# Development Merge Report

**Date:** 26 December 2026  
**Target branch:** `development` only  
**Local `main`:** `c61fbc6df4ffe2cb93ffe80c1563d9efd34e3a8a` (unchanged)  
**Remote `origin/development` at review start/end:** `da7d7bddf43e3e362b1c29246cd853c4f7320641`  
**Push:** none from this review. After the Product Owner published `development`, GitHub records PR #25 and PR #26 as **MERGED**. PR #27 remains **OPEN** and `CONFLICTING`.

## Open PR census

| PR Number | Title                                                                                      | Developer                             | Source Branch                                         | Dependencies                                                                                                                             | CI Status                                                                                        | Merge Priority              |
| --------: | ------------------------------------------------------------------------------------------ | ------------------------------------- | ----------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------ | --------------------------- |
|        26 | chore(deps): bump shivammathur/setup-php from 2.40.0 to 2.41.0 in the github-actions group | Dependabot (`app/dependabot`)         | `dependabot/github_actions/github-actions-30f8f9a2ab` | None. Independent of #25/#27.                                                                                                            | GitHub `ci` and `mysql` failed on published `development` baseline issues; Playwright succeeded. | 1, after baseline CI repair |
|        25 | draft functiolity                                                                          | charu (`charujain123-web` / `jcharu`) | `draft_functionlity`                                  | Conflicts with later Truck Create / ULIP and session-panel work. Independent of #26.                                                     | No GitHub checks reported. Mergeable state `CONFLICTING`.                                        | 2                           |
|        27 | Dashboard                                                                                  | Rohit Suthar (`TTC-Rohit`)            | `dashboard`                                           | Built on older `/management` and `/operations` architecture. Conflicts with current session-panel `development`. Independent of #25/#26. | No GitHub checks reported. Mergeable state `CONFLICTING`.                                        | 3; not merged               |

No other open PRs were present. None of the three PRs was obsolete or already fully available on `development` before review. PR #26’s action pin was not yet on published `development`. PR #25 draft persistence was not on `development`. PR #27 dashboard suite was not on `development`.

Merge order used: baseline CI repair → PR #26 → PR #25 → PR #27 review without merge.

## Summary

|  PR | Developer    | Issues Identified                                                                                                                                                                                                                                                                                                                                  | Corrections                                                                                                                                                                                                                           | Enhancements                                                                                                                            | Tests                                                                                                              | Merge Status                         |
| --: | ------------ | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------ | ------------------------------------ |
|  26 | Dependabot   | None in the action bump. Red checks were baseline Composer advisories and MySQL identifier length.                                                                                                                                                                                                                                                 | Baseline CI: Composer advisory updates; MySQL-safe subscription invoice index/FK names; dialect-safe nullability; forward index rename. Action pin accepted unchanged.                                                                | None                                                                                                                                    | Local MySQL migrate/seed and dialect slice after baseline fix; Composer/npm audits clean                           | **Merged locally**                   |
|  25 | charu        | Incoming Truck Create dropped VAHAN/ULIP; Reference By narrowed; OwnFleet trip Clear removed; sensitive draft fields stored; drafts had no TTL/logout wipe; station drafts on unused form; challan/party/invoice restore bugs; unrelated accounting rewrites.                                                                                      | Kept current VAHAN form and re-applied drafts; restored Reference By and Clear trip; stripped sensitive fields; 7-day TTL and logout wipe; scoped challan/party drafts; kept suggested document numbers; omitted accounting rewrites. | Vehicle drafts include current OwnFleet/registration fields; geography inactive `selected_id` coverage; e2e asserts both Clear actions. | Geography/party/vehicle Pest; types/check; Playwright drafts + linked-bilty 14 passed                              | **Merged locally after corrections** |
|  27 | Rohit Suthar | Owner operational KPI/chart suite and Recharts lack PO approval; `/management` `/operations` routes; Owner `company_id` query; demo seeders, hardcoded password, `forceDelete`; PR-source entitlement historical-module regression; float money; hire RBAC gap; LR trend without workflow filter; MetricCard restyle; oversized dashboard rewrite. | None from the PR. Left unmerged. Later CI follow-up on `development` is independent.                                                                                                                                                  | None                                                                                                                                    | Review inspection only for PR files. Current dashboard/panel tests kept passing because the branch was not merged. | **Not merged**                       |

## Totals

| Item                                                | Count / result |
| --------------------------------------------------- | -------------- |
| Total PRs reviewed                                  | 3              |
| Total PRs successfully merged locally               | 2 (#25, #26)   |
| Duplicate or obsolete PRs                           | 0              |
| PRs left open because of unresolved critical issues | 1 (#27)        |

## Critical issues resolved

- Published `development` CI failed Composer audit (`league/commonmark`, `nesbot/carbon`, `spomky-labs/pki-framework`) and MySQL migrations with identifier names longer than 64 characters. Those were repaired in `6b17a4a8` before PR #26.
- PR #25 would have reversed current Truck Create / ULIP, Reference By, OwnFleet Clear, and session-panel Playwright assumptions. Those were corrected before the local merge was treated as successful.
- Remaining local CI blockers after that work: stale customer dashboard Pest assertion, Playwright session cache reusing a Branch Panel session, and Larastan errors. Those were repaired in `c8ef5148`.
- PR #27 critical issues were **not** accepted onto `development`.

## Database migrations introduced

From the baseline CI repair, not from the three PRs themselves:

- Forward rename `2026_12_26_175742_rename_truncated_subscription_invoice_payment_index`
- In-place MySQL-safe short index/FK names on already-local subscription pre-invoice and invoice-payment migrations that had not been safely applicable on MySQL CI

PR #25 and PR #26 introduced no migrations. PR #27 introduced no migrations and was not merged.

Disposable verification:

- PostgreSQL `nexus_test` on port 5433: `migrate:fresh --seed` and `LocalDemoWorkspaceSeeder` succeeded
- MySQL `nexus_mysql_ci_fix` on port 3307: `migrate:fresh --seed` succeeded

## Dependency vulnerabilities identified and resolved

Published `origin/development` Composer audit failed on:

- `league/commonmark` `<2.11.1` — updated to 2.11.5
- `nesbot/carbon` `<3.17.0` — updated to 3.17.0
- `spomky-labs/pki-framework` `>=1.6.2,<1.6.5` — updated to 1.6.5

After those updates, and again after remaining local work:

- `composer audit`: no advisories
- `composer audit --no-dev`: no advisories
- `npm audit --audit-level=high`: 0 vulnerabilities

PR #26 only changed the GitHub Actions `setup-php` pin to `shivammathur/setup-php@c91f2a269170e088f7ac26baf75b2ed61772ce8a` (2.41.0). PR #27’s `recharts` dependency was not installed.

## Pending issues

- PR #27 remains unmerged pending Product Owner decisions and a rewrite onto current architecture. See [27.md](./27.md).
- GitHub PR #27 stays **open**. PRs #25 and #26 are merged on GitHub after the Product Owner published `development`.
- Published `origin/development` is `57c13b97`. Local `development` has later docs commits that are not published.
- Remote GitHub Actions run `51953962009` on published HEAD `57c13b97` was in progress during the PR #25 follow-up.
- Create-form drafts still store ordinary operational fields in `localStorage`. Sensitive identity and bank fields are no longer stored. Restored master IDs that can no longer be resolved stay selected until server validation.
- Full Pest suite was not re-run after every merge, per the assignment. Targeted module tests and CI smoke journeys were run.

## CI status

Published `origin/development` HEAD `da7d7bdd` GitHub run `51947150495`:

- `ci`: failed at Composer audit
- `mysql`: failed at subscription pre-invoice identifier length
- `playwright`: failed Partload workspace smoke because Owner `/branches` was opened while a cached Branch Panel session was active

Local `development` after this assignment:

- Composer and npm audits clean
- MySQL fresh migrate/seed clean
- Larastan clean
- Pint clean on changed PHP
- `npm run types:check`, `npm run check` (after docs formatting), `npm run build` clean
- Playwright CI smoke sequence clean on disposable `nexus_test`

## Git commit IDs

Local commits created for this assignment, oldest first:

| Commit                                     | Message                                                                     |
| ------------------------------------------ | --------------------------------------------------------------------------- |
| `6b17a4a822023ea9f3fdadc53a8f37b1da07ffda` | fix: resolve CI failures after PR integration                               |
| `5c129bca91857ec2543f0b8c1536f9dc6feecbb6` | chore(deps): bump shivammathur/setup-php (PR #26 head, brought in by merge) |
| `76fe43fe44dc470ff0082f4bebe49153379af49f` | merge: integrate PR #26 into development                                    |
| `91f34e108d735548159e93bd221c349e1861acac` | docs: document review and improvements for PR #26                           |
| `58579d179a7196a060d7dace35d919c5f21d1673` | draft functiolity (PR #25 head, brought in by merge)                        |
| `5c58e64e2f7e769aaa589ac6c0e0a972e00287e2` | merge: integrate PR #25 into development                                    |
| `6778cdbf9a94bb977fb09b1c0961cace98b018ef` | fix: correct validation issues identified in PR #25                         |
| `a7aebc6ee009615e96343a1dba792623c038060f` | test: add regression coverage for PR #25                                    |
| `8d63388fdb0beff187d0332878d418b7c01e2836` | docs: document review and improvements for PR #25                           |
| `c8ef51487091f511ce1a43029995b60955526699` | fix: resolve remaining CI failures after PR integration                     |
| `58a517a9ddb177f2c8ddd5934ce3fb6ff823b183` | docs: document review of PR #27                                             |
| `c1b030f9eb426b63d86833ee1a9268b7b5593079` | docs: record development merge report                                       |
| `57c13b97d7e86ebffc11daba2cc7ebca1e8c45d9` | docs: record merge report commit references                                 |
| `26e8cc60a932b415ef06f6a8e6df7224f8339f70` | docs: correct PR #27 review findings                                        |

PR review documents:

- [25.md](./25.md)
- [26.md](./26.md)
- [27.md](./27.md)

No force-push, history rewrite, source-branch deletion, or `main` change occurred.

## Deployment requirements

- Product Owner review of local `development` before any publish.
- No production deployment is authorized by this review.
- After publish, confirm GitHub Actions `ci`, `mysql`, and `playwright` on the new `development` HEAD.
- Do not run `LocalDemoWorkspaceSeeder` or Playwright demo journeys against production.
- Do not enable live Razorpay, production tax-invoice issuance, or PDF package changes as part of this merge.
- PR #27 must not be merged until Owner dashboard design, Recharts, session-panel routing, entitlement, demo-data, and financial-permission issues are resolved under an explicit Product Owner decision.

## Follow-up: authorized PR #27 integration

**Date:** 26 December 2026  
**Authorization:** Product Owner rewrite-and-merge of PR #27 onto current session-panel architecture.  
**Push:** none. Local `main` remains `c61fbc6df4ffe2cb93ffe80c1563d9efd34e3a8a`.

The original review in sections above is unchanged. PR #27 was later merged locally with `--no-ff` so `9afc7fdbd7e92555862b340f99d62e16ad55de7e` remains an ancestor of `development`. Incoming `/management` dashboards, company dashboard panel, float money, hire-permission gaps, and unsafe demo seeders were not kept.

| Commit                                     | Message                                                          |
| ------------------------------------------ | ---------------------------------------------------------------- |
| `ceb73a0b9b413b1b9ea3de5ec54ddb8a7ce844b5` | merge: integrate dashboard PR #27 into development               |
| `d0f7178728fa6155d5deaf82ac6de621a0adb025` | refactor: align dashboards with session-based panel architecture |
| `a33802e120553b87a47e70372be1f69be6fc2037` | refactor: simplify owner and branch dashboards                   |
| `aa8719729124ea0a73fb7ed947c68ab01e391eb9` | fix: remove unsafe dashboard demo seeders                        |
| `2038d14946e3311b1ca8221bb948b36d1e12f3c4` | test: verify dashboard calculations and access restrictions      |
| `714c7a95ac2975851f45730d09c108d6c987b7e0` | docs: update PR 27 review with corrections and enhancements      |

Targeted Pest, PHPStan, Pint, types, build, audits, and browser QA are recorded in [27.md](./27.md). GitHub PR #27 stays open until the Product Owner publishes `development`. Do not close it manually. After publish, confirm GitHub Actions on the new HEAD.
