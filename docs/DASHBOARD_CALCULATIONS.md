# TruckBill Nexus — Dashboard Calculations Reference

This document is the calculation reference for the session-based Owner and Branch dashboards served from `GET /dashboard`.

> **Period resolver:** `app/Domains/Company/DashboardPeriod.php`  
> **Filters:** `app/Domains/Company/DashboardFilter.php`  
> **Aggregates:** `app/Domains/Company/DashboardAggregation.php`  
> **Insights:** `app/Domains/Company/DashboardInsightsService.php`  
> **Alerts:** `app/Domains/Company/DashboardAlertService.php`  
> **Owner payload:** `app/Domains/Company/OwnerDashboardService.php`  
> **Branch payload:** `app/Domains/Company/BranchDashboardService.php`  
> **Accounting statements:** `AccountingWorkspaceService`  
> **Timezone persistence:** `docs/APPLICATION_TIMEZONE.md`

`/management` and `/operations` remain compatibility redirects. They are not dashboard handlers. Tenant identifiers `company_id`, `branch_id`, and `owner_id` are never accepted from the query string. Owner analytical filters use `filter_company` and `filter_branch` after ownership checks.

The dashboard shows compact business KPIs, one operating performance chart, fleet counts, subscribed module summaries, and non-zero alert counts. It does not return recent transaction registers, ageing buckets, or detailed profitability reports. Detailed analysis stays in Reports.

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

Period figures use the selected window. Outstanding receivables and payables are **as-of** the company business date and ignore the period filter.

Owner company and branch filters narrow the owned-company set. Product filter `all` / `broker` / `ownfleet` / `partload` intersects entitled workflow contexts.

### 1.2 Tenant and panel scope

- Owner Dashboard consolidates only companies where `owner_user_id` is the authenticated owner.
- Branch Dashboard uses the session branch. URL `company_id` / `branch_id` values are rejected.
- Combined totals count each transaction once.
- Owner queries apply each company's own entitled workflow contexts, so an OwnFleet-only company cannot contribute Broker bilties or invoices.
- Quick Branch Access lists only owned, active companies and their active branches. Entering a branch reuses the existing workspace context POST and keeps that branch until the user exits or switches.

### 1.3 Entitlement and permission scoping

Branch metrics intersect company read entitlements (`CompanyCapabilityResolver`) with branch permissions (`PermissionAuthorizer`).

- Missing module entitlement hides the corresponding OwnFleet, Broker, or Partload summary.
- Hire payables require `lorry_hire_voucher` **and** `broker.lorry_hire.view`.
- Invoice receivables and pending-invoice counts require an invoice add-on entitlement.
- Users without `platform.view_freight` receive `null` for revenue, expenses, profit, receivables, and payables, and an empty chart.
- Accounting P&L on the dashboard also requires accounting entitlement. Branch users additionally need `branch.accounting.view_financial`.
- Paid-contract activation keeps the existing historical-module guard: trial modules do not reappear after a paid contract.
- ULIP statistics are not shown on the dashboard.

### 1.4 Decimal precision

Monetary values use `DecimalMoney` / `bcadd` / `bcsub` at 2 decimal places. Percentages return `null` when the denominator is zero.

### 1.5 Exclusions

Cancelled lorry receipts, cancelled hires, cancelled trips, draft/cancelled invoices, cancelled challans, and soft-deleted rows are excluded from operational counts and financial totals.

---

## 2. Business summary

The KPI row shows Revenue, Expenses, Profit, Bilties, Receivables, and Payables.

| Card            | Operating basis (no authorized P&L)                    | Accounting basis (authorized P&L) |
| --------------- | ------------------------------------------------------ | --------------------------------- |
| **Revenue**     | Booked freight                                         | Period P&L `total_income`         |
| **Expenses**    | Direct operating expenses                              | Period P&L `total_expenses`       |
| **Profit**      | Operating contribution                                 | Period P&L `net_profit`           |
| **Bilties**     | Count of non-cancelled LRs in the period               | Same operational count            |
| **Receivables** | `SUM(balance_due)` where `balance_due > 0`             | Same as-of invoice outstanding    |
| **Payables**    | `SUM(outstanding_amount)` for open non-cancelled hires | Same as-of hire outstanding       |

Profit margin is shown under the Profit amount. It is profit ÷ revenue × 100. The Profit card labels the basis as **Operating contribution** or **Accounting profit**.

Booked freight is `SUM(freight_total + COALESCE(additional_charges_total, 0))` on non-cancelled LRs by `lr_date`. It is operational booking value, not accounting revenue, invoiced amount, or cash collected.

Direct operating expenses are hire cost + trip expenses + Partload operating cost when that cost is greater than zero. Hire cost reuses `LorryHireCalculationService::summarize()`:

`hire_cost = net_payable + tds_amount`

Operating contribution is booked freight − direct expenses. This is a recorded-cost margin, not net accounting profit.

When accounting is entitled and authorized, the dashboard runs period P&L only. Cash, bank, vendor outstanding, receivables ageing, and general-expense totals are not loaded on the dashboard.

GST collected on invoices is not treated as business income. Accounting `total_income` already excludes GST as income.

---

## 3. Performance chart

The dashboard keeps one chart: monthly booked freight versus direct operating expenses for the six months ending in the selected period. The series stays operational even when the KPI cards use accounting profit, so the chart remains comparable across companies with and without accounting.

The chart is omitted for freight-restricted viewers and when every plotted month is zero.

---

## 4. Fleet and module summaries

Fleet summary is shown only when OwnFleet is in the filtered entitled set and the company has active own vehicles:

- **Total** — active own vehicles
- **On trip** — distinct vehicles on pending or in-progress trips
- **Available** — total − on trip
- **Maintenance** — own vehicles in under-maintenance, breakdown, or awaiting-parts status

Module summaries appear only for entitled modules:

| Broker             | OwnFleet           | Partload           |
| ------------------ | ------------------ | ------------------ |
| Total Bilties      | Total Trips        | Total Bilties      |
| Pending Lorry Hire | Running Trips      | In Transit         |
| Pending POD        | Completed Trips    | Pending Loading    |
| Pending Invoices   | Available Vehicles | Pending Deliveries |

Pending lorry hires, pending POD, pending invoices, running trips, pending loading, and pending deliveries are as-of counts. Completed trips use completed non-deleted trips whose `start_at` falls in the IST period converted to UTC. In-transit Partload consignments are Partload LRs with status `in_progress`.

---

## 5. Alerts

`DashboardAlertService` returns count-only alerts from existing registers. Zero counts are omitted. Critical items sort before warnings. Branch alerts link to the matching authorized register and existing filters. Owner Panel operational alerts stay count-only; subscription alerts link to Owner subscriptions. The dashboard does not introduce a separate alert-management store.

| Alert                            | Count rule                                                                 | Tone     |
| -------------------------------- | -------------------------------------------------------------------------- | -------- |
| Pending Lorry Hire               | Pending Broker LRs without a live hire                                     | warning  |
| Pending POD / Memo               | Delivered Broker LRs without a completed memo                              | warning  |
| Running trips pending closure    | OwnFleet trips with status `in_progress`                                   | warning  |
| Pending invoices                 | Issued/paid invoices with `balance_due > 0`                                | warning  |
| Pending Partload loading         | Existing Partload pending-loading count                                    | warning  |
| Pending forwarding / deliveries  | Existing Partload pending counts                                           | warning  |
| Expired vehicle documents        | Current documents with `expiry_date` before the business date              | critical |
| Documents expiring soon          | Current documents expiring within 30 days                                  | warning  |
| Expiring driving licences        | `PartyService` licence expiry, including current driving-licence documents | warning  |
| Expiring E-Way Bills             | Live E-Way Bills with `valid_until` within 2 days                          | warning  |
| Overdue maintenance              | Service schedules with status `overdue`                                    | critical |
| Tyre / battery replacement       | In-service items with warranty expiry within 30 days or already expired    | warning  |
| Low inventory stock              | Store balances at or below a positive reorder level                        | warning  |
| Overdue customer payments        | Outstanding invoices past due date, or past default credit days            | critical |
| Outstanding transporter payments | Non-cancelled hires with `outstanding_amount > 0`                          | warning  |
| Pending accounting approvals     | Draft accounting vouchers                                                  | warning  |
| Upcoming subscription renewal    | Active subscriptions with `paid_through_date` in the next 30 days          | warning  |
| Trial expiry                     | Trials ending within 30 days                                               | warning  |
| Pending subscription payments    | Subscriptions in `pending_payment`                                         | critical |

Fleet alert counts follow the same branch visibility used by the fleet registers: company-wide rows with a null `branch_id`, plus rows for the selected branch. Subscription alerts appear on the Owner Panel.

---

## 6. Owner consolidation

Owner Dashboard remains read-only. Operational create actions stay on Branch Panel screens.

Owner overview also provides Quick Branch Access for authorized active branches, grouped by company, with search. Analytical company and branch filters remain available for consolidated figures and do not enter a branch session.

---

## 7. Reconciliation notes

Automated coverage lives in `tests/Feature/DashboardInsightsTest.php`, `tests/Feature/BranchDashboardInsightsTest.php`, `tests/Feature/DashboardRedesignTest.php`, and `tests/Feature/ApplicationTimezoneTest.php`.

1. Branch totals exclude other branches of the same company.
2. Owner totals exclude companies owned by another user.
3. Cancelled and soft-deleted bilties do not increment period counts.
4. Date-range filters keep last-month and this-month bilty counts independent.
5. Freight-restricted users do not receive financial amounts in the Inertia payload.
6. Date-only business fields are not timezone shifted. Timestamp columns remain UTC.
7. Alert counts omit zeros and stay inside the active branch or owned-company scope.
