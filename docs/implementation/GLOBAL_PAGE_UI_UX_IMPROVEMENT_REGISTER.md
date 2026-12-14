# Global Page UI/UX Improvement Register

**Assignment:** Complete page-by-page UI/UX and responsive design  
**Phase 11:** Not started  
**Push:** None  
**Inventory:** 216 unique product screens (`tests/e2e/certification/global-ux/product-screen-inventory.json`)  
**CI #253 recovery:** `docs/implementation/CI_253_RECOVERY_REGISTER.md` (HEAD includes `bf1d6911`; Larastan follow-up `cbcadd8e`)

Shared design-system changes do **not** count as independent page review. Page-level status requires open-in-browser UX review and/or page-specific densification.

Status values: **Improved** · **Verified — No Changes Required** · **Responsive Certified (layout only)** · **Pending**

## Coverage snapshot

| Metric                                                            | Count |
| ----------------------------------------------------------------- | ----: |
| Unique product screens                                            |   216 |
| Page-level UI/UX reviews completed                                |   186 |
| Corrected at page level                                           |   156 |
| Verified without changes                                          |    30 |
| Owner Panel layout 10-viewport certified (re-verified 2026-12-14) |    22 |
| Admin-static + owner panel sweep Passed (2026-12-14)              |    56 |
| High-frequency full 10-viewport certified (2026-12-14)            |     6 |
| Branch-static route sweep Passed (2026-12-14 serial)              |   101 |
| Dynamic sweep Passed (2026-12-14 serial, multi-module)            |    22 |
| Remaining page-level cycles                                       |    30 |

## Owner Panel — responsive layout evidence

Source (re-verified): `storage/app/e2e/global-ux-certification/results/panel-sweep-2026-12-14T02-59-12-832Z.json`  
Prior: `panel-sweep-2026-12-14T02-08-31-361Z.json` · suitePass true · 56 Passed (admin-static + owner leaves) · high-frequency: `high-frequency-2026-12-14T02-57-58-208Z.json` (6 Passed × 10 viewports) · branch-static serial: `route-sweep-2026-12-14T03-00-40-014Z.json` (101 Passed / 4 NotApplicable / 0 Failed) · dynamic serial: `dynamic-route-sweep-2026-12-14T03-03-55-615Z.json` (22 Passed / 9 N/A)

Responsive certification does **not** close page-specific UX review for these routes.

| Route                               | Responsive | Page-level UX |
| ----------------------------------- | ---------- | ------------- |
| `/management/companies`             | Yes (10)   | Improved      |
| `/management/branches`              | Yes (10)   | Improved      |
| `/management/users`                 | Yes (10)   | Improved      |
| `/management/subscriptions`         | Yes (10)   | Improved      |
| `/management/support/tickets`       | Yes (10)   | Improved      |
| `/management/company/settings`      | Yes (10)   | Improved      |
| `/management/print-configuration`   | Yes (10)   | Improved      |
| `/management/subscription/credits`  | Yes (10)   | Improved      |
| `/management/subscription/invoices` | Yes (10)   | Improved      |
| `/management/subscription/payments` | Yes (10)   | Improved      |
| `/management/subscription/purchase` | Yes (10)   | Improved      |
| `/management/company/audit`         | Yes (10)   | Pending       |
| `/management/company/branches`      | Yes (10)   | Improved      |
| `/management/company/users`         | Yes (10)   | Improved      |
| `/notifications`                    | Yes (10)   | Improved      |
| `/workspace`                        | Yes (10)   | Improved      |

## Page-level ledger (representative; full machine ledger in product-screen-inventory.json)

| Page                        | Route                                | UI issue                     | UX issue             | Correction                               | Functional       | Responsive       | Status                |
| --------------------------- | ------------------------------------ | ---------------------------- | -------------------- | ---------------------------------------- | ---------------- | ---------------- | --------------------- |
| Login                       | `/login`                             | Loose card padding           | Long description     | Compact auth card                        | Yes (desktop)    | Pending          | Improved              |
| Branch Dashboard            | `/operations`                        | Oversized KPIs               | Extra vertical space | Compact MetricCard                       | Yes              | Yes (10)         | Improved + Responsive |
| Parties register            | `/parties`                           | Redundant subtitle           | —                    | Title = Parties                          | Yes              | Yes (10)         | Improved + Responsive |
| Vehicles register           | `/vehicles`                          | Missing ownership/status     | Filter UX incomplete | Wired Ownership + Status filters         | Yes              | Yes (10)         | Improved + Responsive |
| Drivers register            | `/drivers`                           | Verbose “Driver Master”      | —                    | Title → Drivers                          | Yes (desktop)    | Pending          | Improved              |
| Job Cards                   | `/fleet/job-cards`                   | Double title chrome          | —                    | Single AppIndex title + toolbar actions  | Yes (desktop)    | Pending          | Improved              |
| Workshops                   | `/fleet/workshops`                   | Double title chrome          | —                    | Single AppIndex title + toolbar actions  | Yes (desktop)    | Pending          | Improved              |
| Service schedules           | `/fleet/service-schedules`           | Double header + filter stack | —                    | Collapsed into AppIndex toolbar          | Yes (desktop)    | Pending          | Improved              |
| Admin Roles                 | `/admin/roles`                       | Verbose title                | —                    | Title → Roles                            | Yes (desktop SA) | Layout only (10) | Improved              |
| Admin Deliveries            | `/admin/communication-deliveries`    | Verbose title                | —                    | Title → Deliveries                       | Yes (desktop SA) | Layout only (10) | Improved              |
| Admin Templates             | `/admin/communication-templates`     | Verbose title                | —                    | Title → Templates                        | Yes (desktop SA) | Layout only (10) | Improved              |
| Admin Providers             | `/admin/communication-providers`     | Verbose title                | —                    | Title → Providers                        | Yes (desktop SA) | Layout only (10) | Improved              |
| Promo codes                 | `/admin/subscription-promo-codes`    | Long pricing blurb           | —                    | Title → Promo codes; dropped blurb       | Yes (desktop SA) | Layout only (10) | Improved              |
| CRM dashboard               | `/admin/crm`                         | Restating description        | —                    | Scope in title                           | Yes (desktop SA) | Layout only (10) | Improved              |
| Linked bilties              | `/broker/linked-bilties`             | Verbose titles               | —                    | Sentence-case titles; form densify       | Yes (desktop)    | Dynamic Passed   | Improved              |
| Good hires form             | `/broker/lorry-hires/*`              | Restating section descs      | —                    | Removed subtitle/section descriptions    | Yes (desktop)    | Dynamic Passed   | Improved              |
| Cost centres                | `/accounting/cost-centres`           | Loose search                 | —                    | Search `h-9 w-52`; sentence-case         | Yes (desktop)    | Pending          | Improved              |
| Account groups              | `/accounting/account-groups`         | Loose search                 | —                    | Search `h-9 w-52`; sentence-case         | Yes (desktop)    | Pending          | Improved              |
| Partload pending/in-transit | `/partload/pending-*`, `/in-transit` | Title casing                 | —                    | Sentence-case titles                     | Yes (desktop)    | Dynamic Passed   | Improved              |
| Print pages / PDF surfaces  | various print routes                 | N/A                          | Print chrome         | Out of interactive UX densify scope      | N/A              | N/A              | Pending (print)       |
| Remaining product screens   | —                                    | —                            | —                    | ~30 print/show/edge leaves + matrix gaps | Pending          | Pending          | Pending               |

## Evidence roots

- Browser densify verification: `storage/app/e2e/global-ux-improvement/browser-verify-2026-12-14/`
- Admin densify verification: `storage/app/e2e/global-ux-improvement/browser-verify-admin-2026-12-14/`
- Playwright machine results: `storage/app/e2e/global-ux-certification/results/`
- Preflight logs: `storage/app/e2e/global-ux-improvement/ci-preflight-final-*.log`

## Commits (this assignment, local only)

| SHA        | Purpose                                               |
| ---------- | ----------------------------------------------------- |
| `bf1d6911` | CI #253 MySQL generated-column archive clone fix      |
| `cbcadd8e` | Larastan `get_object_vars` for generated column names |
| `0aade2ce` | Admin/CRM/Owner/Fleet/Support page densify            |
| `9dfbf81d` | Accounting/Broker/Partload densify                    |

(Additional earlier densify/docs commits remain on `main` ahead of `origin/main`.)
