<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branch\OwnFleetAssets;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyOptionQuery;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Master\Vehicle\VehicleOptionQuery;
use App\Domains\OwnFleetAssets\Catalogues\FleetAssetCatalogueService;
use App\Domains\OwnFleetAssets\Enums\TyreDisposalType;
use App\Domains\OwnFleetAssets\Enums\TyreStatus;
use App\Domains\OwnFleetAssets\Support\FleetAssetAccess;
use App\Domains\OwnFleetAssets\Tyres\TyreService;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FleetAssetCatalogue;
use App\Models\FleetStore;
use App\Models\SparePart;
use App\Models\Tyre;
use App\Models\TyreRetread;
use App\Models\TyreWarrantyClaim;
use App\Models\Vehicle;
use App\Support\Presentation\FreightAmountPresentation;
use App\Support\Time\CompanyBusinessClock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Tyre Master & Complete Physical Tyre Lifecycle Controller (§21–§34).
 */
final class TyreController extends Controller
{
    use AuthorizesBranchPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly FleetAssetAccess $fleetAccess,
        private readonly TyreService $tyres,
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
            PermissionCodes::FLEET_TYRE_VIEW,
            'tyre_management',
            requireMutation: false,
        );

        $filters = [
            'search' => $request->string('search')->toString() ?: null,
            'status' => $request->string('status')->toString() ?: null,
            'brand' => $request->string('brand')->toString() ?: null,
            'store_id' => $request->string('store_id')->toString() ?: null,
            'vehicle_id' => $request->string('vehicle_id')->toString() ?: null,
        ];

        $page = $this->tyres->paginate($actor, $company, $branch, $filters);
        $today = CompanyBusinessClock::today($company);
        $maySeeAmounts = $this->authorizer->allowsCustomer($actor, PermissionCodes::PLATFORM_VIEW_FREIGHT, $company, $branch)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_EXPENSE_VIEW, $company, $branch);

        $canManage = $this->fleetAccess->hasPermission($actor, $company, $branch, PermissionCodes::FLEET_TYRE_MANAGE)
            && $this->capabilities->allowsMutate($company, CompanyCapabilities::OWNFLEET_TYRES);

        $stores = FleetStore::query()
            ->where('company_id', $company->id)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get()
            ->map(static fn (FleetStore $s): array => ['id' => $s->id, 'store_code' => $s->store_code, 'name' => $s->name])
            ->values()
            ->all();

        $tyreParts = SparePart::query()
            ->where('company_id', $company->id)
            ->where('part_classification', 'tyre')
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
            ->get(['id', 'registration_number', 'tyre_layout_id', 'current_odometer_km']);

        foreach ($ownVehicles as $v) {
            $vehicleSlotMap[$v->id] = [
                'current_odometer_km' => $v->current_odometer_km !== null ? (string) $v->current_odometer_km : null,
                'positions' => $this->tyres->positionsForVehicle($v),
            ];
        }

        $vendors = app(PartyOptionQuery::class)->forRoles($company, $branch, PartyRoleType::GeneralVendor, 150);
        $catalogues = $this->catalogues->groupedForDomain($company, 'tyre', false);

        return Inertia::render('branch/fleet/tyres/index', [
            'company' => $this->companyPayload($company),
            'branch' => $this->branchPayload($branch),
            'today' => $today,
            'may_see_amounts' => $maySeeAmounts,
            'can_manage' => $canManage,
            'filters' => $filters,
            'tyres' => [
                'data' => collect($page->items())->map(function (Tyre $tyre) use ($today, $maySeeAmounts): array {
                    $analytics = $this->tyres->lifecycleAnalytics($tyre, $today);
                    $openRetread = $tyre->retreads->firstWhere('status', 'dispatched');
                    $openClaim = $tyre->warrantyClaims->firstWhere('status', 'submitted');

                    return [
                        'id' => $tyre->id,
                        'internal_number' => $tyre->internal_number,
                        'serial_number' => $tyre->serial_number,
                        'barcode_qr_code' => $tyre->barcode_qr_code,
                        'brand' => $tyre->brand,
                        'model' => $tyre->model,
                        'size' => $tyre->size,
                        'tyre_type' => $tyre->tyre_type,
                        'purchase_date' => $tyre->purchase_date?->toDateString(),
                        'warranty_expiry_date' => $tyre->warranty_expiry_date?->toDateString(),
                        'expected_life_km' => $tyre->expected_life_km !== null ? (string) $tyre->expected_life_km : null,
                        'current_tread_depth_mm' => $tyre->current_tread_depth_mm !== null ? (string) $tyre->current_tread_depth_mm : null,
                        'current_condition' => $tyre->current_condition,
                        'status' => $tyre->status->value,
                        'status_label' => $tyre->status->label(),
                        'store_id' => $tyre->store_id,
                        'store_name' => $tyre->store?->name,
                        'current_vehicle_id' => $tyre->current_vehicle_id,
                        'current_vehicle_number' => $tyre->currentVehicle?->registration_number,
                        'current_position_key' => $tyre->current_position_key,
                        'supplier_name' => $tyre->supplier?->name,
                        'retread_count' => $tyre->retread_count,
                        'open_retread_id' => $openRetread?->id,
                        'open_warranty_claim_id' => $openClaim?->id,
                        'analytics' => [
                            'total_km' => $analytics['total_km'],
                            'age_days' => $analytics['age_days'],
                            'purchase_cost' => $this->freightPresentation->presentAmount($analytics['purchase_cost'], $maySeeAmounts),
                            'retread_cost' => $this->freightPresentation->presentAmount($analytics['retread_cost'], $maySeeAmounts),
                            'repair_cost' => $this->freightPresentation->presentAmount($analytics['repair_cost'], $maySeeAmounts),
                            'disposal_recovery' => $this->freightPresentation->presentAmount($analytics['disposal_recovery'], $maySeeAmounts),
                            'total_lifecycle_cost' => $this->freightPresentation->presentAmount($analytics['total_lifecycle_cost'], $maySeeAmounts),
                            'cost_per_km' => $analytics['cost_per_km'] !== null
                                ? $this->freightPresentation->presentAmount($analytics['cost_per_km'], $maySeeAmounts)
                                : null,
                        ],
                    ];
                })->values()->all(),
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'total' => $page->total(),
                    'per_page' => $page->perPage(),
                ],
            ],
            'options' => [
                'statuses' => collect(TyreStatus::cases())->map(static fn (TyreStatus $s): array => ['value' => $s->value, 'label' => $s->label()])->values()->all(),
                'disposal_types' => collect(TyreDisposalType::cases())->map(static fn (TyreDisposalType $d): array => ['value' => $d->value, 'label' => $d->label()])->values()->all(),
                'stores' => $stores,
                'tyre_parts' => $tyreParts,
                'vehicles' => $vehicles,
                'vehicle_slots' => $vehicleSlotMap,
                'vendors' => $vendors,
                'catalogues' => $catalogues,
            ],
            'links' => [
                'index' => route('branch.fleet.tyres.index', absolute: false),
                'store' => route('branch.fleet.tyres.store', absolute: false),
                'install' => route('branch.fleet.tyres.install', absolute: false),
                'replace' => route('branch.fleet.tyres.replace', absolute: false),
                'rotate' => route('branch.fleet.tyres.rotate', absolute: false),
                'catalogue_store' => route('branch.fleet.tyres.catalogues.store', absolute: false),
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
            'size' => ['required', 'string', 'max:80'],
            'tyre_type' => ['nullable', 'string', 'max:60'],
            'manufacturing_date' => ['nullable', 'date'],
            'purchase_date' => ['nullable', 'date'],
            'supplier_party_id' => ['nullable', 'uuid'],
            'purchase_cost' => ['nullable', 'numeric', 'min:0'],
            'warranty_expiry_date' => ['nullable', 'date'],
            'warranty_km' => ['nullable', 'numeric', 'min:0'],
            'expected_life_km' => ['nullable', 'numeric', 'min:0'],
            'initial_tread_depth_mm' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'initial_condition' => ['nullable', 'string', 'max:40'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        $tyre = $this->tyres->registerTyre($actor, $company, $branch, $data);

        return back()->with('success', "Tyre {$tyre->internal_number} ({$tyre->serial_number}) registered.");
    }

    public function install(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $data = $request->validate([
            'tyre_id' => ['required', 'uuid'],
            'vehicle_id' => ['required', 'uuid'],
            'position_key' => ['required', 'string', 'max:40'],
            'installed_at' => ['nullable', 'date'],
            'odometer_km' => ['required', 'numeric', 'min:0'],
            'condition' => ['nullable', 'string', 'max:40'],
            'tread_depth_mm' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        $tyre = Tyre::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey($data['tyre_id'])->firstOrFail();
        $vehicle = Vehicle::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey($data['vehicle_id'])->firstOrFail();

        $this->tyres->install($actor, $company, $branch, $tyre, $vehicle, $data['position_key'], $data);

        return back()->with('success', "Tyre {$tyre->internal_number} installed on {$vehicle->registration_number} [{$data['position_key']}].");
    }

    public function remove(Request $request, Tyre $tyre, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if ($tyre->company_id !== $company->id) {
            abort(404);
        }

        $data = $request->validate([
            'removed_at' => ['nullable', 'date'],
            'odometer_km' => ['required', 'numeric', 'min:0'],
            'removal_reason' => ['required', 'string', 'max:120'],
            'condition' => ['nullable', 'string', 'max:40'],
            'tread_depth_mm' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'next_destination' => ['required', Rule::in(['in_stock', 'repair', 'retread', 'warranty', 'scrap', 'disposal'])],
            'return_store_id' => ['nullable', 'uuid'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        $this->tyres->remove($actor, $company, $branch, $tyre, $data);

        return back()->with('success', "Tyre {$tyre->internal_number} removed cleanly.");
    }

    public function replace(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $data = $request->validate([
            'vehicle_id' => ['required', 'uuid'],
            'old_tyre_id' => ['required', 'uuid'],
            'new_tyre_id' => ['required', 'uuid', 'different:old_tyre_id'],
            'replaced_at' => ['nullable', 'date'],
            'odometer_km' => ['required', 'numeric', 'min:0'],
            'removal_reason' => ['required', 'string', 'max:120'],
            'old_condition' => ['nullable', 'string', 'max:40'],
            'old_tread_depth_mm' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'next_destination' => ['required', Rule::in(['in_stock', 'repair', 'retread', 'warranty', 'scrap', 'disposal'])],
            'return_store_id' => ['nullable', 'uuid'],
            'new_condition' => ['nullable', 'string', 'max:40'],
            'new_tread_depth_mm' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        $vehicle = Vehicle::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey($data['vehicle_id'])->firstOrFail();
        $oldTyre = Tyre::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey($data['old_tyre_id'])->firstOrFail();
        $newTyre = Tyre::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey($data['new_tyre_id'])->firstOrFail();

        $this->tyres->replace(
            $actor,
            $company,
            $branch,
            $vehicle,
            $oldTyre,
            $newTyre,
            [
                'removed_at' => $data['replaced_at'] ?? null,
                'odometer_km' => $data['odometer_km'],
                'removal_reason' => $data['removal_reason'],
                'condition' => $data['old_condition'] ?? null,
                'tread_depth_mm' => $data['old_tread_depth_mm'] ?? null,
                'next_destination' => $data['next_destination'],
                'return_store_id' => $data['return_store_id'] ?? null,
                'remarks' => $data['remarks'] ?? null,
            ],
            [
                'installed_at' => $data['replaced_at'] ?? null,
                'odometer_km' => $data['odometer_km'],
                'condition' => $data['new_condition'] ?? null,
                'tread_depth_mm' => $data['new_tread_depth_mm'] ?? null,
                'remarks' => $data['remarks'] ?? null,
            ],
        );

        return back()->with('success', "Replaced {$oldTyre->internal_number} with {$newTyre->internal_number} on {$vehicle->registration_number}.");
    }

    public function rotate(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $data = $request->validate([
            'vehicle_id' => ['required', 'uuid'],
            'from_position_key' => ['required', 'string', 'max:40'],
            'to_position_key' => ['required', 'string', 'max:40', 'different:from_position_key'],
            'rotation_date' => ['nullable', 'date'],
            'odometer_km' => ['required', 'numeric', 'min:0'],
            'condition' => ['nullable', 'string', 'max:40'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        $vehicle = Vehicle::query()->where('company_id', $company->id)->whereNull('deleted_at')->whereKey($data['vehicle_id'])->firstOrFail();
        $this->tyres->rotate($actor, $company, $branch, $vehicle, $data);

        return back()->with('success', "Rotated tyres {$data['from_position_key']} <-> {$data['to_position_key']} on {$vehicle->registration_number}.");
    }

    public function transfer(Request $request, Tyre $tyre, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if ($tyre->company_id !== $company->id) {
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
        $this->tyres->transferBetweenVehicles($actor, $company, $branch, $tyre, $targetVehicle, $data);

        return back()->with('success', "Transferred tyre {$tyre->internal_number} to {$targetVehicle->registration_number}.");
    }

    public function sendRetread(Request $request, Tyre $tyre, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if ($tyre->company_id !== $company->id) {
            abort(404);
        }

        $data = $request->validate([
            'vendor_party_id' => ['required', 'uuid'],
            'retread_type' => ['required', 'string', 'max:80'],
            'dispatch_date' => ['nullable', 'date'],
            'expected_return_date' => ['nullable', 'date'],
            'dispatch_condition' => ['nullable', 'string', 'max:40'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        $this->tyres->sendForRetread($actor, $company, $branch, $tyre, $data);

        return back()->with('success', "Tyre {$tyre->internal_number} dispatched for retreading.");
    }

    public function receiveRetread(Request $request, TyreRetread $retread, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if ($retread->company_id !== $company->id) {
            abort(404);
        }

        $data = $request->validate([
            'received_date' => ['nullable', 'date'],
            'return_store_id' => ['required', 'uuid'],
            'retread_cost' => ['required', 'numeric', 'min:0'],
            'received_condition' => ['nullable', 'string', 'max:40'],
            'tread_depth_mm' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'warranty_months' => ['nullable', 'integer', 'min:0', 'max:120'],
            'warranty_km' => ['nullable', 'numeric', 'min:0'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        $this->tyres->receiveFromRetread($actor, $company, $branch, $retread, $data);

        return back()->with('success', 'Retreaded tyre received back into stock.');
    }

    public function repair(Request $request, Tyre $tyre, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if ($tyre->company_id !== $company->id) {
            abort(404);
        }

        $data = $request->validate([
            'repair_type' => ['required', Rule::in(['puncture', 'repair', 'valve_stem', 'tube'])],
            'repair_date' => ['nullable', 'date'],
            'vendor_party_id' => ['nullable', 'uuid'],
            'cost' => ['required', 'numeric', 'min:0'],
            'return_store_id' => ['nullable', 'uuid'],
            'mark_returned_to_stock' => ['sometimes', 'boolean'],
            'description' => ['required', 'string', 'max:300'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        $this->tyres->recordRepair($actor, $company, $branch, $tyre, $data);

        return back()->with('success', "Repair logged for tyre {$tyre->internal_number}.");
    }

    public function submitWarranty(Request $request, Tyre $tyre, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if ($tyre->company_id !== $company->id) {
            abort(404);
        }

        $data = $request->validate([
            'vendor_party_id' => ['nullable', 'uuid'],
            'claim_date' => ['nullable', 'date'],
            'claim_reason' => ['required', 'string', 'max:500'],
            'claimed_amount' => ['nullable', 'numeric', 'min:0'],
        ]);

        $claim = $this->tyres->submitWarrantyClaim($actor, $company, $branch, $tyre, $data);

        return back()->with('success', "Warranty claim {$claim->claim_number} submitted.");
    }

    public function resolveWarranty(Request $request, TyreWarrantyClaim $claim, Company $company, Branch $branch): RedirectResponse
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
            'resolution_notes' => ['nullable', 'string', 'max:500'],
        ]);

        $this->tyres->resolveWarrantyClaim($actor, $company, $branch, $claim, $data);

        return back()->with('success', "Warranty claim {$claim->claim_number} updated.");
    }

    public function dispose(Request $request, Tyre $tyre, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if ($tyre->company_id !== $company->id) {
            abort(404);
        }

        $data = $request->validate([
            'disposal_date' => ['nullable', 'date'],
            'disposal_type' => ['required', Rule::enum(TyreDisposalType::class)],
            'disposal_reason' => ['required', 'string', 'max:200'],
            'disposal_recovery' => ['nullable', 'numeric', 'min:0'],
            'disposal_buyer_party_id' => ['nullable', 'uuid'],
            'condition' => ['nullable', 'string', 'max:40'],
            'remarks' => ['nullable', 'string', 'max:500'],
            'supporting_file' => ['nullable', 'file', 'max:10240'],
        ]);

        $this->tyres->dispose($actor, $company, $branch, $tyre, $data, $request->file('supporting_file'));

        return back()->with('success', "Tyre {$tyre->internal_number} disposed.");
    }

    public function storeCatalogue(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->fleetAccess->assertCapabilityAndPermission($actor, $company, $branch, PermissionCodes::FLEET_TYRE_MANAGE, 'tyre_management', true);

        $data = $request->validate([
            'catalogue_type' => ['required', Rule::in(['brand', 'model', 'size', 'tyre_type', 'condition', 'retread_type', 'removal_reason', 'disposal_reason'])],
            'name' => ['required', 'string', 'max:120'],
            'code' => ['nullable', 'string', 'max:40'],
        ]);

        $item = $this->catalogues->create($actor, $company, 'tyre', $data['catalogue_type'], $data['name'], $data['code'] ?? null);

        return back()->with('success', "Added tyre master value [{$item->name}].");
    }

    public function toggleCatalogue(Request $request, FleetAssetCatalogue $catalogue, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->fleetAccess->assertCapabilityAndPermission($actor, $company, $branch, PermissionCodes::FLEET_TYRE_MANAGE, 'tyre_management', true);

        $data = $request->validate([
            'is_active' => ['required', 'boolean'],
            'remark' => ['required', 'string', 'max:250'],
        ]);

        $this->catalogues->toggleActive($company, $catalogue, (bool) $data['is_active'], $data['remark']);

        return back()->with('success', 'Tyre catalogue updated.');
    }
}
