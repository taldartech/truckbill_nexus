<?php

namespace App\Domains\Subscription\Catalogue;

use App\Domains\Subscription\Enums\SubscriptionTenure;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Purchase\SubscriptionPurchaseService;
use App\Domains\Subscription\Support\DecimalMath;
use App\Domains\Subscription\Support\SubscriptionClock;
use App\Models\CompanySubscription;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionAddonPeriodPrice;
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
     * Preview pricing and rule impact of a draft catalogue against currently published prices
     * without affecting live customer checkout or existing contracted subscriptions.
     *
     * @return array{
     *     draft: array<string, mixed>,
     *     live_catalogue: array<string, mixed>|null,
     *     active_subscriptions_unaffected: int,
     *     plan_changes: list<array<string, mixed>>,
     *     addon_changes: list<array<string, mixed>>,
     *     discount_rule_changes: list<array<string, mixed>>,
     *     sample_quotes: list<array<string, mixed>>
     * }
     */
    public function previewImpact(SubscriptionCatalogueVersion $draft): array
    {
        $live = $this->resolver->resolveLive();

        $draftPlans = SubscriptionPlan::query()->where('catalogue_version_id', $draft->id)->get()->keyBy(fn (SubscriptionPlan $p): string => $p->module.':'.$p->code);
        $livePlans = $live === null ? collect() : SubscriptionPlan::query()->where('catalogue_version_id', $live->id)->get()->keyBy(fn (SubscriptionPlan $p): string => $p->module.':'.$p->code);

        $planChanges = [];
        foreach ($draftPlans as $key => $plan) {
            /** @var SubscriptionPlan|null $old */
            $old = $livePlans->get($key);
            if ($old === null || DecimalMath::compare((string) $plan->annual_price, (string) $old->annual_price, 2) !== 0 || $plan->is_active !== $old->is_active) {
                $planChanges[] = [
                    'module' => $plan->module,
                    'name' => $plan->name,
                    'old_price' => $old !== null ? (string) $old->annual_price : null,
                    'new_price' => (string) $plan->annual_price,
                    'old_active' => $old !== null ? (bool) $old->is_active : null,
                    'new_active' => (bool) $plan->is_active,
                ];
            }
        }

        $draftAddons = SubscriptionAddon::query()->where('catalogue_version_id', $draft->id)->get()->keyBy('code');
        $liveAddons = $live === null ? collect() : SubscriptionAddon::query()->where('catalogue_version_id', $live->id)->get()->keyBy('code');

        $addonChanges = [];
        foreach ($draftAddons as $code => $addon) {
            /** @var SubscriptionAddon|null $old */
            $old = $liveAddons->get($code);
            if ($old === null || DecimalMath::compare((string) $addon->annual_price, (string) $old->annual_price, 2) !== 0 || $addon->is_active !== $old->is_active) {
                $addonChanges[] = [
                    'code' => $addon->code,
                    'name' => $addon->name,
                    'old_price' => $old !== null ? (string) $old->annual_price : null,
                    'new_price' => (string) $addon->annual_price,
                    'old_active' => $old !== null ? (bool) $old->is_active : null,
                    'new_active' => (bool) $addon->is_active,
                ];
            }
        }

        $draftRules = SubscriptionDiscountRule::query()->where('catalogue_version_id', $draft->id)->get()->keyBy('code');
        $liveRules = $live === null ? collect() : SubscriptionDiscountRule::query()->where('catalogue_version_id', $live->id)->get()->keyBy('code');

        $ruleChanges = [];
        foreach ($draftRules as $code => $rule) {
            /** @var SubscriptionDiscountRule|null $old */
            $old = $liveRules->get($code);
            if ($old === null || DecimalMath::compare((string) $rule->discount_value, (string) $old->discount_value, 2) !== 0 || $rule->is_enabled !== $old->is_enabled) {
                $ruleChanges[] = [
                    'code' => $rule->code,
                    'name' => $rule->name,
                    'old_value' => $old !== null ? $old->formattedValue() : null,
                    'new_value' => $rule->formattedValue(),
                    'old_enabled' => $old !== null ? (bool) $old->is_enabled : null,
                    'new_enabled' => (bool) $rule->is_enabled,
                ];
            }
        }

        $purchase = app(SubscriptionPurchaseService::class);
        $sampleScenarios = [
            ['label' => '1 Module (Broker · Yearly)', 'modules' => ['broker']],
            ['label' => '2 Modules (Broker + OwnFleet · Yearly)', 'modules' => ['broker', 'ownfleet']],
            ['label' => '3 Modules (Full Suite · Yearly)', 'modules' => ['broker', 'ownfleet', 'partload']],
        ];

        $sampleQuotes = [];
        foreach ($sampleScenarios as $scenario) {
            /** @var list<string> $draftIds */
            $draftIds = array_values($draftPlans->whereIn('module', $scenario['modules'])->where('is_active', true)->pluck('id')->map(static fn (mixed $id): string => (string) $id)->all());
            /** @var list<string> $liveIds */
            $liveIds = array_values($livePlans->whereIn('module', $scenario['modules'])->where('is_active', true)->pluck('id')->map(static fn (mixed $id): string => (string) $id)->all());

            $draftTotal = $draftIds !== []
                ? (string) $purchase->quoteForProspect([
                    'plan_ids' => $draftIds,
                    'tenure' => SubscriptionTenure::Yearly->value,
                    'catalogue_version_id' => $draft->id,
                    '_allow_non_live_catalogue' => true,
                ])['total_payable']
                : '0.00';

            $liveTotal = $liveIds !== []
                ? (string) $purchase->quoteForProspect([
                    'plan_ids' => $liveIds,
                    'tenure' => SubscriptionTenure::Yearly->value,
                    'catalogue_version_id' => $live?->id,
                    '_allow_non_live_catalogue' => true,
                ])['total_payable']
                : '0.00';

            $sampleQuotes[] = [
                'scenario' => $scenario['label'],
                'live_total' => $liveTotal,
                'draft_total' => $draftTotal,
                'delta' => DecimalMath::sub($draftTotal, $liveTotal, 2),
            ];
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
            'active_subscriptions_unaffected' => CompanySubscription::query()->where('status', 'active')->count(),
            'plan_changes' => $planChanges,
            'addon_changes' => $addonChanges,
            'discount_rule_changes' => $ruleChanges,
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
