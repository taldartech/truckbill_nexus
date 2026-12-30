<?php

namespace App\Domains\Subscription\Capacity;

use App\Domains\Subscription\Catalogue\SubscriptionCatalogueAdminService;
use App\Domains\Subscription\Support\SubscriptionClock;
use App\Models\SubscriptionCatalogueVersion;
use App\Models\SubscriptionIncludedCapacityRule;
use App\Models\SubscriptionPlan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Evaluates Admin-configured included capacity rules and aggregation strategies
 * (shared base, highest allowance, cumulative, module-specific, or plan capacity units).
 */
final class CommercialCapacityResolver
{
    /**
     * @param  Collection<int, SubscriptionPlan>  $plans
     * @return array{
     *     included_branches: int,
     *     branches_unlimited: bool,
     *     included_seats: int,
     *     seats_unlimited: bool,
     *     seats_per_included_branch: int,
     *     included_storage_gb: int,
     *     included_storage_bytes: int,
     *     storage_unlimited: bool,
     *     ownfleet_vehicles: int|null,
     *     vehicles_unlimited: bool,
     *     lr_credits_broker: int,
     *     broker_credits_unlimited: bool,
     *     lr_credits_partload: int,
     *     partload_credits_unlimited: bool,
     *     sms_credits: int,
     *     sms_credits_unlimited: bool,
     *     aggregation_strategies: array<string, string>
     * }
     */
    public function resolve(
        ?SubscriptionCatalogueVersion $catalogue,
        Collection $plans,
        ?CarbonImmutable $asOf = null,
    ): array {
        $now = $asOf ?? app(SubscriptionClock::class)->now();
        $rules = $catalogue === null
            ? collect()
            : SubscriptionIncludedCapacityRule::query()
                ->where('catalogue_version_id', $catalogue->id)
                ->where('is_active', true)
                ->where(fn ($q) => $q->whereNull('effective_from')->orWhere('effective_from', '<=', $now))
                ->where(fn ($q) => $q->whereNull('effective_until')->orWhere('effective_until', '>=', $now))
                ->orderBy('sort_order')
                ->get();

        $branchesDefault = (int) config('subscription.capacity.included_branches', 2);
        $seatsPerBranchDefault = (int) config('subscription.capacity.seats_per_included_branch', 3);
        $storageBytesDefault = (int) config('subscription.storage.default_allocation_bytes', 0);
        $storageGbDefault = $storageBytesDefault > 0
            ? intdiv($storageBytesDefault, SubscriptionCatalogueAdminService::BYTES_PER_GB)
            : 0;

        $branches = $this->resolveResource($rules, 'branches', $plans, $branchesDefault);
        $users = $this->resolveResource($rules, 'users', $plans, $branchesDefault * $seatsPerBranchDefault);
        $storage = $this->resolveResource($rules, 'storage_gb', $plans, $storageGbDefault);
        $vehicles = $this->resolvePlanDrivenResource($rules, 'vehicles', 'ownfleet', $plans);
        $brokerCredits = $this->resolvePlanDrivenResource($rules, 'lr_credits_broker', 'broker', $plans);
        $partloadCredits = $this->resolvePlanDrivenResource($rules, 'lr_credits_partload', 'partload', $plans);
        $smsCredits = $this->resolveResource($rules, 'sms_credits', $plans, 0);

        $includedBranches = $branches['unlimited'] ? 0 : $branches['quantity'];
        $includedSeats = $users['unlimited'] ? 0 : $users['quantity'];
        $storageGb = $storage['unlimited'] ? 0 : $storage['quantity'];
        $storageBytes = $storage['unlimited'] ? 0 : ($storageGb * SubscriptionCatalogueAdminService::BYTES_PER_GB);

        $seatsPerBranch = $includedBranches > 0
            ? max(1, (int) intdiv($includedSeats, $includedBranches))
            : $seatsPerBranchDefault;

        return [
            'included_branches' => $includedBranches,
            'branches_unlimited' => $branches['unlimited'],
            'included_seats' => $includedSeats,
            'seats_unlimited' => $users['unlimited'],
            'seats_per_included_branch' => $seatsPerBranch,
            'included_storage_gb' => $storageGb,
            'included_storage_bytes' => $storageBytes,
            'storage_unlimited' => $storage['unlimited'],
            'ownfleet_vehicles' => $vehicles['unlimited'] ? null : ($vehicles['quantity'] > 0 ? $vehicles['quantity'] : null),
            'vehicles_unlimited' => $vehicles['unlimited'],
            'lr_credits_broker' => $brokerCredits['unlimited'] ? 0 : $brokerCredits['quantity'],
            'broker_credits_unlimited' => $brokerCredits['unlimited'],
            'lr_credits_partload' => $partloadCredits['unlimited'] ? 0 : $partloadCredits['quantity'],
            'partload_credits_unlimited' => $partloadCredits['unlimited'],
            'sms_credits' => $smsCredits['unlimited'] ? 0 : $smsCredits['quantity'],
            'sms_credits_unlimited' => $smsCredits['unlimited'],
            'aggregation_strategies' => [
                'branches' => $branches['strategy'],
                'users' => $users['strategy'],
                'storage_gb' => $storage['strategy'],
                'vehicles' => $vehicles['strategy'],
                'lr_credits_broker' => $brokerCredits['strategy'],
                'lr_credits_partload' => $partloadCredits['strategy'],
                'sms_credits' => $smsCredits['strategy'],
            ],
        ];
    }

    /**
     * @param  Collection<int, SubscriptionIncludedCapacityRule>  $rules
     * @param  Collection<int, SubscriptionPlan>  $plans
     * @return Collection<int, SubscriptionIncludedCapacityRule>
     */
    private function filterApplicableRules(Collection $rules, string $resourceType, Collection $plans): Collection
    {
        $selectedModules = $plans->pluck('module')->unique()->all();
        $selectedPlanIds = $plans->pluck('id')->all();

        return $rules
            ->where('resource_type', $resourceType)
            ->filter(function (SubscriptionIncludedCapacityRule $rule) use ($selectedModules, $selectedPlanIds): bool {
                if ($rule->scope_type === 'plan' && $rule->plan_id !== null) {
                    return in_array($rule->plan_id, $selectedPlanIds, true);
                }
                if ($rule->scope_type === 'module' && $rule->module !== null) {
                    return in_array($rule->module, $selectedModules, true);
                }

                return true;
            })
            ->sortBy(function (SubscriptionIncludedCapacityRule $rule): int {
                $specificity = match ($rule->scope_type) {
                    'plan' => 0,
                    'module' => 1,
                    default => 2,
                };

                return ($specificity * 10000) + (int) $rule->sort_order;
            })
            ->values();
    }

    /**
     * @param  Collection<int, SubscriptionIncludedCapacityRule>  $rules
     * @param  Collection<int, SubscriptionPlan>  $plans
     * @return array{quantity: int, unlimited: bool, strategy: string}
     */
    private function resolveResource(
        Collection $rules,
        string $resourceType,
        Collection $plans,
        int $fallbackQuantity,
    ): array {
        $matching = $rules->where('resource_type', $resourceType);
        if ($matching->isEmpty()) {
            return ['quantity' => $fallbackQuantity, 'unlimited' => false, 'strategy' => 'config_default'];
        }

        $applicable = $this->filterApplicableRules($rules, $resourceType, $plans);
        if ($applicable->isEmpty()) {
            return ['quantity' => 0, 'unlimited' => false, 'strategy' => 'none'];
        }

        // If a more specific plan/module rule explicitly disables this resource, honor that specificity unless an enabled rule exists at the same or higher specificity.
        $enabled = $applicable->filter(fn (SubscriptionIncludedCapacityRule $rule): bool => $rule->is_enabled);
        if ($enabled->isEmpty()) {
            return ['quantity' => 0, 'unlimited' => false, 'strategy' => 'disabled'];
        }

        /** @var SubscriptionIncludedCapacityRule $primary */
        $primary = $enabled->first();
        $strategy = (string) $primary->aggregation_strategy;

        if ($enabled->contains(fn (SubscriptionIncludedCapacityRule $rule): bool => $rule->is_unlimited)) {
            return ['quantity' => 0, 'unlimited' => true, 'strategy' => $strategy];
        }

        return match ($strategy) {
            'highest' => ['quantity' => max(0, (int) $enabled->max('included_quantity')), 'unlimited' => false, 'strategy' => $strategy],
            'cumulative' => ['quantity' => max(0, (int) $enabled->sum('included_quantity')), 'unlimited' => false, 'strategy' => $strategy],
            'module_specific' => ['quantity' => max(0, (int) $primary->included_quantity), 'unlimited' => false, 'strategy' => $strategy],
            default => ['quantity' => max(0, (int) $primary->included_quantity), 'unlimited' => false, 'strategy' => $strategy],
        };
    }

    /**
     * @param  Collection<int, SubscriptionIncludedCapacityRule>  $rules
     * @param  Collection<int, SubscriptionPlan>  $plans
     * @return array{quantity: int, unlimited: bool, strategy: string}
     */
    private function resolvePlanDrivenResource(
        Collection $rules,
        string $resourceType,
        string $module,
        Collection $plans,
    ): array {
        $matching = $rules->where('resource_type', $resourceType);
        $modulePlans = $plans->where('module', $module);
        $planSum = (int) $modulePlans->sum(fn (SubscriptionPlan $p): int => max(0, (int) $p->capacity_units));

        if ($matching->isEmpty()) {
            return ['quantity' => $planSum, 'unlimited' => false, 'strategy' => 'plan_units'];
        }

        $applicable = $this->filterApplicableRules($rules, $resourceType, $plans);
        $enabled = $applicable->filter(fn (SubscriptionIncludedCapacityRule $rule): bool => $rule->is_enabled);
        if ($enabled->isEmpty()) {
            return ['quantity' => 0, 'unlimited' => false, 'strategy' => 'disabled'];
        }

        if ($modulePlans->isEmpty() && $enabled->every(fn (SubscriptionIncludedCapacityRule $r): bool => $r->scope_type === 'module' || $r->scope_type === 'plan')) {
            return ['quantity' => 0, 'unlimited' => false, 'strategy' => 'none'];
        }

        /** @var SubscriptionIncludedCapacityRule $primary */
        $primary = $enabled->first();
        $strategy = (string) $primary->aggregation_strategy;

        if ($enabled->contains(fn (SubscriptionIncludedCapacityRule $rule): bool => $rule->is_unlimited)) {
            return ['quantity' => 0, 'unlimited' => true, 'strategy' => $strategy];
        }

        $quantity = match ($strategy) {
            'plan_units' => $planSum + max(0, (int) $primary->included_quantity),
            'highest' => max($planSum, (int) $enabled->max('included_quantity')),
            'cumulative' => $planSum + (int) $enabled->sum('included_quantity'),
            default => max(0, (int) $primary->included_quantity) > 0 ? (int) $primary->included_quantity : $planSum,
        };

        return ['quantity' => max(0, $quantity), 'unlimited' => false, 'strategy' => $strategy];
    }
}
