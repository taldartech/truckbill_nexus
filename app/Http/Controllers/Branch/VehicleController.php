<?php

namespace App\Http\Controllers\Branch;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Company\MasterDataVisibilityResolver;
use App\Domains\Document\DocumentAttachmentService;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Exceptions\MasterDomainException;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyOptionQuery;
use App\Domains\Master\Support\MasterAccess;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Master\Vehicle\VehicleBulkUploadService;
use App\Domains\Master\Vehicle\VehicleOptionQuery;
use App\Domains\Master\Vehicle\VehicleService;
use App\Domains\OwnFleet\Driver\VehicleDriverAssignmentService;
use App\Domains\OwnFleetAssets\Odometer\VehicleOdometerService;
use App\Domains\OwnFleetAssets\Support\FleetAssetAccess;
use App\Domains\OwnFleetAssets\Vehicles\VehicleAssetWorkspaceService;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Ulip\Access\UlipAccessService;
use App\Domains\Ulip\Access\UlipFeatureAvailability;
use App\Domains\Ulip\Echallan\EchallanRecordService;
use App\Domains\Ulip\Fastag\VehicleFastagService;
use App\Domains\Ulip\Vahan\VahanVehicleDocumentRegistrar;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Branch\Concerns\PresentsDocumentDrawer;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\OwnerCatalogueItem;
use App\Models\OwnerTyreLayout;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDriverAssignment;
use App\Rules\IndianVehicleRegistrationRule;
use App\Support\Audit\ArchivedAuditLookup;
use App\Support\Time\CompanyBusinessClock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class VehicleController extends Controller
{
    use AuthorizesBranchPanel;
    use PresentsDocumentDrawer;

    private readonly CompanyCapabilityResolver $capabilities;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer,
        private readonly VehicleService $vehicles,
        private readonly DocumentAttachmentService $documents,
        private readonly EchallanRecordService $echallans,
        private readonly VahanVehicleDocumentRegistrar $vahanDocuments,
        ?CompanyCapabilityResolver $capabilities = null,
    ) {
        $this->capabilities = $capabilities ?? app(CompanyCapabilityResolver::class);
    }

    public function index(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $permissions = $this->masterPermissions($actor, $company, $branch, $this->access, $this->authorizer);
        $permissions['can_create'] = $permissions['can_create']
            && $this->capabilities->allowsMutate($company, CompanyCapabilities::MASTERS_VEHICLES)
            && $this->capabilities->allowedVehicleOwnerships($company) !== [];

        try {
            $active = $request->query('active');
            $ownership = $request->string('ownership')->toString();
            $primaryDriver = $request->string('primary_driver')->toString();
            $page = $this->vehicles->search(
                actor: $actor,
                company: $company,
                branch: $branch,
                query: $request->string('q')->toString() ?: null,
                isActive: $active === null || $active === '' ? null : filter_var($active, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE),
                ownership: $ownership !== '' ? $ownership : null,
                perPage: min(100, max(1, (int) $request->input('per_page', 15))),
                primaryDriver: $primaryDriver !== '' ? $primaryDriver : null,
            );
        } catch (MasterDomainException $e) {
            abort(403, $e->getMessage());
        }

        return Inertia::render('branch/masters/vehicles/index', [
            'company' => $this->companyPayload($company),
            'branch' => $this->branchPayload($branch),
            'permissions' => $permissions,
            'filters' => [
                'q' => $request->string('q')->toString(),
                'active' => $request->string('active')->toString(),
                'ownership' => $request->string('ownership')->toString(),
                'primary_driver' => $request->string('primary_driver')->toString(),
            ],
            'vehicles' => [
                'data' => collect($page->items())->map(fn (Vehicle $vehicle): array => $this->vehiclePayload($vehicle))->values()->all(),
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'total' => $page->total(),
                    'per_page' => $page->perPage(),
                ],
            ],
            'dataVisibility' => $this->dataVisibilityPresentation($company),
            'links' => array_merge($this->branchMasterNavLinks(), [
                'index' => route('branch.vehicles.index', absolute: false),
                'archived' => route('branch.vehicles.archived', absolute: false),
                'create' => route('branch.vehicles.create', absolute: false),
                'store' => route('branch.vehicles.store', absolute: false),
                'bulk_upload_template' => $permissions['can_create']
                    ? route('branch.vehicles.bulk-upload.template', absolute: false)
                    : null,
                'bulk_upload' => $permissions['can_create']
                    ? route('branch.vehicles.bulk-upload', absolute: false)
                    : null,
            ]),
            'bulkUpload' => $permissions['can_create']
                ? app(VehicleBulkUploadService::class)->fieldGuide()
                : null,
        ]);
    }

    public function archivedIndex(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $permissions = $this->masterPermissions($actor, $company, $branch, $this->access, $this->authorizer);

        try {
            $ownership = $request->string('ownership')->toString();
            $vehicleType = $request->string('vehicle_type')->toString();
            $page = $this->vehicles->searchArchived(
                actor: $actor,
                company: $company,
                branch: $branch,
                query: $request->string('q')->toString() ?: null,
                vehicleType: $vehicleType !== '' ? $vehicleType : null,
                ownership: $ownership !== '' ? $ownership : null,
                perPage: min(100, max(1, (int) $request->input('per_page', 15))),
            );
        } catch (MasterDomainException $e) {
            abort(403, $e->getMessage());
        }

        $items = collect($page->items());
        $vehicleIds = array_values($items->pluck('id')->map(fn (mixed $id): string => (string) $id)->all());
        $auditMeta = app(ArchivedAuditLookup::class)->forDeletedSubjects($company->id, [
            Vehicle::class => $vehicleIds,
        ]);
        $timezone = CompanyBusinessClock::timezone($company);

        $rows = $items->map(function (Vehicle $vehicle) use ($auditMeta, $timezone): array {
            $audit = $auditMeta[Vehicle::class.':'.$vehicle->id] ?? null;

            return array_merge($this->vehiclePayload($vehicle), [
                'odometer_km' => $vehicle->current_odometer_km !== null ? (string) $vehicle->current_odometer_km : null,
                'deleted_at' => $vehicle->deleted_at?->timezone($timezone)->format('d-m-Y H:i'),
                'deleted_by_name' => $audit['deleted_by_name'] ?? null,
                'deletion_reason' => $audit['remark'] ?? null,
                'show_url' => route('branch.vehicles.archived.show', [$vehicle->id], absolute: false),
            ]);
        })->values()->all();

        $allowedOwnerships = array_map(
            fn (VehicleOwnership $o): array => [
                'value' => $o->value,
                'label' => $o === VehicleOwnership::Own ? 'Own Vehicle' : 'Market Vehicle',
            ],
            $this->capabilities->allowedVehicleOwnerships($company, forMutation: false),
        );

        return Inertia::render('branch/masters/vehicles/archived', [
            'company' => $this->companyPayload($company),
            'branch' => $this->branchPayload($branch),
            'permissions' => $permissions,
            'ownershipOptions' => $allowedOwnerships,
            'filters' => [
                'q' => $request->string('q')->toString(),
                'ownership' => $request->string('ownership')->toString(),
                'vehicle_type' => $request->string('vehicle_type')->toString(),
            ],
            'vehicles' => [
                'data' => $rows,
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'total' => $page->total(),
                    'per_page' => $page->perPage(),
                ],
            ],
            'links' => array_merge($this->branchMasterNavLinks(), [
                'index' => route('branch.vehicles.archived', absolute: false),
                'active_index' => route('branch.vehicles.index', absolute: false),
            ]),
        ]);
    }

    public function archivedShow(Request $request, string $vehicle, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $permissions = $this->masterPermissions($actor, $company, $branch, $this->access, $this->authorizer);

        if (! Str::isUuid($vehicle)) {
            abort(404);
        }

        try {
            $archivedVehicle = $this->vehicles->findArchivedForBranch($actor, $company, $branch, $vehicle);
        } catch (MasterDomainException $e) {
            $status = str_contains(strtolower($e->getMessage()), 'not authorized') ? 403 : 404;
            abort($status, $e->getMessage());
        }

        $auditMeta = app(ArchivedAuditLookup::class)->forDeletedSubjects($company->id, [
            Vehicle::class => [$archivedVehicle->id],
        ]);
        $audit = $auditMeta[Vehicle::class.':'.$archivedVehicle->id] ?? null;
        $timezone = CompanyBusinessClock::timezone($company);

        $permissions['can_edit'] = false;
        $permissions['can_delete'] = false;
        $permissions['can_create'] = false;

        $assetWorkspace = app(VehicleAssetWorkspaceService::class)->buildForVehicle($actor, $company, $branch, $archivedVehicle);
        $assetWorkspace['can_update_odometer'] = false;
        if (is_array($assetWorkspace['documents'] ?? null)) {
            $assetWorkspace['documents']['can_upload'] = false;
        }
        if (is_array($assetWorkspace['tyres'] ?? null)) {
            $assetWorkspace['tyres']['can_manage'] = false;
        }
        if (is_array($assetWorkspace['batteries'] ?? null)) {
            $assetWorkspace['batteries']['can_manage'] = false;
        }
        if (is_array($assetWorkspace['maintenance'] ?? null)) {
            $assetWorkspace['maintenance']['can_manage'] = false;
        }

        $documentDrawer = $this->documentDrawerPayload(
            $actor,
            $company,
            $branch,
            'vehicle',
            $archivedVehicle->id,
            $this->documents,
            $permissions,
        );
        if (is_array($documentDrawer)) {
            $documentDrawer['canUpload'] = false;
            $documentDrawer['canReplace'] = false;
            $documentDrawer['canDelete'] = false;
        }

        return Inertia::render('branch/masters/vehicles/show', [
            'company' => $this->companyPayload($company),
            'branch' => $this->branchPayload($branch),
            'permissions' => $permissions,
            'vehicle' => $this->vehiclePayload($archivedVehicle),
            'echallanRecords' => $this->echallans->payloadForVehicle($archivedVehicle),
            'assetWorkspace' => $assetWorkspace,
            'driverManagement' => null,
            'documentDrawer' => $documentDrawer,
            'links' => array_merge($this->branchMasterNavLinks(), [
                'index' => route('branch.vehicles.archived', absolute: false),
                'edit' => null,
                'update' => null,
                'destroy' => null,
                'driverAssign' => null,
                'driverRemove' => null,
                'driverHistory' => null,
                'vehicleDriversIndex' => null,
                'partiesOptionsUrl' => null,
                'partiesStoreUrl' => null,
                'documents' => route('branch.documents.index', [
                    'company' => $company,
                    'branch' => $branch,
                    'parentType' => 'vehicle',
                    'parentId' => $archivedVehicle->id,
                ], absolute: false),
            ]),
            'is_archived' => true,
            'archived_info' => [
                'deleted_at' => $archivedVehicle->deleted_at?->timezone($timezone)->format('d-m-Y H:i'),
                'deleted_by_name' => $audit['deleted_by_name'] ?? null,
                'remark' => $audit['remark'] ?? null,
            ],
        ]);
    }

    public function options(Request $request, Company $company, Branch $branch): JsonResponse
    {
        $this->activateBranchPanel($request, $company, $branch, $this->access);

        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'selected_id' => ['nullable', 'uuid'],
            'ownership' => ['nullable', 'array', 'max:4'],
            'ownership.*' => [Rule::enum(VehicleOwnership::class)],
            'active_only' => ['nullable', 'boolean'],
        ]);

        $allowedOwnerships = $this->capabilities->allowedVehicleOwnerships($company, forMutation: false);
        $ownershipInputs = $validated['ownership'] ?? null;
        if (is_array($ownershipInputs)) {
            $requested = [];
            foreach ($ownershipInputs as $ownershipInput) {
                $requested[] = $ownershipInput instanceof VehicleOwnership
                    ? $ownershipInput
                    : VehicleOwnership::from((string) $ownershipInput);
            }
            $ownerships = array_values(array_uintersect(
                $requested,
                $allowedOwnerships,
                fn (VehicleOwnership $a, VehicleOwnership $b): int => $a->value <=> $b->value,
            ));
        } else {
            $ownerships = $allowedOwnerships;
        }

        $options = $ownerships === []
            ? []
            : app(VehicleOptionQuery::class)->forBranch(
                company: $company,
                branch: $branch,
                limit: (int) ($validated['limit'] ?? 50),
                query: $validated['q'] ?? null,
                selectedId: $validated['selected_id'] ?? null,
                ownerships: $ownerships,
                activeOnly: array_key_exists('active_only', $validated)
                    ? (bool) $validated['active_only']
                    : true,
            );

        return response()->json([
            'data' => $options,
            'meta' => [
                'count' => count($options),
                'limit' => (int) ($validated['limit'] ?? 50),
                'q' => $validated['q'] ?? '',
            ],
        ]);
    }

    public function bulkUploadTemplate(
        Request $request,
        Company $company,
        Branch $branch,
        VehicleBulkUploadService $bulkUpload,
    ): \Symfony\Component\HttpFoundation\Response {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->authorizeVehicleMutation($actor, $company, $branch, 'can_create');

        return $bulkUpload->downloadTemplate($company, $branch);
    }

    public function bulkUpload(
        Request $request,
        Company $company,
        Branch $branch,
        VehicleBulkUploadService $bulkUpload,
    ): JsonResponse {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->authorizeVehicleMutation($actor, $company, $branch, 'can_create');

        $validated = $request->validate([
            'file' => ['required', 'file', 'extensions:csv,txt,xlsx', 'max:5120'],
        ], [
            'file.extensions' => 'The uploaded file must be a CSV (.csv) or Excel (.xlsx) file.',
        ]);

        return response()->json($bulkUpload->processUpload(
            actor: $actor,
            company: $company,
            branch: $branch,
            file: $validated['file'],
        ));
    }

    public function create(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $permissions = $this->masterPermissions($actor, $company, $branch, $this->access, $this->authorizer);

        if (! $permissions['can_create']) {
            abort(403);
        }

        if ($this->capabilities->allowedVehicleOwnerships($company) === []) {
            abort(403, $this->capabilities->denyMessage($company, CompanyCapabilities::MASTERS_VEHICLES));
        }

        $ownsAllowed = $this->capabilities->allowsMutate($company, CompanyCapabilities::VEHICLE_OWNERSHIP_OWN);
        $driversEnabled = $this->capabilities->allowsMutate($company, CompanyCapabilities::OWNFLEET_VEHICLE_DRIVERS);
        $canCreateParty = $this->capabilities->allowsMutate($company, CompanyCapabilities::MASTERS_PARTIES);

        return Inertia::render('branch/masters/vehicles/form', [
            'company' => $this->companyPayload($company),
            'branch' => $this->branchPayload($branch),
            'permissions' => $permissions,
            'mode' => 'create',
            'vehicle' => null,
            'driversEnabled' => $driversEnabled,
            'canFetchVehicleDocuments' => $this->canFetchVehicleDocuments($actor, $company, $branch),
            'canFetchTgvahanDocuments' => $this->canFetchTgvahanDocuments($actor, $company, $branch),
            'canFetchVahanChassisDocuments' => $this->canFetchVahanChassisDocuments($actor, $company, $branch),
            'formOptions' => $this->formOptions($company, $branch),
            'dataVisibility' => $this->dataVisibilityPresentation($company),
            'links' => array_merge($this->branchMasterNavLinks(), [
                'index' => route('branch.vehicles.index', absolute: false),
                'store' => route('branch.vehicles.store', absolute: false),
                // can_create already enforced above for this create screen.
                'truckTypesStoreUrl' => $this->capabilities->allowsMutate($company, CompanyCapabilities::OWNFLEET_TRUCK_TYPES)
                    ? route('branch.truck-types.store', absolute: false)
                    : null,
                'tyreLayoutsStoreUrl' => $ownsAllowed
                    ? route('branch.tyre-layouts.store', absolute: false)
                    : null,
                'partiesOptionsUrl' => route('branch.parties.options', absolute: false),
                'partiesStoreUrl' => $canCreateParty ? route('branch.parties.store', absolute: false) : null,
            ]),
        ]);
    }

    public function store(Request $request, Company $company, Branch $branch): RedirectResponse|JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->authorizeVehicleMutation(
            $actor,
            $company,
            $branch,
            'can_create',
            $request->input('ownership'),
        );

        $maxYear = now(filled($company->timezone) ? (string) $company->timezone : 'Asia/Kolkata')->year;

        $validated = $request->validate([
            'registration_number' => ['required', 'string', 'max:32', new IndianVehicleRegistrationRule],
            'vehicle_type' => ['nullable', 'string', 'max:100'],
            'make' => ['nullable', 'string', 'max:100'],
            'model' => ['nullable', 'string', 'max:100'],
            'manufacture_year' => ['nullable', 'integer', 'min:1950', 'max:'.$maxYear],
            'chassis_number' => ['nullable', 'string', 'max:100'],
            'engine_number' => ['nullable', 'string', 'max:100'],
            'capacity_mt' => ['nullable', 'numeric', 'min:0'],
            'default_mileage_km_per_liter' => ['nullable', 'numeric', 'min:0.01', 'max:100'],
            'fuel_tank_capacity_ltr' => ['nullable', 'numeric', 'min:1', 'max:5000'],
            'registration_date' => ['nullable', 'date', 'before_or_equal:today'],
            'is_active' => ['sometimes', 'boolean'],
            'vahan_document_types' => ['sometimes', 'array'],
            'vahan_document_types.*' => ['string', Rule::in([
                'registration_certificate',
                'insurance',
                'fitness_certificate',
                'puc',
                'road_tax',
            ])],
            'vahan_lookup_source' => ['sometimes', 'nullable', 'string', Rule::in(['vahan', 'vahan05'])],
            'tgvahan_document_types' => ['sometimes', 'array'],
            'tgvahan_document_types.*' => ['string', Rule::in([
                'registration_certificate',
                'insurance',
                'fitness_certificate',
                'puc',
                'road_tax',
                'national_permit',
            ])],
            'ownership' => ['required', Rule::enum(VehicleOwnership::class)],
            'truck_type_id' => ['nullable', 'uuid'],
            'tyre_layout_id' => ['nullable', 'uuid'],
            'owner_party_id' => ['nullable', 'uuid'],
            'primary_driver_party_id' => ['nullable', 'uuid'],
            'remark' => ['nullable', 'string', 'max:1000'],
        ]);

        $requestedOwnership = VehicleOwnership::from((string) $validated['ownership']);
        if (! $this->capabilities->allowsVehicleOwnership($company, $requestedOwnership)) {
            $cap = $requestedOwnership === VehicleOwnership::Own
                ? CompanyCapabilities::VEHICLE_OWNERSHIP_OWN
                : CompanyCapabilities::VEHICLE_OWNERSHIP_MARKET;
            abort(403, $this->capabilities->denyMessage($company, $cap));
        }

        $scopeBranch = app(MasterDataVisibilityResolver::class)
            ->scopeBranchForCreate($company, $branch);

        try {
            $vehicle = $this->vehicles->create(
                $actor,
                $company,
                $scopeBranch,
                $validated,
                $validated['remark'] ?? 'Create vehicle',
                $branch,
            );
        } catch (MasterDomainException $e) {
            abort(403, $e->getMessage());
        }

        $documentResult = $this->registerVehicleDocumentsFromVahan(
            $request,
            $actor,
            $company,
            $branch,
            $vehicle,
        );

        if ($request->expectsJson()) {
            $options = app(VehicleOptionQuery::class)->forBranch(
                company: $company,
                branch: $branch,
                limit: 1,
                selectedId: $vehicle->id,
                activeOnly: false,
            );

            $payload = [
                'data' => $options[0] ?? [
                    'id' => $vehicle->id,
                    'registration_number' => $vehicle->registration_number,
                    'ownership' => $vehicle->ownership?->value,
                    'ownership_label' => $vehicle->ownership?->label(),
                    'label' => $vehicle->registration_number,
                    'owner_party_id' => $vehicle->owner_party_id,
                    'owner_name' => null,
                    'owner_declaration_missing' => false,
                    'primary_driver_party_id' => $vehicle->primary_driver_party_id,
                    'primary_driver_name' => null,
                ],
            ];
            if ($documentResult['warning'] !== null) {
                $payload['warning'] = $documentResult['warning'];
            }

            return response()->json($payload, 201);
        }

        $redirect = redirect()
            ->route('branch.vehicles.show', [$vehicle])
            ->with('success', $documentResult['success']);

        if ($documentResult['warning'] !== null) {
            $redirect->with('warning', $documentResult['warning']);
        }

        return $redirect;
    }

    public function show(Request $request, Vehicle $vehicle, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertVehicle($company, $branch, $vehicle);
        $permissions = $this->masterPermissions($actor, $company, $branch, $this->access, $this->authorizer);

        try {
            $this->vehicles->search($actor, $company, $branch, perPage: 1);
        } catch (MasterDomainException $e) {
            abort(403, $e->getMessage());
        }

        $canViewDrivers = $vehicle->ownership === VehicleOwnership::Own
            && $this->capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_VEHICLE_DRIVERS);
        $canManageDrivers = $vehicle->ownership === VehicleOwnership::Own
            && $this->capabilities->allowsMutate($company, CompanyCapabilities::OWNFLEET_VEHICLE_DRIVERS)
            && $permissions['can_edit'];

        $driverAssignmentService = $canViewDrivers ? app(VehicleDriverAssignmentService::class) : null;
        $today = now(filled($company->timezone) ? (string) $company->timezone : 'Asia/Kolkata')->toDateString();
        $activeAssignment = $driverAssignmentService?->currentPrimaryForVehicle($company, $vehicle, $today);
        $assignmentHistory = $driverAssignmentService !== null
            ? $driverAssignmentService->historyForVehicle($company, $vehicle)->take(8)
            : collect();

        return Inertia::render('branch/masters/vehicles/show', [
            'company' => $this->companyPayload($company),
            'branch' => $this->branchPayload($branch),
            'permissions' => $permissions,
            'vehicle' => $this->vehiclePayload($vehicle),
            'echallanRecords' => $this->echallans->payloadForVehicle($vehicle),
            'fastagDetails' => $this->fastagDetails($actor, $company, $branch, $vehicle),
            'assetWorkspace' => app(VehicleAssetWorkspaceService::class)->buildForVehicle($actor, $company, $branch, $vehicle),
            'driverManagement' => $canViewDrivers ? [
                'can_manage' => $canManageDrivers,
                'can_create_party' => $this->capabilities->allowsMutate($company, CompanyCapabilities::MASTERS_PARTIES)
                    && $permissions['can_create'],
                'active_assignment' => $activeAssignment !== null ? [
                    'id' => $activeAssignment->id,
                    'driver_party_id' => $activeAssignment->driver_party_id,
                    'driver_name' => $activeAssignment->driver?->name,
                    'driver_contact_number' => $activeAssignment->driver?->contact_number,
                    'assigned_from' => $activeAssignment->assigned_from->toDateString(),
                    'assigned_to' => $activeAssignment->assigned_to?->toDateString(),
                ] : null,
                'history' => $assignmentHistory->map(fn (VehicleDriverAssignment $row): array => [
                    'id' => $row->id,
                    'driver_name' => $row->driver !== null ? $row->driver->name : '—',
                    'assigned_from' => $row->assigned_from->toDateString(),
                    'assigned_to' => $row->assigned_to?->toDateString(),
                    'status' => $row->statusOn($today),
                    'remarks' => $row->remarks,
                ])->values()->all(),
                'driver_options' => $canManageDrivers
                    ? app(PartyOptionQuery::class)->forRoles($company, $branch, PartyRoleType::Driver, 200)
                    : [],
            ] : null,
            'documentDrawer' => $this->documentDrawerPayload(
                $actor,
                $company,
                $branch,
                'vehicle',
                $vehicle->id,
                $this->documents,
                $permissions,
            ),
            'links' => array_merge($this->branchMasterNavLinks(), [
                'index' => route('branch.vehicles.index', absolute: false),
                'edit' => route('branch.vehicles.edit', [$vehicle], absolute: false),
                'update' => route('branch.vehicles.update', [$vehicle], absolute: false),
                'destroy' => route('branch.vehicles.destroy', [$vehicle], absolute: false),
                'driverAssign' => $canManageDrivers ? route('branch.vehicle-drivers.assign', [$vehicle], absolute: false) : null,
                'driverRemove' => $canManageDrivers ? route('branch.vehicle-drivers.remove', [$vehicle], absolute: false) : null,
                'driverHistory' => $canViewDrivers ? route('branch.vehicle-drivers.history', [$vehicle], absolute: false) : null,
                'vehicleDriversIndex' => $canViewDrivers ? route('branch.vehicle-drivers.index', absolute: false) : null,
                'partiesOptionsUrl' => route('branch.parties.options', absolute: false),
                'partiesStoreUrl' => route('branch.parties.store', absolute: false),
                'documents' => route('branch.documents.index', [
                    'company' => $company,
                    'branch' => $branch,
                    'parentType' => 'vehicle',
                    'parentId' => $vehicle->id,
                ], absolute: false),
            ]),
        ]);
    }

    public function edit(Request $request, Vehicle $vehicle, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertVehicle($company, $branch, $vehicle);
        $permissions = $this->masterPermissions($actor, $company, $branch, $this->access, $this->authorizer);

        if (! $permissions['can_edit']) {
            abort(403);
        }

        $ownsAllowed = $this->capabilities->allowsMutate($company, CompanyCapabilities::VEHICLE_OWNERSHIP_OWN);
        $driversEnabled = $this->capabilities->allowsMutate($company, CompanyCapabilities::OWNFLEET_VEHICLE_DRIVERS);
        $canCreateParty = $permissions['can_create'] && $this->capabilities->allowsMutate($company, CompanyCapabilities::MASTERS_PARTIES);

        return Inertia::render('branch/masters/vehicles/form', [
            'company' => $this->companyPayload($company),
            'branch' => $this->branchPayload($branch),
            'permissions' => $permissions,
            'mode' => 'edit',
            'vehicle' => $this->vehiclePayload($vehicle),
            'driversEnabled' => $driversEnabled,
            'formOptions' => $this->formOptions($company, $branch),
            'links' => array_merge($this->branchMasterNavLinks(), [
                'index' => route('branch.vehicles.index', absolute: false),
                'show' => route('branch.vehicles.show', [$vehicle], absolute: false),
                'update' => route('branch.vehicles.update', [$vehicle], absolute: false),
                'truckTypesStoreUrl' => $permissions['can_create'] && $this->capabilities->allowsMutate($company, CompanyCapabilities::OWNFLEET_TRUCK_TYPES)
                    ? route('branch.truck-types.store', absolute: false)
                    : null,
                'tyreLayoutsStoreUrl' => $permissions['can_create'] && $ownsAllowed
                    ? route('branch.tyre-layouts.store', absolute: false)
                    : null,
                'partiesOptionsUrl' => route('branch.parties.options', absolute: false),
                'partiesStoreUrl' => $canCreateParty ? route('branch.parties.store', absolute: false) : null,
            ]),
        ]);
    }

    public function update(Request $request, Vehicle $vehicle, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertVehicle($company, $branch, $vehicle);
        $this->authorizeVehicleMutation(
            $actor,
            $company,
            $branch,
            'can_edit',
            $request->input('ownership') ?? $vehicle->ownership?->value,
        );

        $maxYear = now(filled($company->timezone) ? (string) $company->timezone : 'Asia/Kolkata')->year;

        $validated = $request->validate([
            'registration_number' => ['sometimes', 'string', 'max:32', new IndianVehicleRegistrationRule],
            'vehicle_type' => ['nullable', 'string', 'max:100'],
            'make' => ['nullable', 'string', 'max:100'],
            'model' => ['nullable', 'string', 'max:100'],
            'manufacture_year' => ['nullable', 'integer', 'min:1950', 'max:'.$maxYear],
            'chassis_number' => ['nullable', 'string', 'max:100'],
            'engine_number' => ['nullable', 'string', 'max:100'],
            'capacity_mt' => ['nullable', 'numeric', 'min:0'],
            'default_mileage_km_per_liter' => ['nullable', 'numeric', 'min:0.01', 'max:100'],
            'fuel_tank_capacity_ltr' => ['nullable', 'numeric', 'min:1', 'max:5000'],
            'registration_date' => ['nullable', 'date', 'before_or_equal:today'],
            'is_active' => ['sometimes', 'boolean'],
            'ownership' => ['required', Rule::enum(VehicleOwnership::class)],
            'truck_type_id' => ['nullable', 'uuid'],
            'tyre_layout_id' => ['nullable', 'uuid'],
            'owner_party_id' => ['nullable', 'uuid'],
            'primary_driver_party_id' => ['nullable', 'uuid'],
            'remark' => ['required', 'string', 'max:1000'],
        ]);

        $requestedOwnership = VehicleOwnership::from((string) $validated['ownership']);
        if (! $this->capabilities->allowsVehicleOwnership($company, $requestedOwnership)) {
            $cap = $requestedOwnership === VehicleOwnership::Own
                ? CompanyCapabilities::VEHICLE_OWNERSHIP_OWN
                : CompanyCapabilities::VEHICLE_OWNERSHIP_MARKET;
            abort(403, $this->capabilities->denyMessage($company, $cap));
        }

        try {
            $this->vehicles->update($actor, $vehicle, $validated, $validated['remark'], $branch);
        } catch (MasterDomainException $e) {
            abort(403, $e->getMessage());
        }

        return redirect()
            ->route('branch.vehicles.show', [$vehicle])
            ->with('success', 'Vehicle updated.');
    }

    public function destroy(Request $request, Vehicle $vehicle, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertVehicle($company, $branch, $vehicle);
        $this->authorizeVehicleMutation(
            $actor,
            $company,
            $branch,
            'can_delete',
            $vehicle->ownership?->value,
        );

        $validated = $request->validate([
            'remark' => ['required', 'string', 'max:1000'],
        ]);

        try {
            $this->vehicles->softDelete($actor, $vehicle, $validated['remark']);
        } catch (MasterDomainException $e) {
            abort(403, $e->getMessage());
        }

        return redirect()
            ->route('branch.vehicles.index')
            ->with('success', 'Vehicle deleted.');
    }

    /**
     * @return array<string, mixed>
     */
    private function vehiclePayload(Vehicle $vehicle): array
    {
        $vehicle->loadMissing(['truckType', 'tyreLayout', 'ownerParty', 'primaryDriver']);

        return [
            'id' => $vehicle->id,
            'registration_number' => $vehicle->registration_number,
            'registration_date' => $vehicle->registration_date?->toDateString(),
            'vehicle_type' => $vehicle->vehicle_type,
            'make' => $vehicle->make,
            'model' => $vehicle->model,
            'manufacture_year' => $vehicle->manufacture_year,
            'chassis_number' => $vehicle->chassis_number,
            'engine_number' => $vehicle->engine_number,
            'capacity_mt' => $vehicle->capacity_mt,
            'default_mileage_km_per_liter' => $vehicle->default_mileage_km_per_liter,
            'fuel_tank_capacity_ltr' => $vehicle->fuel_tank_capacity_ltr,
            'is_active' => (bool) $vehicle->is_active,
            'ownership' => $vehicle->ownership?->value,
            'truck_type_id' => $vehicle->truck_type_id,
            'tyre_layout_id' => $vehicle->tyre_layout_id,
            'owner_party_id' => $vehicle->owner_party_id,
            'primary_driver_party_id' => $vehicle->primary_driver_party_id,
            'truck_type_name' => $vehicle->truckType?->name,
            'tyre_layout_name' => $vehicle->tyreLayout?->name,
            'owner_party_name' => $vehicle->ownerParty?->name,
            'primary_driver_name' => $vehicle->primaryDriver?->name,
            'scope' => $vehicle->branch_id === null ? 'shared' : 'branch',
            'branch_id' => $vehicle->branch_id,
        ];
    }

    /**
     * @return array{
     *     ownershipOptions: array<int, array{value: string, label: string}>,
     *     truckTypesAvailable: bool,
     *     truckTypes: array<int, array{id: string, name: string}>,
     *     tyreLayouts: array<int, array{id: string, name: string}>,
     *     truckOwners: array<int, array{id: string, name: string}>,
     *     drivers: array<int, array{id: string, name: string}>
     * }
     */
    private function formOptions(Company $company, Branch $branch): array
    {
        $allowedOwnerships = $this->capabilities->allowedVehicleOwnerships($company);
        $allowsOwn = in_array(VehicleOwnership::Own, $allowedOwnerships, true);
        $allowsMarket = in_array(VehicleOwnership::Market, $allowedOwnerships, true);

        $truckTypesAvailable = $this->capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_TRUCK_TYPES);
        $truckTypes = $truckTypesAvailable
            ? OwnerCatalogueItem::query()
                ->where('owner_user_id', $company->owner_user_id)
                ->where('catalogue_type', OwnerCatalogueType::TruckType->value)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->orderBy('name')
                ->get(['id', 'name'])
            : collect();

        $tyreLayouts = $allowsOwn
            ? OwnerTyreLayout::query()
                ->where('owner_user_id', $company->owner_user_id)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->orderBy('name')
                ->get(['id', 'name'])
            : collect();

        $partyOptions = app(PartyOptionQuery::class);

        return [
            'ownershipOptions' => collect($allowedOwnerships)->map(fn (VehicleOwnership $case): array => [
                'value' => $case->value,
                'label' => $case->label(),
            ])->values()->all(),
            'truckTypesAvailable' => $truckTypesAvailable,
            'truckTypes' => $truckTypes->map(fn (OwnerCatalogueItem $item): array => [
                'id' => $item->id,
                'name' => $item->name,
            ])->values()->all(),
            'tyreLayouts' => $tyreLayouts->map(fn (OwnerTyreLayout $item): array => [
                'id' => $item->id,
                'name' => $item->name,
            ])->values()->all(),
            'truckOwners' => $allowsMarket
                ? $partyOptions->forRoles($company, $branch, PartyRoleType::TruckOwner)
                : [],
            'drivers' => $this->capabilities->allowsRead($company, CompanyCapabilities::MASTERS_PARTIES_DRIVER_ROLE)
                ? $partyOptions->forRoles($company, $branch, PartyRoleType::Driver)
                : [],
        ];
    }

    private function authorizeVehicleMutation(
        User $actor,
        Company $company,
        Branch $branch,
        string $permissionKey,
        mixed $ownershipInput = null,
    ): void {
        $permissions = $this->masterPermissions($actor, $company, $branch, $this->access, $this->authorizer);
        if (! ($permissions[$permissionKey] ?? false)) {
            abort(403);
        }

        if ($this->capabilities->allowedVehicleOwnerships($company) === []) {
            abort(403, $this->capabilities->denyMessage($company, CompanyCapabilities::MASTERS_VEHICLES));
        }

        if (is_string($ownershipInput) || is_int($ownershipInput)) {
            $requestedOwnership = VehicleOwnership::tryFrom((string) $ownershipInput);
            if ($requestedOwnership !== null && ! $this->capabilities->allowsVehicleOwnership($company, $requestedOwnership)) {
                $cap = $requestedOwnership === VehicleOwnership::Own
                    ? CompanyCapabilities::VEHICLE_OWNERSHIP_OWN
                    : CompanyCapabilities::VEHICLE_OWNERSHIP_MARKET;
                abort(403, $this->capabilities->denyMessage($company, $cap));
            }
        }
    }

    public function updateOdometer(Request $request, Vehicle $vehicle, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertVehicle($company, $branch, $vehicle);

        $permissions = $this->masterPermissions($actor, $company, $branch, $this->access, $this->authorizer);
        $fleetAccess = app(FleetAssetAccess::class);
        $allowed = $permissions['can_edit']
            || $fleetAccess->hasPermission($actor, $company, $branch, PermissionCodes::FLEET_TYRE_MANAGE)
            || $fleetAccess->hasPermission($actor, $company, $branch, PermissionCodes::FLEET_MAINTENANCE_COMPLETE);

        if (! $allowed) {
            abort(403);
        }

        $data = $request->validate([
            'odometer_km' => ['required', 'numeric', 'min:0'],
            'is_meter_correction' => ['sometimes', 'boolean'],
            'remark' => ['nullable', 'string', 'max:500'],
        ]);

        app(VehicleOdometerService::class)->recordReading(
            company: $company,
            branch: $branch,
            vehicle: $vehicle,
            actor: $actor,
            odometerKm: $data['odometer_km'],
            eventType: ($data['is_meter_correction'] ?? false) ? 'meter_correction' : 'manual_reading',
            sourceType: Vehicle::class,
            sourceId: $vehicle->id,
            isMeterCorrection: (bool) ($data['is_meter_correction'] ?? false),
            remark: $data['remark'] ?? 'Manual odometer update',
        );

        return back()->with('success', "Vehicle odometer updated to {$data['odometer_km']} km.");
    }

    private function assertVehicle(Company $company, Branch $branch, Vehicle $vehicle): void
    {
        if ($vehicle->company_id !== $company->id) {
            abort(404);
        }

        try {
            app(MasterAccess::class)
                ->assertRecordVisibleInBranch($company, $branch, Vehicle::class, $vehicle->id);
        } catch (MasterDomainException) {
            abort(404);
        }
    }

    /**
     * @return array{success: string, warning: string|null}
     */
    private function registerVehicleDocumentsFromVahan(
        Request $request,
        User $actor,
        Company $company,
        Branch $branch,
        Vehicle $vehicle,
    ): array {
        $success = 'Vehicle created.';
        $tgvahanCodes = $request->input('tgvahan_document_types', []);
        if (is_array($tgvahanCodes) && $tgvahanCodes !== []) {
            $result = $this->vahanDocuments->registerForVehicle(
                $actor,
                $company,
                $branch,
                $vehicle,
                array_values(array_map(static fn (mixed $code): string => (string) $code, $tgvahanCodes)),
                'tgvahan',
            );
            if ($result['created'] > 0) {
                $success = 'Vehicle created. Selected Vehicle Documents were added from Telangana VAHAN.';
            }

            return ['success' => $success, 'warning' => $result['warning']];
        }

        $selectedCodes = $request->input('vahan_document_types', []);
        if (! is_array($selectedCodes) || $selectedCodes === []) {
            return ['success' => $success, 'warning' => null];
        }

        $source = $request->input('vahan_lookup_source') === 'vahan05' ? 'vahan05' : 'vahan';
        $result = $this->vahanDocuments->registerForVehicle(
            $actor,
            $company,
            $branch,
            $vehicle,
            array_values(array_map(static fn (mixed $code): string => (string) $code, $selectedCodes)),
            $source,
        );
        if ($result['created'] > 0) {
            $success = 'Vehicle created. Selected Vehicle Documents were added from VAHAN.';
        }

        return ['success' => $success, 'warning' => $result['warning']];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fastagDetails(User $actor, Company $company, Branch $branch, Vehicle $vehicle): ?array
    {
        if (! app(UlipFeatureAvailability::class)->featureAvailable(UlipFeatureAvailability::FEATURE_FASTAG_DETAILS)) {
            return null;
        }

        $payload = app(VehicleFastagService::class)->payloadForVehicle($vehicle);
        if (! app(UlipFeatureAvailability::class)->featureAvailable(UlipFeatureAvailability::FEATURE_TOLL_RATES)) {
            $payload = [...$payload, 'toll_category' => null, 'toll_category_label' => null, 'toll_categories' => []];
        }

        return [
            ...$payload,
            'can_manage' => $this->capabilities->allowsMutate($company, CompanyCapabilities::MASTERS_VEHICLES)
                && app(UlipAccessService::class)->allowsDedicatedApi($actor, 'FASTAG_02', $company, $branch),
        ];
    }

    private function canFetchVehicleDocuments(User $actor, Company $company, Branch $branch): bool
    {
        return $this->capabilities->allowsMutate($company, CompanyCapabilities::VEHICLE_OWNERSHIP_OWN)
            && app(UlipFeatureAvailability::class)->featureAvailable(UlipFeatureAvailability::FEATURE_VAHAN_LOOKUP)
            && $this->vahanDocuments->canManageDocuments($actor, $company, $branch);
    }

    private function canFetchTgvahanDocuments(User $actor, Company $company, Branch $branch): bool
    {
        return $this->capabilities->allowsMutate($company, CompanyCapabilities::VEHICLE_OWNERSHIP_OWN)
            && app(UlipFeatureAvailability::class)->featureAvailable(UlipFeatureAvailability::FEATURE_TGVAHAN_LOOKUP)
            && $this->vahanDocuments->canManageDocuments($actor, $company, $branch);
    }

    private function canFetchVahanChassisDocuments(User $actor, Company $company, Branch $branch): bool
    {
        return $this->capabilities->allowsMutate($company, CompanyCapabilities::VEHICLE_OWNERSHIP_OWN)
            && app(UlipFeatureAvailability::class)->featureAvailable(UlipFeatureAvailability::FEATURE_VAHAN_CHASSIS_LOOKUP)
            && $this->vahanDocuments->canManageDocuments($actor, $company, $branch);
    }
}
