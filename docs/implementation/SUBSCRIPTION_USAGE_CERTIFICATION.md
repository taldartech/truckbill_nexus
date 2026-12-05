# Subscription Usage & Entitlement Certification

**Status:** Local certification in progress  
**Baseline HEAD:** `072c18ad2db93c03fdd94210e0a6a4db1222b9e6`  
**Date:** 5 December 2026

## Usage calculation sources (authoritative)

| Resource | Source |
| --- | --- |
| Broker / Partload bilty quotas | `CompanyQuotaCounter` via `QuotaAllocationService` |
| Branches / seats / vehicles / storage limits | `CompanyCapacityService` |
| Storage used bytes | `StorageReconciliationService` |
| Communication / service credits | `SubscriptionCreditLedger` |
| Owner presentation | `OwnerSubscriptionController@overview` → `usage_cards` + `feature_entitlements` |

Owner Panel **Subscription Usage** cards reuse those sources. No parallel counter system was introduced.

## Feature presentation

`feature_entitlements` classifies catalogue feature add-ons relative to entitled parent modules:

- `purchased` — active on the paid contract  
- `available` — parent entitled, add-on not purchased (e.g. Broker Micro → Lorry Hire/Voucher + Invoice)  
- `suspended` — purchased but parent dependency inactive  
- `expired` — historically present, not currently active  

## Automated evidence (local disposable PostgreSQL `:5433`)

| Suite | Result |
| --- | --- |
| `BrokerActivationAndEntitlementMatrixTest` | 5 passed |
| `OwnerSubscriptionOverviewCompletenessTest` | 1 passed (asserts usage_cards + feature_entitlements; Broker-only shows hire/invoice as available) |

## Browser / Playwright / dual-DB / preflight

Tracked for completion in this assignment:

- [ ] Broker Micro purchase journey (browser) without hire/invoice  
- [ ] Add-on upgrade same session  
- [ ] Enquiry Create Bilty vs Create Bilty & Lorry Hire  
- [ ] OwnFleet / Partload optional feature isolation  
- [ ] MySQL 8.4 focused regression  
- [ ] `NEXUS_TEST_DB_PORT=5433 composer ci:preflight`  
- [ ] Historical entitlement mismatch dry-run audit  
- [ ] Playwright CI coverage additions  

## Historical mismatch policy

Unauthorized historical Hire/Invoice/Challan records created under the prior resolver must be reported for Product Owner review. Do **not** auto-delete, auto-activate unpaid add-ons, or reverse financials.
