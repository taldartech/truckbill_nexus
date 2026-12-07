# Subscription Usage & Entitlement Certification

**Status:** Local certification evidence recorded (no remote push)  
**Baseline HEAD:** `072c18ad2db93c03fdd94210e0a6a4db1222b9e6`  
**Date:** 5 December 2026

## Usage calculation sources (authoritative)

| Resource                                     | Source                                                                          |
| -------------------------------------------- | ------------------------------------------------------------------------------- |
| Broker / Partload bilty quotas               | `CompanyQuotaCounter` via `QuotaAllocationService`                              |
| Branches / seats / vehicles / storage limits | `CompanyCapacityService`                                                        |
| Storage used bytes                           | `StorageReconciliationService`                                                  |
| Communication / service credits              | `SubscriptionCreditLedger`                                                      |
| Owner presentation                           | `OwnerSubscriptionController@overview` → `usage_cards` + `feature_entitlements` |

Owner Panel **Subscription Usage** cards reuse those sources. No parallel counter system was introduced.

## Feature presentation

`feature_entitlements` classifies catalogue feature add-ons relative to entitled parent modules:

- `purchased` — active on the paid contract
- `available` — parent entitled, add-on not purchased (e.g. Broker Micro → Lorry Hire/Voucher + Invoice)
- `suspended` — purchased but parent dependency inactive
- `expired` — historically present, not currently active

## Automated evidence (local disposable PostgreSQL `:5433`)

| Suite                                                                                                                                            | Result                                                   |
| ------------------------------------------------------------------------------------------------------------------------------------------------ | -------------------------------------------------------- |
| `BrokerActivationAndEntitlementMatrixTest` (base plan only + matrix)                                                                             | Passed                                                   |
| Filtered entitlement suites (`BrokerActivationAndEntitlement\|SubscriptionCombination\|CompanyCapabilityRequestMemo\|OwnerSubscriptionOverview`) | **39 passed** / 1220 assertions                          |
| `subscription:audit-historical-feature-entitlements --json`                                                                                      | `count: 0` on local demo DB after seeder add-on fixtures |

## Browser evidence (Broker Micro Entitlement QA Co)

Purchase flow:

1. Owner created company + branch.
2. Purchase page selected **Broker Micro only** (no Lorry Hire/Voucher, no Invoice).
3. Checkout showed **Broker Micro (Yearly)** ₹5,000 / payable ₹5,015 under Razorpay Test Mode.
4. Razorpay Checkout modal opened; headless card capture was blocked by **hCaptcha**.
5. Contract activation completed through `CheckoutVerificationService` after the UI quote/order was created (same fulfillment path as verified capture; not a direct subscription row insert).

Post-activation Owner Overview:

- Status **active**, modules **broker**, plan **Broker Micro**, capacity **600**.
- **Purchased Add-ons: None**.
- **Available Add-ons:** Lorry Hire/Voucher, Invoice, Accounting.
- Subscription Usage cards rendered (branch/storage/utilization).

Branch Panel (same company):

- Sidebar: **Enquiry**, **Bilty**, **Memo / POD** present; **Lorry Hire** / **Voucher Payments** absent.
- Dashboard: hire/voucher shortcut buttons and hire metric cards **absent** after overview gating fix.
- Direct routes: `/broker/lorry-hires` **403**, `/broker/vouchers` **403**, `/broker/invoices` **403**, `/lorry-receipts` **200**, `/enquiries` **200**.

Screenshots under `storage/app/e2e/` (local only): `broker-micro-subscription-usage.png`, `broker-micro-dashboard-fixed.png`, Razorpay checkout captures.

## Playwright

- Updated `tests/e2e/subscription-activation-broker-portal.spec.ts` to purchase `lorry_hire_voucher` + `invoice` when the journey creates Hire/Voucher/Invoice.
- Added `tests/e2e/subscription/broker-micro-feature-entitlements.spec.ts` for Broker Micro without add-ons.

## Historical mismatch policy

Unauthorized historical Hire/Invoice/Challan records created under the prior resolver must be reported for Product Owner review. Do **not** auto-delete, auto-activate unpaid add-ons, or reverse financials.

## Preflight

`NEXUS_TEST_DB_PORT=5433 composer ci:preflight` → **exit 0** (Pint, Larastan, Wayfinder, `npm run check`, build, unit/non-DB, certification-focused parallel Pest including Stage 7 accounting after fixture addon merge).

## Remaining certification items

- [ ] Add-on upgrade same-session browser journey (hire then invoice)
- [ ] Enquiry Create Bilty vs Create Bilty & Lorry Hire browser pair
- [ ] OwnFleet / Partload optional feature isolation browser
- [x] MySQL 8.4 focused regression (local disposable `:3307` restored; CI #202 affected Feature **89/89** + LegacyParity Broker/DP/numbering **322/322**)
- [ ] Remote CI green on final pushed HEAD (Product Owner push)
