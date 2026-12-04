<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branch\OwnFleetAssets;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Master\Vehicle\VehicleOptionQuery;
use App\Domains\OwnFleetAssets\Vehicles\VehicleAssetWorkspaceService;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Vehicle;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Company-wide Vehicle Asset Lifecycle History Explorer (§14, §125).
 */
final class FleetAssetHistoryController extends Controller
{
    use AuthorizesBranchPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly CompanyCapabilityResolver $capabilities,
        private readonly VehicleAssetWorkspaceService $workspace,
    ) {}

    public function index(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);

        $hasAnyCap = $this->capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_VEHICLE_DOCUMENTS)
            || $this->capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_TYRES)
            || $this->capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_BATTERIES)
            || $this->capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_MAINTENANCE);

        if (! $hasAnyCap) {
            abort(403, 'OwnFleet asset management subscription is required.');
        }

        $hasAnyPerm = collect([
            PermissionCodes::FLEET_DOCUMENT_VIEW,
            PermissionCodes::FLEET_TYRE_VIEW,
            PermissionCodes::FLEET_BATTERY_VIEW,
            PermissionCodes::FLEET_MAINTENANCE_VIEW,
        ])->contains(fn (string $code): bool => $this->capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_LR)
            && app(PermissionAuthorizer::class)->allowsCustomer($actor, $code, $company, $branch));

        if (! $hasAnyPerm) {
            abort(403);
        }

        $vehicleOptions = app(VehicleOptionQuery::class)->forBranch(
            company: $company,
            branch: $branch,
            limit: 150,
            ownerships: [VehicleOwnership::Own],
            activeOnly: false,
        );

        $selectedId = $request->string('vehicle_id')->toString();
        $selectedVehicle = null;
        if ($selectedId !== '') {
            $selectedVehicle = Vehicle::query()
                ->where('company_id', $company->id)
                ->whereNull('deleted_at')
                ->find($selectedId);
        } elseif ($vehicleOptions !== []) {
            $selectedVehicle = Vehicle::query()
                ->where('company_id', $company->id)
                ->whereNull('deleted_at')
                ->find($vehicleOptions[0]['id']);
        }

        $workspaceData = $selectedVehicle !== null
            ? $this->workspace->buildForVehicle($actor, $company, $branch, $selectedVehicle)
            : null;

        return Inertia::render('branch/fleet/asset-history/index', [
            'company' => $this->companyPayload($company),
            'branch' => $this->branchPayload($branch),
            'vehicles' => $vehicleOptions,
            'selected_vehicle' => $selectedVehicle !== null ? [
                'id' => $selectedVehicle->id,
                'registration_number' => $selectedVehicle->registration_number,
                'make' => $selectedVehicle->make,
                'model' => $selectedVehicle->model,
                'is_active' => $selectedVehicle->is_active,
                'show_url' => route('branch.vehicles.show', [$selectedVehicle], absolute: false),
            ] : null,
            'workspace' => $workspaceData,
            'index_url' => route('branch.fleet.asset-history.index', absolute: false),
        ]);
    }
}
