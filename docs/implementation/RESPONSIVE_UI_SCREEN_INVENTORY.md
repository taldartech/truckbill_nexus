# Responsive UI Screen Inventory

**Baseline HEAD:** `dbee74d516a7a0d57a2d9ba82e3ceda28efd1b35` (inventory re-derived 2026-12-11)  
**Status:** Partial — machine counts reconciled; selective code-review corrections landed; full viewport matrix open.

## Reconciled counts

| Metric                                            |   Count | Method                                                                                                           |
| ------------------------------------------------- | ------: | ---------------------------------------------------------------------------------------------------------------- |
| Page files (`resources/js/pages/**/*.tsx`)        | **235** | `node tests/e2e/certification/global-ux/scripts/count-screen-inventory.mjs` (+1 vs prior: shared/module partial) |
| Unique Inertia page components                    | **204** | Static `Inertia::render('…')` across `app/` (unchanged)                                                          |
| **Product screen ledger** (UX certification unit) | **215** | Module table below — distinct user-facing screen identities (not raw GET cardinality)                            |
| Non-routed page modules (forms, print, partials)  |  **31** | Page files with no matching `Inertia::render` basename                                                           |
| GET routes (Playwright inventory)                 | **313** | `php artisan route:list --json` → `route-inventory.json`                                                         |
| Page-capable GET routes (e2e harness)             | **280** | Excludes `download` + `fragment` sweep tiers only (still includes `{id}` dynamic rows)                           |

Machine snapshot: `tests/e2e/certification/global-ux/screen-inventory-summary.json`.

Notes:

- **215 ≠ 280:** The ledger counts PO-visible screens (owner SPA leaves, Fortify auth, capability-blocked pages). The harness counts every qualifying GET, including each dynamic `{id}` pattern once.
- **235 ≠ 204:** One page component serves many routes; **31** files are partials (LR form, print layouts, hire sections, etc.).
- **Do not** add product ledger + page files + GET routes — different units.
- Excludes Inertia DevTools and non–user-facing internals.

## Module breakdown (routed screens)

| Module                                                         | Screens | Register / index pattern                   |
| -------------------------------------------------------------- | ------: | ------------------------------------------ |
| Admin (platform)                                               |      27 | Mixed `PageShell` + registers              |
| CRM                                                            |       8 | Mixed                                      |
| Broker                                                         |      18 | Mostly `AppIndexPage`                      |
| Partload                                                       |      24 | Mostly `AppIndexPage`                      |
| OwnFleet / shared LR (`branch/lorry-receipts`, `branch/trips`) |      11 | Registers reviewed (prior batch)           |
| Billing (`branch/invoices`, `branch/payments`, FTL form)       |       3 | **Corrected this batch** → register chrome |
| Masters (`branch/masters/*`)                                   |      25 | Mostly `AppIndexPage`                      |
| Fleet (`branch/fleet/*`)                                       |      17 | `AppIndexPage`                             |
| Accounting                                                     |      21 | Mostly `AppIndexPage`                      |
| Enquiry                                                        |       4 | `AppIndexPage` on index                    |
| Owner                                                          |      17 | Owner shell                                |
| Subscription (owner)                                           |      11 | Owner shell                                |
| Support                                                        |      13 | **Partially corrected** (ticket indexes)   |
| Audit                                                          |       4 | Admin compact chrome (partial)             |
| Auth                                                           |       3 | Fortify                                    |
| Config (`settings/*`)                                          |       2 | Profile / security                         |
| Workspace                                                      |       3 | Selectors                                  |
| Shell (`branch/dashboard`)                                     |       1 | Reviewed (prior)                           |
| Notifications                                                  |       1 | —                                          |
| Public `welcome`                                               |       1 | —                                          |

## Review status legend

| Status        | Meaning                                                                                          |
| ------------- | ------------------------------------------------------------------------------------------------ |
| **Reviewed**  | Code inspection for layout, hierarchy, and shared patterns (not browser viewport certification). |
| **Corrected** | Material UX fix landed this batch or a named prior batch.                                        |
| **Inventory** | Listed only; no review claim.                                                                    |
| **Certified** | Viewport evidence on file (still only Dashboard partial).                                        |

## Cumulative review ledger (do not double-count)

**Prior cumulative (~30 screens, batches through GLOBAL_UX_CERTIFICATION_REPORT):**

| ID      | Screen(s)                                                                        | Status               |
| ------- | -------------------------------------------------------------------------------- | -------------------- |
| UX-R-00 | App shell (topbar, sidebar, Cmd+K palette)                                       | Reviewed + corrected |
| UX-R-01 | `branch/dashboard`                                                               | Reviewed + corrected |
| UX-R-02 | `branch/lorry-receipts/index`, `broker/lorry-hires/index`                        | Reviewed + corrected |
| UX-R-03 | `branch/lorry-receipts/show`, `broker/lorry-hires/show`, voucher payment dialogs | Reviewed + corrected |
| UX-R-04 | Partload `bilties/show` + forms, `challans/challan-form`                         | Reviewed + corrected |
| UX-R-05 | `branch/enquiries/show` (booking), `branch/trips/expenses`                       | Reviewed + corrected |
| UX-R-06 | `broker/vouchers/index` (register filters)                                       | Reviewed + corrected |

## This batch — new reviews (code inspection unless noted)

| ID      | Route / page                                                                      | Review           | Corrected                                                 |
| ------- | --------------------------------------------------------------------------------- | ---------------- | --------------------------------------------------------- |
| UX-R-07 | `branch/invoices/index`                                                           | Yes              | Register layout (`AppIndexPage`); filters in toolbar band |
| UX-R-08 | `branch/invoices/archived`                                                        | Yes              | Same register pattern + pagination retained               |
| UX-R-09 | `branch/payments/index`                                                           | Yes              | Register layout; metrics in filter band                   |
| UX-R-10 | `branch/support/tickets/index`                                                    | Yes              | Shared `MySupportTicketsIndex` + empty state              |
| UX-R-11 | `owner/support/tickets/index`                                                     | Yes              | Shared component (with UX-R-10)                           |
| UX-R-12 | `admin/support/tickets/index`                                                     | Yes              | Register layout + filter row                              |
| UX-R-13 | `admin/audit/index`                                                               | Yes              | `PageShell` compact chrome                                |
| UX-R-14 | `broker/vouchers/edit`                                                            | Yes              | `NumericInput` on payment amount                          |
| UX-R-15 | Partload registers (`inwards/index`, `challans/index`, `delivery-receipts/index`) | Yes (pattern OK) | No change                                                 |
| UX-R-16 | `accounting/vouchers/index`                                                       | Yes (pattern OK) | No change                                                 |
| UX-R-17 | `accounting/vouchers/create`, `accounting/opening-balances/create`                | Yes              | `SearchableLedgerSelect` on GL lines (global UX batch)    |
| UX-R-18 | Partload `challans/show` primary CTA                                              | Yes              | `PartloadPrimaryOperationResolver` (reconstruction)       |

**Prior batch:** 10 newly reviewed screen groups, **8** with corrections (+ 1 shared component lifting 2 screens).  
**This batch (global UX):** **2** newly reviewed groups, **2** corrected (accounting ledger + challan CTA already in tree).  
**Cumulative reviewed (unique):** **~42** product screens / groups. **Pending review:** **~173** (`215 − 42`).  
**Cumulative corrected:** **~26**. Browser viewport **certified:** partial (dashboard high-frequency matrix + route/panel sweeps when demo e2e runs).

## Viewport matrix

Check each screen below at these widths. Pass means the primary action is reachable, the form or table does not clip required fields, and focus is visible. Horizontal scroll is acceptable only inside a data table, not on the page shell.

| Token   | Width × height | What to look at                                    | Dashboard status                |
| ------- | -------------: | -------------------------------------------------- | ------------------------------- |
| Mobile  |      390 × 844 | Topbar Search, stacked metrics, no page overflow   | Evidence pending Playwright run |
| Tablet  |     768 × 1024 | Two-column metrics, sidebar collapsed or icon rail | Open                            |
| Laptop  |     1280 × 720 | Sidebar + content; filter wrap                     | Open                            |
| Office  |     1366 × 768 | Metric grid + attention cards                      | Evidence pending Playwright run |
| Desktop |     1440 × 900 | Full width alignment                               | Open                            |
| Wide    |    1920 × 1080 | No empty-skeleton stretch abuse                    | Open                            |

Also spot-check 200% zoom on bilty show and one create form. Status must not depend on colour alone.

## High-frequency workflows (summary)

| Workflow                     | Key screens                           | Review status            | Corrections                                                    |
| ---------------------------- | ------------------------------------- | ------------------------ | -------------------------------------------------------------- |
| Shell                        | Topbar + sidebar                      | Reviewed                 | Cmd+K palette                                                  |
| Dashboard                    | `branch/dashboard`                    | Reviewed                 | Clickable metrics                                              |
| Broker                       | Bilty, hire, vouchers                 | Reviewed                 | Filters, NumericInput (voucher edit this batch)                |
| OwnFleet                     | Dashboard → trip links                | Reviewed                 | Metric deep links                                              |
| Partload                     | Bilty show + registers                | Reviewed / inventory mix | `primaryOperation` on bilty show (prior); registers pattern OK |
| Enquiry                      | Index, show, conversion               | Partial                  | Booking NumericInput (prior)                                   |
| Billing                      | Invoices, payments, archived          | **Reviewed this batch**  | Register chrome                                                |
| Registers                    | Bilty + hire indexes                  | Reviewed                 | Filter UI                                                      |
| Support                      | Branch / owner / admin ticket indexes | **Reviewed this batch**  | Shared register component                                      |
| Masters / Fleet / Accounting | Index registers                       | Mostly inventory         | Already on `AppIndexPage` where migrated                       |

## Evidence location

`storage/app/e2e/global-ux-certification/` — high-frequency matrix, branch static route sweep (`global-ux-route-sweep.spec.ts`), admin + owner panel sweep (`global-ux-panel-sweep.spec.ts`, demo-gated).

## Not certified

Screens marked **Inventory** or reviewed only via code inspection are **not** viewport-certified. Do not mark UX-08 Done for the whole application from this inventory alone.

## Remaining P2 backlog (high frequency)

1. Migrate remaining `PageShell` + nested `FormSection` list pages (admin communication*, CRM leads index, direct payments index, etc.) to `AppIndexPage` where operational.
2. Broader `NumericInput` on uncontrolled trip / main-challan form-post amounts.
3. Playwright viewport passes per module (Broker settle path, Partload create chain).
4. Admin / owner audit list pages — align compact chrome with `admin/audit/index`.
