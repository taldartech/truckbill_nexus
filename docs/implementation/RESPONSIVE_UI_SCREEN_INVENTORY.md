# Responsive UI Screen Inventory

**Baseline HEAD:** `9c358c96337cc7be668fbc84088a4efa4bf74423` (inventory re-derived this batch)  
**Status:** Partial — module counts reconciled; selective code-review corrections landed; full viewport matrix open.

## Reconciled counts

| Metric                                             |   Count | Method                                                                                                                             |
| -------------------------------------------------- | ------: | ---------------------------------------------------------------------------------------------------------------------------------- |
| Page files (`resources/js/pages/**/*.tsx`)         | **234** | `find` (unchanged)                                                                                                                 |
| Unique Inertia page components                     | **204** | `Inertia::render('…')` across `app/` + Fortify views                                                                               |
| **Routed screens** (screen id = HTTP route + page) | **215** | Laravel `Route` list + reflection on controller actions (+ Fortify auth GETs)                                                      |
| Non-routed page modules (forms, print, partials)   | **~30** | Page files not mounted as a sole route target (e.g. `lr-form`, `partload-bilty-form`, `main-challan-form`, job-card print layouts) |

Notes:

- Prior “~206” routed screens was an explore estimate; **215** is the current tree (includes `welcome`, workspace selectors, notifications, capability-blocked).
- **Do not** count routed screens and page files as the same number — registers share one page component across index/create/show routes.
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

**This batch:** 10 newly reviewed screen groups, **8** with corrections (+ 1 shared component lifting 2 screens).  
**Cumulative reviewed (unique):** **~40** routed screens / groups. **Pending review:** **~175** routed screens.  
**Cumulative corrected:** **~24** (prior ~16 + ~8 this batch). Browser viewport **certified:** still partial (Dashboard only).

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

`storage/app/e2e/global-ux-certification/` (Playwright dashboard deep-link spec).

## Not certified

Screens marked **Inventory** or reviewed only via code inspection are **not** viewport-certified. Do not mark UX-08 Done for the whole application from this inventory alone.

## Remaining P2 backlog (high frequency)

1. Migrate remaining `PageShell` + nested `FormSection` list pages (admin communication*, CRM leads index, direct payments index, etc.) to `AppIndexPage` where operational.
2. Broader `NumericInput` on uncontrolled trip / main-challan form-post amounts.
3. Playwright viewport passes per module (Broker settle path, Partload create chain).
4. Admin / owner audit list pages — align compact chrome with `admin/audit/index`.
