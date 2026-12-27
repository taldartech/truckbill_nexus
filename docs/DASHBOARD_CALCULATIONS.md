# TruckBill Nexus — Dashboard Calculations Reference

This document is the calculation reference for the session-based Owner and Branch dashboards served from `GET /dashboard`.

> **Period resolver:** `app/Domains/Company/DashboardPeriod.php`  
> **Filters:** `app/Domains/Company/DashboardFilter.php`  
> **Aggregates:** `app/Domains/Company/DashboardAggregation.php`  
> **Insights:** `app/Domains/Company/DashboardInsightsService.php`  
> **Owner payload:** `app/Domains/Company/OwnerDashboardService.php`  
> **Branch payload:** `app/Domains/Company/BranchDashboardService.php`  
> **Accounting statements:** `AccountingWorkspaceService`  
> **Timezone persistence:** `docs/APPLICATION_TIMEZONE.md`

`/management` and `/operations` remain compatibility redirects. They are not dashboard handlers. Tenant identifiers `company_id`, `branch_id`, and `owner_id` are never accepted from the query string. Owner analytical filters use `filter_company` and `filter_branch` after ownership checks.

The dashboard shows aggregated statistics, charts, module summaries, and alert counts. It does not return recent transaction registers.

---

## 1. Global rules and scoping

### 1.1 Period resolution

`DashboardPeriod::fromRequest()` uses `CompanyBusinessClock` when a company context exists; otherwise Asia/Kolkata.

| Filter key               | Label               | `from`                                           | `to`                  |
| ------------------------ | ------------------- | ------------------------------------------------ | --------------------- |
| `today`                  | Today               | today                                            | today                 |
| `yesterday`              | Yesterday           | yesterday                                        | yesterday             |
| `7d`                     | Last 7 days         | `today - 6 days`                                 | today                 |
| `this_month` _(default)_ | This month          | start of current month                           | today                 |
| `last_month`             | Last month          | start of previous month                          | end of previous month |
| `financial_year`         | This financial year | 1 April of the current Indian financial year     | today                 |
| `custom`                 | `<from> to <to>`    | parsed `from_date` (auto-swapped if `from > to`) | parsed `to_date`      |

Period figures use the selected window. Outstanding receivables, payables, cash, bank, and vendor balances are **as-of** the company business date and ignore the period filter.

Owner company and branch filters narrow the owned-company set. Product filter `all` / `broker` / `ownfleet` / `partload` intersects entitled workflow contexts.

### 1.2 Tenant and panel scope

- Owner Dashboard consolidates only companies where `owner_user_id` is the authenticated owner.
- Branch Dashboard uses the session branch. URL `company_id` / `branch_id` values are rejected.
- Combined totals count each transaction once. Company-wise rows are grouped by `company_id`.
- Owner queries apply each company's own entitled workflow contexts, so an OwnFleet-only company cannot contribute Broker bilties or invoices.

### 1.3 Entitlement and permission scoping

Branch metrics intersect company read entitlements (`CompanyCapabilityResolver`) with branch permissions (`PermissionAuthorizer`).

- Missing module entitlement hides the corresponding OwnFleet, Broker, or Partload section.
- Hire financials require `lorry_hire_voucher` **and** `broker.lorry_hire.view`.
- Users without `platform.view_freight` receive `null` for freight, invoice amounts, collections, hire cost, profit, cash, bank, and accounting figures.
- Accounting cash, bank, P&L, vendor outstanding, and receivables ageing also require accounting entitlement. Branch users additionally need `branch.accounting.view_financial`.
- Paid-contract activation keeps the existing historical-module guard: trial modules do not reappear after a paid contract.
- ULIP statistics are not shown on the dashboard.

### 1.4 Decimal precision

Monetary values use `DecimalMoney` / `bcadd` / `bcsub` at 2 decimal places. Percentages return `null` when the denominator is zero. Weights are stored in kilograms and converted with `OperationalWeight::kgToMt`.

### 1.5 Exclusions

Cancelled lorry receipts, cancelled hires, cancelled trips, draft/cancelled invoices, cancelled challans, and soft-deleted rows are excluded from operational counts and financial totals.

---

## 2. Business performance

| Metric                     | Formula                                                                                        |
| -------------------------- | ---------------------------------------------------------------------------------------------- |
| **Booked freight**         | `SUM(freight_total + COALESCE(additional_charges_total, 0))` on non-cancelled LRs by `lr_date` |
| **Direct expenses**        | Hire cost + trip expenses + Partload operating cost when that cost is greater than zero        |
| **Operating contribution** | Booked freight − direct expenses                                                               |
| **Contribution margin**    | Operating contribution ÷ booked freight × 100                                                  |
| **Total bilties**          | Count of non-cancelled LRs in the period                                                       |
| **Goods transported**      | `SUM(COALESCE(charged_weight, actual_weight, 0))` in KG, displayed as MT                       |

Booked freight is operational booking value. It is not accounting revenue, invoiced amount, or cash collected.

---

## 3. Billing, collections, and receivables

Customer billing uses `broker_invoices` and `broker_invoice_payments`.

| Metric                          | Formula                                                | Date basis               | Filters                                           |
| ------------------------------- | ------------------------------------------------------ | ------------------------ | ------------------------------------------------- |
| **Invoiced amount**             | `SUM(invoice_total)`                                   | `invoice_date` in period | Status `issued` or `paid`; FCM totals include GST |
| **Payments received**           | `SUM(amount_received + tds_amount + deduction_amount)` | `payment_date` in period | Soft-deleted payments excluded                    |
| **Customer outstanding**        | `SUM(balance_due)` where `balance_due > 0`             | As-of now                | Same invoice scope                                |
| **Pending invoices**            | Count of invoices with `balance_due > 0`               | As-of now                | Same invoice scope                                |
| **Customer-wise revenue chart** | `SUM(taxable_total)`                                   | `invoice_date` in period | Excludes GST                                      |

GST collected on invoices is not treated as business income.

---

## 4. Operational volume and margin

### 4.1 OwnFleet

- Vehicle counts: active own vehicles, vehicles on pending/in-progress trips, maintenance statuses, available = own − on trip.
- Completed trips, distance, and diesel litres use completed non-deleted trips whose `start_at` falls in the IST period converted to UTC.
- Trip expenses = `SUM(trip_expenses.amount)` for `expense_date` in the period on non-cancelled trips.
- Trip profitability = OwnFleet booked freight − trip expenses.
- Average revenue per KM = OwnFleet freight ÷ distance. Average cost per KM = trip expenses ÷ distance. Fuel efficiency = distance ÷ diesel litres. Zero denominators return no figure.
- Fleet utilization = vehicles with a non-cancelled trip start in the period ÷ owned vehicles.

### 4.2 Broker / Lorry Hire

Hire cost reuses `LorryHireCalculationService::summarize()`:

`hire_cost = net_payable + tds_amount`

- Hired customer freight = LR freight for period hires.
- Broker gross profitability = hired customer freight − hire cost.
- Profit margin = gross profitability ÷ hired customer freight.
- Transporter outstanding = `SUM(outstanding_amount)` for open non-cancelled hires (as-of now).
- Pending lorry hires, pending POD, and pending invoices are as-of counts.

### 4.3 Partload

- Period bilty count, packages, and KG use Partload `workflow_context`.
- Outgoing challans and completed delivery receipts use period dates.
- Pending loading, forwarding, and deliveries are as-of operational counts.
- In-transit consignments are Partload LRs with status `in_progress`.
- Freight collection uses Partload invoice payments in the period.
- Recorded operating cost = standalone challan charges + main challan charges. Child challans attached to a main challan are excluded so truck freight is not counted twice.
- Partload profitability is shown only when recorded operating cost is greater than zero: Partload freight − recorded operating cost.

### 4.4 Combined operating contribution

`operating_contribution = booked_freight − (hire_cost + trip_expenses + partload_operating_cost)`

This is a recorded-cost margin, not net accounting profit.

---

## 5. Financial overview

When accounting is entitled and authorized, cash, bank, accounting revenue, gross profit, net profit, vendor outstanding, and receivables ageing come from `AccountingWorkspaceService`.

| Figure             | Source                                                                                    |
| ------------------ | ----------------------------------------------------------------------------------------- |
| Accounting revenue | Period P&L `total_income`. GST remains a liability and is not income.                     |
| Gross profit       | Accounting `gross_profit` when statements are available; otherwise operating contribution |
| Net profit         | Accounting `net_profit` when statements are available                                     |
| Cash / bank        | GL ledgers named Cash and Bank                                                            |
| Vendor outstanding | Control account `Vendor Payables`                                                         |
| Receivables ageing | Debtor ageing buckets 0-30, 31-60, 61-90, 90+                                             |
| General expenses   | `SUM(general_expenses.amount)` by `expense_date`                                          |

Cash, bank, customer outstanding, transporter outstanding, and vendor outstanding are labelled with the as-of business date.

Fleet alert counts follow the same branch visibility used by the fleet registers: company-wide rows with a null `branch_id`, plus rows for the selected branch. Tyre and battery attention counts use warranty expiry within 30 days or already expired, which is the recorded date signal available on those masters. Maintenance expenses are omitted when the viewer cannot see freight amounts.

---

## 6. Charts

Charts render only when the viewer may see the underlying figures and the series has relevant data.

| Chart                         | Series                                                                       |
| ----------------------------- | ---------------------------------------------------------------------------- |
| Revenue vs expenses vs profit | Period booked freight, direct expenses, operating contribution               |
| Revenue trend                 | Monthly invoiced amount                                                      |
| Profitability trend           | Monthly booked freight − hire cost − trip expenses − Partload operating cost |
| Revenue by product            | Booked freight by workflow                                                   |
| Expense breakdown             | Hire, trip, Partload operations, general expenses                            |
| Fleet status                  | On trip, available, maintenance                                              |
| Monthly trip performance      | Completed trips by IST month of `start_at`                                   |
| Customer-wise revenue         | Top invoice taxable totals                                                   |
| Vehicle-wise profitability    | Trip freight − trip expenses by vehicle                                      |
| Branch-wise performance       | Owner dashboard booked freight by branch                                     |
| Receivables ageing            | Debtor ageing buckets                                                        |

---

## 7. Owner consolidation

Owner overview also reports:

- Total companies, branches, active users, active subscriptions
- Upcoming renewals: active subscriptions with `paid_through_date` in the next 30 Indian business days
- Company-wise bilties, booked freight, invoiced revenue, receivables, and pending invoices
- A link to the company branch register so the owner can enter an authorized branch

Owner Dashboard remains read-only. Operational create actions stay on Branch Panel screens.

---

## 8. Reconciliation notes

Automated coverage lives in `tests/Feature/DashboardInsightsTest.php`, `tests/Feature/BranchDashboardInsightsTest.php`, `tests/Feature/DashboardRedesignTest.php`, and `tests/Feature/ApplicationTimezoneTest.php`.

1. Branch totals exclude other branches of the same company.
2. Owner totals exclude companies owned by another user.
3. Cancelled and soft-deleted bilties do not increment period counts.
4. Date-range filters keep last-month and this-month bilty counts independent.
5. Freight-restricted users do not receive financial amounts in the Inertia payload.
6. Collection totals use `payment_date`, including TDS and deduction amounts.
7. Date-only business fields are not timezone shifted. Timestamp columns remain UTC.
