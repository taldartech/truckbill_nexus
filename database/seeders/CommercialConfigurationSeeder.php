<?php

namespace Database\Seeders;

use App\Models\SubscriptionBillingPeriod;
use App\Models\SubscriptionCatalogueVersion;
use App\Models\SubscriptionDiscountRule;
use App\Models\SubscriptionIncludedCapacityRule;
use App\Models\SubscriptionLifecyclePolicy;
use App\Models\SubscriptionPricingPolicy;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Seeds dynamic billing periods, included capacity rules, and lifecycle policy defaults
 * without overwriting Admin customizations on subsequent runs.
 */
class CommercialConfigurationSeeder extends Seeder
{
    public function run(?SubscriptionCatalogueVersion $catalogue = null): void
    {
        foreach ($this->defaultPeriods() as $period) {
            SubscriptionBillingPeriod::query()->firstOrCreate(
                ['code' => $period['code']],
                ['id' => (string) Str::uuid(), ...$period],
            );
        }

        SubscriptionLifecyclePolicy::query()->firstOrCreate(
            ['code' => 'default'],
            [
                'id' => (string) Str::uuid(),
                'trial_days' => (int) config('subscription.trial.days', 15),
                'trial_enabled' => true,
                'trial_include_accounting' => (bool) config('subscription.trial.include_accounting', false),
                'paid_grace_days' => (int) config('subscription.paid_grace.days', 10),
                'owner_is_billable_seat' => (bool) config('subscription.capacity.owner_is_billable_seat', false),
                'storage_alert_percent' => (int) config('subscription.storage.alert_percent', 80),
                'storage_block_percent' => (int) config('subscription.storage.block_percent', 100),
                'quota_alert_percent' => (int) config('subscription.quota.alert_percent', 80),
                'quota_block_percent' => (int) config('subscription.quota.block_percent', 100),
                'display_list_divisor' => '0.75',
            ],
        );

        SubscriptionPricingPolicy::query()->firstOrCreate(
            ['code' => 'default'],
            [
                'id' => (string) Str::uuid(),
                'bundle_discount_enabled' => true,
                'period_discount_enabled' => true,
                'renewal_discount_enabled' => true,
                'mid_term_discount_enabled' => true,
                'promo_codes_enabled' => true,
                'proration_enabled' => true,
                'monetary_cap_enabled' => true,
                'monetary_cap_percent' => '30.00',
                'stacking_mode' => SubscriptionPricingPolicy::STACKING_COMPOUND,
                'quote_expiry_minutes' => 60,
            ],
        );

        $version = $catalogue ?? SubscriptionCatalogueVersion::query()
            ->where('is_active', true)
            ->orderByDesc('effective_from')
            ->first();

        if ($version === null) {
            return;
        }

        foreach ($this->defaultCapacityRules() as $rule) {
            SubscriptionIncludedCapacityRule::query()->firstOrCreate(
                [
                    'catalogue_version_id' => $version->id,
                    'code' => $rule['code'],
                ],
                [
                    'id' => (string) Str::uuid(),
                    ...$rule,
                ],
            );
        }

        foreach ($this->defaultDiscountRules() as $discountRule) {
            SubscriptionDiscountRule::query()->firstOrCreate(
                [
                    'catalogue_version_id' => $version->id,
                    'code' => $discountRule['code'],
                ],
                [
                    'id' => (string) Str::uuid(),
                    ...$discountRule,
                ],
            );
        }
    }

    /**
     * @return list<array{
     *     code: string,
     *     name: string,
     *     rule_type: string,
     *     discount_method: string,
     *     discount_value: string,
     *     extra_months: int,
     *     stacking_policy: string,
     *     priority: int,
     *     is_enabled: bool,
     *     allow_initial: bool,
     *     allow_upgrade: bool,
     *     allow_renewal: bool,
     *     min_modules: int|null,
     *     max_modules: int|null,
     *     billing_period_code: string|null,
     *     min_capacity_units: int|null,
     *     target_scope: string
     * }>
     */
    private function defaultDiscountRules(): array
    {
        return [
            [
                'code' => 'bundle_2_modules',
                'name' => '2-Module Bundle Discount',
                'rule_type' => SubscriptionDiscountRule::TYPE_BUNDLE_TIER,
                'discount_method' => SubscriptionDiscountRule::METHOD_PERCENTAGE,
                'discount_value' => '10.00',
                'extra_months' => 0,
                'stacking_policy' => SubscriptionDiscountRule::STACK_COMBINE,
                'priority' => 10,
                'is_enabled' => true,
                'allow_initial' => true,
                'allow_upgrade' => false,
                'allow_renewal' => true,
                'min_modules' => 2,
                'max_modules' => 2,
                'billing_period_code' => null,
                'min_capacity_units' => null,
                'target_scope' => 'all_plans',
            ],
            [
                'code' => 'bundle_3_modules',
                'name' => '3-Module Suite Bundle Discount',
                'rule_type' => SubscriptionDiscountRule::TYPE_BUNDLE_TIER,
                'discount_method' => SubscriptionDiscountRule::METHOD_PERCENTAGE,
                'discount_value' => '15.00',
                'extra_months' => 0,
                'stacking_policy' => SubscriptionDiscountRule::STACK_COMBINE,
                'priority' => 20,
                'is_enabled' => true,
                'allow_initial' => true,
                'allow_upgrade' => false,
                'allow_renewal' => true,
                'min_modules' => 3,
                'max_modules' => null,
                'billing_period_code' => null,
                'min_capacity_units' => null,
                'target_scope' => 'all_plans',
            ],
            [
                'code' => 'renewal_loyalty',
                'name' => 'Renewal Loyalty Discount',
                'rule_type' => SubscriptionDiscountRule::TYPE_RENEWAL,
                'discount_method' => SubscriptionDiscountRule::METHOD_PERCENTAGE,
                'discount_value' => '5.00',
                'extra_months' => 0,
                'stacking_policy' => SubscriptionDiscountRule::STACK_COMBINE,
                'priority' => 30,
                'is_enabled' => true,
                'allow_initial' => false,
                'allow_upgrade' => false,
                'allow_renewal' => true,
                'min_modules' => null,
                'max_modules' => null,
                'billing_period_code' => null,
                'min_capacity_units' => null,
                'target_scope' => 'all_plans',
            ],
            [
                'code' => 'mid_term_2nd_module',
                'name' => 'Mid-Term 2nd Module Discount',
                'rule_type' => SubscriptionDiscountRule::TYPE_MID_TERM_MODULE,
                'discount_method' => SubscriptionDiscountRule::METHOD_PERCENTAGE,
                'discount_value' => '10.00',
                'extra_months' => 0,
                'stacking_policy' => SubscriptionDiscountRule::STACK_COMBINE,
                'priority' => 40,
                'is_enabled' => true,
                'allow_initial' => false,
                'allow_upgrade' => true,
                'allow_renewal' => false,
                'min_modules' => 1,
                'max_modules' => 1,
                'billing_period_code' => null,
                'min_capacity_units' => null,
                'target_scope' => 'selected_modules',
            ],
            [
                'code' => 'mid_term_3rd_module',
                'name' => 'Mid-Term 3rd Module Discount',
                'rule_type' => SubscriptionDiscountRule::TYPE_MID_TERM_MODULE,
                'discount_method' => SubscriptionDiscountRule::METHOD_PERCENTAGE,
                'discount_value' => '15.00',
                'extra_months' => 0,
                'stacking_policy' => SubscriptionDiscountRule::STACK_COMBINE,
                'priority' => 50,
                'is_enabled' => true,
                'allow_initial' => false,
                'allow_upgrade' => true,
                'allow_renewal' => false,
                'min_modules' => 2,
                'max_modules' => null,
                'billing_period_code' => null,
                'min_capacity_units' => null,
                'target_scope' => 'selected_modules',
            ],
        ];
    }

    /**
     * @return list<array{
     *     code: string,
     *     name: string,
     *     duration_value: int,
     *     duration_unit: string,
     *     billing_months: int,
     *     duration_days: int|null,
     *     instalment_count: int,
     *     discount_percent: string,
     *     is_active: bool,
     *     allow_new_purchase: bool,
     *     allow_renewal: bool,
     *     sort_order: int
     * }>
     */
    private function defaultPeriods(): array
    {
        return [
            [
                'code' => 'monthly',
                'name' => 'Monthly',
                'duration_value' => 1,
                'duration_unit' => 'month',
                'billing_months' => 1,
                'duration_days' => null,
                'instalment_count' => 1,
                'discount_percent' => '0.00',
                'is_active' => true,
                'allow_new_purchase' => true,
                'allow_renewal' => true,
                'sort_order' => 10,
            ],
            [
                'code' => 'quarterly',
                'name' => 'Quarterly',
                'duration_value' => 3,
                'duration_unit' => 'month',
                'billing_months' => 3,
                'duration_days' => null,
                'instalment_count' => 1,
                'discount_percent' => '5.00',
                'is_active' => true,
                'allow_new_purchase' => true,
                'allow_renewal' => true,
                'sort_order' => 20,
            ],
            [
                'code' => 'half_yearly',
                'name' => 'Half-Yearly',
                'duration_value' => 6,
                'duration_unit' => 'month',
                'billing_months' => 6,
                'duration_days' => null,
                'instalment_count' => 1,
                'discount_percent' => '8.00',
                'is_active' => true,
                'allow_new_purchase' => true,
                'allow_renewal' => true,
                'sort_order' => 30,
            ],
            [
                'code' => 'yearly',
                'name' => 'Yearly',
                'duration_value' => 1,
                'duration_unit' => 'year',
                'billing_months' => 12,
                'duration_days' => null,
                'instalment_count' => 1,
                'discount_percent' => '15.00',
                'is_active' => true,
                'allow_new_purchase' => true,
                'allow_renewal' => true,
                'sort_order' => 40,
            ],
            [
                'code' => 'three_year_full_advance',
                'name' => '3-Year Full Advance',
                'duration_value' => 3,
                'duration_unit' => 'year',
                'billing_months' => 36,
                'duration_days' => null,
                'instalment_count' => 1,
                'discount_percent' => '25.00',
                'is_active' => true,
                'allow_new_purchase' => true,
                'allow_renewal' => true,
                'sort_order' => 50,
            ],
            [
                'code' => 'three_year_annual_instalments',
                'name' => '3-Year Annual Instalments',
                'duration_value' => 3,
                'duration_unit' => 'year',
                'billing_months' => 36,
                'duration_days' => null,
                'instalment_count' => 3,
                'discount_percent' => '20.00',
                'is_active' => true,
                'allow_new_purchase' => true,
                'allow_renewal' => true,
                'sort_order' => 60,
            ],
        ];
    }

    /**
     * @return list<array{
     *     code: string,
     *     name: string,
     *     resource_type: string,
     *     scope_type: string,
     *     module: string|null,
     *     aggregation_strategy: string,
     *     is_enabled: bool,
     *     is_unlimited: bool,
     *     included_quantity: int,
     *     is_active: bool,
     *     sort_order: int
     * }>
     */
    private function defaultCapacityRules(): array
    {
        $branches = (int) config('subscription.capacity.included_branches', 2);
        $seatsPerBranch = (int) config('subscription.capacity.seats_per_included_branch', 3);
        $storageBytes = (int) config('subscription.storage.default_allocation_bytes', 5368709120);
        $storageGb = $storageBytes > 0 ? intdiv($storageBytes, 1073741824) : 5;

        return [
            [
                'code' => 'included_branches',
                'name' => 'Included Branches',
                'resource_type' => 'branches',
                'scope_type' => 'global',
                'module' => null,
                'aggregation_strategy' => 'shared',
                'is_enabled' => true,
                'is_unlimited' => false,
                'included_quantity' => $branches,
                'is_active' => true,
                'sort_order' => 10,
            ],
            [
                'code' => 'included_users',
                'name' => 'Included User Seats',
                'resource_type' => 'users',
                'scope_type' => 'global',
                'module' => null,
                'aggregation_strategy' => 'shared',
                'is_enabled' => true,
                'is_unlimited' => false,
                'included_quantity' => $branches * $seatsPerBranch,
                'is_active' => true,
                'sort_order' => 20,
            ],
            [
                'code' => 'included_storage_gb',
                'name' => 'Included Document Storage (GB)',
                'resource_type' => 'storage_gb',
                'scope_type' => 'global',
                'module' => null,
                'aggregation_strategy' => 'shared',
                'is_enabled' => true,
                'is_unlimited' => false,
                'included_quantity' => $storageGb,
                'is_active' => true,
                'sort_order' => 30,
            ],
            [
                'code' => 'ownfleet_vehicles',
                'name' => 'OwnFleet Vehicles',
                'resource_type' => 'vehicles',
                'scope_type' => 'module',
                'module' => 'ownfleet',
                'aggregation_strategy' => 'plan_units',
                'is_enabled' => true,
                'is_unlimited' => false,
                'included_quantity' => 0,
                'is_active' => true,
                'sort_order' => 40,
            ],
            [
                'code' => 'broker_lr_credits',
                'name' => 'Broker Included LR/Bilty Credits',
                'resource_type' => 'lr_credits_broker',
                'scope_type' => 'module',
                'module' => 'broker',
                'aggregation_strategy' => 'plan_units',
                'is_enabled' => true,
                'is_unlimited' => false,
                'included_quantity' => 0,
                'is_active' => true,
                'sort_order' => 50,
            ],
            [
                'code' => 'partload_lr_credits',
                'name' => 'Partload Included LR/Bilty Credits',
                'resource_type' => 'lr_credits_partload',
                'scope_type' => 'module',
                'module' => 'partload',
                'aggregation_strategy' => 'plan_units',
                'is_enabled' => true,
                'is_unlimited' => false,
                'included_quantity' => 0,
                'is_active' => true,
                'sort_order' => 60,
            ],
            [
                'code' => 'sms_credits',
                'name' => 'Included Communication Credits',
                'resource_type' => 'sms_credits',
                'scope_type' => 'global',
                'module' => null,
                'aggregation_strategy' => 'shared',
                'is_enabled' => false,
                'is_unlimited' => false,
                'included_quantity' => 0,
                'is_active' => true,
                'sort_order' => 70,
            ],
        ];
    }
}
