# Global Page UI/UX Improvement Register

**Assignment:** Complete page-by-page UI/UX and responsive design  
**Phase 11:** Not started  
**Push:** None  
**Inventory:** 216 unique product screens (`tests/e2e/certification/global-ux/product-screen-inventory.json`)  
**CI #253 recovery:** `docs/implementation/CI_253_RECOVERY_REGISTER.md` (HEAD includes `bf1d6911`)

Shared design-system changes do **not** count as independent page review. Page-level status requires open-in-browser UX review.

Status values: **Improved** · **Verified — No Changes Required** · **Responsive Certified (layout only)** · **Pending**

## Coverage snapshot

| Metric                                                            | Count |
| ----------------------------------------------------------------- | ----: |
| Unique product screens                                            |   216 |
| Page-level UI/UX reviews completed                                |    91 |
| Corrected at page level                                           |    74 |
| Verified without changes                                          |    17 |
| Owner Panel layout 10-viewport certified (re-verified 2026-12-14) |    22 |
| Admin-static + owner panel sweep Passed (2026-12-14)              |    56 |
| High-frequency full 10-viewport certified (2026-12-14)            |     6 |
| Branch-static route sweep Passed (2026-12-14 serial)              |   100 |
| Partload dynamic sweep Passed (2026-12-14 serial)                 |    11 |
| Remaining page-level cycles                                       |   125 |

## Owner Panel — responsive layout evidence

Source (re-verified): `storage/app/e2e/global-ux-certification/results/panel-sweep-2026-12-14T02-08-31-361Z.json`  
Prior: `panel-sweep-2026-12-13T20-00-06-473Z.json` · suitePass true · 56 Passed (admin-static + owner leaves) · high-frequency: `high-frequency-2026-12-14T02-07-13-023Z.json` (6 Passed × 10 viewports) · branch-static serial: `route-sweep-2026-12-14T02-26-25-591Z.json` (100 Passed / 4 NotApplicable / 0 Failed)

Responsive certification does **not** close page-specific UX review for these routes.

| Route                               | Responsive | Page-level UX |
| ----------------------------------- | ---------- | ------------- |
| `/management/companies`             | Yes (10)   | Improved      |
| `/management/branches`              | Yes (10)   | Improved      |
| `/management/users`                 | Yes (10)   | Improved      |
| `/management/subscriptions`         | Yes (10)   | Improved      |
| `/management/support/tickets`       | Yes (10)   | Improved      |
| `/management/company/settings`      | Yes (10)   | Pending       |
| `/management/audit`                 | Yes (10)   | Improved      |
| `/management/print-configuration`   | Yes (10)   | Pending       |
| `/management/subscription`          | Yes (10)   | Improved      |
| `/management/subscription/credits`  | Yes (10)   | Pending       |
| `/management/subscription/invoices` | Yes (10)   | Pending       |
| `/management/subscription/payments` | Yes (10)   | Pending       |
| `/management/subscription/purchase` | Yes (10)   | Pending       |
| `/management/company/audit`         | Yes (10)   | Pending       |
| `/management/company/branches`      | Yes (10)   | Pending       |
| `/management/company/users`         | Yes (10)   | Pending       |
| `/settings/profile`                 | Yes (10)   | Improved      |
| `/settings/security`                | Yes (10)   | Improved      |
| `/settings/appearance`              | Yes (10)   | Improved      |
| `/notifications`                    | Yes (10)   | Pending       |
| `/workspace`                        | Yes (10)   | Pending       |
| `/dashboard`                        | Yes (10)   | Improved      |
| `/management`                       | Yes (10)   | Improved      |

## Page-level reviews

| Screen                    | Route                               | UI Issues                    | UX Issues                | Corrections                                        | Browser Verified | Responsive Verified | Status                         |
| ------------------------- | ----------------------------------- | ---------------------------- | ------------------------ | -------------------------------------------------- | ---------------- | ------------------- | ------------------------------ |
| Login                     | `/login`                            | Loose card padding           | Long description         | Compact auth card                                  | Yes (desktop)    | Pending             | Improved                       |
| Branch Dashboard          | `/operations`                       | Oversized KPIs               | Extra vertical space     | Compact MetricCard                                 | Yes (desktop)    | Pending             | Improved                       |
| Owner home                | `/management`                       | Large metric gaps            | Long intro               | Compact MetricCard                                 | Yes (desktop)    | Pending             | Improved                       |
| Owner company dashboard   | `/management/companies/{company}`   | Large metric gaps            | Same                     | Tighter grid                                       | Pending          | Pending             | Improved                       |
| Bilty register            | `/lorry-receipts`                   | Loose cells; rigid dates     | Filter overflow          | Tighter table; fluid dates                         | Yes (desktop)    | Pending             | Improved                       |
| Bilty create              | `/lorry-receipts/create`            | Gradient LRF heads           | Full-page Back           | Solid heads; Inertia Back                          | Yes (desktop)    | Pending             | Improved                       |
| Lorry Hire register       | `/broker/lorry-hires`               | Loose register chrome        | —                        | Compact table/filters                              | Yes (desktop)    | Pending             | Improved                       |
| Day Book                  | `/accounting/vouchers`              | Loose register chrome        | —                        | Compact table/filters                              | Yes (desktop)    | Pending             | Improved                       |
| Parties register          | `/parties`                          | Redundant subtitle           | —                        | Title = Parties                                    | Yes (desktop)    | Pending             | Improved                       |
| Party create              | `/parties/create`                   | Loose AppFormCard            | —                        | Denser AppFormPage shell                           | Yes (desktop)    | Pending             | Improved                       |
| Vehicles register         | `/vehicles`                         | Missing ownership/status     | Filter UX incomplete     | Wired Ownership + Status filters                   | Yes (desktop)    | Pending             | Improved                       |
| Vehicle create            | `/vehicles/create`                  | Inherited form density       | —                        | LRF + form shell denser                            | Yes (desktop)    | Pending             | Improved                       |
| Drivers register          | `/drivers`                          | —                            | —                        | Meets compact register pattern                     | Yes (desktop)    | Pending             | Verified — No Changes Required |
| Stations register         | `/stations`                         | —                            | —                        | Meets compact register pattern                     | Yes (desktop)    | Pending             | Verified — No Changes Required |
| Bank/Cash register        | `/bank-cash`                        | —                            | —                        | Meets compact register pattern                     | Yes (desktop)    | Pending             | Verified — No Changes Required |
| Goods types               | `/goods-types`                      | Redundant description        | —                        | Removed catalogue description strip                | Yes (desktop)    | Pending             | Improved                       |
| Expense categories        | `/expense-categories`               | Redundant description        | —                        | Removed catalogue description strip                | Yes (desktop)    | Pending             | Improved                       |
| Truck types               | `/truck-types`                      | Redundant description        | —                        | Removed catalogue description strip                | Yes (desktop)    | Pending             | Improved                       |
| Tyre layouts              | `/tyre-layouts`                     | Redundant intro banner       | —                        | Removed axle intro strip                           | Yes (desktop)    | Pending             | Improved                       |
| Package types             | `/package-types`                    | Redundant description        | —                        | Shared catalogue-type fix                          | Pending          | Pending             | Improved                       |
| Document types            | `/document-types`                   | Redundant description        | —                        | Shared catalogue-type fix                          | Pending          | Pending             | Improved                       |
| Enquiries register        | `/enquiries`                        | —                            | —                        | Meets compact register pattern                     | Yes (desktop)    | Pending             | Verified — No Changes Required |
| Enquiry detail            | `/enquiries/{id}`                   | Bare number title; loose     | Unclear document id      | “Enquiry N” title; denser header                   | Yes (desktop)    | Pending             | Improved                       |
| Voucher Payments          | `/broker/vouchers`                  | —                            | —                        | Meets compact register pattern                     | Yes (desktop)    | Pending             | Verified — No Changes Required |
| Book Balance              | `/broker/transporter-balances`      | —                            | —                        | Meets compact register pattern                     | Yes (desktop)    | Pending             | Verified — No Changes Required |
| Bilty detail              | `/lorry-receipts/{id}`              | Duplicate Record Info        | Repeated identity        | Show linkage only when non-duplicate               | Yes (desktop)    | Pending             | Improved                       |
| Manage Expenses           | `/trips/{id}/expenses`              | Redundant section descs      | Subtitle restates        | Removed subtitle + section descs                   | Yes (desktop)    | Pending             | Improved                       |
| Trip workspace            | `/trips/{id}`                       | Next actions + Record Info   | Duplicate actions        | Removed banner + Record Info card                  | Yes (desktop)    | Pending             | Improved                       |
| Multi-point route         | `/trips/{id}/multi-point`           | Nested trip-detail card      | Repeated context         | Compact status line; drop nested card              | Yes (desktop)    | Pending             | Improved                       |
| Bilty register (OwnFleet) | `/lorry-receipts`                   | workflow_context unwired     | Pagination drops filters | Workflow select + query persistence                | Yes (desktop)    | Pending             | Improved                       |
| Fleet Reports             | `/fleet/reports`                    | Long intro strip             | vehicle_id unwired       | Dropped intro; wired vehicle_id                    | Pending          | Pending             | Improved                       |
| Tyres register            | `/fleet/tyres`                      | Oversized title              | —                        | Title → Tyres                                      | Yes (desktop)    | Pending             | Improved                       |
| Batteries register        | `/fleet/batteries`                  | Long title + intro           | —                        | Title → Batteries; removed intro                   | Yes (desktop)    | Pending             | Improved                       |
| Maintenance register      | `/fleet/maintenance`                | Long title + intro           | —                        | Title → Maintenance; removed intro                 | Yes (desktop)    | Pending             | Improved                       |
| Vehicle Documents         | `/fleet/documents`                  | —                            | —                        | Meets compact register pattern                     | Yes (desktop)    | Pending             | Verified — No Changes Required |
| Customer Invoices         | `/invoices`                         | Free-text status filters     | Hard to filter           | Payment/Invoice status selects                     | Yes (desktop)    | Pending             | Improved                       |
| Delivery Receipt show     | `/partload/delivery-receipts/{id}`  | Duplicate Private mark/Basis | —                        | Removed duplicate field pair                       | Pending          | Pending             | Improved                       |
| Partload Bilty register   | `/partload/bilties`                 | Search flex-1 overflow       | Filter wrap              | Fixed search width w-52                            | Yes (desktop)    | Pending             | Improved                       |
| Partload Bilty form       | `/partload/bilties/create`          | Redundant section descs      | Subtitle restates        | Removed subtitle + descriptions                    | Pending          | Pending             | Improved                       |
| Partload Challans         | `/partload/challans`                | Search full-width            | —                        | Search `h-9 w-52`                                  | Yes (desktop)    | Pending             | Improved                       |
| Challan form              | `/partload/challans/create`         | Redundant section descs      | —                        | Removed description props                          | Pending          | Pending             | Improved                       |
| Main Challans             | `/partload/main-challans`           | Search full-width            | —                        | Search `h-9 w-52`                                  | Pending          | Pending             | Improved                       |
| Main Challan form         | `/partload/main-challans/create`    | Redundant section descs      | —                        | Removed description props                          | Pending          | Pending             | Improved                       |
| Inward create             | `/partload/inwards/create`          | Legacy intro copy            | —                        | Removed implementation language                    | Pending          | Pending             | Improved                       |
| Delivery Receipts index   | `/partload/delivery-receipts`       | Search width                 | —                        | Search `h-9 w-52`                                  | Pending          | Pending             | Improved                       |
| Loading Report            | `/partload/loading-reports/create`  | Head/title mismatch          | —                        | Aligned Head title                                 | Pending          | Pending             | Improved                       |
| Partload Reports          | `/partload/reports`                 | Description strip            | —                        | Removed report description strip                   | Pending          | Pending             | Improved                       |
| Companies                 | `/management/companies`             | Long PageShell desc          | —                        | Removed restating description                      | Yes (desktop)    | Layout only (10)    | Improved                       |
| Subscriptions             | `/management/subscriptions`         | Long PageShell desc          | —                        | Removed restating description                      | Pending          | Layout only (10)    | Improved                       |
| Support tickets (owner)   | `/management/support/tickets`       | Restating description        | —                        | Removed description                                | Pending          | Layout only (10)    | Improved                       |
| All users                 | `/management/users`                 | Long PageShell desc          | —                        | Removed restating description                      | Pending          | Layout only (10)    | Improved                       |
| Owner home                | `/management`                       | Long intro                   | —                        | Already compact metrics; drop desc                 | Yes (desktop)    | Layout only (10)    | Improved                       |
| Spare Parts               | `/fleet/spare-parts`                | Catalogue title verbose      | —                        | Title → Spare Parts                                | Yes (desktop)    | Pending             | Improved                       |
| Purchases                 | `/fleet/purchases`                  | Verbose register title       | —                        | Title → Purchases; search `h-9 w-52`               | Yes (desktop)    | Pending             | Improved                       |
| Customer Receipts         | `/payments`                         | Long title; money cols       | —                        | Title → Receipts; right-align money                | Yes (desktop)    | Pending             | Improved                       |
| Stock Register            | `/fleet/stock-register`             | Verbose title; filter wrap   | —                        | Compact title + fixed filter widths                | Yes (desktop)    | Pending             | Improved                       |
| Stores                    | `/fleet/stores`                     | Verbose chrome               | —                        | Title → Stores; search `h-9 w-52`                  | Yes (desktop)    | Pending             | Improved                       |
| Stock Transfers           | `/fleet/stock-transfers`            | Verbose chrome               | —                        | Filter selects `h-9 w-52`                          | Yes (desktop)    | Pending             | Improved                       |
| Stock Adjustments         | `/fleet/stock-adjustments`          | Verbose chrome               | —                        | Tightened register chrome                          | Pending          | Pending             | Improved                       |
| Trial Balance             | `/accounting/reports/trial-balance` | Money cols left-aligned      | —                        | Right-align monetary columns                       | Yes (desktop)    | Pending             | Improved                       |
| Accounting reports set    | `/accounting/reports/*`             | Money alignment / intros     | —                        | Right-align; drop restating copy                   | Yes (desktop)    | Pending             | Improved                       |
| Ledgers                   | `/accounting/ledgers`               | Minor chrome                 | —                        | Title → Ledgers; statement amounts right           | Yes (desktop)    | Pending             | Improved                       |
| Accounting workspace      | `/accounting`                       | Fallback restating desc      | —                        | Keep FY label only                                 | Yes (desktop)    | Pending             | Improved                       |
| Support tickets (branch)  | `/support/tickets`                  | Restating description        | —                        | Removed description strip                          | Pending          | Pending             | Improved                       |
| Companies (admin)         | `/admin/companies`                  | Restating PageShell intro    | —                        | Kept remark requirement only                       | Pending          | Pending             | Improved                       |
| Platform Audit            | `/admin/audit`                      | Restating PageShell intro    | —                        | Kept secrets-redaction warning                     | Pending          | Pending             | Improved                       |
| Roles & permissions       | `/admin/roles`                      | Restating intros             | —                        | Kept Super Admin protection note                   | Pending          | Pending             | Improved                       |
| Communication templates   | `/admin/communication-templates`    | Restating description        | —                        | Removed description                                | Pending          | Pending             | Improved                       |
| Communication providers   | `/admin/communication-providers`    | Restating description        | —                        | Removed description; kept sandbox line             | Pending          | Pending             | Improved                       |
| Communication deliveries  | `/admin/communication-deliveries`   | Restating description        | —                        | Removed description; kept usage figures            | Pending          | Pending             | Improved                       |
| Billing profiles          | `/admin/billing-profiles`           | Restating description        | —                        | Removed description                                | Pending          | Pending             | Improved                       |
| Settings profile          | `/settings/profile`                 | Restating section intro      | —                        | Kept email-administration warning                  | Yes (desktop)    | Layout only (10)    | Improved                       |
| Settings security         | `/settings/security`                | Restating section intro      | —                        | Removed password boilerplate                       | Yes (desktop)    | Layout only (10)    | Improved                       |
| Settings appearance       | `/settings/appearance`              | Restating section intro      | —                        | Removed description                                | Yes (desktop)    | Layout only (10)    | Improved                       |
| Forgot password           | `/forgot-password`                  | —                            | —                        | Reset-link instruction kept                        | Pending          | Pending             | Verified — No Changes Required |
| Reset password            | `/reset-password/{token}`           | Redundant description        | —                        | Removed filler description                         | Pending          | Pending             | Improved                       |
| Broker reports            | `/broker/reports`                   | Description strip            | —                        | Removed report description strip                   | Yes (desktop)    | Pending             | Improved                       |
| High-freq dashboard       | `/operations`                       | —                            | —                        | Full 10-viewport matrix                            | Yes              | Yes (10)            | Responsive Certified           |
| High-freq bilty create    | `/lorry-receipts/create`            | —                            | —                        | Full 10-viewport matrix                            | Yes              | Yes (10)            | Responsive Certified           |
| High-freq challan create  | `/partload/challans/create`         | —                            | —                        | Full 10-viewport matrix                            | Yes              | Yes (10)            | Responsive Certified           |
| High-freq invoice show    | `/broker/invoices/{id}`             | —                            | —                        | Full 10-viewport matrix                            | Yes              | Yes (10)            | Responsive Certified           |
| High-freq parties         | `/parties`                          | —                            | —                        | Full 10-viewport matrix                            | Yes              | Yes (10)            | Responsive Certified           |
| High-freq vehicles        | `/vehicles`                         | —                            | —                        | Full 10-viewport matrix                            | Yes              | Yes (10)            | Responsive Certified           |
| Remaining product screens | —                                   | —                            | —                        | Continues remaining admin surfaces and full matrix | Pending          | Pending             | Pending                        |
