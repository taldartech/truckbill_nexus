<?php

namespace App\Domains\Subscription\Catalogue;

use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Support\DecimalMath;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionAddonPeriodPrice;
use App\Models\SubscriptionBillingPeriod;
use App\Models\SubscriptionCatalogueVersion;
use App\Models\SubscriptionDiscountRule;
use App\Models\SubscriptionIncludedCapacityRule;
use App\Models\SubscriptionLifecyclePolicy;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanPeriodPrice;
use App\Models\SubscriptionPricingPolicy;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Admin management of billing periods, period price overrides, included capacity rules,
 * and lifecycle policies with mandatory audit remarks.
 */
final class CommercialCatalogueConfigService
{
    /** @var list<string> */
    public const DURATION_UNITS = ['day', 'month', 'year'];

    /** @var list<string> */
    public const RESOURCE_TYPES = [
        'branches',
        'users',
        'storage_gb',
        'vehicles',
        'lr_credits_broker',
        'lr_credits_partload',
        'sms_credits',
    ];

    /** @var list<string> */
    public const AGGREGATION_STRATEGIES = [
        'shared',
        'highest',
        'cumulative',
        'module_specific',
        'plan_units',
    ];

    public function __construct(
        private readonly AuditedTransaction $tx = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
    ) {}

    /**
     * @param  array{
     *     name: string,
     *     code?: string|null,
     *     duration_value: int,
     *     duration_unit: string,
     *     instalment_count?: int,
     *     discount_percent: string|int|float,
     *     is_active?: bool,
     *     allow_new_purchase?: bool,
     *     allow_renewal?: bool,
     *     sort_order?: int
     * }  $data
     */
    public function createBillingPeriod(array $data, string $remark): SubscriptionBillingPeriod
    {
        $trimmedRemark = $this->requireRemark($remark);
        $name = trim($data['name']);
        $code = isset($data['code']) && trim((string) $data['code']) !== ''
            ? Str::slug(trim((string) $data['code']), '_')
            : Str::slug($name, '_');

        if (SubscriptionBillingPeriod::query()->where('code', $code)->exists()) {
            throw ValidationException::withMessages(['code' => 'A billing period with this code already exists.']);
        }

        [$durationValue, $durationUnit, $billingMonths, $durationDays] = $this->normalizeDuration(
            (int) $data['duration_value'],
            (string) $data['duration_unit'],
        );

        return $this->tx->run(fn (): SubscriptionBillingPeriod => $this->withPlatformTenant(function () use (
            $code,
            $name,
            $durationValue,
            $durationUnit,
            $billingMonths,
            $durationDays,
            $data,
            $trimmedRemark,
        ): SubscriptionBillingPeriod {
            $period = SubscriptionBillingPeriod::query()->create([
                'code' => $code,
                'name' => $name,
                'duration_value' => $durationValue,
                'duration_unit' => $durationUnit,
                'billing_months' => $billingMonths,
                'duration_days' => $durationDays,
                'instalment_count' => max(1, (int) ($data['instalment_count'] ?? 1)),
                'discount_percent' => $this->percent($data['discount_percent']),
                'is_active' => (bool) ($data['is_active'] ?? true),
                'allow_new_purchase' => (bool) ($data['allow_new_purchase'] ?? true),
                'allow_renewal' => (bool) ($data['allow_renewal'] ?? true),
                'sort_order' => (int) ($data['sort_order'] ?? ((int) SubscriptionBillingPeriod::query()->max('sort_order') + 10)),
            ]);

            $this->audit->write(
                action: AuditAction::Created,
                subjectType: SubscriptionBillingPeriod::class,
                subjectId: $period->id,
                remark: $trimmedRemark,
                before: null,
                after: $period->toArray(),
            );

            return $period;
        }));
    }

    /**
     * @param  array{
     *     name: string,
     *     duration_value: int,
     *     duration_unit: string,
     *     instalment_count?: int,
     *     discount_percent: string|int|float,
     *     is_active: bool,
     *     allow_new_purchase: bool,
     *     allow_renewal: bool,
     *     sort_order?: int
     * }  $data
     */
    public function updateBillingPeriod(SubscriptionBillingPeriod $period, array $data, string $remark): SubscriptionBillingPeriod
    {
        $trimmedRemark = $this->requireRemark($remark);
        [$durationValue, $durationUnit, $billingMonths, $durationDays] = $this->normalizeDuration(
            (int) $data['duration_value'],
            (string) $data['duration_unit'],
        );

        return $this->tx->run(fn (): SubscriptionBillingPeriod => $this->withPlatformTenant(function () use (
            $period,
            $data,
            $durationValue,
            $durationUnit,
            $billingMonths,
            $durationDays,
            $trimmedRemark,
        ): SubscriptionBillingPeriod {
            $locked = SubscriptionBillingPeriod::query()->whereKey($period->id)->lockForUpdate()->firstOrFail();
            $before = $locked->toArray();

            if (! $data['is_active']) {
                $otherActive = SubscriptionBillingPeriod::query()
                    ->where('id', '!=', $locked->id)
                    ->where('is_active', true)
                    ->exists();
                if (! $otherActive) {
                    throw ValidationException::withMessages(['is_active' => 'At least one billing period must remain active.']);
                }
            }

            $locked->fill([
                'name' => trim($data['name']),
                'duration_value' => $durationValue,
                'duration_unit' => $durationUnit,
                'billing_months' => $billingMonths,
                'duration_days' => $durationDays,
                'instalment_count' => max(1, (int) ($data['instalment_count'] ?? $locked->instalment_count)),
                'discount_percent' => $this->percent($data['discount_percent']),
                'is_active' => $data['is_active'],
                'allow_new_purchase' => $data['allow_new_purchase'],
                'allow_renewal' => $data['allow_renewal'],
                'sort_order' => (int) ($data['sort_order'] ?? $locked->sort_order),
            ]);
            $locked->save();

            $this->audit->write(
                action: AuditAction::Updated,
                subjectType: SubscriptionBillingPeriod::class,
                subjectId: $locked->id,
                remark: $trimmedRemark,
                before: $before,
                after: $locked->toArray(),
            );

            return $locked;
        }));
    }

    /**
     * @param  array<string, string|int|float|null>  $pricesByPeriodCode
     */
    public function syncPlanPeriodPrices(SubscriptionPlan $plan, array $pricesByPeriodCode, string $remark): void
    {
        $this->assertCatalogueMutable((string) $plan->catalogue_version_id);
        $trimmedRemark = $this->requireRemark($remark);
        $this->tx->run(function () use ($plan, $pricesByPeriodCode, $trimmedRemark): void {
            $this->withPlatformTenant(function () use ($plan, $pricesByPeriodCode, $trimmedRemark): void {
                $before = SubscriptionPlanPeriodPrice::query()
                    ->where('subscription_plan_id', $plan->id)
                    ->get()
                    ->toArray();

                foreach ($pricesByPeriodCode as $code => $rawPrice) {
                    $periodCode = trim((string) $code);
                    if ($periodCode === '') {
                        continue;
                    }
                    if ($rawPrice === null || $rawPrice === '') {
                        SubscriptionPlanPeriodPrice::query()
                            ->where('subscription_plan_id', $plan->id)
                            ->where('billing_period_code', $periodCode)
                            ->delete();

                        continue;
                    }

                    $price = DecimalMath::of((string) $rawPrice, 2);
                    if (DecimalMath::compare($price, '0', 2) <= 0) {
                        throw ValidationException::withMessages(["period_prices.{$periodCode}" => 'Period price must be greater than zero.']);
                    }

                    SubscriptionPlanPeriodPrice::query()->updateOrCreate(
                        [
                            'subscription_plan_id' => $plan->id,
                            'billing_period_code' => $periodCode,
                        ],
                        [
                            'price' => $price,
                            'is_active' => true,
                        ],
                    );
                }

                $after = SubscriptionPlanPeriodPrice::query()
                    ->where('subscription_plan_id', $plan->id)
                    ->get()
                    ->toArray();

                $this->audit->write(
                    action: AuditAction::Updated,
                    subjectType: SubscriptionPlan::class,
                    subjectId: $plan->id,
                    remark: $trimmedRemark,
                    before: ['period_prices' => $before],
                    after: ['period_prices' => $after],
                );
            });
        });
    }

    /**
     * @param  array<string, string|int|float|null>  $pricesByPeriodCode
     */
    public function syncAddonPeriodPrices(SubscriptionAddon $addon, array $pricesByPeriodCode, string $remark): void
    {
        $this->assertCatalogueMutable((string) $addon->catalogue_version_id);
        $trimmedRemark = $this->requireRemark($remark);
        $this->tx->run(function () use ($addon, $pricesByPeriodCode, $trimmedRemark): void {
            $this->withPlatformTenant(function () use ($addon, $pricesByPeriodCode, $trimmedRemark): void {
                $before = SubscriptionAddonPeriodPrice::query()
                    ->where('subscription_addon_id', $addon->id)
                    ->get()
                    ->toArray();

                foreach ($pricesByPeriodCode as $code => $rawPrice) {
                    $periodCode = trim((string) $code);
                    if ($periodCode === '') {
                        continue;
                    }
                    if ($rawPrice === null || $rawPrice === '') {
                        SubscriptionAddonPeriodPrice::query()
                            ->where('subscription_addon_id', $addon->id)
                            ->where('billing_period_code', $periodCode)
                            ->delete();

                        continue;
                    }

                    $price = DecimalMath::of((string) $rawPrice, 2);
                    if (DecimalMath::compare($price, '0', 2) <= 0) {
                        throw ValidationException::withMessages(["period_prices.{$periodCode}" => 'Period price must be greater than zero.']);
                    }

                    SubscriptionAddonPeriodPrice::query()->updateOrCreate(
                        [
                            'subscription_addon_id' => $addon->id,
                            'billing_period_code' => $periodCode,
                        ],
                        [
                            'price' => $price,
                            'is_active' => true,
                        ],
                    );
                }

                $after = SubscriptionAddonPeriodPrice::query()
                    ->where('subscription_addon_id', $addon->id)
                    ->get()
                    ->toArray();

                $this->audit->write(
                    action: AuditAction::Updated,
                    subjectType: SubscriptionAddon::class,
                    subjectId: $addon->id,
                    remark: $trimmedRemark,
                    before: ['period_prices' => $before],
                    after: ['period_prices' => $after],
                );
            });
        });
    }

    /**
     * @param  array{
     *     name: string,
     *     scope_type?: string,
     *     module?: string|null,
     *     aggregation_strategy: string,
     *     is_enabled: bool,
     *     is_unlimited: bool,
     *     included_quantity: int,
     *     effective_from?: string|null,
     *     effective_until?: string|null,
     *     is_active?: bool
     * }  $data
     */
    public function updateCapacityRule(SubscriptionIncludedCapacityRule $rule, array $data, string $remark): SubscriptionIncludedCapacityRule
    {
        $this->assertCatalogueMutable((string) $rule->catalogue_version_id);
        $trimmedRemark = $this->requireRemark($remark);
        if (! in_array($data['aggregation_strategy'], self::AGGREGATION_STRATEGIES, true)) {
            throw ValidationException::withMessages(['aggregation_strategy' => 'Select a valid aggregation strategy.']);
        }

        return $this->tx->run(fn (): SubscriptionIncludedCapacityRule => $this->withPlatformTenant(function () use ($rule, $data, $trimmedRemark): SubscriptionIncludedCapacityRule {
            $locked = SubscriptionIncludedCapacityRule::query()->whereKey($rule->id)->lockForUpdate()->firstOrFail();
            $before = $locked->toArray();
            $locked->fill([
                'name' => trim($data['name']),
                'scope_type' => $data['scope_type'] ?? $locked->scope_type,
                'module' => array_key_exists('module', $data) ? $data['module'] : $locked->module,
                'aggregation_strategy' => $data['aggregation_strategy'],
                'is_enabled' => $data['is_enabled'],
                'is_unlimited' => $data['is_unlimited'],
                'included_quantity' => max(0, (int) $data['included_quantity']),
                'effective_from' => $data['effective_from'] ?? $locked->effective_from,
                'effective_until' => $data['effective_until'] ?? $locked->effective_until,
                'is_active' => $data['is_active'] ?? $locked->is_active,
            ]);
            $locked->save();

            $this->audit->write(
                action: AuditAction::Updated,
                subjectType: SubscriptionIncludedCapacityRule::class,
                subjectId: $locked->id,
                remark: $trimmedRemark,
                before: $before,
                after: $locked->toArray(),
            );

            return $locked;
        }));
    }

    /**
     * @param  array{
     *     name: string,
     *     resource_type: string,
     *     scope_type: string,
     *     module?: string|null,
     *     aggregation_strategy: string,
     *     is_enabled: bool,
     *     is_unlimited: bool,
     *     included_quantity: int,
     *     effective_from?: string|null,
     *     effective_until?: string|null
     * }  $data
     */
    public function createCapacityRule(SubscriptionCatalogueVersion $catalogue, array $data, string $remark): SubscriptionIncludedCapacityRule
    {
        $this->assertCatalogueMutable((string) $catalogue->id);
        $trimmedRemark = $this->requireRemark($remark);
        if (! in_array($data['resource_type'], self::RESOURCE_TYPES, true)) {
            throw ValidationException::withMessages(['resource_type' => 'Select a valid capacity resource type.']);
        }
        if (! in_array($data['aggregation_strategy'], self::AGGREGATION_STRATEGIES, true)) {
            throw ValidationException::withMessages(['aggregation_strategy' => 'Select a valid aggregation strategy.']);
        }

        $name = trim($data['name']);
        $code = Str::slug($name, '_').'_'.substr((string) Str::uuid(), 0, 6);

        return $this->tx->run(fn (): SubscriptionIncludedCapacityRule => $this->withPlatformTenant(function () use ($catalogue, $code, $name, $data, $trimmedRemark): SubscriptionIncludedCapacityRule {
            $rule = SubscriptionIncludedCapacityRule::query()->create([
                'catalogue_version_id' => $catalogue->id,
                'code' => $code,
                'name' => $name,
                'resource_type' => $data['resource_type'],
                'scope_type' => $data['scope_type'],
                'module' => $data['module'] ?? null,
                'aggregation_strategy' => $data['aggregation_strategy'],
                'is_enabled' => $data['is_enabled'],
                'is_unlimited' => $data['is_unlimited'],
                'included_quantity' => max(0, (int) $data['included_quantity']),
                'effective_from' => $data['effective_from'] ?? null,
                'effective_until' => $data['effective_until'] ?? null,
                'is_active' => true,
                'sort_order' => (int) SubscriptionIncludedCapacityRule::query()
                    ->where('catalogue_version_id', $catalogue->id)
                    ->max('sort_order') + 10,
            ]);

            $this->audit->write(
                action: AuditAction::Created,
                subjectType: SubscriptionIncludedCapacityRule::class,
                subjectId: $rule->id,
                remark: $trimmedRemark,
                before: null,
                after: $rule->toArray(),
            );

            return $rule;
        }));
    }

    /**
     * @param  array{
     *     trial_days: int,
     *     trial_enabled: bool,
     *     trial_include_accounting: bool,
     *     paid_grace_days: int,
     *     owner_is_billable_seat: bool,
     *     storage_alert_percent: int,
     *     storage_block_percent: int,
     *     quota_alert_percent: int,
     *     quota_block_percent: int
     * }  $data
     */
    public function updateLifecyclePolicy(User $actor, array $data, string $remark): SubscriptionLifecyclePolicy
    {
        $trimmedRemark = $this->requireRemark($remark);

        return $this->tx->run(fn (): SubscriptionLifecyclePolicy => $this->withPlatformTenant(function () use ($actor, $data, $trimmedRemark): SubscriptionLifecyclePolicy {
            $policy = SubscriptionLifecyclePolicy::query()->firstOrCreate(
                ['code' => 'default'],
                ['id' => (string) Str::uuid()],
            );
            $before = $policy->toArray();

            $policy->fill([
                'trial_days' => max(0, (int) $data['trial_days']),
                'trial_enabled' => $data['trial_enabled'],
                'trial_include_accounting' => $data['trial_include_accounting'],
                'paid_grace_days' => max(0, (int) $data['paid_grace_days']),
                'owner_is_billable_seat' => $data['owner_is_billable_seat'],
                'storage_alert_percent' => max(1, min(100, (int) $data['storage_alert_percent'])),
                'storage_block_percent' => max(1, min(100, (int) $data['storage_block_percent'])),
                'quota_alert_percent' => max(1, min(100, (int) $data['quota_alert_percent'])),
                'quota_block_percent' => max(1, min(100, (int) $data['quota_block_percent'])),
                'updated_by_user_id' => $actor->id,
            ]);
            $policy->save();

            $this->audit->write(
                action: AuditAction::Updated,
                subjectType: SubscriptionLifecyclePolicy::class,
                subjectId: $policy->id,
                remark: $trimmedRemark,
                before: $before,
                after: $policy->toArray(),
            );

            return $policy;
        }));
    }

    /**
     * @param  array{
     *     bundle_discount_enabled: bool,
     *     period_discount_enabled: bool,
     *     renewal_discount_enabled: bool,
     *     mid_term_discount_enabled: bool,
     *     promo_codes_enabled: bool,
     *     proration_enabled: bool,
     *     monetary_cap_enabled: bool,
     *     monetary_cap_percent: string|int|float,
     *     stacking_mode: string,
     *     quote_expiry_minutes?: int
     * }  $data
     */
    public function updatePricingPolicy(User $actor, array $data, string $remark): SubscriptionPricingPolicy
    {
        $trimmedRemark = $this->requireRemark($remark);
        if (! in_array($data['stacking_mode'], [
            SubscriptionPricingPolicy::STACKING_COMPOUND,
            SubscriptionPricingPolicy::STACKING_ADDITIVE,
            SubscriptionPricingPolicy::STACKING_HIGHEST_ONLY,
        ], true)) {
            throw ValidationException::withMessages(['stacking_mode' => 'Select a valid discount stacking mode.']);
        }

        return $this->tx->run(fn (): SubscriptionPricingPolicy => $this->withPlatformTenant(function () use ($actor, $data, $trimmedRemark): SubscriptionPricingPolicy {
            $policy = SubscriptionPricingPolicy::query()->firstOrCreate(
                ['code' => 'default'],
                ['id' => (string) Str::uuid()],
            );
            $before = $policy->toArray();

            $policy->fill([
                'bundle_discount_enabled' => $data['bundle_discount_enabled'],
                'period_discount_enabled' => $data['period_discount_enabled'],
                'renewal_discount_enabled' => $data['renewal_discount_enabled'],
                'mid_term_discount_enabled' => $data['mid_term_discount_enabled'],
                'promo_codes_enabled' => $data['promo_codes_enabled'],
                'proration_enabled' => $data['proration_enabled'],
                'monetary_cap_enabled' => $data['monetary_cap_enabled'],
                'monetary_cap_percent' => $this->percent($data['monetary_cap_percent']),
                'stacking_mode' => $data['stacking_mode'],
                'quote_expiry_minutes' => max(5, min(1440, (int) ($data['quote_expiry_minutes'] ?? $policy->quote_expiry_minutes))),
                'updated_by_user_id' => $actor->id,
            ]);
            $policy->save();

            $this->audit->write(
                action: AuditAction::Updated,
                subjectType: SubscriptionPricingPolicy::class,
                subjectId: $policy->id,
                remark: $trimmedRemark,
                before: $before,
                after: $policy->toArray(),
            );

            return $policy;
        }));
    }

    /**
     * @param  array{
     *     name: string,
     *     code?: string|null,
     *     rule_type: string,
     *     discount_method: string,
     *     discount_value: string|int|float,
     *     extra_months?: int,
     *     stacking_policy: string,
     *     priority?: int,
     *     is_enabled: bool,
     *     allow_initial: bool,
     *     allow_upgrade: bool,
     *     allow_renewal: bool,
     *     min_modules?: int|null,
     *     max_modules?: int|null,
     *     billing_period_code?: string|null,
     *     min_capacity_units?: int|null,
     *     target_scope?: string,
     *     target_modules?: list<string>|null,
     *     effective_from?: string|null,
     *     effective_until?: string|null
     * }  $data
     */
    public function createDiscountRule(SubscriptionCatalogueVersion $catalogue, array $data, string $remark): SubscriptionDiscountRule
    {
        $this->assertCatalogueMutable((string) $catalogue->id);
        $trimmedRemark = $this->requireRemark($remark);
        $name = trim($data['name']);
        $code = isset($data['code']) && trim((string) $data['code']) !== ''
            ? Str::slug(trim((string) $data['code']), '_')
            : Str::slug($name, '_').'_'.substr((string) Str::uuid(), 0, 6);

        return $this->tx->run(fn (): SubscriptionDiscountRule => $this->withPlatformTenant(function () use ($catalogue, $code, $name, $data, $trimmedRemark): SubscriptionDiscountRule {
            $rule = SubscriptionDiscountRule::query()->create([
                'catalogue_version_id' => $catalogue->id,
                'code' => $code,
                'name' => $name,
                'rule_type' => $data['rule_type'],
                'discount_method' => $data['discount_method'],
                'discount_value' => $data['discount_method'] === SubscriptionDiscountRule::METHOD_PERCENTAGE
                    ? $this->percent($data['discount_value'])
                    : DecimalMath::of((string) $data['discount_value'], 2),
                'extra_months' => max(0, (int) ($data['extra_months'] ?? 0)),
                'stacking_policy' => $data['stacking_policy'],
                'priority' => (int) ($data['priority'] ?? 100),
                'is_enabled' => $data['is_enabled'],
                'allow_initial' => $data['allow_initial'],
                'allow_upgrade' => $data['allow_upgrade'],
                'allow_renewal' => $data['allow_renewal'],
                'min_modules' => $data['min_modules'] ?? null,
                'max_modules' => $data['max_modules'] ?? null,
                'billing_period_code' => isset($data['billing_period_code']) && $data['billing_period_code'] !== ''
                    ? $data['billing_period_code']
                    : null,
                'min_capacity_units' => $data['min_capacity_units'] ?? null,
                'target_scope' => $data['target_scope'] ?? 'all',
                'target_modules' => $data['target_modules'] ?? null,
                'effective_from' => $data['effective_from'] ?? null,
                'effective_until' => $data['effective_until'] ?? null,
            ]);

            $this->audit->write(
                action: AuditAction::Created,
                subjectType: SubscriptionDiscountRule::class,
                subjectId: $rule->id,
                remark: $trimmedRemark,
                before: null,
                after: $rule->toArray(),
            );

            return $rule;
        }));
    }

    /**
     * @param  array{
     *     name: string,
     *     discount_method?: string,
     *     discount_value: string|int|float,
     *     extra_months?: int,
     *     stacking_policy: string,
     *     priority: int,
     *     is_enabled: bool,
     *     allow_initial: bool,
     *     allow_upgrade: bool,
     *     allow_renewal: bool,
     *     min_modules?: int|null,
     *     max_modules?: int|null,
     *     billing_period_code?: string|null,
     *     min_capacity_units?: int|null,
     *     target_scope?: string,
     *     target_modules?: list<string>|null,
     *     effective_from?: string|null,
     *     effective_until?: string|null
     * }  $data
     */
    public function updateDiscountRule(SubscriptionDiscountRule $rule, array $data, string $remark): SubscriptionDiscountRule
    {
        $this->assertCatalogueMutable((string) $rule->catalogue_version_id);
        $trimmedRemark = $this->requireRemark($remark);

        return $this->tx->run(fn (): SubscriptionDiscountRule => $this->withPlatformTenant(function () use ($rule, $data, $trimmedRemark): SubscriptionDiscountRule {
            $locked = SubscriptionDiscountRule::query()->whereKey($rule->id)->lockForUpdate()->firstOrFail();
            $before = $locked->toArray();
            $method = $data['discount_method'] ?? $locked->discount_method;

            $locked->fill([
                'name' => trim($data['name']),
                'discount_method' => $method,
                'discount_value' => $method === SubscriptionDiscountRule::METHOD_PERCENTAGE
                    ? $this->percent($data['discount_value'])
                    : DecimalMath::of((string) $data['discount_value'], 2),
                'extra_months' => max(0, (int) ($data['extra_months'] ?? $locked->extra_months)),
                'stacking_policy' => $data['stacking_policy'],
                'priority' => (int) $data['priority'],
                'is_enabled' => $data['is_enabled'],
                'allow_initial' => $data['allow_initial'],
                'allow_upgrade' => $data['allow_upgrade'],
                'allow_renewal' => $data['allow_renewal'],
                'min_modules' => array_key_exists('min_modules', $data) ? $data['min_modules'] : $locked->min_modules,
                'max_modules' => array_key_exists('max_modules', $data) ? $data['max_modules'] : $locked->max_modules,
                'billing_period_code' => array_key_exists('billing_period_code', $data)
                    ? (($data['billing_period_code'] !== null && $data['billing_period_code'] !== '') ? $data['billing_period_code'] : null)
                    : $locked->billing_period_code,
                'min_capacity_units' => array_key_exists('min_capacity_units', $data) ? $data['min_capacity_units'] : $locked->min_capacity_units,
                'target_scope' => $data['target_scope'] ?? $locked->target_scope,
                'target_modules' => array_key_exists('target_modules', $data) ? $data['target_modules'] : $locked->target_modules,
                'effective_from' => array_key_exists('effective_from', $data) ? $data['effective_from'] : $locked->effective_from,
                'effective_until' => array_key_exists('effective_until', $data) ? $data['effective_until'] : $locked->effective_until,
            ]);
            $locked->save();

            $this->audit->write(
                action: AuditAction::Updated,
                subjectType: SubscriptionDiscountRule::class,
                subjectId: $locked->id,
                remark: $trimmedRemark,
                before: $before,
                after: $locked->toArray(),
            );

            return $locked;
        }));
    }

    private function assertCatalogueMutable(string $catalogueVersionId): void
    {
        $version = SubscriptionCatalogueVersion::query()->find($catalogueVersionId);
        if ($version !== null && $version->status === SubscriptionCatalogueVersion::STATUS_ARCHIVED) {
            throw new SubscriptionDomainException('Archived catalogue versions are immutable and cannot be modified.');
        }
    }

    /**
     * @return array{0: int, 1: string, 2: int, 3: int|null}
     */
    private function normalizeDuration(int $value, string $unit): array
    {
        if (! in_array($unit, self::DURATION_UNITS, true)) {
            throw ValidationException::withMessages(['duration_unit' => 'Select day, month, or year.']);
        }
        if ($value < 1) {
            throw ValidationException::withMessages(['duration_value' => 'Duration value must be at least 1.']);
        }

        return match ($unit) {
            'day' => [$value, 'day', 0, $value],
            'month' => [$value, 'month', $value, null],
            'year' => [$value, 'year', $value * 12, null],
        };
    }

    private function percent(string|int|float $value): string
    {
        $pct = DecimalMath::of((string) $value, 2);
        if (DecimalMath::compare($pct, '0', 2) < 0 || DecimalMath::compare($pct, '100', 2) > 0) {
            throw ValidationException::withMessages(['discount_percent' => 'Discount percentage must be between 0 and 100.']);
        }

        return $pct;
    }

    private function requireRemark(string $remark): string
    {
        $trimmed = trim($remark);
        if ($trimmed === '') {
            throw ValidationException::withMessages(['remark' => 'An edit remark is required.']);
        }

        return $trimmed;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withPlatformTenant(callable $callback): mixed
    {
        $previous = TenantContextHolder::get();
        TenantContextHolder::set(new TenantContext(isInternal: true));

        try {
            return $callback();
        } finally {
            if ($previous === null) {
                TenantContextHolder::clear();
            } else {
                TenantContextHolder::set($previous);
            }
        }
    }
}
