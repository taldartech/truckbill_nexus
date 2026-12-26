# TruckBill Nexus — Dashboard Calculations Reference

This document is the calculation reference for the session-based Owner and Branch dashboards served from `GET /dashboard`.

> **Period resolver:** `app/Domains/Company/DashboardPeriod.php`  
> **Aggregates:** `app/Domains/Company/DashboardAggregation.php`  
> **Owner payload:** `app/Domains/Company/OwnerDashboardService.php`  
> **Branch payload:** `app/Domains/Company/BranchDashboardService.php`  
> **Operational snapshots:** `OwnFleetOperationalOverview`, `BrokerOperationalOverview`, `PartloadOperationalOverview`

`/management` and `/operations` remain compatibility redirects. They are not dashboard handlers. Tenant identifiers are never accepted from the query string.

---

## 1. Global rules and scoping

### 1.1 Period resolution

`DashboardPeriod::fromRequest()` uses `CompanyBusinessClock` when a company context exists; otherwise Asia/Kolkata.

| Filter key               | Label            | `from`                                           | `to`                  |
| ------------------------ | ---------------- | ------------------------------------------------ | --------------------- |
| `today`                  | Today            | today                                            | today                 |
| `7d`                     | Last 7 days      | `today - 6 days`                                 | today                 |
| `this_month` _(default)_ | This month       | start of current month                           | today                 |
| `last_month`             | Last month       | start of previous month                          | end of previous month |
| `custom`                 | `<from> to <to>` | parsed `from_date` (auto-swapped if `from > to`) | parsed `to_date`      |

Period figures (bilties, booked freight, invoiced revenue, collected payments, hire cost, trip expenses) use the selected window. Outstanding receivables and payables are **as-of now** and ignore the period filter.

### 1.2 Tenant and panel scope

- Owner Dashboard consolidates only companies where `owner_user_id` is the authenticated owner.
- Branch Dashboard uses the session branch. URL `company_id` / `branch_id` values are rejected.
- Combined totals count each transaction once. Company-wise rows are grouped by `company_id`.
- Owner queries apply each company's own entitled workflow contexts, so an OwnFleet-only company cannot contribute Broker bilties or invoices.

### 1.3 Entitlement and permission scoping

Branch metrics intersect company read entitlements (`CompanyCapabilityResolver`) with branch permissions (`PermissionAuthorizer`).

- Missing module entitlement hides the corresponding OwnFleet, Broker, or Partload section.
- Hire financials require `lorry_hire_voucher` **and** `broker.lorry_hire.view`.
- Users without `platform.view_freight` receive `null` for freight, invoice amounts, collections, hire cost, profit, and recent-bilty freight. Backend payloads omit those amounts.
- Paid-contract activation keeps the existing historical-module guard: trial modules do not reappear after a paid contract.

### 1.4 Decimal precision

Monetary values use `DecimalMoney` / `bcadd` / `bcsub` at 2 decimal places. Dashboard totals do not cast money through IEEE-754 floats.

### 1.5 Exclusions

Cancelled lorry receipts, cancelled hires, cancelled trips, draft/cancelled invoices, and soft-deleted rows are excluded from operational counts and financial totals.

---

## 2. Billing, collections, and receivables

Customer billing uses `broker_invoices` and `broker_invoice_payments`.

| Metric                      | Formula                                                | Date basis               | Filters                                                                       |
| --------------------------- | ------------------------------------------------------ | ------------------------ | ----------------------------------------------------------------------------- |
| **Invoiced revenue**        | `SUM(invoice_total)`                                   | `invoice_date` in period | Status `issued` or `paid`; entitled workflow context or custom Broker invoice |
| **Collected**               | `SUM(amount_received + tds_amount + deduction_amount)` | `payment_date` in period | Soft-deleted payments excluded; parent invoice in the same invoice scope      |
| **Outstanding receivables** | `SUM(balance_due)` where `balance_due > 0`             | As-of now                | Same invoice scope                                                            |
| **Pending invoices**        | Count of invoices with `balance_due > 0`               | As-of now                | Same invoice scope                                                            |

Booked freight, invoiced revenue, and collected payments are distinct figures.

---

## 3. Operational volume and margin

### 3.1 Bilties

- Count and booked freight use non-cancelled `lorry_receipts` with `lr_date` in the period.
- Booked freight = `SUM(freight_total + COALESCE(additional_charges_total, 0))`.
- Queries stay inside entitled `workflow_context` values (`own_fleet`, `broker`, `partload`).

### 3.2 OwnFleet

- Vehicle counts come from `OwnFleetOperationalOverview`: active own vehicles for the branch, vehicles on pending/in-progress trips, and available = own − on trip.
- Trip expenses = `SUM(trip_expenses.amount)` for `expense_date` in the period on non-cancelled trips.
- Trip profitability = OwnFleet booked freight − trip expenses.

### 3.3 Broker / Lorry Hire

Hire cost reuses `LorryHireCalculationService::summarize()`:

`hire_cost = net_payable + tds_amount`

This matches Broker operational report gross payable before TDS.

- Hired customer freight = LR `freight_total` for period hires.
- Broker gross profitability = hired customer freight − hire cost.
- Transporter outstanding = `SUM(outstanding_amount)` for open non-cancelled hires (as-of now).

### 3.4 Partload

- Period bilty count uses Partload `workflow_context`.
- Pending loading, outgoing challans, pending forwarding, and pending deliveries reuse `PartloadOperationalOverview`.
- In-transit consignments are Partload LRs with status `in_progress`.
- Freight collection uses Partload invoice payments in the period.
- Partload does not invent a profit figure.

### 3.5 Combined gross profit

`gross_profit = booked_freight − (hire_cost + trip_expenses)`

This is a recorded-cost margin, not net accounting profit.

---

## 4. Owner consolidation

Owner overview also reports:

- Total companies, branches, active users, active subscriptions (existing Owner Panel totals)
- Upcoming renewals: active subscriptions with `paid_through_date` in the next 30 days
- Company-wise bilties, booked freight, invoiced revenue, receivables, and pending invoices
- A link to the company branch register so the owner can enter an authorized branch

Owner Dashboard remains read-only. Operational create actions stay on Branch Panel screens.

---

## 5. Reconciliation notes

Automated coverage lives in `tests/Feature/DashboardInsightsTest.php` and `tests/Feature/BranchDashboardInsightsTest.php`.

1. Branch totals exclude other branches of the same company.
2. Owner totals exclude companies owned by another user.
3. Cancelled and soft-deleted bilties do not increment period counts.
4. Date-range filters keep last-month and this-month bilty counts independent.
5. Freight-restricted users do not receive financial amounts in the Inertia payload.
6. Collection totals use `payment_date`, including TDS and deduction amounts.
