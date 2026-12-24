# Subscription Entitlement Matrix (Implementation Register)

**Authority:** `App\Domains\Subscription\Entitlement\CompanyCapabilityResolver` + `CompanyCapabilities` + `AddonDependencyResolver`  
**Last updated:** 2026-12-24 (paid conversion permanently supersedes trial entitlements, reminders, and lifecycle date display)  
**Status:** Implementation register — Broker Micro leakage corrected; lead-based trials documented in `LEAD_BASED_TRIAL_ENTITLEMENTS.md`.

## Resolution rules

1. **Company-scoped only** — never resolve entitlements across Owner-held companies in one session.
2. **Lifecycle** — `SubscriptionEntitlementGate` + `CoreModuleEntitlementResolver` + `LifecyclePolicyService` (`trial_enabled`, `trial_days`, `trial_include_accounting`, `paid_grace_days`) determine active vs historical modules. Active trial modules resolve live from the linked CRM Lead Interested Products (`LeadTrialEntitlementSyncService`); `trialed_modules` is a synchronized operational/audit mirror. Invitation product snapshots are historical only. Active paid / PaidGrace ignore Lead products and unexpired trial modules. After a paid contract has been activated, trial coverage remains historical only: expiry or cancellation does not restore Trial status, trial reminders, or trial modules. Lifecycle dates follow the effective status (`Trial Ends On`, `Renewal Date`, `Grace Period Ends On`, `Expired On`, `Cancellation Date`).
3. **Capabilities** — each boolean is `read` / `mutate` from **purchased** (or trial-snapshot) core module + **explicit feature add-ons** + lifecycle (trial, grace, expired). Parent module purchase does **not** activate separately priced add-ons. Trial feature add-ons are filtered to parents present in the trial snapshot.
4. **RBAC** — subscription capability does not bypass role permissions (`PermissionAuthorizer`).
5. **Shared masters** — parties, stations, bank/cash, documents remain readable when historical view is allowed; mutations follow `mutations_allowed`.
6. **Admin-controlled capacity & thresholds** — `CommercialCapacityResolver` resolves dynamic `branches`, `users`, `storage_gb`, `vehicles`, `lr_credits_broker`, `lr_credits_partload`, and `sms_credits` per plan/module/global rule; `LifecyclePolicyService` supplies configurable `storage_alert_percent`, `storage_block_percent`, `quota_alert_percent`, `quota_block_percent`, and `owner_is_billable_seat`.

## Module → capability map (summary)

| Subscription layer                    | Representative capabilities                                                                                                                        |
| ------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Broker (base plan)**                | `broker.lr`, `broker.deliveries`, `broker.linked_bilties`, `vehicle.ownership.market`                                                              |
| **Broker + `lorry_hire_voucher`**     | `broker.lorry_hire`, `broker.vouchers`, `broker.daily_payments`, `broker.book_balance`                                                             |
| **Broker + `invoice`**                | `broker.invoices` (also contributes to shared customer invoices/payments)                                                                          |
| **OwnFleet (base)**                   | `ownfleet.lr`, `ownfleet.trips`, `ownfleet.trip_expenses`, `ownfleet.diesel`, `ownfleet.invoices`, `vehicle.ownership.own`                         |
| **OwnFleet Phase 10 add-ons**         | documents / tyres / batteries / maintenance / inventory / workshop (per purchased code)                                                            |
| **Partload (base)**                   | `partload.lr`, pipeline, `partload.invoices`                                                                                                       |
| **Partload + `challan_main_challan`** | `partload.challans`, `partload.main_challans`                                                                                                      |
| **Partload + `inward_dr`**            | `partload.inwards`, `partload.delivery_receipts`                                                                                                   |
| **Accounting (add-on)**               | `accounting`                                                                                                                                       |
| **Shared**                            | `customer_invoices` / `customer_payments` only when a source module+feature is entitled; `lr.unified` (Broker+OwnFleet); `enquiries`; core masters |

## Configurable Add-on Dependency Rules (`AddonDependencyResolver`)

| Attribute                     | Supported Values / Rules                                                                       | Enforcement Surface                                                  |
| ----------------------------- | ---------------------------------------------------------------------------------------------- | -------------------------------------------------------------------- |
| `addon_type`                  | `feature` \| `capacity` \| `credit` \| `storage`                                               | Catalogue admin + purchase UI grouping + calculator capacity mapping |
| `charge_type`                 | `recurring` \| `one_time` \| `usage_pack`                                                      | `BillingPeriodService` / `SubscriptionPurchaseService`               |
| `parent_mode`                 | `none` (global), `single` (exactly 1 parent), `any` (≥1 parent), `all` (every declared parent) | `AddonDependencyResolver::resolveEligibility()` + purchase UI lock   |
| `required_parent_modules`     | Subset of `['broker', 'ownfleet', 'partload']`                                                 | Acyclic validated at save; auto-deselected in Owner purchase UI      |
| `required_parent_addon_codes` | Acyclic references to sibling add-on codes in the same catalogue version                       | BFS cycle rejection + transitive eligibility resolution              |
| `available_on_new_purchase`   | Boolean (`true` / `false`)                                                                     | Filters & enforces initial purchase eligibility                      |
| `available_on_renewal`        | Boolean (`true` / `false`)                                                                     | Filters & enforces renewal eligibility                               |
| Quantifiable step constraints | `is_quantifiable`, `min_quantity` (≥1), `max_quantity`, `quantity_increment`                   | Validated by server quote endpoint and UI increment stepper          |

## Cross-module dependency matrix (approved intent)

| Functionality            | Broker | OwnFleet | Partload | Accounting    |
| ------------------------ | ------ | -------- | -------- | ------------- |
| Market Vehicle FTL Bilty | Yes    | No       | No       | No            |
| Own Vehicle FTL Bilty    | No     | Yes      | No       | No            |
| Partload Bilty           | No     | No       | Yes      | No            |
| Customer Invoice         | Yes    | Yes      | Yes      | As applicable |
| Customer Payment         | Yes    | Yes      | Yes      | As applicable |
| Full Accounting Suite    | No     | No       | No       | Yes (add-on)  |
| Tally Export             | No     | No       | No       | Yes (add-on)  |

## Enforcement surfaces (verified present)

| Surface                  | Mechanism                                                                         |
| ------------------------ | --------------------------------------------------------------------------------- |
| HTTP / Inertia           | Middleware + controller `CompanyCapabilityResolver::allows*`                      |
| Policies / services      | `CoreModuleEntitlementResolver`, `AddonDependencyResolver`, capability constants  |
| Sidebar                  | `WorkspaceNavigationService` (strict max 2-level hierarchy) + shared capabilities |
| Vehicle ownership        | `allowedVehicleOwnerships()`                                                      |
| Party roles              | `allowedPartyRoles()`                                                             |
| Print templates & emails | `PrintTemplateResolver` + `config/print_template_entitlements.php`                |

## Verification matrix (SUB-01…SUB-15)

| ID     | Coverage (local)                                                              |
| ------ | ----------------------------------------------------------------------------- |
| SUB-01 | `SubscriptionCombinationMatrixTest` dataset                                   |
| SUB-02 | same                                                                          |
| SUB-03 | same                                                                          |
| SUB-04 | same                                                                          |
| SUB-05 | same (broker + partload)                                                      |
| SUB-06 | same (ownfleet + partload)                                                    |
| SUB-07 | same (all operational)                                                        |
| SUB-08 | same + accounting nav flag                                                    |
| SUB-09 | same (ownfleet + accounting)                                                  |
| SUB-10 | same (partload + accounting)                                                  |
| SUB-11 | same (all operational + accounting)                                           |
| SUB-12 | `BrokerActivationAndEntitlementMatrixTest` (trial / initial lifecycle)        |
| SUB-13 | same (`paid_grace_broker` — read, no mutate)                                  |
| SUB-14 | same (`expired_broker`)                                                       |
| SUB-15 | same + `tests/e2e/subscription/commercial-configuration-and-checkout.spec.ts` |

## Named route catalog & related code

- Named route sample map: `config/subscription_route_capabilities.php`
- Regression tests: `tests/Feature/Subscription/{SubscriptionCombinationMatrixTest,BrokerActivationAndEntitlementMatrixTest,SubscriptionPricingTest,SubscriptionCatalogueAdministrationTest}.php`, `tests/Feature/LegacyAdminSubscriptionsControlPlaneParityTest.php`, `tests/Feature/EntitlementAndDriverWorkflowTest.php`
- Related docs: `docs/engineering/SUBSCRIPTION_COMMERCIAL_CONFIGURATION.md`, `docs/engineering/SUBSCRIPTION_PRICING_RULES.md`
- `app/Domains/Subscription/Entitlement/CompanyCapabilities.php`
- `app/Domains/Subscription/Entitlement/CompanyCapabilityResolver.php`
- `app/Domains/Subscription/Entitlement/CoreModuleEntitlementResolver.php`
- `app/Domains/Subscription/Catalogue/AddonDependencyResolver.php`
- `app/Domains/Company/WorkspaceNavigationService.php`
