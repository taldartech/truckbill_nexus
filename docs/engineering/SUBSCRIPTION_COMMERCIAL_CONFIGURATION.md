# Subscription Commercial Configuration (Control Plane Guide)

**Authority:** `App\Domains\Subscription\{Catalogue,Capacity,Lifecycle}`  
**Last updated:** 2026-12-24  
**Admin Surface:** `/admin/subscription-catalogue` (`Admin\SubscriptionCatalogueController`)

## 1. Overview & Architecture

TruckBill commercial billing configuration is database-driven and platform-administered via `Admin → Subscription Catalogue`. Changes to live prices, add-on dependencies, included capacities, billing periods, discount rules, or lifecycle thresholds require no application redeployment and preserve every existing contracted subscription and finalized invoice snapshot.

All mutating control-plane actions run inside `AuditedTransaction` under platform internal tenant context (`TenantContext(isInternal: true)`), enforce a mandatory non-empty audit `remark`, and emit immutable `AuditLog` entries.

Discount Configuration lists live discount names, percentages, and status. Authorized administrators can edit a percentage, activate or deactivate a discount, and add a supported rule. Priority, effective dates, and stacking stay under Advanced options. The Effective Pricing & Capacity Snapshot shows included capacity only.

## 2. Dynamic Billing Periods & Period Pricing

- **Model:** `SubscriptionBillingPeriod` (`subscription_billing_periods`), managed by `BillingPeriodService` & `CommercialCatalogueConfigService`.
- **Duration units:** `day` (explicit `duration_days`, prorated against `365`), `month`, and `year` (`billing_months` derived as `duration_value * 12`).
- **Eligibility flags:** `is_active`, `allow_new_purchase`, `allow_renewal`, `instalment_count`, `discount_percent`, and display `sort_order`.
- **Per-Period Explicit Pricing:**
    - `SubscriptionPlanPeriodPrice` (`subscription_plan_period_prices`) and `SubscriptionAddonPeriodPrice` (`subscription_addon_period_prices`) allow explicit prices per `(plan|addon, billing_period_code)`.
    - `BillingPeriodService::resolvePlanPeriodPrice()` and `resolveAddonPeriodPrice()` use active explicit period price overrides first, falling back to proportional scaling from `annual_price` (`annual_price * duration_days / 365` or `annual_price * billing_months / 12`).
- **Owner Checkout Simplification:** When only one eligible billing period exists for a flow (`initial` or `renewal`), `/management/companies/{company}/subscription/purchase` automatically locks and compacts the billing period selector.
- **Admin UI:** Billing Period Configuration lists live period names, discounts, and status. Authorized administrators can change a discount or availability independently. Inactive periods remain valid on existing contracts and are hidden from new selections. Duration, eligibility, and sort order stay under Advanced options.

## 3. Configurable Parent-Dependent Add-ons

- **Model:** `SubscriptionAddon` (`subscription_addons`), validated and evaluated by `AddonDependencyResolver`.
- **Classifications:**
    - `addon_type`: `feature | capacity | credit | storage`
    - `charge_type`: `recurring | one_time | usage_pack`
- **Parent Dependency Modes (`parent_mode`):**
    - `none`: Global/independent add-on; requires zero parent dependencies.
    - `single`: Requires exactly one configured parent module or parent add-on.
    - `any`: Eligible when **at least one** configured parent module (`required_parent_modules`) or parent add-on (`required_parent_addon_codes`) is selected/active.
    - `all`: Eligible only when **all** configured parent modules and parent add-ons are selected/active.
- **Safety & Bounds:**
    - `AddonDependencyResolver::validateConfiguration()` enforces exact mode constraints, validates all module/add-on references within the catalogue version, rejects self-dependencies, and runs BFS cycle detection (`assertAcyclic`) to prevent circular add-on graphs.
    - Quantifiable add-ons enforce `min_quantity` (≥ 1), optional `max_quantity`, and `quantity_increment` step validation on both server quote calculation and client selection.
    - Flow flags (`available_on_new_purchase`, `available_on_renewal`) restrict visibility and quote eligibility per flow (`initial`, `renewal`, `upgrade`).

## 4. Included Capacity Rules

- **Model:** `SubscriptionIncludedCapacityRule` (`subscription_included_capacity_rules`), evaluated by `CommercialCapacityResolver`.
- **Resource Types:** `branches`, `users`, `storage_gb`, `vehicles`, `lr_credits_broker`, `lr_credits_partload`, `sms_credits`.
- **Scoping & Specificity:** `global`, `module` (`broker|ownfleet|partload`), or `plan` (`plan_id`), prioritized `plan → module → global` then `sort_order`, filtered by `is_active` and `effective_from`/`effective_until` windows.
- **Aggregation Strategies:** `shared`, `highest`, `cumulative`, `module_specific`, `plan_units`, plus boolean `is_enabled` and `is_unlimited` flags.
- **Consumer Parity:** Both `SubscriptionPurchaseService` (live quote, activation, capacity provisioning) and `SubscriptionCalculatorService` (admin simulator) derive extra billable quantities by subtracting `CommercialCapacityResolver::resolve()` allowances.

## 5. Lifecycle & Threshold Policy

- **Model:** `SubscriptionLifecyclePolicy` (`subscription_lifecycle_policies`), resolved by `LifecyclePolicyService` (with `config/subscription.php` fallback).
- **Admin Controls:**
    - `trial_enabled`, `trial_days`, `trial_include_accounting`
    - `paid_grace_days`
    - `owner_is_billable_seat`
    - `storage_alert_percent`, `storage_block_percent`
    - `quota_alert_percent`, `quota_block_percent`
    - `display_list_divisor`

## 6. Effective-Dated Catalogue Versioning (Draft → Impact → Publish)

- **Workflow Service:** `CommercialVersioningService` (`SubscriptionCatalogueVersion`).
- **Statuses:** `draft`, `published`, `archived` (enforces at most one open draft at a time).
- **Steps:**
    1. **Create Draft (`createDraftFromActive`):** Deep-clones plans, plan period prices, add-ons, add-on period prices, included capacity rules, and discount rules from the live catalogue into an isolated draft (`is_active = false`, `status = 'draft'`).
    2. **Preview Impact (`previewImpact`):** Diffs plan/add-on/discount-rule changes against live catalogue, simulates 1-module / 2-module / 3-module reference quotes, and reports `active_subscriptions_unaffected`.
    3. **Publish (`publish`):** Sets `status = 'published'`, `is_active = true`, `effective_from`, `published_at`, `published_by_user_id`, and `publish_remark`. Immediate publishes (`effective_from <= now()` or blank) archive prior active versions; future-dated publishes display as `Scheduled` in the control plane until their `effective_from` timestamp arrives.
- **Snapshot Pinning:** Active company subscriptions remain pinned to their contracted catalogue items/prices (`CompanySubscriptionItem`); new catalogue changes affect future new purchases, upgrades, and renewals only.
