<?php

namespace App\Http\Controllers\Branch;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyOptionQuery;
use App\Domains\Master\Vehicle\VehicleOptionQuery;
use App\Domains\Partload\Exceptions\PartloadAuthorizationException;
use App\Domains\Partload\Exceptions\PartloadConflictException;
use App\Domains\Partload\Exceptions\PartloadDomainException;
use App\Domains\Partload\Inward\PartloadInwardService;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\OwnerCatalogueItem;
use App\Models\PartloadInwardLine;
use App\Models\PartloadInwardRegister;
use App\Models\Station;
use App\Models\User;
use App\Support\Time\CompanyBusinessClock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PartloadInwardController extends Controller
{
    use AuthorizesBranchPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PartloadInwardService $inwards,
        private readonly PermissionAuthorizer $authorizer,
        private readonly VehicleOptionQuery $vehicleOptions = new VehicleOptionQuery,
        private readonly PartyOptionQuery $partyOptions = new PartyOptionQuery,
    ) {}

    public function index(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_INWARD_VIEW);

        $search = $request->string('search')->toString() ?: null;
        $fromDate = $request->string('from_date')->toString() ?: null;
        $toDate = $request->string('to_date')->toString() ?: null;
        $fromStationId = $request->string('from_station_id')->toString() ?: null;
        $vehicleId = $request->string('vehicle_id')->toString() ?: null;

        if (! $request->hasAny(['from_date', 'to_date', 'search', 'from_station_id', 'vehicle_id', 'all_dates'])) {
            $fromDate = now()->startOfMonth()->toDateString();
            $toDate = now()->endOfMonth()->toDateString();
        }

        $page = $this->inwards->search(
            company: $company,
            branch: $branch,
            search: $search,
            fromDate: $fromDate,
            toDate: $toDate,
            fromStationId: $fromStationId,
            vehicleId: $vehicleId,
        );

        $capabilities = app(CompanyCapabilityResolver::class);
        $canMutate = $this->canCreate($actor, $company, $branch);

        return Inertia::render('partload/inwards/index', [
            'filters' => [
                'search' => $search ?? '',
                'from_date' => $fromDate ?? '',
                'to_date' => $toDate ?? '',
                'from_station_id' => $fromStationId ?? '',
                'vehicle_id' => $vehicleId ?? '',
            ],
            'filterOptions' => [
                'stations' => Station::query()
                    ->whereNull('deleted_at')
                    ->where('is_active', true)
                    ->where('owner_user_id', $company->owner_user_id)
                    ->orderBy('name')
                    ->limit(200)
                    ->get(['id', 'name'])
                    ->map(fn (Station $s): array => ['id' => $s->id, 'name' => $s->name])
                    ->values()->all(),
                'vehicles' => $this->vehicleOptions->forBranch(
                    $company,
                    $branch,
                    ownerships: $capabilities->allowedVehicleOwnerships($company, forMutation: false),
                ),
            ],
            'inwards' => [
                'data' => collect($page->items())->map(function (PartloadInwardRegister $inward): array {
                    $vehicleRegistration = $inward->vehicle?->registration_number;
                    $challanVehicleRegistration = $inward->challan?->vehicle?->registration_number;
                    $driverName = $inward->driver?->name;
                    $challanDriverName = $inward->challan?->driver?->name;

                    return [
                        'id' => $inward->id,
                        'inward_number' => $inward->inward_number,
                        'inward_date' => $inward->inward_date?->toDateString(),
                        'challan_number' => $inward->challan?->challan_number,
                        'from_station_name' => $inward->fromStation?->name,
                        'to_station_name' => $inward->toStation?->name,
                        'challan_date' => $inward->challan_date?->toDateString()
                            ?? $inward->challan?->challan_date?->toDateString(),
                        'vehicle_registration' => $vehicleRegistration ?? $challanVehicleRegistration,
                        'driver_name' => $driverName ?? $inward->driver_name ?? $challanDriverName,
                        'total_packages' => (string) ($inward->total_packages ?? '0.000'),
                        'total_delivery_freight' => (string) ($inward->total_delivery_freight ?? '0.00'),
                        'total_crossing_freight' => (string) ($inward->total_crossing_freight ?? '0.00'),
                        'line_count' => $inward->lines->count(),
                        'urls' => [
                            'show' => route('branch.partload.inwards.show', $inward, absolute: false),
                            'edit' => $canMutate
                                ? route('branch.partload.inwards.edit', $inward, absolute: false)
                                : null,
                            'destroy' => $canMutate
                                ? route('branch.partload.inwards.destroy', $inward, absolute: false)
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
            'permissions' => [
                'can_create' => $canMutate,
                'can_delete' => $canMutate,
            ],
            'urls' => [
                'index' => route('branch.partload.inwards.index', absolute: false),
                'create' => route('branch.partload.inwards.create', absolute: false),
                'stations_options' => null,
                'vehicles_options' => route('branch.vehicles.options', absolute: false),
            ],
        ]);
    }

    public function create(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_INWARD_CREATE);

        return Inertia::render('partload/inwards/create', array_merge(
            $this->inwardFormProps($request, $company, $branch, $actor),
            [
                'nextInwardNumber' => $this->inwards->previewNextInwardNumber($company),
                'defaultDate' => CompanyBusinessClock::today($company),
                'defaultToStationId' => $this->inwards->defaultReceivingStationId($company, $branch),
            ],
        ));
    }

    public function store(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);

        $electronic = filled($request->input('partload_challan_id'));
        $manualBilty = ! $electronic && filled($request->input('lines.0.lorry_receipt_id'));

        try {
            if ($electronic) {
                $validated = $request->validate([
                    'partload_challan_id' => ['required', 'uuid'],
                    'inward_date' => ['nullable', 'date'],
                    'remark' => ['nullable', 'string', 'max:2000'],
                    'lines' => ['nullable', 'array'],
                    'lines.*.lorry_receipt_id' => ['required_with:lines', 'uuid'],
                    'lines.*.disposition' => ['required_with:lines.*.lorry_receipt_id', 'in:delivery,forward'],
                    'lines.*.packages' => ['required_with:lines.*.lorry_receipt_id', 'numeric', 'min:0'],
                    'lines.*.weight_kg' => ['required_with:lines.*.lorry_receipt_id', 'numeric', 'min:0'],
                    'lines.*.is_damaged' => ['nullable', 'boolean'],
                    'lines.*.remark' => ['nullable', 'string', 'max:1000'],
                ]);
                $inward = $this->inwards->createFromChallan($company, $branch, $actor, $validated);
            } elseif ($manualBilty) {
                $validated = $request->validate([
                    'challan_number' => ['required', 'string', 'max:64'],
                    'challan_date' => ['required', 'date'],
                    'from_station_id' => ['required', 'uuid'],
                    'to_station_id' => ['required', 'uuid', 'different:from_station_id'],
                    'vehicle_id' => ['nullable', 'uuid'],
                    'driver_party_id' => ['nullable', 'uuid'],
                    'driver_name' => ['required', 'string', 'max:120'],
                    'inward_date' => ['nullable', 'date'],
                    'remark' => ['nullable', 'string', 'max:2000'],
                    'lines' => ['required', 'array', 'min:1'],
                    'lines.*.lorry_receipt_id' => ['required', 'uuid'],
                    'lines.*.disposition' => ['nullable', 'in:delivery,forward'],
                    'lines.*.packages' => ['required', 'numeric', 'min:0.001'],
                    'lines.*.weight_kg' => ['required', 'numeric', 'min:0.001'],
                    'lines.*.is_damaged' => ['nullable', 'boolean'],
                    'lines.*.remark' => ['nullable', 'string', 'max:1000'],
                ]);
                $inward = $this->inwards->createManual($company, $branch, $actor, $validated);
            } else {
                $validated = $request->validate([
                    'challan_number' => ['required', 'string', 'max:64'],
                    'challan_date' => ['required', 'date'],
                    'from_station_id' => ['required', 'uuid'],
                    'to_station_id' => ['required', 'uuid', 'different:from_station_id'],
                    'vehicle_id' => ['required', 'uuid'],
                    'driver_party_id' => ['nullable', 'uuid'],
                    'driver_name' => ['required_without:driver_party_id', 'nullable', 'string', 'max:120'],
                    'inward_date' => ['nullable', 'date'],
                    'remark' => ['nullable', 'string', 'max:2000'],
                    'lines' => ['required', 'array', 'min:1'],
                    'lines.*.gr_number' => ['required', 'string', 'max:64'],
                    'lines.*.gr_date' => ['required', 'date'],
                    'lines.*.from_station_id' => ['required', 'uuid'],
                    'lines.*.to_station_id' => ['required', 'uuid'],
                    'lines.*.consignor_party_id' => ['required', 'uuid'],
                    'lines.*.consignee_party_id' => ['required', 'uuid'],
                    'lines.*.goods_type_id' => ['required', 'uuid'],
                    'lines.*.packages' => ['required', 'numeric', 'min:0.001'],
                    'lines.*.weight_kg' => ['required', 'numeric', 'min:0.001'],
                    'lines.*.basis_of_booking' => ['required', 'in:Paid,To Pay'],
                    'lines.*.freight' => ['required', 'numeric', 'min:0.01'],
                    'lines.*.home_delivery_charge' => ['nullable', 'numeric', 'min:0'],
                    'lines.*.private_marka' => ['nullable', 'string', 'max:120'],
                    'lines.*.agent_party_id' => ['required', 'uuid'],
                ]);
                $inward = $this->inwards->createExternal($company, $branch, $actor, $validated);
            }
        } catch (PartloadAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (PartloadConflictException $e) {
            throw ValidationException::withMessages([
                $electronic ? 'partload_challan_id' : 'challan_number' => $e->getMessage(),
            ]);
        }

        return redirect()
            ->route('branch.partload.inwards.show', $inward)
            ->with('success', 'Inward Register '.$inward->inward_number.' created.');
    }

    public function show(Request $request, PartloadInwardRegister $partloadInward, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if ((int) $actor->id !== (int) $company->owner_user_id
            && ! $this->authorizer->allowsCustomer($actor, PermissionCodes::PARTLOAD_INWARD_VIEW, $company, $branch)) {
            abort(403, 'Not authorized to view Partload Inward Registers.');
        }

        $inward = $this->inwards->findForBranch($company, $branch, $partloadInward->id);

        return Inertia::render('partload/inwards/show', [
            'inward' => $this->presentInward($inward, $this->canCreate($actor, $company, $branch)),
            'urls' => [
                'index' => route('branch.partload.inwards.index', absolute: false),
                'create' => route('branch.partload.inwards.create', absolute: false),
                'edit' => route('branch.partload.inwards.edit', $inward, absolute: false),
                'challan' => $inward->challan
                    ? route('branch.partload.challans.show', $inward->challan, absolute: false)
                    : null,
            ],
        ]);
    }

    public function edit(Request $request, PartloadInwardRegister $partloadInward, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_INWARD_CREATE);

        $inward = $this->inwards->findForBranch($company, $branch, $partloadInward->id);

        return Inertia::render('partload/inwards/edit', array_merge(
            $this->inwardFormProps($request, $company, $branch, $actor),
            [
                'inward' => $this->presentInwardRegisterDetail($inward),
                'defaultDate' => CompanyBusinessClock::today($company),
                'urls' => array_merge(
                    $this->inwardFormUrls($company, $branch, $actor),
                    [
                        'show' => route('branch.partload.inwards.show', $inward, absolute: false),
                        'update' => route('branch.partload.inwards.update', $inward, absolute: false),
                    ],
                ),
            ],
        ));
    }

    public function update(Request $request, PartloadInwardRegister $partloadInward, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);

        $inward = $this->inwards->findForBranch($company, $branch, $partloadInward->id);
        $isExternal = $inward->lines->contains(
            static fn (PartloadInwardLine $line): bool => ! filled($line->lorry_receipt_id),
        );

        $validated = $isExternal
            ? $request->validate([
                'edit_remark' => ['required', 'string', 'max:2000'],
                'inward_date' => ['required', 'date'],
                'challan_number' => ['required', 'string', 'max:64'],
                'challan_date' => ['required', 'date'],
                'from_station_id' => ['required', 'uuid'],
                'to_station_id' => ['required', 'uuid', 'different:from_station_id'],
                'vehicle_id' => ['required', 'uuid'],
                'driver_party_id' => ['nullable', 'uuid'],
                'driver_name' => ['required_without:driver_party_id', 'nullable', 'string', 'max:120'],
                'lines' => ['required', 'array', 'min:1'],
                'lines.*.id' => ['nullable', 'uuid'],
                'lines.*.gr_number' => ['required', 'string', 'max:64'],
                'lines.*.gr_date' => ['required', 'date'],
                'lines.*.from_station_id' => ['required', 'uuid'],
                'lines.*.to_station_id' => ['required', 'uuid'],
                'lines.*.consignor_party_id' => ['required', 'uuid'],
                'lines.*.consignee_party_id' => ['required', 'uuid'],
                'lines.*.goods_type_id' => ['required', 'uuid'],
                'lines.*.packages' => ['required', 'numeric', 'min:0.001'],
                'lines.*.weight_kg' => ['required', 'numeric', 'min:0.001'],
                'lines.*.basis_of_booking' => ['required', 'in:Paid,To Pay'],
                'lines.*.freight' => ['required', 'numeric', 'min:0.01'],
                'lines.*.home_delivery_charge' => ['nullable', 'numeric', 'min:0'],
                'lines.*.private_marka' => ['nullable', 'string', 'max:120'],
                'lines.*.agent_party_id' => ['required', 'uuid'],
            ])
            : $request->validate([
                'inward_date' => ['required', 'date'],
                'remark' => ['nullable', 'string', 'max:2000'],
                'challan_number' => ['nullable', 'string', 'max:64'],
                'challan_date' => ['nullable', 'date'],
                'driver_name' => ['nullable', 'string', 'max:120'],
                'lines' => ['required', 'array', 'min:1'],
                'lines.*.id' => ['required', 'uuid'],
                'lines.*.disposition' => ['required', 'in:delivery,forward'],
                'lines.*.packages' => ['required', 'numeric', 'min:0'],
                'lines.*.weight_kg' => ['required', 'numeric', 'min:0'],
                'lines.*.is_damaged' => ['nullable', 'boolean'],
                'lines.*.remark' => ['nullable', 'string', 'max:1000'],
            ]);

        try {
            $inward = $this->inwards->update($company, $branch, $actor, $partloadInward, $validated);
        } catch (PartloadAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (PartloadConflictException $e) {
            throw ValidationException::withMessages([
                'lines' => $e->getMessage(),
            ]);
        } catch (PartloadDomainException $e) {
            abort(404, $e->getMessage());
        }

        return redirect()
            ->route('branch.partload.inwards.show', $inward)
            ->with('success', 'Inward Register '.$inward->inward_number.' updated.');
    }

    public function destroy(
        Request $request,
        PartloadInwardRegister $partloadInward,
        Company $company,
        Branch $branch,
    ): RedirectResponse {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_INWARD_CREATE);

        $validated = $request->validate([
            'remark' => ['required', 'string', 'max:2000'],
        ]);

        try {
            $this->inwards->destroy($company, $branch, $actor, $partloadInward, $validated['remark']);
        } catch (PartloadAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (PartloadConflictException $e) {
            throw ValidationException::withMessages([
                'remark' => $e->getMessage(),
            ]);
        } catch (PartloadDomainException $e) {
            abort(404, $e->getMessage());
        }

        return redirect()
            ->route('branch.partload.inwards.index')
            ->with('success', 'Inward Register deleted.');
    }

    /**
     * @return array<string, mixed>
     */
    private function inwardFormProps(Request $request, Company $company, Branch $branch, User $actor): array
    {
        return [
            'stationOptions' => $this->stationOptions($company),
            'vehicleOptions' => $this->vehicleOptionsForForm($company, $branch),
            'driverOptions' => $this->partyOptions->forRoles($company, $branch, PartyRoleType::Driver, 300),
            'partyOptions' => collect($this->partyOptions->forRoles($company, $branch, PartyRoleType::Consignor, 300))
                ->merge($this->partyOptions->forRoles($company, $branch, PartyRoleType::Consignee, 300))
                ->unique('id')
                ->values()
                ->all(),
            'agentOptions' => $this->partyOptions->forRoles($company, $branch, PartyRoleType::Transporter, 300),
            'goodsTypes' => $this->goodsTypeOptions($company),
            'urls' => $this->inwardFormUrls($company, $branch, $actor),
        ];
    }

    /**
     * @return array<string, string|null>
     */
    private function inwardFormUrls(Company $company, Branch $branch, User $actor): array
    {
        $capabilities = app(CompanyCapabilityResolver::class);
        $canCreateMaster = $this->masterPermissions($actor, $company, $branch, $this->access, $this->authorizer)['can_create'];

        return [
            'index' => route('branch.partload.inwards.index', absolute: false),
            'store' => route('branch.partload.inwards.store', absolute: false),
            'vehicles_options' => route('branch.vehicles.options', absolute: false),
            'parties_options' => route('branch.parties.options', absolute: false),
            'goods_types_store' => $canCreateMaster && $capabilities->allowsMutate($company, CompanyCapabilities::MASTERS_GOODS_TYPES)
                ? route('branch.goods-types.store', absolute: false)
                : null,
        ];
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    private function stationOptions(Company $company): array
    {
        return Station::query()
            ->where('owner_user_id', $company->owner_user_id)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Station $station): array => [
                'id' => $station->id,
                'name' => $station->name,
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function vehicleOptionsForForm(Company $company, Branch $branch): array
    {
        $capabilities = app(CompanyCapabilityResolver::class);

        return $this->vehicleOptions->forBranch(
            $company,
            $branch,
            ownerships: $capabilities->allowedVehicleOwnerships($company, forMutation: false),
        );
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    private function goodsTypeOptions(Company $company): array
    {
        return OwnerCatalogueItem::query()
            ->where('owner_user_id', $company->owner_user_id)
            ->where('catalogue_type', OwnerCatalogueType::GoodsType->value)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->limit(200)
            ->get(['id', 'name'])
            ->map(fn (OwnerCatalogueItem $item): array => ['id' => (string) $item->id, 'name' => (string) $item->name])
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function presentInwardRegisterDetail(PartloadInwardRegister $inward): array
    {
        return [
            'id' => $inward->id,
            'inward_number' => $inward->inward_number,
            'inward_date' => $inward->inward_date?->toDateString(),
            'from_station_id' => $inward->from_station_id,
            'to_station_id' => $inward->to_station_id,
            'challan_number' => $inward->challan_number ?: $inward->challan?->challan_number,
            'challan_date' => $inward->challan_date?->toDateString()
                ?? $inward->challan?->challan_date?->toDateString(),
            'vehicle_id' => $inward->vehicle_id,
            'driver_party_id' => $inward->driver_party_id,
            'driver_name' => $inward->driver?->name ?? $inward->driver_name ?? $inward->challan?->driver?->name,
            'lines' => $inward->lines->map(fn (PartloadInwardLine $line): array => $this->presentInwardLine($line))->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentInward(PartloadInwardRegister $inward, bool $canEdit): array
    {
        $vehicleRegistration = $inward->vehicle?->registration_number;
        $challanVehicleRegistration = $inward->challan?->vehicle?->registration_number;
        $driverName = $inward->driver?->name;
        $challanDriverName = $inward->challan?->driver?->name;

        return [
            'id' => $inward->id,
            'inward_number' => $inward->inward_number,
            'inward_date' => $inward->inward_date?->toDateString(),
            'challan_number' => $inward->challan_number ?: $inward->challan?->challan_number,
            'challan_date' => $inward->challan_date?->toDateString()
                ?? $inward->challan?->challan_date?->toDateString(),
            'from_station_id' => $inward->from_station_id,
            'to_station_id' => $inward->to_station_id,
            'from_station_name' => $inward->fromStation?->name,
            'to_station_name' => $inward->toStation?->name,
            'vehicle_id' => $inward->vehicle_id,
            'vehicle_registration' => $vehicleRegistration ?? $challanVehicleRegistration,
            'driver_party_id' => $inward->driver_party_id,
            'driver_name' => $driverName ?? $inward->driver_name ?? $challanDriverName,
            'remark' => $inward->remark,
            'manual' => $inward->partload_challan_id === null,
            'total_packages' => (string) ($inward->total_packages ?? '0.000'),
            'total_delivery_freight' => (string) ($inward->total_delivery_freight ?? '0.00'),
            'total_crossing_freight' => (string) ($inward->total_crossing_freight ?? '0.00'),
            'can_edit' => $canEdit,
            'lines' => $inward->lines->map(fn (PartloadInwardLine $line): array => $this->presentInwardLine($line, forShow: true))->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentInwardLine(PartloadInwardLine $line, bool $forShow = false): array
    {
        $receipt = $this->goodsReceiptFields($line->lorryReceipt);
        $hasDeliveryReceipt = $line->deliveryReceipt !== null && $line->deliveryReceipt->deleted_at === null;
        $locked = $line->status->value === 'challaned' || $hasDeliveryReceipt;
        $isExternal = ! filled($line->lorry_receipt_id);

        $base = [
            'id' => $line->id,
            'gr_number' => $isExternal ? $line->gr_number : $line->lorryReceipt?->lr_number,
            'gr_date' => $isExternal ? $line->gr_date?->toDateString() : ($receipt['gr_date'] ?? null),
            'from_station_id' => $isExternal ? $line->from_station_id : $line->lorryReceipt?->from_station_id,
            'to_station_id' => $isExternal ? $line->to_station_id : $line->lorryReceipt?->to_station_id,
            'consignor_party_id' => $isExternal ? $line->consignor_party_id : $line->lorryReceipt?->consignor_party_id,
            'consignee_party_id' => $isExternal ? $line->consignee_party_id : $line->lorryReceipt?->consignee_party_id,
            'goods_type_id' => $isExternal ? $line->goods_type_id : $line->lorryReceipt?->goodsRows->first()?->goods_type_id,
            'agent_party_id' => $isExternal ? $line->agent_party_id : $line->lorryReceipt?->billing_customer_party_id,
            'lorry_receipt_id' => $line->lorry_receipt_id,
            'lr_number' => $line->lorryReceipt?->lr_number,
            'consignor_name' => $isExternal ? $line->consignor?->name : $line->lorryReceipt?->consignor?->name,
            'consignee_name' => $isExternal ? $line->consignee?->name : $line->lorryReceipt?->consignee?->name,
            'from_station_name' => $isExternal ? $line->fromStation?->name : $line->lorryReceipt?->fromStation?->name,
            'to_station_name' => $isExternal ? $line->toStation?->name : $line->lorryReceipt?->toStation?->name,
            'goods_name' => $isExternal
                ? $line->goodsType?->name
                : ($line->lorryReceipt ? ($receipt['goods_name'] ?? null) : null),
            'goods_type_name' => $isExternal
                ? $line->goodsType?->name
                : ($line->lorryReceipt?->goodsRows->first()?->goodsType->name
                    ?? $line->lorryReceipt?->goodsRows->first()?->goods_description),
            'basis_of_booking' => $line->basis_of_booking ?: ($receipt['basis_of_booking'] ?? null),
            'freight' => (string) ($line->freight ?? '0.00'),
            'home_delivery_charge' => (string) ($line->home_delivery_charge ?? '0.00'),
            'private_marka' => $line->private_marka,
            'agent_name' => $line->agent_name ?: ($receipt['agent_name'] ?? null),
            'packages' => (string) $line->packages,
            'weight_kg' => (string) $line->weight_kg,
            'locked' => $locked,
            'has_delivery_receipt' => $hasDeliveryReceipt,
            'status' => $line->status->value,
            'status_label' => $line->status->label(),
            'disposition' => $line->disposition->value,
            'disposition_label' => $line->disposition->label(),
        ];

        if ($forShow) {
            return array_merge($base, [
                'dispatched_packages' => bcadd(
                    $this->decimalString($line->packages, 3),
                    $this->decimalString($line->shortage_packages ?? 0, 3),
                    3,
                ),
                'dispatched_weight_kg' => bcadd(
                    $this->decimalString($line->weight_kg, 3),
                    $this->decimalString($line->shortage_weight_kg ?? 0, 3),
                    3,
                ),
                'shortage_packages' => (string) ($line->shortage_packages ?? '0.000'),
                'shortage_weight_kg' => (string) ($line->shortage_weight_kg ?? '0.000'),
                'is_damaged' => (bool) $line->is_damaged,
                'remark' => $line->remark,
                'create_dr_url' => $line->disposition->value === 'delivery' && $line->status->value === 'pending' && ! $hasDeliveryReceipt
                    ? route('branch.partload.delivery-receipts.create', array_filter([
                        'lorry_receipt_id' => $line->lorry_receipt_id,
                        'partload_inward_line_id' => $line->id,
                    ]), absolute: false)
                    : null,
            ]);
        }

        return $base;
    }

    /**
     * @return array{
     *     gr_date: ?string,
     *     from_station_name: ?string,
     *     consignor_name: ?string,
     *     consignee_name: ?string,
     *     goods_name: ?string,
     *     basis_of_booking: ?string,
     *     freight: ?string,
     *     private_marka: ?string,
     *     agent_name: ?string
     * }
     */
    private function goodsReceiptFields(?LorryReceipt $lr): array
    {
        $goods = $lr === null
            ? null
            : $lr->goodsRows->whereNull('deleted_at')->sortBy('position')->first();
        $goodsName = $goods?->goodsType?->name ?: $goods?->goods_description;

        return [
            'gr_date' => $lr?->lr_date?->toDateString(),
            'from_station_name' => $lr?->fromStation?->name,
            'consignor_name' => $lr?->consignor?->name,
            'consignee_name' => $lr?->consignee?->name,
            'goods_name' => filled($goodsName) ? trim((string) $goodsName) : null,
            'basis_of_booking' => $lr?->freight_payment_term?->label(),
            'freight' => $lr?->freight_total !== null ? (string) $lr->freight_total : null,
            'private_marka' => filled($lr?->reference_by) ? trim((string) $lr->reference_by) : null,
            'agent_name' => $lr?->billingCustomer?->name,
        ];
    }

    private function canCreate(User $actor, Company $company, Branch $branch): bool
    {
        return (int) $actor->id === (int) $company->owner_user_id
            || $this->authorizer->allowsCustomer($actor, PermissionCodes::PARTLOAD_INWARD_CREATE, $company, $branch);
    }

    /**
     * @return numeric-string
     */
    private function decimalString(mixed $value, int $scale = 3): string
    {
        if (! is_numeric($value)) {
            return number_format(0, $scale, '.', '');
        }

        return number_format((float) $value, $scale, '.', '');
    }

    private function assertPermission(User $actor, Company $company, Branch $branch, string $code): void
    {
        if ((int) $actor->id === (int) $company->owner_user_id) {
            return;
        }

        if (! $this->authorizer->allowsCustomer($actor, $code, $company, $branch)) {
            abort(403, 'Not authorized for Partload Inward Registers.');
        }
    }
}
