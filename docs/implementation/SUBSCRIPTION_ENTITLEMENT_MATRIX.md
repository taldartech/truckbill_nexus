# Subscription Entitlement Matrix (Implementation Register)

**Authority:** `App\Domains\Subscription\Entitlement\CompanyCapabilityResolver` + `CompanyCapabilities`  
**Last updated:** 2026-12-03 (local — production readiness Stage 2 baseline)  
**Status:** Implementation register — expand route/screen coverage in certification passes.

## Resolution rules

1. **Company-scoped only** — never resolve entitlements across Owner-held companies in one session.
2. **Lifecycle** — `SubscriptionEntitlementGate` + `CoreModuleEntitlementResolver` determine active vs historical modules.
3. **Capabilities** — each boolean is `read` / `mutate` from subscription module presence + lifecycle (trial, grace, expired).
4. **RBAC** — subscription capability does not bypass role permissions (`PermissionAuthorizer`).
5. **Shared masters** — parties, stations, bank/cash, documents remain readable when historical view is allowed; mutations follow `mutations_allowed`.

## Module → capability map (summary)

| Subscription module                 | Representative capabilities                                                                                                                    |
| ----------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------- |
| **Broker**                          | `broker.lr`, `broker.lorry_hire`, `broker.vouchers`, `broker.deliveries`, `broker.invoices`, `broker.book_balance`, `vehicle.ownership.market` |
| **OwnFleet**                        | `ownfleet.lr`, `ownfleet.trips`, `ownfleet.trip_expenses`, `ownfleet.diesel`, `ownfleet.invoices`, `vehicle.ownership.own`                     |
| **Partload**                        | `partload.lr`, `partload.challans`, `partload.inwards`, `partload.invoices`, `vehicle.ownership.market`                                        |
| **Accounting (add-on)**             | `accounting`                                                                                                                                   |
| **Shared (any operational module)** | `customer_invoices`, `customer_payments`, `lr.unified` (Broker+OwnFleet only), `enquiries`, core masters                                       |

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

| Surface             | Mechanism                                                    |
| ------------------- | ------------------------------------------------------------ |
| HTTP / Inertia      | Middleware + controller `CompanyCapabilityResolver::allows*` |
| Policies / services | `CoreModuleEntitlementResolver`, capability constants        |
| Sidebar             | `WorkspaceNavigationService` + shared Inertia capabilities   |
| Vehicle ownership   | `allowedVehicleOwnerships()`                                 |
| Party roles         | `allowedPartyRoles()`                                        |

## Verification backlog (SUB-01…SUB-15)

| ID     | Coverage (local)                                                       |
| ------ | ---------------------------------------------------------------------- |
| SUB-01 | `SubscriptionCombinationMatrixTest` dataset                            |
| SUB-02 | same                                                                   |
| SUB-03 | same                                                                   |
| SUB-04 | same                                                                   |
| SUB-05 | same (broker + partload)                                               |
| SUB-06 | same (ownfleet + partload)                                             |
| SUB-07 | same (all operational)                                                 |
| SUB-08 | same + accounting nav flag                                             |
| SUB-09 | same (ownfleet + accounting)                                           |
| SUB-10 | same (partload + accounting)                                           |
| SUB-11 | same (all operational + accounting)                                    |
| SUB-12 | `BrokerActivationAndEntitlementMatrixTest` (trial / initial lifecycle) |
| SUB-13 | same (`paid_grace_broker` — read, no mutate)                           |
| SUB-14 | same (`expired_broker`)                                                |
| SUB-15 | same (mid-activation / purchase flows in activation suite)             |

Browser matrices for every SUB row remain **Pending** in `PRODUCTION_READINESS_REGISTER.md`.

## Named route catalog

Authoritative sample map: `config/subscription_route_capabilities.php`  
Regression tests: `tests/Feature/Subscription/SubscriptionCombinationMatrixTest.php`  
Broader HTTP matrix: `tests/Feature/EntitlementAndDriverWorkflowTest.php`, `tests/Feature/Subscription/BrokerActivationAndEntitlementMatrixTest.php`

## Related code

- `app/Domains/Subscription/Entitlement/CompanyCapabilities.php`
- `app/Domains/Subscription/Entitlement/CompanyCapabilityResolver.php`
- `app/Domains/Subscription/Entitlement/CoreModuleEntitlementResolver.php`
- `app/Domains/Company/WorkspaceNavigationService.php`
