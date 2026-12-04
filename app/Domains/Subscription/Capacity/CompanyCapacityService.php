<?php

namespace App\Domains\Subscription\Capacity;

use App\Domains\Subscription\Catalogue\EffectiveCatalogueResolver;
use App\Domains\Subscription\Catalogue\SubscriptionCatalogueAdminService;
use App\Domains\Subscription\Lifecycle\LifecyclePolicyService;
use App\Domains\Subscription\Support\SubscriptionClock;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\CompanySubscription;
use App\Models\SubscriptionCatalogueVersion;
use App\Models\SubscriptionPlan;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Company capacity evaluation driven by Admin-configured commercial rules and
 * paid subscription contracts. Unpaid upgrades are never activated here.
 */
final class CompanyCapacityService
{
    private readonly EffectiveCatalogueResolver $catalogueResolver;

    private readonly SubscriptionClock $clock;

    public function __construct(
        private readonly CommercialCapacityResolver $capacityResolver = new CommercialCapacityResolver,
        private readonly LifecyclePolicyService $policies = new LifecyclePolicyService,
        ?SubscriptionClock $clock = null,
        ?EffectiveCatalogueResolver $catalogueResolver = null,
    ) {
        $this->clock = $clock ?? app(SubscriptionClock::class);
        $this->catalogueResolver = $catalogueResolver ?? new EffectiveCatalogueResolver($this->clock);
    }

    /**
     * Evaluate active capacity including paid extra branches, seats, vehicles, and storage.
     *
     * @return array{
     *     included_branches: int,
     *     seats_per_included_branch: int,
     *     included_seats: int,
     *     purchased_branches: int,
     *     purchased_seats: int,
     *     purchased_storage_bytes: int,
     *     branch_limit: int,
     *     seat_limit: int,
     *     storage_limit_bytes: int,
     *     vehicle_limit: int|null,
     *     branches_unlimited: bool,
     *     seats_unlimited: bool,
     *     storage_unlimited: bool,
     *     vehicles_unlimited: bool,
     *     owner_is_billable_seat: bool,
     *     used_branches: int,
     *     used_billable_seats: int,
     *     used_vehicles: int,
     *     used_own_vehicles: int,
     *     available_branch_slots: int,
     *     available_seat_slots: int,
     *     available_user_capacity: int,
     *     available_vehicle_slots: int|null,
     *     pending_note: string
     * }
     */
    public function evaluateForCompany(Company $company): array
    {
        [$branches, $seats, $storageBytes] = $this->activePurchasedExtras($company);
        $base = $this->evaluate($company, $branches, $seats);

        $active = $this->activePaidSubscription($company);
        $snapshotCap = ($active !== null && is_array($active->contract_snapshot['included_capacity'] ?? null))
            ? $active->contract_snapshot['included_capacity']
            : null;

        if ($snapshotCap !== null) {
            $storageUnlimited = (bool) ($snapshotCap['storage_unlimited'] ?? false);
            $baseStorage = $storageUnlimited ? 0 : (int) ($snapshotCap['included_storage_bytes'] ?? 0);
        } else {
            $catalogue = $this->resolveCatalogueForSubscription($active);
            $plans = $this->resolvePlansForSubscription($active);
            $resolved = $this->capacityResolver->resolve($catalogue, $plans, $this->clock->now());

            $storageUnlimited = (bool) $resolved['storage_unlimited'];
            $baseStorage = $storageUnlimited
                ? 0
                : $resolved['included_storage_bytes'];
        }

        $storageLimit = $storageUnlimited ? PHP_INT_MAX : ($baseStorage + $storageBytes);

        return array_merge($base, [
            'purchased_storage_bytes' => $storageBytes,
            'storage_limit_bytes' => $storageLimit,
        ]);
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    public function activePurchasedExtras(Company $company): array
    {
        $active = $this->activePaidSubscription($company);

        if ($active === null) {
            return [0, 0, 0];
        }

        $extraBranches = 0;
        $extraSeats = 0;
        $extraStorage = 0;

        foreach ($active->items as $item) {
            $code = $item->code !== '' ? $item->code : ($item->addon !== null ? $item->addon->code : '');
            $qty = max(1, (int) ($item->quantity ?? 1));
            if ($code === 'extra_branch') {
                $extraBranches += $qty;
            } elseif ($code === 'extra_user') {
                $extraSeats += $qty;
            } elseif ($code === 'extra_storage') {
                $bytesPerUnit = $item->storage_bytes_per_unit_snapshot !== null
                    ? (int) $item->storage_bytes_per_unit_snapshot
                    : ($item->addon !== null
                        ? (int) $item->addon->storage_bytes_per_unit
                        : (5 * SubscriptionCatalogueAdminService::BYTES_PER_GB));
                $extraStorage += $qty * max(0, $bytesPerUnit);
            }
        }

        $breakdown = is_array($active->pricing_breakdown) ? $active->pricing_breakdown : [];
        $extraBranches = max($extraBranches, (int) ($breakdown['purchased_branches'] ?? $breakdown['extra_branches'] ?? 0));
        $extraSeats = max($extraSeats, (int) ($breakdown['purchased_seats'] ?? $breakdown['extra_seats'] ?? 0));

        return [$extraBranches, $extraSeats, $extraStorage];
    }

    /**
     * @return array{0: int, 1: int}
     */
    public function purchasedCapacityFromSubscription(?CompanySubscription $active): array
    {
        if ($active === null) {
            return [0, 0];
        }

        $raw = $active->getAttribute('pricing_breakdown');
        $breakdown = is_array($raw) ? $raw : [];

        $branches = (int) ($breakdown['purchased_branches'] ?? $breakdown['extra_branches'] ?? 0);
        $seats = (int) ($breakdown['purchased_seats'] ?? $breakdown['extra_seats'] ?? 0);

        return [max(0, $branches), max(0, $seats)];
    }

    /**
     * Batch-evaluate active capacity for multiple companies using purchased extras from
     * each company's active paid subscription breakdown.
     *
     * @param  Collection<int, Company>  $companies
     * @return array<string, array{
     *     included_branches: int,
     *     seats_per_included_branch: int,
     *     included_seats: int,
     *     purchased_branches: int,
     *     purchased_seats: int,
     *     branch_limit: int,
     *     seat_limit: int,
     *     vehicle_limit: int|null,
     *     branches_unlimited: bool,
     *     seats_unlimited: bool,
     *     storage_unlimited: bool,
     *     vehicles_unlimited: bool,
     *     owner_is_billable_seat: bool,
     *     used_branches: int,
     *     used_billable_seats: int,
     *     used_vehicles: int,
     *     used_own_vehicles: int,
     *     available_branch_slots: int,
     *     available_seat_slots: int,
     *     available_user_capacity: int,
     *     available_vehicle_slots: int|null,
     *     pending_note: string
     * }>
     */
    public function evaluateBatch(Collection $companies): array
    {
        if ($companies->isEmpty()) {
            return [];
        }

        $now = CarbonImmutable::instance($this->clock->now());
        $companyIds = $companies->pluck('id')->all();

        $activeByCompany = CompanySubscription::query()
            ->whereIn('company_id', $companyIds)
            ->where('status', 'active')
            ->whereNotNull('activated_at')
            ->whereNull('deleted_at')
            ->with(['items.addon'])
            ->orderByDesc('activated_at')
            ->get()
            ->groupBy('company_id')
            ->map(fn (Collection $group): ?CompanySubscription => $group->first());

        $branchCounts = Branch::query()
            ->whereIn('company_id', $companyIds)
            ->whereNull('deactivated_at')
            ->whereNull('deleted_at')
            ->selectRaw('company_id, COUNT(*) as cnt')
            ->groupBy('company_id')
            ->pluck('cnt', 'company_id');

        $seatMembershipsByCompany = CompanyMembership::query()
            ->whereIn('company_id', $companyIds)
            ->whereNull('deactivated_at')
            ->whereNull('deleted_at')
            ->whereHas('user', fn ($q) => $q->whereNull('deactivated_at')->whereNull('deleted_at'))
            ->whereHas('branchAssignments', fn ($q) => $q->whereNull('deactivated_at')->whereNull('deleted_at'))
            ->get(['company_id', 'user_id'])
            ->groupBy('company_id');

        $vehicleRowsByCompany = Vehicle::query()
            ->whereIn('company_id', $companyIds)
            ->whereNull('deleted_at')
            ->selectRaw('company_id, COUNT(*) as total_count, COALESCE(SUM(CASE WHEN ownership = ? THEN 1 ELSE 0 END), 0) as own_count', ['own'])
            ->groupBy('company_id')
            ->get()
            ->keyBy('company_id');

        $neededCatalogueIds = [];
        $neededPlanIds = [];
        $needsLiveCatalogue = false;
        $needsDefaultOwnerBillable = false;

        foreach ($companies as $company) {
            /** @var CompanySubscription|null $active */
            $active = $activeByCompany->get($company->id);
            $snapshot = $active !== null && is_array($active->contract_snapshot) ? $active->contract_snapshot : null;
            $snapshotCap = is_array($snapshot['included_capacity'] ?? null) ? $snapshot['included_capacity'] : null;
            $snapshotTerms = is_array($snapshot['lifecycle_terms'] ?? null) ? $snapshot['lifecycle_terms'] : null;

            if (! isset($snapshotTerms['owner_is_billable_seat'])) {
                $needsDefaultOwnerBillable = true;
            }

            if ($snapshotCap === null) {
                if ($active !== null && $active->catalogue_version_id !== '') {
                    $neededCatalogueIds[$active->catalogue_version_id] = true;
                } else {
                    $needsLiveCatalogue = true;
                }

                if ($active !== null) {
                    foreach ($active->items as $item) {
                        if ($item->item_type === 'plan' && filled($item->plan_id)) {
                            $neededPlanIds[(string) $item->plan_id] = true;
                        }
                    }
                }
            }
        }

        $cataloguesById = $neededCatalogueIds !== []
            ? SubscriptionCatalogueVersion::query()->whereIn('id', array_keys($neededCatalogueIds))->get()->keyBy('id')
            : collect();
        $liveCatalogue = $needsLiveCatalogue ? $this->catalogueResolver->resolveLive($now) : null;
        $plansById = $neededPlanIds !== []
            ? SubscriptionPlan::query()->whereIn('id', array_keys($neededPlanIds))->get()->keyBy('id')
            : collect();
        $defaultOwnerBillable = $needsDefaultOwnerBillable ? $this->policies->ownerIsBillableSeat() : false;

        $results = [];
        foreach ($companies as $company) {
            /** @var CompanySubscription|null $active */
            $active = $activeByCompany->get($company->id);
            [$extraBranches, $extraSeats] = $this->purchasedCapacityFromSubscription($active);
            $snapshot = $active !== null && is_array($active->contract_snapshot) ? $active->contract_snapshot : null;
            $snapshotCap = is_array($snapshot['included_capacity'] ?? null) ? $snapshot['included_capacity'] : null;
            $snapshotTerms = is_array($snapshot['lifecycle_terms'] ?? null) ? $snapshot['lifecycle_terms'] : null;

            if ($snapshotCap !== null) {
                $resolved = $this->resolvedFromSnapshot($snapshotCap);
            } else {
                $catalogue = ($active !== null && $active->catalogue_version_id !== '')
                    ? ($cataloguesById->get($active->catalogue_version_id) ?? $liveCatalogue)
                    : $liveCatalogue;
                $plans = $active === null
                    ? collect()
                    : $active->items
                        ->where('item_type', 'plan')
                        ->map(fn ($item): ?SubscriptionPlan => filled($item->plan_id) ? $plansById->get((string) $item->plan_id) : null)
                        ->filter()
                        ->values();

                $resolved = $this->capacityResolver->resolve($catalogue, $plans, $now);
            }

            $ownerBillable = isset($snapshotTerms['owner_is_billable_seat'])
                ? (bool) $snapshotTerms['owner_is_billable_seat']
                : $defaultOwnerBillable;

            $usedBranches = (int) ($branchCounts->get($company->id) ?? 0);
            /** @var Collection<int, CompanyMembership> $seatRows */
            $seatRows = $seatMembershipsByCompany->get($company->id, collect());
            $billableSeats = $ownerBillable
                ? $seatRows->count()
                : $seatRows->filter(
                    fn (CompanyMembership $membership): bool => (int) $membership->user_id !== (int) $company->owner_user_id,
                )->count();

            $vehicleRow = $vehicleRowsByCompany->get($company->id);
            $usedVehicles = (int) ($vehicleRow?->getAttribute('total_count') ?? 0);
            $usedOwnVehicles = (int) ($vehicleRow?->getAttribute('own_count') ?? 0);

            $results[$company->id] = $this->buildEvaluationPayload(
                active: $active,
                resolved: $resolved,
                ownerBillable: $ownerBillable,
                extraPurchasedBranches: $extraBranches,
                extraPurchasedSeats: $extraSeats,
                usedBranches: $usedBranches,
                billableSeats: $billableSeats,
                usedVehicles: $usedVehicles,
                usedOwnVehicles: $usedOwnVehicles,
            );
        }

        return $results;
    }

    /**
     * @return array{
     *     included_branches: int,
     *     seats_per_included_branch: int,
     *     included_seats: int,
     *     purchased_branches: int,
     *     purchased_seats: int,
     *     branch_limit: int,
     *     seat_limit: int,
     *     vehicle_limit: int|null,
     *     branches_unlimited: bool,
     *     seats_unlimited: bool,
     *     storage_unlimited: bool,
     *     vehicles_unlimited: bool,
     *     owner_is_billable_seat: bool,
     *     used_branches: int,
     *     used_billable_seats: int,
     *     used_vehicles: int,
     *     used_own_vehicles: int,
     *     available_branch_slots: int,
     *     available_seat_slots: int,
     *     available_user_capacity: int,
     *     available_vehicle_slots: int|null,
     *     pending_note: string
     * }
     */
    public function evaluate(Company $company, int $extraPurchasedBranches = 0, int $extraPurchasedSeats = 0): array
    {
        $active = $this->activePaidSubscription($company);
        $snapshot = $active !== null && is_array($active->contract_snapshot) ? $active->contract_snapshot : null;
        $snapshotCap = is_array($snapshot['included_capacity'] ?? null) ? $snapshot['included_capacity'] : null;
        $snapshotTerms = is_array($snapshot['lifecycle_terms'] ?? null) ? $snapshot['lifecycle_terms'] : null;

        if ($snapshotCap !== null) {
            $resolved = $this->resolvedFromSnapshot($snapshotCap);
        } else {
            $catalogue = $this->resolveCatalogueForSubscription($active);
            $plans = $this->resolvePlansForSubscription($active);
            $resolved = $this->capacityResolver->resolve(
                $catalogue,
                $plans,
                CarbonImmutable::instance($this->clock->now()),
            );
        }

        $ownerBillable = isset($snapshotTerms['owner_is_billable_seat'])
            ? (bool) $snapshotTerms['owner_is_billable_seat']
            : $this->policies->ownerIsBillableSeat();

        $usedBranches = Branch::query()
            ->where('company_id', $company->id)
            ->whereNull('deactivated_at')
            ->whereNull('deleted_at')
            ->count();

        $billableSeatQuery = CompanyMembership::query()
            ->where('company_id', $company->id)
            ->whereNull('deactivated_at')
            ->whereNull('deleted_at')
            ->whereHas('user', fn ($q) => $q->whereNull('deactivated_at')->whereNull('deleted_at'))
            ->whereHas('branchAssignments', fn ($q) => $q->whereNull('deactivated_at')->whereNull('deleted_at'));

        if (! $ownerBillable) {
            $billableSeatQuery->where('user_id', '!=', (int) $company->owner_user_id);
        }

        $billableSeats = $billableSeatQuery->count();

        $vehicleCounts = Vehicle::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->selectRaw('COUNT(*) as total_count, COALESCE(SUM(CASE WHEN ownership = ? THEN 1 ELSE 0 END), 0) as own_count', ['own'])
            ->first();
        $usedVehicles = (int) ($vehicleCounts?->getAttribute('total_count') ?? 0);
        $usedOwnVehicles = (int) ($vehicleCounts?->getAttribute('own_count') ?? 0);

        return $this->buildEvaluationPayload(
            active: $active,
            resolved: $resolved,
            ownerBillable: $ownerBillable,
            extraPurchasedBranches: $extraPurchasedBranches,
            extraPurchasedSeats: $extraPurchasedSeats,
            usedBranches: $usedBranches,
            billableSeats: $billableSeats,
            usedVehicles: $usedVehicles,
            usedOwnVehicles: $usedOwnVehicles,
        );
    }

    /**
     * @param  array<string, mixed>  $snapshotCap
     * @return array{
     *     included_branches: int,
     *     branches_unlimited: bool,
     *     included_seats: int,
     *     seats_unlimited: bool,
     *     seats_per_included_branch: int,
     *     included_storage_bytes: int,
     *     storage_unlimited: bool,
     *     ownfleet_vehicles: int|null,
     *     vehicles_unlimited: bool
     * }
     */
    private function resolvedFromSnapshot(array $snapshotCap): array
    {
        return [
            'included_branches' => (int) ($snapshotCap['included_branches'] ?? 0),
            'branches_unlimited' => (bool) ($snapshotCap['branches_unlimited'] ?? false),
            'included_seats' => (int) ($snapshotCap['included_seats'] ?? 0),
            'seats_unlimited' => (bool) ($snapshotCap['seats_unlimited'] ?? false),
            'seats_per_included_branch' => (int) ($snapshotCap['seats_per_included_branch'] ?? 3),
            'included_storage_bytes' => (int) ($snapshotCap['included_storage_bytes'] ?? 0),
            'storage_unlimited' => (bool) ($snapshotCap['storage_unlimited'] ?? false),
            'ownfleet_vehicles' => isset($snapshotCap['ownfleet_vehicles']) ? (int) $snapshotCap['ownfleet_vehicles'] : null,
            'vehicles_unlimited' => (bool) ($snapshotCap['vehicles_unlimited'] ?? false),
        ];
    }

    /**
     * @param  array{
     *     included_branches: int,
     *     branches_unlimited: bool,
     *     included_seats: int,
     *     seats_unlimited: bool,
     *     seats_per_included_branch: int,
     *     included_storage_bytes: int,
     *     storage_unlimited: bool,
     *     ownfleet_vehicles: int|null,
     *     vehicles_unlimited: bool
     * }  $resolved
     * @return array{
     *     included_branches: int,
     *     seats_per_included_branch: int,
     *     included_seats: int,
     *     purchased_branches: int,
     *     purchased_seats: int,
     *     branch_limit: int,
     *     seat_limit: int,
     *     vehicle_limit: int|null,
     *     branches_unlimited: bool,
     *     seats_unlimited: bool,
     *     storage_unlimited: bool,
     *     vehicles_unlimited: bool,
     *     owner_is_billable_seat: bool,
     *     used_branches: int,
     *     used_billable_seats: int,
     *     used_vehicles: int,
     *     used_own_vehicles: int,
     *     available_branch_slots: int,
     *     available_seat_slots: int,
     *     available_user_capacity: int,
     *     available_vehicle_slots: int|null,
     *     pending_note: string
     * }
     */
    private function buildEvaluationPayload(
        ?CompanySubscription $active,
        array $resolved,
        bool $ownerBillable,
        int $extraPurchasedBranches,
        int $extraPurchasedSeats,
        int $usedBranches,
        int $billableSeats,
        int $usedVehicles,
        int $usedOwnVehicles,
    ): array {
        $includedBranches = $resolved['included_branches'];
        $includedSeats = $resolved['included_seats'];
        $seatsPerBranch = $resolved['seats_per_included_branch'];
        $purchasedBranches = max(0, $extraPurchasedBranches);
        $purchasedSeats = max(0, $extraPurchasedSeats);

        $branchLimit = $resolved['branches_unlimited'] ? PHP_INT_MAX : ($includedBranches + $purchasedBranches);
        $seatLimit = $resolved['seats_unlimited'] ? PHP_INT_MAX : ($includedSeats + $purchasedSeats);
        $availableBranchSlots = $resolved['branches_unlimited'] ? PHP_INT_MAX : max(0, $branchLimit - $usedBranches);
        $availableSeats = $resolved['seats_unlimited'] ? PHP_INT_MAX : max(0, $seatLimit - $billableSeats);

        $vehicleLimit = $this->resolveVehicleLimit($active, $resolved);
        $vehiclesUnlimited = $resolved['vehicles_unlimited'];
        $availableVehicles = ($vehiclesUnlimited || $vehicleLimit === null)
            ? null
            : max(0, $vehicleLimit - $usedOwnVehicles);

        return [
            'included_branches' => $includedBranches,
            'seats_per_included_branch' => $seatsPerBranch,
            'included_seats' => $includedSeats,
            'purchased_branches' => $purchasedBranches,
            'purchased_seats' => $purchasedSeats,
            'branch_limit' => $branchLimit,
            'seat_limit' => $seatLimit,
            'vehicle_limit' => $vehicleLimit,
            'branches_unlimited' => $resolved['branches_unlimited'],
            'seats_unlimited' => $resolved['seats_unlimited'],
            'storage_unlimited' => $resolved['storage_unlimited'],
            'vehicles_unlimited' => $vehiclesUnlimited,
            'owner_is_billable_seat' => $ownerBillable,
            'used_branches' => $usedBranches,
            'used_billable_seats' => $billableSeats,
            'used_vehicles' => $usedVehicles,
            'used_own_vehicles' => $usedOwnVehicles,
            'available_branch_slots' => $availableBranchSlots,
            'available_seat_slots' => $availableSeats,
            'available_user_capacity' => $availableSeats,
            'available_vehicle_slots' => $availableVehicles,
            'pending_note' => 'Unpaid capacity upgrades must not be treated as active entitlements. Active limits derive from Admin commercial rules and paid subscription snapshots.',
        ];
    }

    private function activePaidSubscription(Company $company): ?CompanySubscription
    {
        return CompanySubscription::query()
            ->where('company_id', $company->id)
            ->where('status', 'active')
            ->whereNotNull('activated_at')
            ->whereNull('deleted_at')
            ->with(['items.addon'])
            ->orderByDesc('activated_at')
            ->first();
    }

    private function resolveCatalogueForSubscription(?CompanySubscription $subscription): ?SubscriptionCatalogueVersion
    {
        return $this->catalogueResolver->resolveForCompanyContract(
            $subscription,
            CarbonImmutable::instance($this->clock->now()),
        );
    }

    /**
     * @return Collection<int, SubscriptionPlan>
     */
    private function resolvePlansForSubscription(?CompanySubscription $subscription): Collection
    {
        if ($subscription === null) {
            return collect();
        }

        $planIds = $subscription->items
            ->where('item_type', 'plan')
            ->pluck('plan_id')
            ->filter()
            ->values()
            ->all();

        if ($planIds === []) {
            return collect();
        }

        return SubscriptionPlan::query()->whereIn('id', $planIds)->get();
    }

    public function ownerIsBillableSeatForCompany(Company $company): bool
    {
        $active = $this->activePaidSubscription($company);
        if ($active !== null && is_array($active->contract_snapshot['lifecycle_terms'] ?? null)
            && array_key_exists('owner_is_billable_seat', $active->contract_snapshot['lifecycle_terms'])) {
            return (bool) $active->contract_snapshot['lifecycle_terms']['owner_is_billable_seat'];
        }

        return $this->policies->ownerIsBillableSeat();
    }

    /**
     * @param  array{ownfleet_vehicles: int|null, vehicles_unlimited: bool}  $resolved
     */
    private function resolveVehicleLimit(?CompanySubscription $active, array $resolved): ?int
    {
        if ($active === null || $resolved['vehicles_unlimited']) {
            return null;
        }

        $snapshotCap = is_array($active->contract_snapshot['included_capacity'] ?? null)
            ? $active->contract_snapshot['included_capacity']
            : null;
        if ($snapshotCap !== null) {
            if ((bool) ($snapshotCap['vehicles_unlimited'] ?? false)) {
                return null;
            }
            if (isset($snapshotCap['ownfleet_vehicles']) && (int) $snapshotCap['ownfleet_vehicles'] > 0) {
                return (int) $snapshotCap['ownfleet_vehicles'];
            }
        }

        $planSnapshotUnits = 0;
        foreach ($active->items as $item) {
            if ($item->item_type === 'plan' && $item->module === 'ownfleet' && (int) $item->capacity_units_snapshot > 0) {
                $planSnapshotUnits += (int) $item->capacity_units_snapshot;
            }
        }

        if ($planSnapshotUnits > 0) {
            return $planSnapshotUnits;
        }

        return $resolved['ownfleet_vehicles'];
    }
}
