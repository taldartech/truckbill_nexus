<?php

namespace App\Domains\Subscription\Capacity;

use App\Domains\Subscription\Catalogue\EffectiveCatalogueResolver;
use App\Domains\Subscription\Catalogue\SubscriptionCatalogueAdminService;
use App\Domains\Subscription\Lifecycle\LifecyclePolicyService;
use App\Domains\Subscription\Support\SubscriptionClock;
use App\Models\Branch;
use App\Models\BranchAssignment;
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
        $catalogue = $this->resolveCatalogueForSubscription($active);
        $plans = $this->resolvePlansForSubscription($active);
        $resolved = $this->capacityResolver->resolve($catalogue, $plans, $this->clock->now());

        $baseStorage = $resolved['storage_unlimited']
            ? 0
            : $resolved['included_storage_bytes'];
        $storageLimit = $resolved['storage_unlimited'] ? PHP_INT_MAX : ($baseStorage + $storageBytes);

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
                $bytesPerUnit = $item->addon !== null
                    ? (int) $item->addon->storage_bytes_per_unit
                    : (5 * SubscriptionCatalogueAdminService::BYTES_PER_GB);
                $extraStorage += $qty * max(0, $bytesPerUnit);
            }
        }

        $breakdown = is_array($active->pricing_breakdown) ? $active->pricing_breakdown : [];
        $extraBranches = max($extraBranches, (int) ($breakdown['purchased_branches'] ?? $breakdown['extra_branches'] ?? 0));
        $extraSeats = max($extraSeats, (int) ($breakdown['purchased_seats'] ?? $breakdown['extra_seats'] ?? 0));

        return [$extraBranches, $extraSeats, $extraStorage];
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
        $catalogue = $this->resolveCatalogueForSubscription($active);
        $plans = $this->resolvePlansForSubscription($active);
        $resolved = $this->capacityResolver->resolve(
            $catalogue,
            $plans,
            CarbonImmutable::instance($this->clock->now()),
        );

        $includedBranches = $resolved['included_branches'];
        $includedSeats = $resolved['included_seats'];
        $seatsPerBranch = $resolved['seats_per_included_branch'];
        $ownerBillable = $this->policies->ownerIsBillableSeat();
        $purchasedBranches = max(0, $extraPurchasedBranches);
        $purchasedSeats = max(0, $extraPurchasedSeats);

        $usedBranches = Branch::query()
            ->where('company_id', $company->id)
            ->whereNull('deactivated_at')
            ->whereNull('deleted_at')
            ->count();

        $memberships = CompanyMembership::query()
            ->where('company_id', $company->id)
            ->whereNull('deactivated_at')
            ->whereNull('deleted_at')
            ->whereHas('user', fn ($q) => $q->whereNull('deactivated_at')->whereNull('deleted_at'))
            ->get();

        $billableSeats = 0;
        foreach ($memberships as $membership) {
            if (! $ownerBillable && (int) $membership->user_id === (int) $company->owner_user_id) {
                continue;
            }
            $hasBranchSeat = BranchAssignment::query()
                ->where('company_membership_id', $membership->id)
                ->whereNull('deactivated_at')
                ->whereNull('deleted_at')
                ->exists();
            if ($hasBranchSeat) {
                $billableSeats++;
            }
        }

        $usedVehicles = Vehicle::query()->where('company_id', $company->id)->whereNull('deleted_at')->count();
        $usedOwnVehicles = Vehicle::query()
            ->where('company_id', $company->id)
            ->where('ownership', 'own')
            ->whereNull('deleted_at')
            ->count();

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

    /**
     * @param  array{ownfleet_vehicles: int|null, vehicles_unlimited: bool}  $resolved
     */
    private function resolveVehicleLimit(?CompanySubscription $active, array $resolved): ?int
    {
        if ($active === null || $resolved['vehicles_unlimited']) {
            return null;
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
