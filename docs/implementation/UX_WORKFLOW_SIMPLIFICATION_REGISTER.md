# UX Workflow Simplification Register

**Baseline HEAD:** `0ac1262bdd6d71f65dda3b49eb8fdaa5a847a58a`  
**Scope:** UX foundation only. Phase 11 is not started.  
**Status values:** Planned / In progress / Done.

## Screen inventory

| Source                                |     Count | Notes                                                                   |
| ------------------------------------- | --------: | ----------------------------------------------------------------------- |
| Page files under `resources/js/pages` |       235 | `screen-inventory-summary.json` (2026-12-11).                           |
| Unique Inertia page components        |       204 | Static `Inertia::render` inventory.                                     |
| Product screen ledger                 |       215 | Distinct user-facing screens — see `RESPONSIVE_UI_SCREEN_INVENTORY.md`. |
| Non-routed page partials              |        31 | Forms, print layouts, shared section modules.                           |
| GET routes (e2e harness)              | 313 / 280 | Raw / page-capable (excludes download+fragment).                        |

Print, auth, and admin catalogue pages are inside the page-file count. The correction backlog below is limited to high-frequency branch operations.

## How the click estimates were counted

These are **estimated** code-path counts, not timed user studies.

- An **action click** opens a page, dialog, or confirmation. Keystrokes inside fields are not counted.
- A **page transition** is an Inertia visit to another URL. A dialog that stays on the same URL is 0 transitions.
- The happy path assumes one consignment, the user is already inside the branch workspace, entitlements are on, and validation passes.
- Ranges cover an optional extra dialog the code already has (memo/POD, draft challan versus dispatch-on-save).

## High-frequency workflows (before)

### Broker — Bilty create → Hire → Voucher → Deliver → Invoice → Payment

Code path: dashboard or Bilty register → `lorry-receipts/create` + `BiltyConfirmationDialog` → bilty show → hire create + `LorryHireConfirmationDialog` → hire show. Voucher Payment and Mark as Delivered are dialogs on the hire show (`preserveScroll` on the voucher submit). Invoice is `primaryOperation.invoice_create_url` from the bilty, then Receive Payment on the invoice show. Dashboard metric cards for “Bilty awaiting Hire” and “Open Lorry Hires” are not links. The broker overview builds a market-ownership register URL that the dashboard does not render.

| Step     | Estimated action clicks | Estimated page transitions | What the code does today                                                         |
| -------- | ----------------------: | -------------------------: | -------------------------------------------------------------------------------- |
| Bilty    |                       3 |                          2 | Open create, review, confirm. Lands on show.                                     |
| Hire     |                       3 |                          2 | Show action `create_lorry_hire`, review, confirm.                                |
| Voucher  |                       3 |                          0 | “Voucher Payment” dialog on the hire show, then confirm.                         |
| Deliver  |                     2–4 |                          0 | “Mark as Delivered” dialog. Add 2 clicks when memo/POD assign is still required. |
| Invoice  |                       4 |                          3 | Open bilty from the hire, Create Invoice, review, confirm.                       |
| Payment  |                       3 |                          0 | “Receive Payment” dialog on the invoice show.                                    |
| **Path** |               **18–20** |                      **7** | Field entry is extra on every form.                                              |

### OwnFleet — Bilty create → Start → Expenses → Complete → Invoice → Payment

The shared bilty form creates the trip with the bilty (`OwnFleetConfirmationDialog`). Start on the bilty show is the “Mark In Progress” status modal (`next_status === in_progress`). Expenses and completion live on the trip show (“Add expense” + confirm, “Complete trip” dialog). The trip page also has a separate “Dispatch trip” odometer dialog; that is an alternate start, not an extra page once the trip is open. Invoice and receipt then follow the same customer invoice and payment screens as Broker.

| Step     | Estimated action clicks | Estimated page transitions | What the code does today                                                           |
| -------- | ----------------------: | -------------------------: | ---------------------------------------------------------------------------------- |
| Bilty    |                       3 |                          2 | Create form, own-fleet confirmation, show. Trip exists.                            |
| Start    |                       2 |                          0 | “Mark In Progress” on the bilty show.                                              |
| Expenses |                       3 |                          1 | Manage Expenses opens the trip, add one expense, confirm.                          |
| Complete |                       2 |                          0 | “Complete trip” dialog on that same trip page.                                     |
| Invoice  |                       4 |                          3 | Back to the bilty, Create Invoice, review, confirm.                                |
| Payment  |                       3 |                          0 | Receive Payment dialog.                                                            |
| **Path** |                  **17** |                      **6** | “Mark Delivered (POD)” on the bilty is a further status step when that URL is set. |

### Partload — Bilty → Challan → Dispatch → Inward → DR → Invoice → Payment

The bilty show lifecycle block only links Challan, Inward, Delivery Receipt, and Customer Invoice **after** those documents exist. Before that the labels are static text (“Not loaded”, “Pending”, “Unbilled”). Each create starts from its sidebar register. Challan save can be “Review & Dispatch” on the same confirmation, so dispatch is often not its own page. Customer Invoice and Customer Receipts are `/invoices` and `/payments`, not buttons on the bilty.

| Step     | Estimated action clicks | Estimated page transitions | What the code does today                                                                   |
| -------- | ----------------------: | -------------------------: | ------------------------------------------------------------------------------------------ |
| Bilty    |                       3 |                          2 | Partload register → create → confirmation → show.                                          |
| Challan  |                       4 |                          2 | Sidebar Challan → create → select the bilty → review/confirm.                              |
| Dispatch |                     0–1 |                          0 | Included when the confirm label is “Review & Dispatch”. +1 if a draft is dispatched later. |
| Inward   |                       3 |                          2 | Sidebar Inward → create → confirmation.                                                    |
| DR       |                       3 |                          2 | Sidebar Delivery Receipt → create → confirmation.                                          |
| Invoice  |                       3 |                          2 | Customer Invoice register → create → confirmation.                                         |
| Payment  |                       3 |                          1 | Customer Receipts (`/payments`), then the receipt action.                                  |
| **Path** |               **19–20** |                     **11** | Baseline: no next-step create on bilty show.                                               |

### Enquiry → Convert

Conversion is not a single button on a new enquiry. `enquiry.primary_action` walks request quotations (its own page), record quotation (dialog), finalize transporter (dialog), then booking details on the show page. `CombinedConversionDialog` opens from “Create Bilty & Lorry Hire” (or “Create Bilty” when hire is not required) only after `canConvert` is true.

| Step                 | Estimated action clicks | Estimated page transitions | What the code does today                                 |
| -------------------- | ----------------------: | -------------------------: | -------------------------------------------------------- |
| Open enquiry         |                       1 |                          1 | Register → show.                                         |
| Request quotations   |                       2 |                          2 | Leave show, submit the request page, return.             |
| Record quotation     |                       2 |                          0 | Dialog + confirm on the show page.                       |
| Finalize transporter |                       2 |                          0 | Dialog + confirm.                                        |
| Convert              |                       2 |                          1 | Open combined conversion, confirm. Lands on the booking. |
| **Path**             |                   **9** |                      **4** | Booking-detail field entry and “Save Details” are extra. |

Skipping the request-quotations page (when the primary action is already “record quotation”) drops about 2 clicks and 2 transitions.

## Correction backlog

P0 is a broken or dead-end step on a path above. P1 is repeated effort that does not block the path. P2 is layout certification.

Foundation already in the tree, with adoption still open: `MetricCard` optional `href`, `NumericInput` (not wired into amount fields), and the topbar nav command palette. Those rows stay **Planned** until the screens use them. Searchable select is **Done** from the earlier standard.

| ID    | Priority | Correction                                  | Status      | Evidence in the current code                                                                                                                                     |
| ----- | -------- | ------------------------------------------- | ----------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| UX-00 | —        | Searchable select and Quick Add header      | Done        | `docs/implementation/GLOBAL_SEARCHABLE_SELECT_STANDARD.md`. `SearchableCombobox`, party/vehicle/station wrappers.                                                |
| UX-01 | P0       | Clickable dashboard metrics                 | Done        | `MetricCard` `href` on Branch dashboard OwnFleet and Broker attention cards.                                                                                     |
| UX-02 | P0       | `without_lorry_hire` / open hire deep links | Done        | `BrokerOperationalOverview` links; LR filter `without_lorry_hire`; hire `status=open`. Covered by `tests/Feature/Ux/OperationalRegisterFilterUxTest.php`.        |
| UX-03 | P0       | Primary CTA on bilty show                   | Done        | Broker Create Hire primary. Partload show `primaryOperation` (Challan → Dispatch → Inward → DR → Invoice → Payment).                                             |
| UX-04 | P1       | Remove shortcut duplicates                  | Done        | Dashboard Shortcuts grid removed; Cmd/Ctrl+K tip retained.                                                                                                       |
| UX-05 | P1       | LR ownership filter                         | Done        | Ownership select + Awaiting hire checkbox on bilty register filter bar.                                                                                          |
| UX-06 | P1       | Numeric input standard                      | In progress | Adopted: voucher/combined payment, Partload bilty/challan forms, enquiry booking details, controlled trip expense fields. Uncontrolled form-post amounts remain. |
| UX-07 | P1       | Nav command palette                         | Done        | `NavCommandPalette` mounted in `AppTopbar` (sidebar layout). Tip on dashboard. Browser acceptance in UX certification report.                                    |
| UX-08 | P2       | Responsive form and table polish            | In progress | Dashboard evidence at 1366×768 and 390×844. Full matrix still open — see `RESPONSIVE_UI_SCREEN_INVENTORY.md`.                                                    |
| UX-09 | P0       | Partload FTL eligibility (PR #10)           | Done        | To-Be-Billed Partload eligibility via challan/delivery stages (`FtlInvoiceEligibility`).                                                                         |
| UX-10 | P1       | Quick Add accessible name                   | Done        | Combobox Add button `aria-label={`Add ${label}`}` (e.g. Add From Station) with green “+ Add” text.                                                               |

## After (high-frequency Broker attention path)

Dashboard → click “Bilty awaiting Hire” → filtered market Pending register (0 manual filter clicks) → open bilty → primary Create Lorry Hire → hire show. Open hires similarly one click from the dashboard.

| Path change                  | Before (est.) | After (est.) | Notes                                                                |
| ---------------------------- | ------------: | -----------: | -------------------------------------------------------------------- |
| Reach awaiting-hire register |             3 |            1 | Was: sidebar → Bilty → set ownership/status/hire filters. Now: card. |
| Reach open hire register     |             2 |            1 | Was: sidebar → Hires → status. Now: card with `status=open`.         |
| Create Hire CTA prominence   |             — |            — | Primary button styling only; same confirm dialog retained.           |

**Measured (Playwright, 2026-12-11)** — `storage/app/e2e/ux-before-after/measurements-after.json`; action-click columns still **estimated** (DOM counters not populated):

| Scenario            | PW duration |             Inertia visits | Network requests |
| ------------------- | ----------: | -------------------------: | ---------------: |
| Awaiting Lorry Hire |   **2.8 s** | **3** (incl. login/branch) |            **7** |
| Open Lorry Hires    |   **3.0 s** |                      **3** |            **7** |
| Master Quick Add    |   **2.4 s** |                      **2** |            **6** |
| Broker settlement   |  **18.0 s** |                      **9** |           **31** |

OwnFleet settlement measurement **failed** (FTL eligible list); Partload / isolated invoice-payment rows **not run** (serial spec stopped after failure).

Do not treat the full Broker settle path as 25% shorter until voucher/invoice/payment dialogs are remeasured in browser certification.

## After — Partload reconstruction (`primaryOperation` + challan workspace)

**Measured:** none end-to-end (Playwright settlement still environment-sensitive). **Estimated** when operators use bilty/challan show primary CTAs (`PartloadPrimaryOperationResolver`) instead of sidebar register hops.

| Step (est.)              | Before (sidebar path) |                                             After (primary CTA path) |           Δ action clicks | Δ Inertia visits |
| ------------------------ | --------------------: | -------------------------------------------------------------------: | ------------------------: | ---------------: |
| Challan from bilty       |                     4 |       2–3 (Create Challan on show → form; optional dispatch confirm) |              **−1 to −2** |           **−1** |
| External Inward Register |                     3 | 2 (`/partload/inwards/create` typed challan + GR; no Challan parent) |                    **−1** |           **−1** |
| DR / Invoice / Payment   |                3 each |         2 each (deep-linked create / invoice hash / payment section) | **−1 each** when CTA used |      **−1 each** |
| Optional Main Challan    |       +3 sidebar hops |                       +1–2 (Open Main Challan on draft challan show) |              **−1 to −2** |           **−1** |
| **Full TBB path (est.)** |    **19–20** / **11** |                                                  **13–16** / **7–8** |              **−4 to −6** |     **−3 to −4** |

Label: **estimated** from code-path inspection + `UX_BEFORE_AFTER_COMPARISON.md` row 3; not a measured Playwright wall-clock reduction.

## Out of scope for this register

- Phase 11.
- Replacing financial calculation, tax, TDS, or rounding services.
- Wiring every amount field to `NumericInput` in one batch.
- Claiming full viewport certification for every page file.
