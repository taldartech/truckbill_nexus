<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branch\OwnFleetAssets;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyOptionQuery;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Master\Vehicle\VehicleOptionQuery;
use App\Domains\OwnFleetAssets\Batteries\BatteryService;
use App\Domains\OwnFleetAssets\Catalogues\FleetAssetCatalogueService;
use App\Domains\OwnFleetAssets\Enums\BatteryDisposalType;
use App\Domains\OwnFleetAssets\Enums\BatteryStatus;
use App\Domains\OwnFleetAssets\Support\FleetAssetAccess;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\Battery;
use App\Models\BatteryWarrantyClaim;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FleetAssetCatalogue;
use App\Models\FleetStore;
use App\Models\SparePart;
use App\Models\Vehicle;
use App\Support\Presentation\FreightAmountPresentation;
use App\Support\Time\CompanyBusinessClock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Battery Master & Complete Physical Battery Lifecycle Controller (§35–§43).
 */
final class BatteryController extends Controller
{
    use AuthorizesBranchPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly FleetAssetAccess $fleetAccess,
        private readonly BatteryService $batteries,
        private readonly FleetAssetCatalogueService $catalogues,
        private readonly PermissionAuthorizer $authorizer,
        private readonly CompanyCapabilityResolver $capabilities,
        private readonly FreightAmountPresentation $freightPresentation,
    ) {}

    public function index(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_BATTERY_VIEW,
            'battery_management',
            requireMutation: false,
        );

        $filters = [
            'search' => $request->string('search')->toString() ?: null,
            'status' => $request->string('status')->toString() ?: null,
            'brand' => $request->string('brand')->toString() ?: null,
            'store_id' => $request->string('store_id')->toString() ?: null,
            'vehicle_id' => $request->string('vehicle_id')->toString() ?: null,
        ];

        $page = $this->batteries->paginate($actor, $company, $branch, $filters);
        $today = CompanyBusinessClock::today($company);
        $maySeeAmounts = $this->authorizer->allowsCustomer($actor, PermissionCodes::PLATFORM_VIEW_FREIGHT, $company, $branch)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_EXPENSE_VIEW, $company, $branch);

        $canManage = $this->fleetAccess->hasPermission($actor, $company, $branch, PermissionCodes::FLEET_BATTERY_MANAGE)
            && $this->capabilities->allowsMutate($company, CompanyCapabilities::OWNFLEET_BATTERIES);

        $stores = FleetStore::query()
            ->where('company_id', $company->id)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get()
            ->map(static fn (FleetStore $s): array => ['id' => $s->id, 'store_code' => $s->store_code, 'name' => $s->name])
            ->values()
            ->all();

        $batteryParts = SparePart::query()
            ->where('company_id', $company->id)
            ->where('part_classification', 'battery')
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get()
            ->map(static fn (SparePart $p): array => ['id' => $p->id, 'part_code' => $p->part_code, 'part_name' => $p->name])
            ->values()
            ->all();

        $vehicles = app(VehicleOptionQuery::class)->forBranch(
            company: $company,
            branch: $branch,
            limit: 150,
            ownerships: [VehicleOwnership::Own],
            activeOnly: true,
        );

        $vehicleSlotMap = [];
        $ownVehicles = Vehicle::query()
            ->where('company_id', $company->id)
            ->where('ownership', VehicleOwnership::Own->value)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->get(['id', 'registration_number', 'battery_slot_count', 'current_odometer_km']);

        foreach ($ownVehicles as $v) {
            $vehicleSlotMap[$v->id] = [
                'current_odometer_km' => $v->current_odometer_km !== null ? (string) $v->current_odometer_km : null,
                'slot_count' => max(1, (int) $v->battery_slot_count),
                'positions' => $this->batteries->positionsForVehicle($v),
            ];
        }

        $vendors = app(PartyOptionQuery::class)->forRoles($company, $branch, PartyRoleType::GeneralVendor, 150);
        $catalogues = $this->catalogues->groupedForDomain($company, 'battery', false);

        $rows = [];
        foreach ($page->items() as $battery) {
            $analytics = $this->batteries->lifecycleAnalytics($battery, $today);
            $openClaim = $battery->warrantyClaims->firstWhere('status', 'submitted');
            $latestInspection = $battery->inspections->first();

            $rows[] = [
                'id' => $battery->id,
                'internal_number' => $battery->internal_number,
                'serial_number' => $battery->serial_number,
                'barcode_qr_code' => $battery->barcode_qr_code,
                'brand' => $battery->brand,
                'model' => $battery->model,
                'battery_type' => $battery->battery_type,
                'voltage' => $battery->voltage,
                'capacity_ah' => $battery->capacity_ah,
                'purchase_date' => $battery->purchase_date?->toDateString(),
                'warranty_start_date' => $battery->warranty_start_date?->toDateString(),
                'warranty_expiry_date' => $battery->warranty_expiry_date?->toDateString(),
                'expected_life_months' => $battery->expected_life_months,
                'current_condition' => $battery->current_condition,
                'status' => $battery->status->value,
                'status_label' => $battery->status->label(),
                'store_id' => $battery->store_id,
                'store_name' => $battery->store?->name,
                'current_vehicle_id' => $battery->current_vehicle_id,
                'current_vehicle_number' => $battery->currentVehicle?->registration_number,
                'current_position_key' => $battery->current_position_key,
                'supplier_name' => $battery->supplier?->name,
                'open_warranty_claim_id' => $openClaim?->id,
                'latest_inspection' => $latestInspection !== null ? [
                    'inspection_date' => $latestInspection->inspection_date->toDateString(),
                    'voltage_reading' => $latestInspection->voltage_reading !== null ? (string) $latestInspection->voltage_reading : null,
                    'condition' => $latestInspection->battery_condition,
                    'charging_condition' => $latestInspection->charging_condition,
                    'next_inspection_date' => $latestInspection->next_inspection_date?->toDateString(),
                ] : null,
                'analytics' => [
                    'age_days' => $analytics['age_days'],
                    'installed_days' => $analytics['installed_days'],
                    'total_km' => $analytics['total_km'],
                    'warranty_status' => $analytics['warranty_status'],
                    'warranty_status_label' => $analytics['warranty_status_label'],
                    'warranty_days_remaining' => $analytics['warranty_days_remaining'],
                    'purchase_cost' => $this->freightPresentation->presentAmount($analytics['purchase_cost'], $maySeeAmounts),
                    'repair_cost' => $this->freightPresentation->presentAmount($analytics['repair_cost'], $maySeeAmounts),
                    'disposal_recovery' => $this->freightPresentation->presentAmount($analytics['disposal_recovery'], $maySeeAmounts),
                    'total_lifecycle_cost' => $this->freightPresentation->presentAmount($analytics['total_lifecycle_cost'], $maySeeAmounts),
                ],
            ];
        }

        return Inertia::render('branch/fleet/batteries/index', [
            'company' => $this->companyPayload($company),
            'branch' => $this->branchPayload($branch),
            'today' => $today,
            'may_see_amounts' => $maySeeAmounts,
            'can_manage' => $canManage,
            'filters' => $filters,
            'batteries' => [
                'data' => $rows,
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'total' => $page->total(),
                    'per_page' => $page->perPage(),
                ],
            ],
            'options' => [
                'statuses' => collect(BatteryStatus::cases())->map(static fn (BatteryStatus $s): array => ['value' => $s->value, 'label' => $s->label()])->values()->all(),
                'disposal_types' => collect(BatteryDisposalType::cases())->map(static fn (BatteryDisposalType $d): array => ['value' => $d->value, 'label' => $d->label()])->values()->all(),
                'stores' => $stores,
                'battery_parts' => $batteryParts,
                'vehicles' => $vehicles,
                'vehicle_slots' => $vehicleSlotMap,
                'vendors' => $vendors,
                'catalogues' => $catalogues,
            ],
            'links' => [
                'index' => route('branch.fleet.batteries.index', absolute: false),
                'store' => route('branch.fleet.batteries.store', absolute: false),
                'install' => route('branch.fleet.batteries.install', absolute: false),
                'replace' => route('branch.fleet.batteries.replace', absolute: false),
                'catalogue_store' => route('branch.fleet.batteries.catalogues.store', absolute: false),
            ],
        ]);
    }

    public function store(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $data = $request->validate([
            'internal_number' => ['nullable', 'string', 'max:40'],
            'serial_number' => ['required', 'string', 'max:80'],
            'barcode_qr_code' => ['nullable', 'string', 'max:80'],
            'spare_part_id' => ['nullable', 'uuid'],
            'store_id' => ['nullable', 'uuid'],
            'record_store_receipt' => ['sometimes', 'boolean'],
            'brand' => ['required', 'string', 'max:100'],
            'model' => ['nullable', 'string', 'max:100'],
            'battery_type' => ['nullable', 'string', 'max:60'],
            'voltage' => ['required', 'string', 'max:40'],
            'capacity_ah' => ['required', 'string', 'max:40'],
            'manufacturing_date' => ['nullable', 'date'],
            'purchase_date' => ['nullable', 'date'],
            'supplier_party_id' => ['nullable', 'uuid'],
            'purchase_cost' => ['nullable', 'numeric', 'min:0'],
            'warranty_start_date' => ['nullable', 'date'],
            'warranty_expiry_date' => ['nullable', 'date'],
            'expected_life_months' => ['nullable', 'integer', 'min:0', 'max:240'],
            'initial_condition' => ['nullable', 'string', 'max:40'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        $battery = $this->batteries->registerBattery($actor, $company, $branch, $data);

        return back()->with('success', "Battery {$battery->internal_number} ({$battery->serial_number}) registered.");
    }

    public function install(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $data = $request->validate([
            'battery_id' => ['required', 'uuid'],
            'vehicle_id' => ['required', 'uuid'],
            'position_key' => ['required', 'string', 'max:40'],
            'installed_at' => ['nullable', 'date'],
            'odometer_km' => ['required', 'numeric', 'min:0'],
            'condition' => ['nullable', 'string', 'max:40'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        $battery = Battery::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey($data['battery_id'])->firstOrFail();
        $vehicle = Vehicle::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey($data['vehicle_id'])->firstOrFail();

        $this->batteries->install($actor, $company, $branch, $battery, $vehicle, $data['position_key'], $data);

        return back()->with('success', "Battery {$battery->internal_number} installed on {$vehicle->registration_number} [{$data['position_key']}].");
    }

    public function remove(Request $request, Battery $battery, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if ($battery->company_id !== $company->id) {
            abort(404);
        }

        $data = $request->validate([
            'removed_at' => ['nullable', 'date'],
            'odometer_km' => ['required', 'numeric', 'min:0'],
            'removal_reason' => ['required', 'string', 'max:120'],
            'condition' => ['nullable', 'string', 'max:40'],
            'next_destination' => ['required', Rule::in(['in_stock', 'repair', 'warranty', 'scrap', 'disposal'])],
            'return_store_id' => ['nullable', 'uuid'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        $this->batteries->remove($actor, $company, $branch, $battery, $data);

        return back()->with('success', "Battery {$battery->internal_number} removed cleanly.");
    }

    public function replace(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $data = $request->validate([
            'vehicle_id' => ['required', 'uuid'],
            'old_battery_id' => ['required', 'uuid'],
            'new_battery_id' => ['required', 'uuid', 'different:old_battery_id'],
            'replaced_at' => ['nullable', 'date'],
            'odometer_km' => ['required', 'numeric', 'min:0'],
            'removal_reason' => ['required', 'string', 'max:120'],
            'old_condition' => ['nullable', 'string', 'max:40'],
            'next_destination' => ['required', Rule::in(['in_stock', 'repair', 'warranty', 'scrap', 'disposal'])],
            'return_store_id' => ['nullable', 'uuid'],
            'is_exchange' => ['sometimes', 'boolean'],
            'exchange_credit_amount' => ['nullable', 'numeric', 'min:0'],
            'is_warranty_replacement' => ['sometimes', 'boolean'],
            'new_condition' => ['nullable', 'string', 'max:40'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        $vehicle = Vehicle::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey($data['vehicle_id'])->firstOrFail();
        $oldBattery = Battery::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey($data['old_battery_id'])->firstOrFail();
        $newBattery = Battery::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey($data['new_battery_id'])->firstOrFail();

        $this->batteries->replace(
            $actor,
            $company,
            $branch,
            $vehicle,
            $oldBattery,
            $newBattery,
            [
                'removed_at' => $data['replaced_at'] ?? null,
                'odometer_km' => $data['odometer_km'],
                'removal_reason' => $data['removal_reason'],
                'condition' => $data['old_condition'] ?? null,
                'next_destination' => $data['next_destination'],
                'return_store_id' => $data['return_store_id'] ?? null,
                'is_exchange' => (bool) ($data['is_exchange'] ?? false),
                'exchange_credit_amount' => $data['exchange_credit_amount'] ?? null,
                'is_warranty_replacement' => (bool) ($data['is_warranty_replacement'] ?? false),
                'remarks' => $data['remarks'] ?? null,
            ],
            [
                'installed_at' => $data['replaced_at'] ?? null,
                'odometer_km' => $data['odometer_km'],
                'condition' => $data['new_condition'] ?? null,
                'remarks' => $data['remarks'] ?? null,
            ],
        );

        return back()->with('success', "Replaced {$oldBattery->internal_number} with {$newBattery->internal_number} on {$vehicle->registration_number}.");
    }

    public function inspect(Request $request, Battery $battery, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if ($battery->company_id !== $company->id) {
            abort(404);
        }

        $data = $request->validate([
            'inspection_date' => ['nullable', 'date'],
            'odometer_km' => ['nullable', 'numeric', 'min:0'],
            'voltage_reading' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'condition' => ['required', 'string', 'max:40'],
            'charging_condition' => ['nullable', 'string', 'max:80'],
            'observed_issues' => ['nullable', 'string', 'max:500'],
            'recommended_action' => ['nullable', 'string', 'max:250'],
            'next_inspection_date' => ['nullable', 'date'],
        ]);

        $this->batteries->recordInspection($actor, $company, $branch, $battery, $data);

        return back()->with('success', "Battery inspection recorded for {$battery->internal_number}.");
    }

    public function transfer(Request $request, Battery $battery, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if ($battery->company_id !== $company->id) {
            abort(404);
        }

        $data = $request->validate([
            'target_vehicle_id' => ['required', 'uuid'],
            'target_position_key' => ['required', 'string', 'max:40'],
            'transfer_date' => ['nullable', 'date'],
            'source_odometer_km' => ['required', 'numeric', 'min:0'],
            'target_odometer_km' => ['required', 'numeric', 'min:0'],
            'condition' => ['nullable', 'string', 'max:40'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        $targetVehicle = Vehicle::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey($data['target_vehicle_id'])->firstOrFail();
        $this->batteries->transferBetweenVehicles($actor, $company, $branch, $battery, $targetVehicle, $data);

        return back()->with('success', "Transferred battery {$battery->internal_number} to {$targetVehicle->registration_number}.");
    }

    public function repair(Request $request, Battery $battery, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if ($battery->company_id !== $company->id) {
            abort(404);
        }

        $data = $request->validate([
            'repair_type' => ['required', Rule::in(['charging', 'repair', 'terminal_service', 'electrolyte_topup'])],
            'repair_date' => ['nullable', 'date'],
            'vendor_party_id' => ['nullable', 'uuid'],
            'cost' => ['required', 'numeric', 'min:0'],
            'return_store_id' => ['nullable', 'uuid'],
            'mark_returned_to_stock' => ['sometimes', 'boolean'],
            'description' => ['required', 'string', 'max:300'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        $this->batteries->recordRepair($actor, $company, $branch, $battery, $data);

        return back()->with('success', "Charging/repair logged for battery {$battery->internal_number}.");
    }

    public function submitWarranty(Request $request, Battery $battery, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if ($battery->company_id !== $company->id) {
            abort(404);
        }

        $data = $request->validate([
            'vendor_party_id' => ['nullable', 'uuid'],
            'claim_date' => ['nullable', 'date'],
            'claim_reason' => ['required', 'string', 'max:500'],
            'claimed_amount' => ['nullable', 'numeric', 'min:0'],
        ]);

        $claim = $this->batteries->submitWarrantyClaim($actor, $company, $branch, $battery, $data);

        return back()->with('success', "Warranty claim {$claim->claim_number} submitted.");
    }

    public function resolveWarranty(Request $request, BatteryWarrantyClaim $claim, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if ($claim->company_id !== $company->id) {
            abort(404);
        }

        $data = $request->validate([
            'status' => ['required', Rule::in(['approved_credit', 'replacement_issued', 'rejected'])],
            'resolved_date' => ['nullable', 'date'],
            'approved_credit_amount' => ['nullable', 'numeric', 'min:0'],
            'return_store_id' => ['nullable', 'uuid'],
            'replacement_serial_number' => ['nullable', 'string', 'max:80'],
            'resolution_notes' => ['nullable', 'string', 'max:500'],
        ]);

        $this->batteries->resolveWarrantyClaim($actor, $company, $branch, $claim, $data);

        return back()->with('success', "Warranty claim {$claim->claim_number} updated.");
    }

    public function dispose(Request $request, Battery $battery, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if ($battery->company_id !== $company->id) {
            abort(404);
        }

        $data = $request->validate([
            'disposal_date' => ['nullable', 'date'],
            'disposal_type' => ['required', Rule::enum(BatteryDisposalType::class)],
            'disposal_reason' => ['required', 'string', 'max:200'],
            'disposal_recovery' => ['nullable', 'numeric', 'min:0'],
            'disposal_buyer_party_id' => ['nullable', 'uuid'],
            'condition' => ['nullable', 'string', 'max:40'],
            'remarks' => ['nullable', 'string', 'max:500'],
            'supporting_file' => ['nullable', 'file', 'max:10240'],
        ]);

        $this->batteries->dispose($actor, $company, $branch, $battery, $data, $request->file('supporting_file'));

        return back()->with('success', "Battery {$battery->internal_number} disposed.");
    }

    public function updateVehicleSlots(Request $request, Vehicle $vehicle, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if ($vehicle->company_id !== $company->id) {
            abort(404);
        }

        $data = $request->validate([
            'slot_count' => ['required', 'integer', 'min:1', 'max:6'],
        ]);

        $this->batteries->updateVehicleSlotCount($actor, $company, $branch, $vehicle, (int) $data['slot_count']);

        return back()->with('success', "Battery slot configuration updated to {$data['slot_count']} slot(s).");
    }

    public function storeCatalogue(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->fleetAccess->assertCapabilityAndPermission($actor, $company, $branch, PermissionCodes::FLEET_BATTERY_MANAGE, 'battery_management', true);

        $data = $request->validate([
            'catalogue_type' => ['required', Rule::in(['brand', 'model', 'battery_type', 'voltage', 'capacity_ah', 'condition', 'removal_reason'])],
            'name' => ['required', 'string', 'max:120'],
            'code' => ['nullable', 'string', 'max:40'],
        ]);

        $item = $this->catalogues->create($actor, $company, 'battery', $data['catalogue_type'], $data['name'], $data['code'] ?? null);

        return back()->with('success', "Added battery master value [{$item->name}].");
    }

    public function toggleCatalogue(Request $request, FleetAssetCatalogue $catalogue, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->fleetAccess->assertCapabilityAndPermission($actor, $company, $branch, PermissionCodes::FLEET_BATTERY_MANAGE, 'battery_management', true);

        $data = $request->validate([
            'is_active' => ['required', 'boolean'],
            'remark' => ['required', 'string', 'max:250'],
        ]);

        $this->catalogues->toggleActive($company, $catalogue, (bool) $data['is_active'], $data['remark']);

        return back()->with('success', 'Battery catalogue updated.');
    }
}
