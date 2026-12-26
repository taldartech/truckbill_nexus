# TruckBill Nexus — Dashboard Calculations Reference

This document is the single reference for every metric, formula, date basis, status filter, and aggregation rule used in the unified TruckBill Nexus dashboard across all three scopes:

- **All Companies** (`GET /management`)
- **Selected Company** (`GET /management/companies/{company}/dashboard`)
- **Branch** (`GET /operations`)

> **Primary Backend Source of Truth:** `app/Domains/Company/UnifiedDashboardService.php`  
> **Supporting Services:** `app/Domains/Company/BranchDashboardService.php`, `app/Domains/Company/OwnerGlobalPanelService.php`, `app/Domains/OwnFleet/Trip/OwnFleetOperationalOverview.php`, `app/Domains/OwnFleet/Reporting/OwnFleetTripReportService.php`, `app/Domains/Partload/PartloadOperationalOverview.php`  
> **UI Presentation:** `resources/js/components/dashboard/unified-dashboard-widgets.tsx`, `resources/js/pages/owner/home.tsx`, `resources/js/pages/owner/company-dashboard.tsx`, `resources/js/pages/branch/dashboard.tsx`

---

## 1. Global Rules & Scoping

### 1.1 Period Resolution & Previous-Period Comparison
`UnifiedDashboardService::resolvePeriod($company, $period, $fromDate, $toDate)` uses each company's timezone via `CompanyBusinessClock::now($company)`.

| Filter Key | Label | `from` | `to` |
| --- | --- | --- | --- |
| `today` | Today | today | today |
| `7d` | Last 7 Days | `today - 6 days` | today |
| `this_month` *(default)* | This Month | start of current month | today |
| `last_month` | Last Month | start of previous month | end of previous month |
| `custom` | `<from> to <to>` | parsed `from_date` (auto-swapped if `from > to`) | parsed `to_date` |

- **Previous period length:** `days = diffInDays(from, to) + 1`
- **`previous_to`:** `from - 1 day`
- **`previous_from`:** `previous_to - (days - 1) days`
- **6-month trend buckets:** Rolling 6 months ending in the current month (`subMonthsNoOverflow`).

### 1.2 Delta Percentage (Period-over-Period)
Computed in UI (`computeDeltaPct(current, previous)`):
- If `previous === 0` or `null`: `null` (no delta badge shown).
- Otherwise: `((current - previous) / |previous|) * 100`.
- **Rule:** Percentage metrics are **never** summed or averaged across branches or companies — always recomputed from summed numerators and denominators.

### 1.3 Finalized Invoice Scope
`UnifiedDashboardService::applyFinalizedInvoiceScope()` restricts customer invoice queries to:
- `broker_invoices.deleted_at IS NULL`
- `broker_invoices.status IN ('issued', 'paid')`

**Draft**, **Cancelled**, and **soft-deleted** invoices are **excluded** from Invoiced, Collected, Collection Rate, Customer Outstanding, Due Today, Overdue, Ageing, Top Overdue Customers, and Invoice vs Collection trends.

### 1.4 Entitlement & Permission Scoping
`UnifiedDashboardService::entitledInvoiceContexts($company, $branch, $actor)` intersects company subscription entitlements/add-ons (`CompanyCapabilityResolver`) with RBAC permissions (`PermissionAuthorizer::allowsCustomer`) on branch scope.
- When an entitlement or permission is missing, metrics return `null` (hidden or `N/A` in UI — **never** shown as `₹0`).
- **UI Presentation Rule:** Internal workflow contexts (trips, hired dispatches, consolidated shipments) silently control eligibility and calculations in the backend; the UI organizes metrics purely by business purpose without exposing internal model names.

### 1.5 Decimal & Rounding Precision
- Monetary totals use `bcadd` / `bcsub` / `bccomp` (2 decimal places) in PHP where summed across rows.
- Overpayment guard: `max(0, balance_due)` on every open invoice and `outstanding_amount > 0` on every open hire.

---

## 2. Billing, Collections & Receivables (All 3 Scopes)

All customer billing metrics use `broker_invoices` and `broker_invoice_payments` (shared across all authorized billing contexts).

| Metric | Formula | Source Table(s) | Date Basis | Filters |
| --- | --- | --- | --- | --- |
| **Invoiced** | `SUM(invoice_total)` | `broker_invoices` | `invoice_date` in `[from, to]` | Finalized (`issued`, `paid`), non-deleted, entitled context, company/branch scope |
| **Invoice Count** | `COUNT(*)` | `broker_invoices` | `invoice_date` in `[from, to]` | Same as Invoiced |
| **Collected** | `SUM(amount_received + COALESCE(tds_amount, 0) + COALESCE(deduction_amount, 0))` | `broker_invoice_payments` JOIN `broker_invoices` | **`payment_date`** in `[from, to]` | Non-deleted payment, finalized non-deleted invoice, entitled context, company/branch scope |
| **Collection Rate (%)** | `(Collected / Invoiced) × 100` (rounded to 1 decimal; `null` if `Invoiced ≤ 0`) | Derived | Same period | Recalculated from summed numerators/denominators |
| **Customer Outstanding** | `SUM(GREATEST(balance_due, 0))` | `broker_invoices` | **As-of now** (ignores period filter) | Finalized, `balance_due > 0`, non-deleted, entitled context |
| **Open Invoice Count** | Count of open invoices where `GREATEST(balance_due, 0) > 0` | `broker_invoices` | As-of now | Same as Customer Outstanding |
| **Effective Due Date** | `due_date ?? (invoice_date + 30 days)` (`BrokerInvoice::effectiveDueDate()`) | `broker_invoices` | Per invoice | Used identically across KPIs, ageing, top overdue, and action links |
| **Due Today Count / Amount** | Open invoices where `effectiveDueDate() === today` | `broker_invoices` | As-of today | Same as Customer Outstanding |
| **Upcoming Collections (7d)** | Open invoices where `today ≤ effectiveDueDate() ≤ today + 7 days` | `broker_invoices` | As-of today | Same as Customer Outstanding |
| **Overdue Count / Amount** | Open invoices where `effectiveDueDate() < today` | `broker_invoices` | As-of today | Same as Customer Outstanding (`?payment_status=overdue` link matches this exact rule) |
| **Ageing Buckets** | `Not Due` (`due === null` or `due ≥ today`), `1–30 d`, `31–60 d`, `61–90 d`, `90+ d` where `daysOverdue = diffInDays(effectiveDueDate(), today)` | `broker_invoices` | As-of today | Sum of all 5 buckets === **Customer Outstanding** |
| **Top Overdue Customers** | Group overdue open invoices by `billing_customer_party_id`; sum `balance_due`, count invoices, take max `daysOverdue` (`oldest_days`); sort desc by amount; top 5 | `broker_invoices` | As-of today | Overdue open invoices only |
| **Invoice vs Collection Trend (6m)** | Monthly `invoiced` grouped by `invoice_date` vs monthly `collected` (`amount_received + tds_amount + deduction_amount`) grouped by `payment_date` | `broker_invoices`, `broker_invoice_payments` | 6 rolling months | Same finalized & entitled context rules |

---

## 3. Operational Volume & Direct Margin Calculations

### 3.1 LRs / Bilties Count
- **`lrs_in_period`**: Count of non-cancelled, non-deleted `lorry_receipts` inside `[from, to]` scoped to company/branch and entitled contexts.
- **Unallocated Bucket (`branch_id IS NULL`)**: Computed separately so `Company Total === SUM(Branches) + Unallocated` always holds.

### 3.2 Trip Operations (Internal: `ownFleetPeriodFinancials`)
- **Date basis:** `trips.start_at` between `from 00:00:00` and `to 23:59:59`.
- **Trip filter:** `company_id = ?`, `deleted_at IS NULL`, `status != 'cancelled'`, optional `branch_id` filter.

| Metric | Formula | Source |
| --- | --- | --- |
| **Trip Count** | `COUNT(*)` of matching trips | `trips` |
| **Total Distance (km)** | `SUM(COALESCE(trip_distance, expected_distance, 0))` | `trips` |
| **Trip Freight** | `SUM(freight_total + COALESCE(additional_charges_total, 0))` for non-cancelled, non-deleted LRs linked via `lr.trip_id IN matchingTrips` **OR** `lr.id IN matchingTrips.lorry_receipt_id` | `lorry_receipts` |
| **Trip Expenses** | `SUM(amount)` for non-deleted expenses on matching trips | `trip_expenses` |
| **Diesel Litres** | `SUM(CASE WHEN is_diesel = true THEN COALESCE(diesel_litres, 0) ELSE 0 END)` | `trip_expenses` |
| **Trip Margin** | `bcsub(Trip Freight, Trip Expenses, 2)` | Derived (excludes overheads — **not** net profit) |
| **Avg Mileage (km/L)** | `Total Distance / Diesel Litres` (`0.00` / displayed as `N/A` when `Diesel Litres = 0`) | Derived |

**Cross-Month LR Deduplication (`ownFleetDeduplicatedFreightByMonth`):**
When joining `lorry_receipts` to `trips` via `trips.lorry_receipt_id = lr.id OR lr.trip_id = trips.id`, each LR is deduplicated to **exactly one canonical trip/month** using priority:
1. Trip matching `lorry_receipts.trip_id` (canonical trip), else
2. Earliest `trips.start_at`.

### 3.3 Hired Dispatch Operations (Internal: `brokerPeriodFinancials`)
- **Date basis:** `lorry_receipts.lr_date` in `[from, to]`.
- **Filters:** Non-cancelled, non-deleted `lorry_hires` and `lorry_receipts`. Requires `BROKER_LORRY_HIRE` capability (otherwise hire cost/margin/payable return `null`).

| Metric | Formula | Source |
| --- | --- | --- |
| **LR Count** | `COUNT(*)` of matching non-cancelled LRs | `lorry_receipts` |
| **Customer Freight (all LRs)** | `SUM(freight_total)` over all matching LRs | `lorry_receipts` |
| **Hired LR Count** | Count of active hires linked to matching LRs in period | `lorry_hires` JOIN `lorry_receipts` |
| **Hired Customer Freight** | `SUM(lorry_receipts.freight_total)` **only** for LRs with an active hire | `lorry_hires` JOIN `lorry_receipts` |
| **Lorry Hire Cost (Gross)** | For each hire: `netPayable(freight_total, tds_amount, customAmountsTotal, adjustments) + tds_amount` (via `LorryHireCalculationService`) | `lorry_hires` + `adjustments` + `customAmounts` |
| **Hired Margin** | `bcsub(Hired Customer Freight, Lorry Hire Cost, 2)` | Derived (excludes overheads — **not** net profit) |
| **Transporter Payable (Outstanding)** | `SUM(outstanding_amount)` over **all** open non-cancelled hires where `outstanding_amount > 0` (via `LorryHireCalculationService::summarize()`) | **As-of now** (ignores period filter) |

### 3.4 Consolidated Shipment Operations (Internal: `partloadPeriodSummary`)
- **Bilty Count:** `COUNT(*)` of non-cancelled, non-deleted LRs where `lr_date` in `[from, to]`.
- **Shipment Freight:** `SUM(freight_total + COALESCE(additional_charges_total, 0))` for matching LRs.
- **Challan Count:** `COUNT(*)` of non-cancelled, non-deleted `partload_challans` where `challan_date` in `[from, to]` (returns `null` if challan add-on not entitled).
- **Inward Count:** `COUNT(*)` of non-deleted `partload_inward_registers` where `inward_date` in `[from, to]`.
- **Profit:** **Intentionally `null`** (no reliable direct cost ledger exists — **never** shown as `₹0`).

---

## 4. Consolidated Dashboard UI Formulas

These formulas combine compatible internal streams into unified purpose-based views **without** exposing internal model names:

| UI Card / Section | Formula | Notes |
| --- | --- | --- |
| **Operational Freight** (`Revenue & Margin Overview`) | `Trip Freight + Hired Customer Freight + Shipment Freight` (each only if present/entitled) | Combined operational freight value for the period |
| **Direct Operating Costs** | `Trip Expenses + Lorry Hire Cost` (only where recorded) | Shown as `N/A` if no costed stream applies |
| **Calculated Margin / Operating Margin** | `Trip Margin + Hired Margin` (only across streams with recorded direct costs) | Explicitly labeled *partial scope* when uncosted shipments exist; **excludes overheads** |
| **Margin %** | `(Calculated Margin / Margin Base Freight) × 100` where `Margin Base Freight = Trip Freight + Hired Customer Freight` | Excludes uncosted shipment freight from denominator so margin % is never diluted |
| **Pending Bilties** (`Live Operations`) | `Pending Trips + Bilties Awaiting Hire + Bilties Awaiting Loading` (each gated by entitlement + permission) | Consolidated operational backlog |
| **Inward Pending** (`Live Operations`) | `pending_forward + pending_deliveries` | Returns `null` (shown as `—`) unless user has **both** `can_view_inwards` and `can_view_deliveries` |
| **Total Bilties / LRs (6m Bar Chart)** | Per month: `trip_trend.trips + lr_trend.lrs + shipment_trend.bilties` | Single consolidated volume bar + `Inward Receipts` bar when applicable |
| **Monthly Financial Trend (6m Line Chart)** | Per month: `freight = trip.freight + hire.freight`, `direct_costs = trip.expenses + hire.hire_cost`, `margin = trip.profit + hire.profit` | Single consolidated line chart |
| **Company / Branch Expanded Margin** | `Trip Margin + Hired Margin` (if either present) | Displayed as `Calculated Margin (recorded costs)` |

---

## 5. Fleet Status, Utilization & Idle Trucks

- **Live Fleet Status** (`OwnFleetOperationalOverview` & `OwnFleetTripReportService`):
  - **On Trip / In Transit:** Active owned vehicles with a live `InProgress` trip across **all branches** of the company (prevents shared vehicles with `branch_id IS NULL` running in Branch B from appearing Available or Idle in Branch A).
  - **Available:** Active owned vehicles with no live `InProgress` trip.
  - **Invariant:** `Own Vehicles === Available + On Trip` (reconciles between Live Operations cards, Live Fleet Status strip, and Vehicle Utilization table).
- **Period Idle Days vs Days Since Last Trip:**
  - **`Idle days in selected period`** (`utilization.period_idle_label`): Days within the selected `[from, to]` period where the vehicle had no active trip.
  - **`Days since last trip`** (`idle_since_label`): Elapsed days since the vehicle's most recent trip ended (all-time / point-in-time), used for the Idle Trucks threshold filter (`7+ d`, etc.).

---

## 6. Reconciliation Invariants

All automated tests (`tests/Feature/UnifiedDashboardReconciliationTest.php`, `tests/Feature/BranchDashboardInsightsTest.php`) enforce:

1. **Branch → Company:** `Company Total === SUM(Branch Rows) + Unallocated (branch_id IS NULL)` for LRs, Invoiced, Collected, Customer Outstanding, and Overdue.
2. **Company → All Companies:** `Portfolio Total === SUM(Authorized Companies)` (excluding unentitled `null` values rather than coercing to `0`).
3. **Ageing → Outstanding:** `Not Due + (1–30 d) + (31–60 d) + (61–90 d) + (90+ d) === Customer Outstanding`.
4. **Overdue Consistency:** Primary KPI overdue count/amount === Ageing overdue sum === Top Overdue Customers scope === `?payment_status=overdue` drill-down.
5. **No Double Counting:** Cross-month LR-to-trip `OR` joins are deduplicated to one canonical month; overpaid invoices are floored at `0.00`.
6. **No Fake Profit:** Uncosted shipments and `consolidated_net_profit` remain `null` (never `₹0`).
7. **Collection Date Integrity:** Collections are attributed by `payment_date` (not `invoice_date`) and include `tds_amount` + `deduction_amount`.
