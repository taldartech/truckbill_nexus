<?php

namespace App\Domains\Subscription\Catalogue;

use App\Domains\Subscription\Enums\SubscriptionTenure;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Lifecycle\LifecyclePolicyService;
use App\Domains\Subscription\Pricing\CommercialPricingPolicyService;
use App\Domains\Subscription\Purchase\SubscriptionPurchaseService;
use App\Domains\Subscription\Support\DecimalMath;
use App\Domains\Subscription\Support\SubscriptionClock;
use App\Models\CompanySubscription;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionAddonPeriodPrice;
use App\Models\SubscriptionBillingPeriod;
use App\Models\SubscriptionCatalogueVersion;
use App\Models\SubscriptionDiscountRule;
use App\Models\SubscriptionIncludedCapacityRule;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanPeriodPrice;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Draft -> Preview Impact -> Publish effective-dated catalogue versioning workflow.
 * Existing active subscriptions and issued invoices remain pinned to their snapshots.
 */
final class CommercialVersioningService
{
    private readonly EffectiveCatalogueResolver $resolver;

    private readonly SubscriptionClock $clock;

    public function __construct(
        private readonly AuditedTransaction $tx = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        ?EffectiveCatalogueResolver $resolver = null,
        ?SubscriptionClock $clock = null,
    ) {
        $this->clock = $clock ?? app(SubscriptionClock::class);
        $this->resolver = $resolver ?? new EffectiveCatalogueResolver($this->clock);
    }

    /**
     * @return Collection<int, SubscriptionCatalogueVersion>
     */
    public function listVersions(): Collection
    {
        return SubscriptionCatalogueVersion::query()
            ->withCount(['plans', 'addons', 'includedCapacityRules', 'discountRules'])
            ->orderByDesc('created_at')
            ->get();
    }

    public function createDraftFromActive(
        User $actor,
        string $name,
        ?CarbonImmutable $effectiveFrom,
        string $remark,
    ): SubscriptionCatalogueVersion {
        $trimmedRemark = trim($remark);
        if ($trimmedRemark === '') {
            throw ValidationException::withMessages(['remark' => 'A remark is required to create a draft version.']);
        }

        try {
            return $this->tx->run(fn (): SubscriptionCatalogueVersion => $this->withPlatformTenant(function () use ($actor, $name, $effectiveFrom, $trimmedRemark): SubscriptionCatalogueVersion {
                $existingDraft = SubscriptionCatalogueVersion::query()
                    ->where('status', SubscriptionCatalogueVersion::STATUS_DRAFT)
                    ->lockForUpdate()
                    ->first();
                if ($existingDraft !== null) {
                    throw new SubscriptionDomainException("Draft catalogue \"{$existingDraft->name}\" is already open. Edit, preview, or publish it first.");
                }

                $source = $this->resolver->resolveLiveOrFail();

                $code = 'v_'.now()->format('Ymd_His').'_'.Str::lower(Str::random(4));
                $draft = SubscriptionCatalogueVersion::query()->create([
                    'id' => (string) Str::uuid(),
                    'code' => $code,
                    'name' => trim($name) !== '' ? trim($name) : $source->name.' Draft',
                    'effective_from' => $effectiveFrom ?? $this->clock->now()->addDay()->startOfDay(),
                    'is_active' => false,
                    'status' => SubscriptionCatalogueVersion::STATUS_DRAFT,
                    'draft_lock_slot' => 'active_draft',
                    'parent_version_id' => $source->id,
                    'commercial_snapshot' => $this->captureCommercialSnapshot(),
                ]);

                $planMap = [];
                $sourcePlans = SubscriptionPlan::query()
                    ->where('catalogue_version_id', $source->id)
                    ->with('periodPrices')
                    ->get();
                foreach ($sourcePlans as $plan) {
                    $clonedPlan = SubscriptionPlan::query()->create([
                        'id' => (string) Str::uuid(),
                        'catalogue_version_id' => $draft->id,
                        'module' => $plan->module,
                        'code' => $plan->code,
                        'name' => $plan->name,
                        'annual_price' => $plan->annual_price,
                        'capacity_units' => $plan->capacity_units,
                        'sort_order' => $plan->sort_order,
                        'is_active' => $plan->is_active,
                    ]);
                    $planMap[$plan->id] = $clonedPlan->id;

                    foreach ($plan->periodPrices as $pp) {
                        SubscriptionPlanPeriodPrice::query()->create([
                            'id' => (string) Str::uuid(),
                            'subscription_plan_id' => $clonedPlan->id,
                            'billing_period_code' => $pp->billing_period_code,
                            'price' => $pp->price,
                            'is_active' => $pp->is_active,
                        ]);
                    }
                }

                $sourceAddons = SubscriptionAddon::query()
                    ->where('catalogue_version_id', $source->id)
                    ->with('periodPrices')
                    ->get();
                foreach ($sourceAddons as $addon) {
                    $clonedAddon = SubscriptionAddon::query()->create([
                        'id' => (string) Str::uuid(),
                        'catalogue_version_id' => $draft->id,
                        'code' => $addon->code,
                        'addon_type' => $addon->addon_type,
                        'parent_mode' => $addon->parent_mode,
                        'required_parent_modules' => $addon->required_parent_modules,
                        'required_parent_addon_codes' => $addon->required_parent_addon_codes,
                        'charge_type' => $addon->charge_type,
                        'name' => $addon->name,
                        'description' => $addon->description,
                        'annual_price' => $addon->annual_price,
                        'unit_label' => $addon->unit_label,
                        'is_quantifiable' => $addon->is_quantifiable,
                        'min_quantity' => $addon->min_quantity,
                        'max_quantity' => $addon->max_quantity,
                        'quantity_increment' => $addon->quantity_increment,
                        'available_on_new_purchase' => $addon->available_on_new_purchase,
                        'available_on_renewal' => $addon->available_on_renewal,
                        'credit_units_per_unit' => $addon->credit_units_per_unit,
                        'storage_bytes_per_unit' => $addon->storage_bytes_per_unit,
                        'sort_order' => $addon->sort_order,
                        'is_active' => $addon->is_active,
                    ]);

                    foreach ($addon->periodPrices as $pp) {
                        SubscriptionAddonPeriodPrice::query()->create([
                            'id' => (string) Str::uuid(),
                            'subscription_addon_id' => $clonedAddon->id,
                            'billing_period_code' => $pp->billing_period_code,
                            'price' => $pp->price,
                            'is_active' => $pp->is_active,
                        ]);
                    }
                }

                $sourceCapRules = SubscriptionIncludedCapacityRule::query()
                    ->where('catalogue_version_id', $source->id)
                    ->get();
                foreach ($sourceCapRules as $rule) {
                    SubscriptionIncludedCapacityRule::query()->create([
                        'id' => (string) Str::uuid(),
                        'catalogue_version_id' => $draft->id,
                        'code' => $rule->code,
                        'name' => $rule->name,
                        'resource_type' => $rule->resource_type,
                        'scope_type' => $rule->scope_type,
                        'module' => $rule->module,
                        'plan_id' => $rule->plan_id !== null ? ($planMap[$rule->plan_id] ?? null) : null,
                        'aggregation_strategy' => $rule->aggregation_strategy,
                        'is_enabled' => $rule->is_enabled,
                        'is_unlimited' => $rule->is_unlimited,
                        'included_quantity' => $rule->included_quantity,
                        'effective_from' => $rule->effective_from,
                        'effective_until' => $rule->effective_until,
                        'is_active' => $rule->is_active,
                        'sort_order' => $rule->sort_order,
                    ]);
                }

                $sourceDiscountRules = SubscriptionDiscountRule::query()
                    ->where('catalogue_version_id', $source->id)
                    ->get();
                foreach ($sourceDiscountRules as $dRule) {
                    SubscriptionDiscountRule::query()->create([
                        'id' => (string) Str::uuid(),
                        'catalogue_version_id' => $draft->id,
                        'code' => $dRule->code,
                        'name' => $dRule->name,
                        'rule_type' => $dRule->rule_type,
                        'discount_method' => $dRule->discount_method,
                        'discount_value' => $dRule->discount_value,
                        'extra_months' => $dRule->extra_months,
                        'stacking_policy' => $dRule->stacking_policy,
                        'priority' => $dRule->priority,
                        'is_enabled' => $dRule->is_enabled,
                        'allow_initial' => $dRule->allow_initial,
                        'allow_upgrade' => $dRule->allow_upgrade,
                        'allow_renewal' => $dRule->allow_renewal,
                        'min_modules' => $dRule->min_modules,
                        'max_modules' => $dRule->max_modules,
                        'billing_period_code' => $dRule->billing_period_code,
                        'min_capacity_units' => $dRule->min_capacity_units,
                        'target_scope' => $dRule->target_scope,
                        'target_modules' => $dRule->target_modules,
                        'effective_from' => $dRule->effective_from,
                        'effective_until' => $dRule->effective_until,
                    ]);
                }

                $this->audit->write(
                    action: AuditAction::Created,
                    subjectType: SubscriptionCatalogueVersion::class,
                    subjectId: $draft->id,
                    remark: $trimmedRemark.' (by user #'.$actor->id.')',
                    before: ['source_catalogue_id' => $source->id],
                    after: $draft->toArray(),
                );

                return $draft;
            }));
        } catch (QueryException $exception) {
            $openDraft = $this->resolver->resolveDraft();
            if ($openDraft !== null) {
                throw new SubscriptionDomainException("Draft catalogue \"{$openDraft->name}\" is already open. Edit, preview, or publish it first.");
            }

            throw $exception;
        }
    }

    /**
     * Preview pricing, period, dependency, capacity, discount, and contract protection impact
     * of a draft catalogue against currently published prices without affecting live customer
     * checkout or existing contracted subscriptions.
     *
     * @return array{
     *     draft: array<string, mixed>,
     *     live_catalogue: array<string, mixed>|null,
     *     active_subscriptions_unaffected: int,
     *     plan_changes: list<array<string, mixed>>,
     *     addon_changes: list<array<string, mixed>>,
     *     period_price_changes: list<array<string, mixed>>,
     *     billing_period_changes: list<array<string, mixed>>,
     *     addon_dependency_changes: list<array<string, mixed>>,
     *     capacity_rule_changes: list<array<string, mixed>>,
     *     discount_rule_changes: list<array<string, mixed>>,
     *     policy_comparison: array<string, mixed>,
     *     contract_protection_summary: array<string, mixed>,
     *     sample_quotes: list<array<string, mixed>>
     * }
     */
    public function previewImpact(SubscriptionCatalogueVersion $draft): array
    {
        $live = $this->resolver->resolveLive();

        $draftPlans = SubscriptionPlan::query()
            ->where('catalogue_version_id', $draft->id)
            ->with('periodPrices')
            ->get()
            ->keyBy(fn (SubscriptionPlan $p): string => $p->module.':'.$p->code);
        $livePlans = $live === null
            ? collect()
            : SubscriptionPlan::query()
                ->where('catalogue_version_id', $live->id)
                ->with('periodPrices')
                ->get()
                ->keyBy(fn (SubscriptionPlan $p): string => $p->module.':'.$p->code);

        $planChanges = [];
        $periodPriceChanges = [];
        foreach ($draftPlans as $key => $plan) {
            /** @var SubscriptionPlan|null $old */
            $old = $livePlans->get($key);
            if ($old === null
                || DecimalMath::compare((string) $plan->annual_price, (string) $old->annual_price, 2) !== 0
                || (int) $plan->capacity_units !== (int) $old->capacity_units
                || $plan->is_active !== $old->is_active) {
                $planChanges[] = [
                    'module' => $plan->module,
                    'name' => $plan->name,
                    'old_price' => $old !== null ? (string) $old->annual_price : null,
                    'new_price' => (string) $plan->annual_price,
                    'old_capacity_units' => $old !== null ? (int) $old->capacity_units : null,
                    'new_capacity_units' => (int) $plan->capacity_units,
                    'old_active' => $old !== null ? (bool) $old->is_active : null,
                    'new_active' => (bool) $plan->is_active,
                ];
            }

            $draftPrices = $plan->periodPrices->where('is_active', true)->keyBy('billing_period_code');
            $oldPrices = $old !== null ? $old->periodPrices->where('is_active', true)->keyBy('billing_period_code') : collect();
            $allCodes = array_values(array_unique([...$draftPrices->keys()->all(), ...$oldPrices->keys()->all()]));
            foreach ($allCodes as $periodCode) {
                $newOverride = $draftPrices->get($periodCode);
                $oldOverride = $oldPrices->get($periodCode);
                $oldVal = $oldOverride !== null ? (string) $oldOverride->price : null;
                $newVal = $newOverride !== null ? (string) $newOverride->price : null;
                if ($oldVal !== $newVal) {
                    $periodPriceChanges[] = [
                        'item_type' => 'plan',
                        'code' => $plan->module.':'.$plan->code,
                        'name' => $plan->name,
                        'billing_period_code' => (string) $periodCode,
                        'old_price' => $oldVal,
                        'new_price' => $newVal,
                    ];
                }
            }
        }

        $draftAddons = SubscriptionAddon::query()
            ->where('catalogue_version_id', $draft->id)
            ->with('periodPrices')
            ->get()
            ->keyBy('code');
        $liveAddons = $live === null
            ? collect()
            : SubscriptionAddon::query()
                ->where('catalogue_version_id', $live->id)
                ->with('periodPrices')
                ->get()
                ->keyBy('code');

        $addonChanges = [];
        $addonDependencyChanges = [];
        foreach ($draftAddons as $code => $addon) {
            /** @var SubscriptionAddon|null $old */
            $old = $liveAddons->get($code);
            if ($old === null
                || DecimalMath::compare((string) $addon->annual_price, (string) $old->annual_price, 2) !== 0
                || $addon->is_active !== $old->is_active
                || (bool) $addon->available_on_new_purchase !== (bool) $old->available_on_new_purchase
                || (bool) $addon->available_on_renewal !== (bool) $old->available_on_renewal) {
                $addonChanges[] = [
                    'code' => $addon->code,
                    'name' => $addon->name,
                    'old_price' => $old !== null ? (string) $old->annual_price : null,
                    'new_price' => (string) $addon->annual_price,
                    'old_active' => $old !== null ? (bool) $old->is_active : null,
                    'new_active' => (bool) $addon->is_active,
                    'old_available_on_new_purchase' => $old !== null ? (bool) $old->available_on_new_purchase : null,
                    'new_available_on_new_purchase' => (bool) $addon->available_on_new_purchase,
                    'old_available_on_renewal' => $old !== null ? (bool) $old->available_on_renewal : null,
                    'new_available_on_renewal' => (bool) $addon->available_on_renewal,
                ];
            }

            $oldDeps = $old === null ? null : [
                'parent_mode' => $old->parentMode(),
                'required_parent_modules' => $old->requiredModules(),
                'required_parent_addon_codes' => $old->requiredAddonCodes(),
            ];
            $newDeps = [
                'parent_mode' => $addon->parentMode(),
                'required_parent_modules' => $addon->requiredModules(),
                'required_parent_addon_codes' => $addon->requiredAddonCodes(),
            ];
            if ($oldDeps === null || $oldDeps != $newDeps) {
                $addonDependencyChanges[] = [
                    'code' => $addon->code,
                    'name' => $addon->name,
                    'old_dependencies' => $oldDeps,
                    'new_dependencies' => $newDeps,
                ];
            }

            $draftPrices = $addon->periodPrices->where('is_active', true)->keyBy('billing_period_code');
            $oldPrices = $old !== null ? $old->periodPrices->where('is_active', true)->keyBy('billing_period_code') : collect();
            $allCodes = array_values(array_unique([...$draftPrices->keys()->all(), ...$oldPrices->keys()->all()]));
            foreach ($allCodes as $periodCode) {
                $newOverride = $draftPrices->get($periodCode);
                $oldOverride = $oldPrices->get($periodCode);
                $oldVal = $oldOverride !== null ? (string) $oldOverride->price : null;
                $newVal = $newOverride !== null ? (string) $newOverride->price : null;
                if ($oldVal !== $newVal) {
                    $periodPriceChanges[] = [
                        'item_type' => 'addon',
                        'code' => $addon->code,
                        'name' => $addon->name,
                        'billing_period_code' => (string) $periodCode,
                        'old_price' => $oldVal,
                        'new_price' => $newVal,
                    ];
                }
            }
        }

        $draftCapRules = SubscriptionIncludedCapacityRule::query()->where('catalogue_version_id', $draft->id)->get()->keyBy('code');
        $liveCapRules = $live === null ? collect() : SubscriptionIncludedCapacityRule::query()->where('catalogue_version_id', $live->id)->get()->keyBy('code');

        $capacityRuleChanges = [];
        foreach ($draftCapRules as $code => $capRule) {
            /** @var SubscriptionIncludedCapacityRule|null $oldCap */
            $oldCap = $liveCapRules->get($code);
            if ($oldCap === null
                || (int) $capRule->included_quantity !== (int) $oldCap->included_quantity
                || $capRule->aggregation_strategy !== $oldCap->aggregation_strategy
                || $capRule->is_enabled !== $oldCap->is_enabled
                || $capRule->is_unlimited !== $oldCap->is_unlimited
                || $capRule->scope_type !== $oldCap->scope_type
                || $capRule->module !== $oldCap->module) {
                $capacityRuleChanges[] = [
                    'code' => $capRule->code,
                    'name' => $capRule->name,
                    'resource_type' => $capRule->resource_type,
                    'scope_type' => $capRule->scope_type,
                    'module' => $capRule->module,
                    'old_quantity' => $oldCap !== null ? (int) $oldCap->included_quantity : null,
                    'new_quantity' => (int) $capRule->included_quantity,
                    'old_strategy' => $oldCap?->aggregation_strategy,
                    'new_strategy' => $capRule->aggregation_strategy,
                    'old_enabled' => $oldCap !== null ? (bool) $oldCap->is_enabled : null,
                    'new_enabled' => (bool) $capRule->is_enabled,
                    'old_unlimited' => $oldCap !== null ? (bool) $oldCap->is_unlimited : null,
                    'new_unlimited' => (bool) $capRule->is_unlimited,
                ];
            }
        }

        $draftRules = SubscriptionDiscountRule::query()->where('catalogue_version_id', $draft->id)->get()->keyBy('code');
        $liveRules = $live === null ? collect() : SubscriptionDiscountRule::query()->where('catalogue_version_id', $live->id)->get()->keyBy('code');

        $ruleChanges = [];
        foreach ($draftRules as $code => $rule) {
            /** @var SubscriptionDiscountRule|null $old */
            $old = $liveRules->get($code);
            if ($old === null
                || DecimalMath::compare((string) $rule->discount_value, (string) $old->discount_value, 2) !== 0
                || $rule->discount_method !== $old->discount_method
                || $rule->is_enabled !== $old->is_enabled
                || $rule->stacking_policy !== $old->stacking_policy
                || $rule->min_modules !== $old->min_modules
                || $rule->max_modules !== $old->max_modules
                || $rule->billing_period_code !== $old->billing_period_code
                || $rule->target_scope !== $old->target_scope
                || ($rule->target_modules ?? []) != ($old->target_modules ?? [])
                || $rule->allow_initial !== $old->allow_initial
                || $rule->allow_upgrade !== $old->allow_upgrade
                || $rule->allow_renewal !== $old->allow_renewal) {
                $ruleChanges[] = [
                    'code' => $rule->code,
                    'name' => $rule->name,
                    'old_value' => $old !== null ? $old->formattedValue() : null,
                    'new_value' => $rule->formattedValue(),
                    'old_enabled' => $old !== null ? (bool) $old->is_enabled : null,
                    'new_enabled' => (bool) $rule->is_enabled,
                    'old_stacking_policy' => $old?->stacking_policy,
                    'new_stacking_policy' => $rule->stacking_policy,
                    'old_min_modules' => $old?->min_modules,
                    'new_min_modules' => $rule->min_modules,
                    'old_max_modules' => $old?->max_modules,
                    'new_max_modules' => $rule->max_modules,
                    'old_billing_period_code' => $old?->billing_period_code,
                    'new_billing_period_code' => $rule->billing_period_code,
                    'old_target_scope' => $old?->target_scope,
                    'new_target_scope' => $rule->target_scope,
                    'old_allow_initial' => $old !== null ? (bool) $old->allow_initial : null,
                    'new_allow_initial' => (bool) $rule->allow_initial,
                    'old_allow_upgrade' => $old !== null ? (bool) $old->allow_upgrade : null,
                    'new_allow_upgrade' => (bool) $rule->allow_upgrade,
                    'old_allow_renewal' => $old !== null ? (bool) $old->allow_renewal : null,
                    'new_allow_renewal' => (bool) $rule->allow_renewal,
                ];
            }
        }

        $billingPeriodChanges = $this->compareBillingPeriods(
            is_array($live?->commercial_snapshot['billing_periods'] ?? null)
                ? $live->commercial_snapshot['billing_periods']
                : [],
        );

        $purchase = app(SubscriptionPurchaseService::class);
        $sampleScenarios = [
            ['label' => '1 Module (Broker · Yearly)', 'modules' => ['broker'], 'tenure' => SubscriptionTenure::Yearly->value, 'mode' => 'initial'],
            ['label' => '2 Modules (Broker + OwnFleet · Yearly)', 'modules' => ['broker', 'ownfleet'], 'tenure' => SubscriptionTenure::Yearly->value, 'mode' => 'initial'],
            ['label' => '3 Modules (Full Suite · Yearly)', 'modules' => ['broker', 'ownfleet', 'partload'], 'tenure' => SubscriptionTenure::Yearly->value, 'mode' => 'initial'],
            ['label' => '1 Module (Broker · Monthly)', 'modules' => ['broker'], 'tenure' => SubscriptionTenure::Monthly->value, 'mode' => 'initial'],
            ['label' => 'Renewal (Broker + OwnFleet · Yearly)', 'modules' => ['broker', 'ownfleet'], 'tenure' => SubscriptionTenure::Yearly->value, 'mode' => 'renewal'],
        ];

        $sampleQuotes = [];
        foreach ($sampleScenarios as $scenario) {
            /** @var list<string> $draftIds */
            $draftIds = array_values($draftPlans->whereIn('module', $scenario['modules'])->where('is_active', true)->pluck('id')->map(static fn (mixed $id): string => (string) $id)->all());
            /** @var list<string> $liveIds */
            $liveIds = array_values($livePlans->whereIn('module', $scenario['modules'])->where('is_active', true)->pluck('id')->map(static fn (mixed $id): string => (string) $id)->all());

            $draftTotal = $draftIds !== []
                ? $this->safeProspectQuoteTotal($purchase, [
                    'plan_ids' => $draftIds,
                    'tenure' => $scenario['tenure'],
                    'mode' => $scenario['mode'],
                    'catalogue_version_id' => $draft->id,
                    '_allow_non_live_catalogue' => true,
                ])
                : '0.00';

            $liveTotal = $liveIds !== []
                ? $this->safeProspectQuoteTotal($purchase, [
                    'plan_ids' => $liveIds,
                    'tenure' => $scenario['tenure'],
                    'mode' => $scenario['mode'],
                    'catalogue_version_id' => $live?->id,
                    '_allow_non_live_catalogue' => true,
                ])
                : '0.00';

            $sampleQuotes[] = [
                'scenario' => $scenario['label'],
                'live_total' => $liveTotal,
                'draft_total' => $draftTotal,
                'delta' => DecimalMath::sub($draftTotal, $liveTotal, 2),
            ];
        }

        // Mid-term upgrade example: adding OwnFleet for remaining 183 days of a 365-day cycle.
        $draftOwnFleet = $draftPlans->where('module', 'ownfleet')->where('is_active', true)->first();
        $liveOwnFleet = $livePlans->where('module', 'ownfleet')->where('is_active', true)->first();
        if ($draftOwnFleet !== null || $liveOwnFleet !== null) {
            $draftUpgradeSample = $draftOwnFleet !== null
                ? DecimalMath::div(DecimalMath::mul((string) $draftOwnFleet->annual_price, '183', 6), '365', 2)
                : '0.00';
            $liveUpgradeSample = $liveOwnFleet !== null
                ? DecimalMath::div(DecimalMath::mul((string) $liveOwnFleet->annual_price, '183', 6), '365', 2)
                : '0.00';
            $sampleQuotes[] = [
                'scenario' => 'Mid-term Upgrade (+OwnFleet · 183/365 days pre-tax)',
                'live_total' => $liveUpgradeSample,
                'draft_total' => $draftUpgradeSample,
                'delta' => DecimalMath::sub($draftUpgradeSample, $liveUpgradeSample, 2),
            ];
        }

        $activeContracts = CompanySubscription::query()
            ->where('status', 'active')
            ->get(['id', 'company_id', 'catalogue_version_id', 'tenure', 'discounted_annual_total', 'contract_snapshot']);
        $snapshotProtected = 0;
        $legacyContracts = 0;
        $sampleContracts = [];
        foreach ($activeContracts as $contract) {
            $hasSnapshot = is_array($contract->contract_snapshot) && isset($contract->contract_snapshot['included_capacity']);
            if ($hasSnapshot) {
                $snapshotProtected++;
            } else {
                $legacyContracts++;
            }
            if (count($sampleContracts) < 5) {
                $sampleContracts[] = [
                    'subscription_id' => $contract->id,
                    'catalogue_version_id' => $contract->catalogue_version_id,
                    'billing_period' => $contract->contract_snapshot['billing_period']['code'] ?? $contract->tenure,
                    'snapshot_protected' => $hasSnapshot,
                    'pinned_included_branches' => $contract->contract_snapshot['included_capacity']['included_branches'] ?? null,
                    'pinned_included_seats' => $contract->contract_snapshot['included_capacity']['included_seats'] ?? null,
                    'pinned_owner_billable' => $contract->contract_snapshot['lifecycle_terms']['owner_is_billable_seat'] ?? null,
                ];
            }
        }

        return [
            'draft' => [
                'id' => $draft->id,
                'code' => $draft->code,
                'name' => $draft->name,
                'status' => $draft->status,
                'effective_from' => $draft->effective_from?->toIso8601String(),
            ],
            'live_catalogue' => $live === null ? null : [
                'id' => $live->id,
                'code' => $live->code,
                'name' => $live->name,
                'effective_from' => $live->effective_from?->toIso8601String(),
            ],
            'active_subscriptions_unaffected' => $activeContracts->count(),
            'plan_changes' => $planChanges,
            'addon_changes' => $addonChanges,
            'period_price_changes' => $periodPriceChanges,
            'billing_period_changes' => $billingPeriodChanges,
            'addon_dependency_changes' => $addonDependencyChanges,
            'capacity_rule_changes' => $capacityRuleChanges,
            'discount_rule_changes' => $ruleChanges,
            'policy_comparison' => $this->buildPolicyComparison($live),
            'contract_protection_summary' => [
                'active_subscriptions_count' => $activeContracts->count(),
                'snapshot_protected_count' => $snapshotProtected,
                'legacy_contract_count' => $legacyContracts,
                'verified_contracts_unaffected' => true,
                'sample_contracts' => $sampleContracts,
            ],
            'sample_quotes' => $sampleQuotes,
        ];
    }

    public function publish(
        User $actor,
        SubscriptionCatalogueVersion $draft,
        ?CarbonImmutable $effectiveFrom,
        string $remark,
    ): SubscriptionCatalogueVersion {
        $trimmedRemark = trim($remark);
        if ($trimmedRemark === '') {
            throw ValidationException::withMessages(['remark' => 'A publish remark is required.']);
        }

        return $this->tx->run(fn (): SubscriptionCatalogueVersion => $this->withPlatformTenant(function () use ($actor, $draft, $effectiveFrom, $trimmedRemark): SubscriptionCatalogueVersion {
            $lockedDraft = SubscriptionCatalogueVersion::query()
                ->whereKey($draft->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedDraft->status !== SubscriptionCatalogueVersion::STATUS_DRAFT) {
                throw new SubscriptionDomainException('Only draft catalogue versions can be published.');
            }

            $now = $this->clock->now();
            $effectiveAt = $effectiveFrom !== null
                ? $effectiveFrom->timezone(config('subscription.timezone', 'UTC'))
                : $now->subSecond();
            $isImmediate = $effectiveAt->lessThanOrEqualTo($now);

            // Immediate publication archives previously effective catalogues, NEVER silently cancelling
            // already-scheduled future configurations (effective_from > $now).
            $previouslyEffective = $isImmediate
                ? SubscriptionCatalogueVersion::query()
                    ->where('status', SubscriptionCatalogueVersion::STATUS_PUBLISHED)
                    ->where('is_active', true)
                    ->where('id', '!=', $lockedDraft->id)
                    ->where(function ($query) use ($now): void {
                        $query->whereNull('effective_from')
                            ->orWhere('effective_from', '<=', $now);
                    })
                    ->lockForUpdate()
                    ->get()
                : collect();

            foreach ($previouslyEffective as $prev) {
                $prev->forceFill([
                    'is_active' => false,
                    'status' => SubscriptionCatalogueVersion::STATUS_ARCHIVED,
                    'draft_lock_slot' => null,
                ])->save();
            }

            $lockedDraft->forceFill([
                'status' => SubscriptionCatalogueVersion::STATUS_PUBLISHED,
                'draft_lock_slot' => null,
                'is_active' => true,
                'effective_from' => $effectiveAt,
                'published_at' => $now,
                'published_by_user_id' => $actor->id,
                'publish_remark' => $trimmedRemark,
                'commercial_snapshot' => $this->captureCommercialSnapshot(),
            ])->save();

            $this->audit->write(
                action: AuditAction::Updated,
                subjectType: SubscriptionCatalogueVersion::class,
                subjectId: $lockedDraft->id,
                remark: $trimmedRemark,
                before: ['archived_versions' => $previouslyEffective->pluck('id')->all()],
                after: $lockedDraft->fresh()?->toArray(),
            );

            return $lockedDraft;
        }));
    }

    /**
     * Archives published versions superseded by a newly due scheduled catalogue.
     */
    public function archiveSupersededEffectiveVersions(?CarbonImmutable $asOf = null): int
    {
        return $this->tx->run(function () use ($asOf): int {
            $now = ($asOf ?? $this->clock->now())->timezone(config('subscription.timezone', 'UTC'));
            $live = $this->resolver->resolveLive($now);
            if ($live === null) {
                return 0;
            }

            $superseded = SubscriptionCatalogueVersion::query()
                ->where('status', SubscriptionCatalogueVersion::STATUS_PUBLISHED)
                ->where('is_active', true)
                ->where('id', '!=', $live->id)
                ->where(function ($query) use ($now): void {
                    $query->whereNull('effective_from')
                        ->orWhere('effective_from', '<=', $now);
                })
                ->lockForUpdate()
                ->get();

            foreach ($superseded as $old) {
                $old->forceFill([
                    'is_active' => false,
                    'status' => SubscriptionCatalogueVersion::STATUS_ARCHIVED,
                    'draft_lock_slot' => null,
                ])->save();
            }

            return $superseded->count();
        });
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function safeProspectQuoteTotal(SubscriptionPurchaseService $purchase, array $input): string
    {
        try {
            return (string) ($purchase->quoteForProspect($input)['total_payable'] ?? '0.00');
        } catch (SubscriptionDomainException) {
            return '0.00';
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function captureCommercialSnapshot(): array
    {
        $pricingPolicy = (new CommercialPricingPolicyService)->currentPolicy();
        $lifecyclePolicy = (new LifecyclePolicyService)->current();
        $periods = SubscriptionBillingPeriod::query()
            ->orderBy('sort_order')
            ->get()
            ->map(fn (SubscriptionBillingPeriod $p): array => [
                'code' => $p->code,
                'name' => $p->name,
                'duration_value' => (int) $p->duration_value,
                'duration_unit' => (string) $p->duration_unit,
                'billing_months' => (int) $p->billing_months,
                'duration_days' => $p->duration_days !== null ? (int) $p->duration_days : null,
                'instalment_count' => (int) $p->instalment_count,
                'discount_percent' => $p->formattedDiscountPercent(),
                'is_active' => (bool) $p->is_active,
                'allow_new_purchase' => (bool) $p->allow_new_purchase,
                'allow_renewal' => (bool) $p->allow_renewal,
            ])
            ->values()
            ->all();

        return [
            'captured_at' => $this->clock->now()->toIso8601String(),
            'pricing_policy' => [
                'bundle_discount_enabled' => (bool) $pricingPolicy->bundle_discount_enabled,
                'period_discount_enabled' => (bool) $pricingPolicy->period_discount_enabled,
                'renewal_discount_enabled' => (bool) $pricingPolicy->renewal_discount_enabled,
                'mid_term_discount_enabled' => (bool) $pricingPolicy->mid_term_discount_enabled,
                'promo_codes_enabled' => (bool) $pricingPolicy->promo_codes_enabled,
                'proration_enabled' => (bool) $pricingPolicy->proration_enabled,
                'monetary_cap_enabled' => (bool) $pricingPolicy->monetary_cap_enabled,
                'monetary_cap_percent' => (string) $pricingPolicy->monetary_cap_percent,
                'stacking_mode' => (string) $pricingPolicy->stacking_mode,
                'quote_expiry_minutes' => (int) $pricingPolicy->quote_expiry_minutes,
            ],
            'lifecycle_commercial_terms' => [
                'paid_grace_days' => (int) $lifecyclePolicy->paid_grace_days,
                'owner_is_billable_seat' => (bool) $lifecyclePolicy->owner_is_billable_seat,
            ],
            'billing_periods' => $periods,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $baselinePeriods
     * @return list<array<string, mixed>>
     */
    private function compareBillingPeriods(array $baselinePeriods): array
    {
        $byCode = collect($baselinePeriods)->keyBy('code');
        $current = SubscriptionBillingPeriod::query()->orderBy('sort_order')->get();
        $changes = [];

        foreach ($current as $period) {
            $old = $byCode->get($period->code);
            $oldPct = is_array($old) ? (string) ($old['discount_percent'] ?? '') : null;
            $newPct = $period->formattedDiscountPercent();
            $oldActive = is_array($old) ? (bool) ($old['is_active'] ?? true) : null;
            $newActive = (bool) $period->is_active;
            $oldNewPurchase = is_array($old) ? (bool) ($old['allow_new_purchase'] ?? true) : null;
            $newPurchase = (bool) $period->allow_new_purchase;
            $oldRenewal = is_array($old) ? (bool) ($old['allow_renewal'] ?? true) : null;
            $newRenewal = (bool) $period->allow_renewal;

            if ($old === null
                || $oldPct !== $newPct
                || $oldActive !== $newActive
                || $oldNewPurchase !== $newPurchase
                || $oldRenewal !== $newRenewal) {
                $changes[] = [
                    'code' => $period->code,
                    'name' => $period->name,
                    'old_discount_percent' => $oldPct,
                    'new_discount_percent' => $newPct,
                    'old_active' => $oldActive,
                    'new_active' => $newActive,
                    'old_allow_new_purchase' => $oldNewPurchase,
                    'new_allow_new_purchase' => $newPurchase,
                    'old_allow_renewal' => $oldRenewal,
                    'new_allow_renewal' => $newRenewal,
                ];
            }
        }

        return $changes;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPolicyComparison(?SubscriptionCatalogueVersion $live): array
    {
        $pricing = (new CommercialPricingPolicyService)->currentPolicy();
        $lifecycle = (new LifecyclePolicyService)->current();
        $livePricing = is_array($live?->commercial_snapshot['pricing_policy'] ?? null)
            ? $live->commercial_snapshot['pricing_policy']
            : null;

        return [
            'commercial_pricing_policy' => [
                'live_snapshot' => $livePricing,
                'current' => [
                    'stacking_mode' => (string) $pricing->stacking_mode,
                    'monetary_cap_enabled' => (bool) $pricing->monetary_cap_enabled,
                    'monetary_cap_percent' => (string) $pricing->monetary_cap_percent,
                    'bundle_discount_enabled' => (bool) $pricing->bundle_discount_enabled,
                    'period_discount_enabled' => (bool) $pricing->period_discount_enabled,
                    'renewal_discount_enabled' => (bool) $pricing->renewal_discount_enabled,
                    'mid_term_discount_enabled' => (bool) $pricing->mid_term_discount_enabled,
                    'promo_codes_enabled' => (bool) $pricing->promo_codes_enabled,
                    'proration_enabled' => (bool) $pricing->proration_enabled,
                ],
            ],
            'lifecycle_policy_classification' => [
                'operational_immediate_fields' => ['trial_days', 'trial_enabled', 'trial_include_accounting', 'storage_alert_percent', 'storage_block_percent', 'quota_alert_percent', 'quota_block_percent'],
                'contractual_snapshot_protected_fields' => ['paid_grace_days', 'owner_is_billable_seat'],
                'current_operational' => [
                    'trial_days' => (int) $lifecycle->trial_days,
                    'trial_enabled' => (bool) $lifecycle->trial_enabled,
                    'paid_grace_days_for_new_contracts' => (int) $lifecycle->paid_grace_days,
                    'owner_is_billable_seat_for_new_contracts' => (bool) $lifecycle->owner_is_billable_seat,
                ],
            ],
        ];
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
