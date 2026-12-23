<?php

namespace App\Domains\OwnFleet\Trip;

use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Trip;
use App\Models\TripExpense;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Presentation\FreightAmountPresentation;
use Illuminate\Support\Facades\DB;

/**
 * Branch Dashboard OwnFleet operational snapshot — discoverability, not advanced reporting.
 */
final class OwnFleetOperationalOverview
{
    public function __construct(
        private readonly ?CompanyCapabilityResolver $capabilities = null,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly FreightAmountPresentation $freightPresentation = new FreightAmountPresentation,
    ) {}

    /**
     * @return array<string, mixed>|null
     */
    public function forBranch(Company $company, Branch $branch, User $actor): ?array
    {
        $capabilities = $this->capabilities ?? app(CompanyCapabilityResolver::class);
        if (! $capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_LR)) {
            return null;
        }

        $canView = $this->authorizer->allowsCustomer($actor, PermissionCodes::TRIP_VIEW, $company, $branch);
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        $ownVehicles = Vehicle::query()
            ->where('company_id', $company->id)
            ->where('ownership', VehicleOwnership::Own->value)
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->where(function ($query) use ($branch): void {
                $query->whereNull('branch_id')->orWhere('branch_id', $branch->id);
            })
            ->count();

        // Live "on trip" = currently InProgress across ALL branches of the company
        // (so shared branch_id IS NULL vehicles running in Branch B are NOT shown available in Branch A).
        $vehiclesOnTrip = (int) Trip::query()
            ->join('vehicles', 'vehicles.id', '=', 'trips.vehicle_id')
            ->where('trips.company_id', $company->id)
            ->whereNull('trips.deleted_at')
            ->where('trips.status', TripStatus::InProgress->value)
            ->where('vehicles.company_id', $company->id)
            ->where('vehicles.ownership', VehicleOwnership::Own->value)
            ->whereNull('vehicles.deleted_at')
            ->where('vehicles.is_active', true)
            ->where(function ($query) use ($branch): void {
                $query->whereNull('vehicles.branch_id')->orWhere('vehicles.branch_id', $branch->id);
            })
            ->distinct('trips.vehicle_id')
            ->count('trips.vehicle_id');

        $availableVehicles = max(0, $ownVehicles - $vehiclesOnTrip);

        $tripCounts = Trip::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->select([
                DB::raw("COALESCE(SUM(CASE WHEN status = '".TripStatus::Pending->value."' THEN 1 ELSE 0 END), 0) as pending_count"),
                DB::raw("COALESCE(SUM(CASE WHEN status = '".TripStatus::InProgress->value."' THEN 1 ELSE 0 END), 0) as in_progress_count"),
                DB::raw("COALESCE(SUM(CASE WHEN status = '".TripStatus::Completed->value."' THEN 1 ELSE 0 END), 0) as completed_count"),
            ])
            ->first();

        $tripsPending = (int) ($tripCounts->pending_count ?? 0);
        $tripsInProgress = (int) ($tripCounts->in_progress_count ?? 0);
        $tripsCompleted = (int) ($tripCounts->completed_count ?? 0);

        $expensesRecorded = TripExpense::query()
            ->join('trips', 'trips.id', '=', 'trip_expenses.trip_id')
            ->where('trip_expenses.company_id', $company->id)
            ->whereNull('trip_expenses.deleted_at')
            ->where('trips.company_id', $company->id)
            ->where('trips.branch_id', $branch->id)
            ->whereNull('trips.deleted_at')
            ->count();

        return [
            'entitled' => true,
            'can_view_trips' => $canView,
            'can_view_freight' => $maySeeFreight,
            'metrics' => [
                'own_vehicles' => $ownVehicles,
                'available_vehicles' => $availableVehicles,
                'vehicles_on_trip' => $vehiclesOnTrip,
                'trips_pending' => $tripsPending,
                'trips_in_progress' => $tripsInProgress,
                'trips_completed' => $tripsCompleted,
                'expenses_recorded' => $expensesRecorded,
            ],
            'links' => [
                'bilty_register' => route('branch.lorry-receipts.index', [
                    'ownership' => 'own',
                ], absolute: false),
                'create_bilty' => route('branch.lorry-receipts.create', absolute: false),
                'own_vehicles' => route('branch.vehicles.index', [
                    'ownership' => 'own',
                ], absolute: false),
                'pending_bilties' => route('branch.lorry-receipts.index', [
                    'ownership' => 'own',
                    'status' => 'pending',
                ], absolute: false),
                'in_progress_bilties' => route('branch.lorry-receipts.index', [
                    'ownership' => 'own',
                    'status' => 'in_progress',
                ], absolute: false),
                'expenses' => route('branch.lorry-receipts.index', [
                    'ownership' => 'own',
                    'status' => 'in_progress',
                ], absolute: false),
            ],
        ];
    }
}
