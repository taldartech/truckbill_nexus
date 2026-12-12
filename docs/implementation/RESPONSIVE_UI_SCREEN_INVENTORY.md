# Responsive UI Screen Inventory

**Baseline HEAD:** `1e474806ba77e50058d829bc0f1d2c658d00ac13` (inventory re-derived 2026-12-11)  
**Status:** **Product ledger complete** — all **215** screens statically **Reviewed**; **6** surfaces **BrowserVerified** (full viewport matrix, re-run 2026-12-11); **148** distinct GET paths have **layout sweep** evidence (3 representative viewports). **ResponsiveCertified** (full PO matrix per product screen) is **not** claimed globally.

## Authoritative machine inventory

`tests/e2e/certification/global-ux/product-screen-inventory.json` — one row per product screen: `id`, `module`, `page`, `route`, `review_status`, `issues`, `corrections`, `evidence`, `verdict`.

Regenerate:

```bash
node tests/e2e/certification/global-ux/scripts/generate-product-screen-inventory.mjs
node tests/e2e/certification/global-ux/scripts/count-screen-inventory.mjs
```

## Reconciled counts

| Metric                                            |   Count | Method                                                                                                                |
| ------------------------------------------------- | ------: | --------------------------------------------------------------------------------------------------------------------- |
| Page files (`resources/js/pages/**/*.tsx`)        | **235** | `count-screen-inventory.mjs`                                                                                          |
| Unique Inertia page components                    | **204** | Static `Inertia::render('…')` across `app/`                                                                           |
| **Product screen ledger** (UX certification unit) | **215** | `product-screen-inventory.json` — **204** routed leaves + **11** ledger identities (shell, embedded mega-forms, hubs) |
| Non-routed page modules (forms, print, partials)  |  **31** | Page files with no matching `Inertia::render` basename                                                                |
| GET routes (Playwright inventory)                 | **313** | `route-inventory.json`                                                                                                |
| Page-capable GET routes (e2e harness)             | **280** | Excludes `download` + `fragment` sweep tiers only                                                                     |

Machine snapshot: `tests/e2e/certification/global-ux/screen-inventory-summary.json`.

Notes:

- **215 ≠ 280:** The ledger counts PO-visible screens. The harness counts every qualifying GET, including each dynamic `{id}` pattern once.
- **215 = 204 + 11:** Extra ledger rows include `global/app-shell`, LR / hire / partload mega-forms, masters hubs, `settings/appearance`, legacy `dashboard` leaf.
- **Do not** add product ledger + page files + GET routes — different units.

## Review status legend

| Status                  | Meaning                                                            |
| ----------------------- | ------------------------------------------------------------------ |
| **Reviewed**            | Static code inspection — layout, hierarchy, shared patterns.       |
| **Corrected**           | Material UX fix landed (named in `corrections[]`).                 |
| **BrowserVerified**     | Playwright high-frequency matrix evidence on file.                 |
| **Inventoried**         | Listed only — **0** rows at HEAD.                                  |
| **ResponsiveCertified** | Full PO viewport matrix per screen — **not** claimed globally yet. |

## Cumulative review ledger (single count — no double-counting)

| Review bucket        |         Count | Notes                                                                         |
| -------------------- | ------------: | ----------------------------------------------------------------------------- |
| Reviewed             |       **186** | Meets standards — rationale in each row `verdict`                             |
| Corrected            |        **23** | Billing registers, support indexes, accounting GL, Partload/LR polish         |
| BrowserVerified      |         **6** | Full matrix — `global-ux-high-frequency.spec.ts` (2026-12-11: 6/6 pass)       |
| LayoutSweepVerified† | **148** paths | Representative 3-viewport sweeps — deduped across panel + branch route suites |
| **Total reviewed**   |       **215** | **Pending static review: 0**                                                  |

†**LayoutSweepVerified** is route-level layout evidence (`ROUTE_SWEEP_VIEWPORTS`), not the product-ledger **ResponsiveCertified** full matrix. Five branch-static routes skipped (export/context/binary). **Owner settings:** legacy `/owner/settings` only 301s to a non-existent `/management/settings`; panel sweeps must use **`/management/company/settings`** after `management.company` context (not the legacy URL). Dynamic `{id}` routes: **`storage/app/e2e/certification-route-fixtures.json`** (**89** resolved / **8** blocked / **5** N/A of **102** templates). See `sweep-execution-2026-12-11.json` and `sweep-execution-2026-12-11-dynamic.json`.

### Machine counts (ledger — no estimates)

| Metric                                                      |            Count | Source                                                                                                   |
| ----------------------------------------------------------- | ---------------: | -------------------------------------------------------------------------------------------------------- |
| Corrected                                                   |           **23** | `product-screen-inventory.json` rows with `review_status: Corrected`                                     |
| Reviewed                                                    |          **186** | Same ledger                                                                                              |
| BrowserVerified                                             |            **6** | Same ledger                                                                                              |
| **ResponsiveCertified** (full PO matrix per product screen) |            **6** | **Not claimed globally** — only `BrowserVerified` rows; **209** ledger screens lack full-matrix evidence |
| Dynamic route fixtures                                      | **89** / **102** | `e2e:export-certification-route-fixtures`                                                                |

**Prior cumulative (before this completion batch):** **~42** screen groups (UX-R-00 … UX-R-18 in earlier reports).  
**This batch reviewed:** **173** additional ledger rows (`215 − 42`).  
**Material corrections this batch:** billing invoices/archived/payments → `AppIndexPage`; branch/owner support → `MySupportTicketsIndex`; admin support register chrome; LR header Quick Add; Partload addon row add link.

### Prior batch IDs (retained for traceability)

| ID         | Screen(s)                                                                        | Status               |
| ---------- | -------------------------------------------------------------------------------- | -------------------- |
| UX-R-00    | App shell (topbar, sidebar, Cmd+K palette)                                       | Reviewed + corrected |
| UX-R-01    | `branch/dashboard`                                                               | BrowserVerified      |
| UX-R-02    | `branch/lorry-receipts/index`, `broker/lorry-hires/index`                        | Corrected            |
| UX-R-03    | `branch/lorry-receipts/show`, `broker/lorry-hires/show`, voucher payment dialogs | Reviewed + corrected |
| UX-R-04    | Partload `bilties/show` + forms, `challans/challan-form`                         | Corrected            |
| UX-R-05    | `branch/enquiries/show` (booking), `branch/trips/expenses`                       | Reviewed + corrected |
| UX-R-06    | `broker/vouchers/index` (register filters)                                       | Corrected            |
| UX-R-07–18 | Billing, support, audit, accounting ledger, challan CTA (see global UX report)   | Corrected / Reviewed |

Full per-screen rows: `product-screen-inventory.json`.

## Module breakdown (product ledger)

| Module                                                         | Screens | Register pattern (typical)            |
| -------------------------------------------------------------- | ------: | ------------------------------------- |
| Admin (platform)                                               |      27 | Mixed `PageShell` + registers         |
| CRM                                                            |       8 | Mixed                                 |
| Broker                                                         |      18 | `AppIndexPage` on operational indexes |
| Partload                                                       |      24 | `AppIndexPage` + hub show pages       |
| OwnFleet / shared LR (`branch/lorry-receipts`, `branch/trips`) |      11 | Registers + `lr-form` identity        |
| Billing (`branch/invoices`, `branch/payments`)                 |       3 | **Corrected** → `AppIndexPage`        |
| Masters (`branch/masters/*`)                                   |      25 | Mostly `AppIndexPage`                 |
| Fleet (`branch/fleet/*`)                                       |      17 | `AppIndexPage`                        |
| Accounting                                                     |      21 | Mostly `AppIndexPage`                 |
| Enquiry                                                        |       4 | `AppIndexPage` on index               |
| Owner                                                          |      17 | Owner shell                           |
| Subscription (owner)                                           |      11 | Owner shell                           |
| Support                                                        |      13 | **Corrected** ticket indexes          |
| Audit                                                          |       4 | Admin compact chrome                  |
| Auth                                                           |       3 | Fortify                               |
| Config (`settings/*`)                                          |       2 | Profile / security                    |
| Workspace                                                      |       3 | Selectors                             |
| Shell (`branch/dashboard` + app shell)                         |       2 | Reviewed / BrowserVerified            |
| Notifications                                                  |       1 | —                                     |
| Public `welcome`                                               |       1 | —                                     |

## Viewport matrix

Check each screen at Mobile 390, Tablet 768, Laptop 1280, Office 1366, Desktop 1440, Wide 1920. **BrowserVerified** applies only to the six high-frequency targets in `high-frequency-targets.ts` (10 viewports). **LayoutSweepVerified** routes use mobile 390, tablet 1024, desktop 1920 only. All other **Reviewed** ledger rows remain static inspection unless evidence exists under `storage/app/e2e/global-ux-certification/`.

### Executed browser sweeps (2026-12-11, local demo)

| Suite                    | Spec                               |   Paths | Pass | Skip | Viewports          |
| ------------------------ | ---------------------------------- | ------: | ---: | ---: | ------------------ |
| High frequency           | `global-ux-high-frequency.spec.ts` |       6 |    6 |    0 | Full matrix (10)   |
| Panel + owner            | `global-ux-panel-sweep.spec.ts`    |      41 |   40 |    1 | Representative (3) |
| Branch static            | `global-ux-route-sweep.spec.ts`    |     106 |  101 |    5 | Representative (3) |
| **Deduped layout paths** | —                                  | **148** |    — |    — | —                  |

Deferred route inventory groups (no run this session): `dynamic` **102**, `authenticated-static` **32**, `download` **27**, `fragment` **6**, `public` **5**, `public-auth` **1** — see sweep execution JSON.

Evidence: `storage/app/e2e/global-ux-certification/` + `results/latest.json` (last finalized suite: branch route sweep).

## Not certified globally

**Reviewed ≠ ResponsiveCertified.** Do not mark UX-08 Done for the whole application from this inventory alone.

## Remaining P2 backlog

1. Migrate remaining admin `PageShell` list pages (communication*, CRM leads index, direct payments) to `AppIndexPage` when PO prioritizes.
2. Broader `NumericInput` on uncontrolled trip / main-challan form-post amounts.
3. Playwright viewport passes per module (dynamic `{id}` routes need fixture IDs).
4. Admin / owner audit list pages — align compact chrome with `admin/audit/index`.
