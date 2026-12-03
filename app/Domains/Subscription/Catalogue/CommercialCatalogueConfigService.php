<?php

namespace App\Domains\Subscription\Catalogue;

use App\Domains\Subscription\Support\DecimalMath;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionAddonPeriodPrice;
use App\Models\SubscriptionBillingPeriod;
use App\Models\SubscriptionCatalogueVersion;
use App\Models\SubscriptionIncludedCapacityRule;
use App\Models\SubscriptionLifecyclePolicy;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanPeriodPrice;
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
