# Responsive UI Screen Inventory

**Baseline HEAD:** `0ac1262bdd6d71f65dda3b49eb8fdaa5a847a58a`  
**Status:** Partial — high-frequency shell/dashboard evidence captured; full matrix open.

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

## High-frequency screens

| Workflow  | Screens                                      | Review status  | Corrections this batch                                       |
| --------- | -------------------------------------------- | -------------- | ------------------------------------------------------------ |
| Shell     | App topbar + sidebar                         | Reviewed       | Cmd+K palette in topbar; Search control                      |
| Dashboard | `branch/dashboard.tsx`                       | Reviewed       | Clickable metrics; Shortcuts removed; viewport evidence path |
| Broker    | Bilty index/show, hire index, voucher dialog | Reviewed       | Ownership/awaiting-hire filters; open status; NumericInput   |
| OwnFleet  | Dashboard metrics → bilty/trip links         | Reviewed       | Metric deep links                                            |
| Partload  | Bilty create/show, challan, inward, DR       | Inventory only | No create-next CTA yet (UX-03 remainder)                     |
| Enquiry   | Show, booking, conversion                    | Inventory only | Unchanged this batch                                         |
| Billing   | Invoices / payments indexes                  | Inventory only | Unchanged this batch                                         |
| Registers | Bilty + hire indexes                         | Reviewed       | Filter UI + Pest coverage                                    |

## Evidence location

`storage/app/e2e/global-ux-certification/` (created by Playwright dashboard deep-link spec).

## Not certified

Screens marked Inventory only are **not** certified. Do not mark UX-08 Done for the whole application from this inventory alone.
