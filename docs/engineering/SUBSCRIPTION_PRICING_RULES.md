# Subscription Pricing & Discount Rules (Authoritative Specification)

**Authority:** `App\Domains\Subscription\Pricing\{CommercialPricingPolicyService,SubscriptionPricingCalculator}` & `SubscriptionPurchaseService`  
**Last updated:** 2026-12-04  
**Simulator Surface:** `/admin/subscription-calculator` (`Admin\SubscriptionCalculatorController`)

## 1. Authoritative Evaluation Pipeline

Both customer checkout (`/management/companies/{company}/subscription/quote` & `purchase`) and the internal Admin Pricing Simulator (`/admin/subscription-calculator/quote`) share the same domain calculation pipeline (`SubscriptionPurchaseService::quote()` → `CommercialPricingPolicyService::evaluate()` → `SubscriptionPricingCalculator::calculateFromPeriodAmount()`).

Never duplicate pricing arithmetic on the React/TypeScript client.

## 2. Global Pricing Policy Switches

Stored in `subscription_pricing_policies` (`SubscriptionPricingPolicy::current()`):

| Switch / Setting            | Default    | Effect                                                                   |
| --------------------------- | ---------- | ------------------------------------------------------------------------ |
| `bundle_discount_enabled`   | `true`     | Enables/disables multi-module bundle discounts globally                  |
| `period_discount_enabled`   | `true`     | Enables/disables billing-period percentage discounts globally            |
| `renewal_discount_enabled`  | `true`     | Enables/disables loyalty renewal discounts globally                      |
| `mid_term_discount_enabled` | `true`     | Enables/disables mid-term module addition discounts                      |
| `promo_codes_enabled`       | `true`     | Controls promo code input visibility and backend acceptance              |
| `proration_enabled`         | `true`     | Toggles actual-day proration vs full-period charging on mid-term items   |
| `monetary_cap_enabled`      | `true`     | Enforces global monetary discount ceiling across stacked discounts       |
| `monetary_cap_percent`      | `30.00`    | Maximum monetary discount percentage allowed when cap is active          |
| `stacking_mode`             | `compound` | Percentage stacking strategy: `compound` \| `additive` \| `highest_only` |
| `quote_expiry_minutes`      | `60`       | TTL (minimum 5 minutes) for issued `SubscriptionQuote` tokens            |

When `promo_codes_enabled` is `false`, `SubscriptionPurchaseService` rejects promo code redemption attempts with a domain exception and `/management/companies/{company}/subscription/purchase` hides the Promo Code box.

## 3. Configurable Discount Rules

Stored in `subscription_discount_rules` (`SubscriptionDiscountRule`) scoped per `SubscriptionCatalogueVersion` and ordered by `priority`, then `name`:

- **Rule Types (`rule_type`):**
    - `bundle_tier`
    - `billing_period`
    - `renewal`
    - `mid_term_module`
    - `capacity_tier`
    - `custom_promotional`
- **Discount Methods (`discount_method`):**
    - `percentage` (`discount_value` %)
    - `fixed_amount` (`discount_value` ₹)
    - `extra_months` (`extra_months` — excluded from monetary cap per Rules §15)
- **Rule Criteria & Scoping:**
    - Flow toggles: `allow_initial`, `allow_upgrade`, `allow_renewal`
    - Module bounds: `min_modules`, `max_modules` (evaluates `existingModuleCount` for `mid_term_module`, otherwise selected module count)
    - Period restriction: optional `billing_period_code`
    - Capacity threshold: optional `min_capacity_units`
    - Target modules: optional `target_modules` list
    - Effective window: optional `effective_from` / `effective_until`
    - Rule stacking policy (`stacking_policy`): `combine` or `mutually_exclusive`

When a catalogue version has zero configured `SubscriptionDiscountRule` rows, `CommercialPricingPolicyService::evaluate()` preserves canonical fallback behavior (`SubscriptionPricingCalculator` 0%/10%/15% bundle, 5% renewal, mid-term module tier). Whenever rules exist, each rule produces an explicit trace in `applied_rules` or `rejected_rules` with exact rejection reasons.

## 4. Discount Stacking Modes & Monetary Cap

- **`compound` (default):** Applies bundle → period → renewal → extra rule percentages sequentially on remaining working amount, followed by fixed discounts and promo codes, clamping each step to `remainingCap = monetaryCap - priorMonetaryDiscounts`.
- **`additive`:** Sums eligible percentage tiers (up to `monetary_cap_percent` when `monetary_cap_enabled = true`) against the pre-bundle period amount before applying fixed extras/coupons within remaining cap.
- **`highest_only`:** Keeps only the single highest percentage across `bundle_percent`, `period_percent`, `renewal_percent`, and `extra_percent` for non-upgrade flows, zeroing the remaining percentage buckets.
- **Extra Months Exclusion:** `extra_months` from rules and promo codes extend the subscription term without consuming `monetary_cap`.
- **UI Transparency:** `0%` and disabled discount buckets are suppressed on customer quotes; `applied_rules` badges show active rule breakdowns cleanly.

## 5. Quote Integrity Tokens (`quote_token`)

- Unless `skip_quote_persist = true` (used by Admin Pricing Simulator / draft impact previews), `SubscriptionPurchaseService::quote()` persists a `SubscriptionQuote` record with `quote_token`, `catalogue_version_id`, resolved configuration snapshot, monetary totals, and `expires_at` (`now + quote_expiry_minutes`).
- Checkout submission passes `quote_token`. `SubscriptionPurchaseService` locks the stored `SubscriptionQuote` row for update and validates expiration, ownership, and configuration digest, preventing silent checkout total drift if Admin pricing changed mid-session; expired or mismatched quotes return an inline `Refresh Quote` prompt.

## 6. Tenant Middleware Compatibility (Admin Simulator)

- Global middleware `RejectClientTenantIdentifiers` rejects HTTP payloads containing `company_id`, `branch_id`, or `owner_id`.
- `/admin/subscription-calculator/quote` therefore accepts `simulated_company_id` (`nullable|uuid`) instead of `company_id` so Super Admin can evaluate initial/renewal/upgrade scenarios against a simulated tenant profile without violating tenant-isolation middleware.
