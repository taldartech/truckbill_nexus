# Subscription Feature Entitlement Audit

**Status:** Corrective implementation complete (local; no push)  
**Baseline HEAD:** `072c18ad2db93c03fdd94210e0a6a4db1222b9e6`  
**Date:** 5 December 2026

## Root cause

`CompanyCapabilityResolver` granted Broker add-on capabilities (`broker.lorry_hire`, `broker.vouchers`, `broker.daily_payments`, `broker.book_balance`, `broker.invoices`) whenever the Broker **core module** was active. The commercial catalogue prices those capabilities as independent feature add-ons (`lorry_hire_voucher`, `invoice`). The same leakage pattern existed for Partload `challan_main_challan` / `inward_dr` and for shared `customer_invoices` / `customer_payments` (any core module).

A secondary UI leak remained in `BrokerOperationalOverview`: Broker module entitlement alone populated Branch Dashboard hire/voucher links and hire metric cards. That is corrected so links/metrics require the purchased add-on + RBAC.

## Correction

Authoritative resolution now requires:

| Capability group                                             | Requires                                                 |
| ------------------------------------------------------------ | -------------------------------------------------------- |
| Broker LR, deliveries, linked bilties                        | Broker module                                            |
| Broker Lorry Hire / Vouchers / Daily Payments / Book Balance | Broker + `lorry_hire_voucher`                            |
| Broker Invoices                                              | Broker + `invoice`                                       |
| OwnFleet base (LR, trips, diesel, base expenses, invoices)   | OwnFleet module                                          |
| Phase 10 fleet assets                                        | OwnFleet + respective add-on (unchanged)                 |
| Partload LR / pipeline                                       | Partload module                                          |
| Partload Challans / Main Challans                            | Partload + `challan_main_challan`                        |
| Partload Inwards / Delivery Receipts                         | Partload + `inward_dr`                                   |
| Shared Customer Invoices / Payments                          | Broker+invoice **or** OwnFleet base **or** Partload base |
| Accounting                                                   | `accounting` add-on (unchanged)                          |

Trial unlocks the commercial feature add-on set via `CoreModuleEntitlementResolver::trialFeatureAddonCodes()`. Paid conversion to a narrower plan does not retain trial-only add-ons.

## Domain + route enforcement

- Route middleware continues to map routes → capability codes (`config/subscription_route_capabilities.php`).
- Domain services assert feature mutate capability (Broker hire/voucher/invoice/book balance; Partload challan/main challan/inward/DR).
- Navigation intersects capability + RBAC (Partload challan/inward keys no longer use parent-module-only flags).
- Branch Dashboard hire/voucher shortcuts and hire metrics require `lorry_hire_voucher` (not Broker alone).

## Enquiry conversion (ADR-016 amendment)

- Broker **with** `lorry_hire_voucher`: Create Bilty & Lorry Hire (atomic).
- Broker **without** add-on: Create Bilty only; hire freight readiness omitted; no hidden Hire.

## Broker commercial matrix (certified by Pest)

| Scenario                                  | Base Bilty | Hire/Voucher | Invoice |
| ----------------------------------------- | ---------- | ------------ | ------- |
| Broker plan only                          | Allowed    | Denied       | Denied  |
| Broker + `lorry_hire_voucher` + `invoice` | Allowed    | Allowed      | Allowed |

## Historical mismatch dry-run

Command: `php artisan subscription:audit-historical-feature-entitlements`

Reports companies with operational feature records that lack the corresponding purchased add-on. Never deletes, activates, charges, or reverses financials.

## Remaining policy notes

- `advanced_expense` remains catalogue-defined; OwnFleet trip expenses stay in OwnFleet base until Product Owner clarifies advanced-vs-basic expense boundary.
- Historical records are not deleted; historical read follows existing grace/restricted policy when the add-on was previously purchased/trialed.
