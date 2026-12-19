# Unified Quick Bilty Search — Implementation Register

**Status:** Implemented (local)  
**Authorization:** PO-ERP-001 ops parity / legacy gaps OF-M05 + PLD-13  
**Scope:** Read-only search and OwnFleet-style dense detail dashboard across OwnFleet, Broker, and Partload on unified `LorryReceipt`

## Summary

One branch-panel Quick Bilty Search surface finds bilties by LR number (exact + partial), auto-detects `workflow_context`, and assembles:

1. Dense detail dashboard (label/value grids, amount tables, invoice TOTAL/PAID/BALANCE cards, SUMMARY strip)
2. Derived lifecycle stages with status labels and detail text
3. Permission-aware financial metrics
4. Connected-record links

No new tables, no workflow mutations. Trip identity uses LR number (Trip has no `trip_number`).

## Routes

| Method | Path                                 | Name                                |
| ------ | ------------------------------------ | ----------------------------------- |
| GET    | `/quick-bilty-search`                | `branch.quick-bilty-search.index`   |
| GET    | `/quick-bilty-search/results`        | `branch.quick-bilty-search.results` |
| GET    | `/quick-bilty-search/{lorryReceipt}` | `branch.quick-bilty-search.show`    |

Capability middleware: `lr.unified+partload.lr`. Permission: `lr.view` + entitled module contexts.

## Domain services

| Class                              | Role                                                                                   |
| ---------------------------------- | -------------------------------------------------------------------------------------- |
| `QuickBiltySearchService`          | Entitled contexts + LR-number search via `LorryReceiptService::search`                 |
| `BiltyLifecycleProjector`          | Model-specific stages from existing records                                            |
| `QuickBiltyFinancialSummary`       | Metrics via `FtlInvoiceCalculator` / `LorryHireCalculationService` + freight redaction |
| `QuickBiltyDetailDashboardBuilder` | OwnFleet-style dense sections + `summary_strip`                                        |
| `ConnectedRecordsBuilder`          | Permission-filtered linked records + show URLs                                         |
| `QuickBiltyOverviewAssembler`      | Orchestration / eager-load graphs                                                      |

## UI

- Page: `resources/js/pages/branch/quick-bilty-search/index.tsx` — search + **DetailDashboard first** + lifecycle + invoices & receipts
- Dense dashboard: `quick-bilty-detail-dashboard.tsx` (SUMMARY dark strip, colored section headers, 4-col info grids, tables, invoice cards)
- Bilty information keeps the original field layout and now shows customer, consignor, consignee, vehicle, and driver details in place. Party names link to the party record. Vehicle numbers stay plain text. Details then show phone and GSTIN on one line, then address, then city with state on one line. Address stays on one line with an ellipsis; hover always shows the full address in a tooltip. Party name links do not underline on hover. This layout is used for every party field on the overview, including hire transporter and OwnFleet stop cards. Hire, voucher, memo/POD, challan, and invoice records also link to their show pages when the viewer is authorized. Print sits beside View for Bilty/LR, Lorry hire, each Challan, each Main challan, and each customer invoice the viewer may print. Print buttons use the green action style.
- Summary strip shows **Invoiced** with Received and Due for invoice-applicable bilties. Uninvoiced bilties show Pending customer invoice. Partload Paid / To Pay / FOC hide the invoice card.
- Partload dashboard: separate **Challan** and **Main challan** tables (date, Draft/Created or Created/Dispatched, truck, driver, total charges, View, Print). Bilty additional charges appear once when present. Overview bottom is invoices & receipts only.
- Lifecycle: compact stage cards with `status_label` + detail text (not icon-only ticks)
- Search dropdown updates on every keystroke: current hits narrow immediately, then the latest server result replaces the list. Stale responses are ignored. The search bar shows no loading spinner.
- An exact bilty-number match opens the overview automatically, including while typing, even when other likely numbers exist. If there is no exact match, a single remaining hit also opens. Multiple likely matches stay in the drop list.
- Branch nav flag: `quick_bilty_search`. Sidebar places Quick Bilty Search as a pinned item directly under Dashboard, with no Operations parent.

## Gaps closed

| Legacy gap                          | Status                                     |
| ----------------------------------- | ------------------------------------------ |
| OwnFleet OF-M05 Quick search        | Implemented (LR-number based, multi-model) |
| Partload PLD-13 / screen map row 20 | Implemented                                |

## Limitations

- Search scoped to active company + branch (session tenant)
- Does not invent Partload LR `Delivered` from DR
- Shared invoice payments are not bilty-allocated unless domain allocation exists
- Read-only; does not replace module show pages
