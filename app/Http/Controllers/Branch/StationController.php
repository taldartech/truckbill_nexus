<?php

namespace App\Http\Controllers\Branch;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Geography\Concerns\ResolvesAddressGeography;
use App\Domains\Master\Exceptions\MasterDomainException;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyOptionQuery;
use App\Domains\Master\Station\StationBulkUploadService;
use App\Domains\Master\Station\StationService;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Party;
use App\Models\Station;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class StationController extends Controller
{
    use AuthorizesBranchPanel;
    use ResolvesAddressGeography;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer,
        private readonly StationService $stations,
    ) {}

    public function index(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $permissions = $this->masterPermissions($actor, $company, $branch, $this->access, $this->authorizer);

        try {
            $page = $this->stations->search(
                actor: $actor,
                company: $company,
                branch: $branch,
                query: $request->string('q')->toString() ?: null,
                perPage: min(100, max(1, (int) $request->input('per_page', 15))),
            );
        } catch (MasterDomainException $e) {
            abort(403, $e->getMessage());
        }

        $defaults = $this->stations->effectiveDefaultTransporters(
            $company,
            $branch,
            array_values(array_map(fn (Station $station): string => $station->id, $page->items())),
        );

        return Inertia::render('branch/masters/stations/index', [
            'company' => $this->companyPayload($company),
            'branch' => $this->branchPayload($branch),
            'permissions' => $permissions,
            'canManageOwnerStations' => $permissions['can_create'] || $permissions['can_edit'] || $permissions['can_delete'],
            'canCreateOwnerStations' => $permissions['can_create'],
            'canEditOwnerStations' => $permissions['can_edit'],
            'canDeleteOwnerStations' => $permissions['can_delete'],
            'transporterOptions' => $this->transporterOptions($company, $branch),
            'filters' => ['q' => $request->string('q')->toString()],
            'stations' => [
                'data' => collect($page->items())->map(function (Station $station) use ($defaults): array {
                    return [
                        'id' => $station->id,
                        'name' => $station->name,
                        'state' => $station->state,
                        'city' => $station->city,
                        'is_active' => (bool) $station->is_active,
                        'default_transporter_party_id' => $defaults[$station->id] ?? null,
                    ];
                })->values()->all(),
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'total' => $page->total(),
                ],
            ],
            'links' => [
                'hub' => route('branch.masters.index'),
                'index' => route('branch.stations.index'),
                'store' => route('branch.stations.store'),
                'bulk_upload_template' => $permissions['can_create']
                    ? route('branch.stations.bulk-upload.template', absolute: false)
                    : null,
                'bulk_upload' => $permissions['can_create']
                    ? route('branch.stations.bulk-upload', absolute: false)
                    : null,
            ],
            'bulkUpload' => $permissions['can_create']
                ? app(StationBulkUploadService::class)->fieldGuide()
                : null,
        ]);
    }

    public function bulkUploadTemplate(
        Request $request,
        Company $company,
        Branch $branch,
        StationBulkUploadService $bulkUpload,
    ): \Symfony\Component\HttpFoundation\Response {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $permissions = $this->masterPermissions($actor, $company, $branch, $this->access, $this->authorizer);
        if (! $permissions['can_create']) {
            abort(403, 'Not authorized to create stations.');
        }

        return $bulkUpload->downloadTemplate($company, $branch);
    }

    public function bulkUpload(
        Request $request,
        Company $company,
        Branch $branch,
        StationBulkUploadService $bulkUpload,
    ): JsonResponse {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $permissions = $this->masterPermissions($actor, $company, $branch, $this->access, $this->authorizer);
        if (! $permissions['can_create']) {
            abort(403, 'Not authorized to create stations.');
        }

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

    public function create(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $permissions = $this->masterPermissions($actor, $company, $branch, $this->access, $this->authorizer);

        if (! $permissions['can_create']) {
            abort(403, 'Not authorized to create stations.');
        }

        return redirect()->route('branch.stations.index');
    }

    public function store(Request $request, Company $company, Branch $branch): RedirectResponse|JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            ...$this->geographyValidationRules(true),
            'is_active' => ['sometimes', 'boolean'],
            'default_transporter_party_id' => ['nullable', 'uuid'],
            'default_transporter_scope' => ['nullable', Rule::in(['company', 'branch'])],
            'remark' => ['nullable', 'string', 'max:1000'],
        ]);

        $validated = $this->withResolvedGeography($validated);
        $transporter = $this->resolveDefaultTransporter(
            $company,
            $validated['default_transporter_party_id'] ?? null,
            'default_transporter_party_id',
        );

        try {
            $station = $this->stations->create($actor, $company, $validated, $validated['remark'] ?? 'Create station');
            if ($transporter !== null) {
                $scopeBranch = ($validated['default_transporter_scope'] ?? 'company') === 'branch' ? $branch : null;
                $this->stations->setDefaultTransporter(
                    $actor,
                    $station,
                    $company,
                    $scopeBranch,
                    $transporter,
                    $validated['remark'] ?? 'Set station default transporter',
                );
            }
        } catch (MasterDomainException $e) {
            abort(403, $e->getMessage());
        }

        if ($request->expectsJson()) {
            return response()->json([
                'data' => [
                    'id' => $station->id,
                    'name' => $station->name,
                    'default_transporter_party_id' => $transporter?->id,
                ],
            ], 201);
        }

        return redirect()
            ->route('branch.stations.show', [$station])
            ->with('success', 'Station created.');
    }

    public function show(Request $request, Station $station, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertStationVisible($company, $station);
        $permissions = $this->masterPermissions($actor, $company, $branch, $this->access, $this->authorizer);

        try {
            $this->stations->search($actor, $company, $branch, perPage: 1);
        } catch (MasterDomainException $e) {
            abort(403, $e->getMessage());
        }

        $defaultTransporterPartyId = $this->stations->effectiveDefaultTransporter($company, $branch, $station);
        $defaultTransporterPartyName = $defaultTransporterPartyId !== null
            ? Party::query()->where('company_id', $company->id)->whereKey($defaultTransporterPartyId)->value('name')
            : null;

        return Inertia::render('branch/masters/stations/show', [
            'company' => $this->companyPayload($company),
            'branch' => $this->branchPayload($branch),
            'permissions' => $permissions,
            'canManageOwnerStations' => $permissions['can_create'] || $permissions['can_edit'] || $permissions['can_delete'],
            'canCreateOwnerStations' => $permissions['can_create'],
            'canEditOwnerStations' => $permissions['can_edit'],
            'canDeleteOwnerStations' => $permissions['can_delete'],
            'transporterOptions' => $this->transporterOptions($company, $branch),
            'station' => [
                'id' => $station->id,
                'name' => $station->name,
                'state' => $station->state,
                'state_id' => $station->state_id,
                'city' => $station->city,
                'city_id' => $station->city_id,
                'is_active' => (bool) $station->is_active,
                'default_transporter_party_id' => $defaultTransporterPartyId,
                'default_transporter_party_name' => $defaultTransporterPartyName,
            ],
            'links' => [
                'hub' => route('branch.masters.index'),
                'index' => route('branch.stations.index'),
                'edit' => route('branch.stations.edit', [$station]),
                'update' => route('branch.stations.update', [$station]),
                'destroy' => route('branch.stations.destroy', [$station]),
                'set_default_transporter' => route('branch.stations.default-transporter', [$station]),
            ],
        ]);
    }

    public function edit(Request $request, Station $station, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertStationVisible($company, $station);
        $permissions = $this->masterPermissions($actor, $company, $branch, $this->access, $this->authorizer);

        if (! $permissions['can_edit']) {
            abort(403, 'Not authorized to edit stations.');
        }

        return Inertia::render('branch/masters/stations/form', [
            'company' => $this->companyPayload($company),
            'branch' => $this->branchPayload($branch),
            'permissions' => $permissions,
            'transporterOptions' => $this->transporterOptions($company, $branch),
            'mode' => 'edit',
            'station' => [
                'id' => $station->id,
                'name' => $station->name,
                'state' => $station->state,
                'state_id' => $station->state_id,
                'city' => $station->city,
                'city_id' => $station->city_id,
                'is_active' => (bool) $station->is_active,
                'default_transporter_party_id' => $this->stations->effectiveDefaultTransporter($company, $branch, $station),
            ],
            'links' => [
                'hub' => route('branch.masters.index'),
                'index' => route('branch.stations.index'),
                'show' => route('branch.stations.show', [$station]),
                'update' => route('branch.stations.update', [$station]),
            ],
        ]);
    }

    public function update(Request $request, Station $station, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertStationVisible($company, $station);

        $geoRules = $this->geographyValidationRules(true);
        if ($station->state_id !== null && $station->city_id !== null) {
            foreach ($geoRules as $field => $rules) {
                $geoRules[$field] = ['sometimes', ...$rules];
            }
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            ...$geoRules,
            'is_active' => ['sometimes', 'boolean'],
            'default_transporter_party_id' => ['nullable', 'uuid'],
            'default_transporter_scope' => ['nullable', Rule::in(['company', 'branch'])],
            'remark' => ['required', 'string', 'max:1000'],
        ]);
        $validated = $this->withResolvedGeography($validated);
        $hasDefaultTransporter = array_key_exists('default_transporter_party_id', $validated);
        $transporter = $hasDefaultTransporter
            ? $this->resolveDefaultTransporter(
                $company,
                $validated['default_transporter_party_id'] ?? null,
                'default_transporter_party_id',
            )
            : null;

        try {
            $this->stations->update($actor, $station, $company, $validated, $validated['remark']);
            if ($hasDefaultTransporter) {
                $scopeBranch = ($validated['default_transporter_scope'] ?? 'company') === 'branch' ? $branch : null;
                $this->stations->setDefaultTransporter(
                    $actor,
                    $station,
                    $company,
                    $scopeBranch,
                    $transporter,
                    $validated['remark'],
                );
            }
        } catch (MasterDomainException $e) {
            abort(403, $e->getMessage());
        }

        return redirect()
            ->route('branch.stations.show', [$station])
            ->with('success', 'Station updated.');
    }

    public function destroy(Request $request, Station $station, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertStationVisible($company, $station);

        $validated = $request->validate([
            'remark' => ['required', 'string', 'max:1000'],
        ]);

        try {
            $this->stations->softDelete($actor, $station, $company, $validated['remark']);
        } catch (MasterDomainException $e) {
            abort(403, $e->getMessage());
        }

        return redirect()
            ->route('branch.stations.index')
            ->with('success', 'Station deleted.');
    }

    public function setDefaultTransporter(Request $request, Station $station, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertStationVisible($company, $station);

        $validated = $request->validate([
            'transporter_party_id' => ['nullable', 'uuid'],
            'scope' => ['required', Rule::in(['company', 'branch'])],
            'remark' => ['required', 'string', 'max:1000'],
        ]);

        $transporter = $this->resolveDefaultTransporter(
            $company,
            $validated['transporter_party_id'] ?? null,
            'transporter_party_id',
        );

        $scopeBranch = $validated['scope'] === 'branch' ? $branch : null;

        try {
            $this->stations->setDefaultTransporter(
                $actor,
                $station,
                $company,
                $scopeBranch,
                $transporter,
                $validated['remark'],
            );
        } catch (MasterDomainException $e) {
            abort(403, $e->getMessage());
        }

        return back()->with('success', 'Default transporter updated.');
    }

    private function assertStationVisible(Company $company, Station $station): void
    {
        if ((int) $station->owner_user_id !== (int) $company->owner_user_id) {
            abort(404);
        }
    }

    private function resolveDefaultTransporter(Company $company, ?string $partyId, string $errorField): ?Party
    {
        if (! filled($partyId)) {
            return null;
        }

        $party = Party::query()
            ->where('company_id', $company->id)
            ->whereKey((string) $partyId)
            ->whereNull('deleted_at')
            ->first();

        if ($party === null) {
            throw ValidationException::withMessages([
                $errorField => 'Selected transporter party does not belong to this company.',
            ]);
        }

        return $party;
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    private function transporterOptions(Company $company, Branch $branch): array
    {
        return array_map(
            static fn (array $option): array => [
                'id' => (string) $option['id'],
                'name' => (string) $option['name'],
            ],
            app(PartyOptionQuery::class)->forRoles(
                company: $company,
                branch: $branch,
                roles: [PartyRoleType::Transporter],
                limit: 100,
            ),
        );
    }
}
