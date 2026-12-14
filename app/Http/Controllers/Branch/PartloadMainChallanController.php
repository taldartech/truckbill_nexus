<?php

namespace App\Http\Controllers\Branch;

use App\Domains\Communications\DocumentCommunicationSummaryService;
use App\Domains\Company\CompanyAccessService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyOptionQuery;
use App\Domains\Master\Vehicle\VehicleOptionQuery;
use App\Domains\Partload\Challan\PartloadChallanService;
use App\Domains\Partload\Enums\PartloadMainChallanStatus;
use App\Domains\Partload\Exceptions\PartloadAuthorizationException;
use App\Domains\Partload\Exceptions\PartloadConflictException;
use App\Domains\Partload\Exceptions\PartloadDomainException;
use App\Domains\Partload\MainChallan\PartloadMainChallanService;
use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Branch\Concerns\ResolvesBranchPrintTemplate;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\PartloadChallan;
use App\Models\PartloadMainChallan;
use App\Models\Station;
use App\Models\User;
use App\Support\Presentation\FreightAmountPresentation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PartloadMainChallanController extends Controller
{
    use AuthorizesBranchPanel;
    use ResolvesBranchPrintTemplate;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer,
        private readonly PartloadMainChallanService $mainChallans,
        private readonly PartyOptionQuery $partyOptions = new PartyOptionQuery,
        private readonly VehicleOptionQuery $vehicleOptions = new VehicleOptionQuery,
        private readonly FreightAmountPresentation $freightPresentation = new FreightAmountPresentation,
    ) {}

    public function index(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_CHALLAN_VIEW);
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        $search = $request->string('search')->toString() ?: null;
        $fromDate = $request->string('from_date')->toString() ?: null;
        $toDate = $request->string('to_date')->toString() ?: null;
        $vehicleId = $request->string('vehicle_id')->toString() ?: null;
        $fromStationId = $request->string('from_station_id')->toString() ?: null;

        if (! $request->hasAny(['from_date', 'to_date', 'search', 'status', 'vehicle_id', 'from_station_id', 'all_dates'])) {
            $fromDate = now()->startOfMonth()->toDateString();
            $toDate = now()->endOfMonth()->toDateString();
        }

        $page = $this->mainChallans->search(
            company: $company,
            branch: $branch,
            status: $request->string('status')->toString() ?: null,
            perPage: min(100, max(1, (int) $request->input('per_page', 15))),
            search: $search,
            fromDate: $fromDate,
            toDate: $toDate,
            vehicleId: $vehicleId,
            fromStationId: $fromStationId,
        );

        $capabilities = app(CompanyCapabilityResolver::class);

        return Inertia::render('partload/main-challans/index', [
            'filters' => [
                'status' => $request->string('status')->toString(),
                'search' => $search ?? '',
                'from_date' => $fromDate ?? '',
                'to_date' => $toDate ?? '',
                'vehicle_id' => $vehicleId ?? '',
                'from_station_id' => $fromStationId ?? '',
            ],
            'filterOptions' => [
                'vehicles' => $this->vehicleOptions->forBranch(
                    $company,
                    $branch,
                    ownerships: $capabilities->allowedVehicleOwnerships($company, forMutation: false),
                ),
                'stations' => Station::query()
                    ->whereNull('deleted_at')
                    ->where('is_active', true)
                    ->where('owner_user_id', $company->owner_user_id)
                    ->orderBy('name')
                    ->limit(200)
                    ->get(['id', 'name'])
                    ->map(fn (Station $s): array => ['id' => $s->id, 'name' => $s->name])
                    ->values()
                    ->all(),
            ],
            'permissions' => $this->permissions($actor, $company, $branch, $maySeeFreight),
            'urls' => [
                'index' => route('branch.partload.main-challans.index', absolute: false),
                'create' => route('branch.partload.main-challans.create', absolute: false),
                'vehicles_options' => route('branch.vehicles.options', absolute: false),
            ],
            'statusOptions' => collect(PartloadMainChallanStatus::cases())->map(fn (PartloadMainChallanStatus $status): array => [
                'value' => $status->value,
                'label' => $status->label(),
            ])->values()->all(),
            'mainChallans' => [
                'data' => collect($page->items())->map(fn (PartloadMainChallan $main): array => $this->listRow($main, $maySeeFreight))->values()->all(),
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'total' => $page->total(),
                    'per_page' => $page->perPage(),
                ],
            ],
        ]);
    }

    public function create(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_CHALLAN_CREATE);
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        $eligible = $this->mainChallans->eligibleChallans($company, $branch);
        $preselectChallanId = $request->string('partload_challan_id')->toString() ?: null;
        $selectedChallanIds = [];
        if (
            $preselectChallanId !== null
            && $eligible->contains('id', $preselectChallanId)
        ) {
            $selectedChallanIds = [$preselectChallanId];
        }

        $capabilities = app(CompanyCapabilityResolver::class);

        return Inertia::render('partload/main-challans/create', [
            'selectedChallanIds' => $selectedChallanIds,
            'eligibleChallans' => $eligible
                ->map(fn (PartloadChallan $challan): array => $this->presentEligibleChallan($challan, $maySeeFreight))
                ->values()
                ->all(),
            'stationOptions' => Station::query()
                ->whereNull('deleted_at')
                ->where('is_active', true)
                ->where('owner_user_id', $company->owner_user_id)
                ->orderBy('name')
                ->limit(200)
                ->get(['id', 'name', 'city', 'state'])
                ->map(fn (Station $station): array => [
                    'id' => $station->id,
                    'name' => $station->name,
                    'city' => $station->city,
                    'state' => $station->state,
                ])->values()->all(),
            'vehicleOptions' => $this->vehicleOptions->forBranch(
                $company,
                $branch,
                ownerships: $capabilities->allowedVehicleOwnerships($company, forMutation: false),
            ),
            'driverOptions' => $this->partyOptions->forRoles($company, $branch, PartyRoleType::Driver),
            'toAccountPartyOptions' => $this->partyOptions->forRoles($company, $branch, [
                PartyRoleType::Transporter,
                PartyRoleType::Customer,
                PartyRoleType::GeneralVendor,
            ]),
            'permissions' => array_merge($this->permissions($actor, $company, $branch, $maySeeFreight), [
                'can_create_masters' => $this->masterPermissions(
                    $actor,
                    $company,
                    $branch,
                    $this->access,
                    $this->authorizer,
                )['can_create'],
                'can_quick_create_stations' => $this->masterPermissions($actor, $company, $branch, $this->access, $this->authorizer)['can_create'],
                'allowed_vehicle_ownerships' => array_map(
                    static fn ($ownership): string => $ownership->value,
                    $capabilities->allowedVehicleOwnerships($company, forMutation: true),
                ),
            ]),
            'urls' => [
                'store' => route('branch.partload.main-challans.store', absolute: false),
                'index' => route('branch.partload.main-challans.index', absolute: false),
                'stations_store' => route('branch.stations.store', absolute: false),
                'vehicles_store' => route('branch.vehicles.store', absolute: false),
                'vehicles_options' => route('branch.vehicles.options', absolute: false),
                'parties_store' => route('branch.parties.store', absolute: false),
                'parties_options' => route('branch.parties.options', absolute: false),
            ],
        ]);
    }

    public function store(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $validated = $request->validate([
            'main_challan_date' => ['nullable', 'date'],
            'from_station_id' => ['required', 'uuid'],
            'to_station_id' => ['required', 'uuid', 'different:from_station_id'],
            'vehicle_id' => ['required', 'uuid'],
            'driver_party_id' => ['required', 'uuid'],
            'partload_challan_ids' => ['required', 'array', 'min:1'],
            'partload_challan_ids.*' => ['uuid'],
            'truck_freight' => ['nullable', 'numeric', 'min:0'],
            'labour_charge' => ['nullable', 'numeric', 'min:0'],
            'kat' => ['nullable', 'numeric', 'min:0'],
            'home_delivery_charge' => ['nullable', 'numeric', 'min:0'],
            'other_charge' => ['nullable', 'numeric', 'min:0'],
            'cash_received' => ['nullable', 'numeric', 'min:0'],
            'cash_paid' => ['nullable', 'numeric', 'min:0'],
            'crossing_freight' => ['nullable', 'numeric', 'min:0'],
            'cartage_dalali_pf' => ['nullable', 'numeric', 'min:0'],
            'gst_amount' => ['nullable', 'numeric', 'min:0'],
            'to_account_party_id' => ['nullable', 'uuid'],
            'remark' => ['nullable', 'string', 'max:2000'],
            'dispatch' => ['sometimes', 'boolean'],
        ]);

        try {
            $main = $this->mainChallans->create($company, $branch, $actor, $validated);
        } catch (PartloadAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (PartloadConflictException $e) {
            throw ValidationException::withMessages(['partload_challan_ids' => $e->getMessage()]);
        } catch (PartloadDomainException $e) {
            throw ValidationException::withMessages(['main_challan' => $e->getMessage()]);
        }

        return redirect()
            ->route('branch.partload.main-challans.show', $main)
            ->with('success', 'Main Challan '.$main->main_challan_number.' created.');
    }

    public function edit(Request $request, PartloadMainChallan $partloadMainChallan, Company $company, Branch $branch): Response|RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_CHALLAN_CREATE);
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        $main = $this->mainChallans->findForBranch($company, $branch, $partloadMainChallan->id);
        $main->loadMissing(['toAccountParty']);
        if ($main->status !== PartloadMainChallanStatus::Created) {
            return redirect()
                ->route('branch.partload.main-challans.show', $main)
                ->with('error', 'Only Created Main Challans can be edited.');
        }

        $eligible = $this->mainChallans->eligibleChallans($company, $branch);
        $attached = $main->lines
            ->map(fn ($line) => $line->challan)
            ->filter(fn ($challan): bool => $challan instanceof PartloadChallan)
            ->values();
        $mergedChallans = $attached->concat($eligible)->unique('id')->values();
        $capabilities = app(CompanyCapabilityResolver::class);

        return Inertia::render('partload/main-challans/edit', [
            'mainChallan' => $this->detailPayload($main, $maySeeFreight),
            'selectedChallanIds' => $main->lines->pluck('partload_challan_id')->values()->all(),
            'eligibleChallans' => $mergedChallans
                ->map(fn (PartloadChallan $challan): array => $this->presentEligibleChallan($challan, $maySeeFreight))
                ->values()
                ->all(),
            'stationOptions' => Station::query()
                ->whereNull('deleted_at')
                ->where('is_active', true)
                ->where('owner_user_id', $company->owner_user_id)
                ->orderBy('name')
                ->limit(200)
                ->get(['id', 'name', 'city', 'state'])
                ->map(fn (Station $s): array => [
                    'id' => $s->id,
                    'name' => $s->name,
                    'city' => $s->city,
                    'state' => $s->state,
                ])->values()->all(),
            'vehicleOptions' => $this->vehicleOptions->forBranch(
                $company,
                $branch,
                ownerships: $capabilities->allowedVehicleOwnerships($company, forMutation: false),
            ),
            'driverOptions' => $this->partyOptions->forRoles($company, $branch, PartyRoleType::Driver),
            'toAccountPartyOptions' => $this->partyOptions->forRoles($company, $branch, [
                PartyRoleType::Transporter,
                PartyRoleType::Customer,
                PartyRoleType::GeneralVendor,
            ]),
            'permissions' => array_merge($this->permissions($actor, $company, $branch, $maySeeFreight), [
                'can_create_masters' => $this->masterPermissions(
                    $actor,
                    $company,
                    $branch,
                    $this->access,
                    $this->authorizer,
                )['can_create'],
                'can_quick_create_stations' => $this->masterPermissions($actor, $company, $branch, $this->access, $this->authorizer)['can_create'],
                'allowed_vehicle_ownerships' => array_map(
                    static fn ($ownership): string => $ownership->value,
                    $capabilities->allowedVehicleOwnerships($company, forMutation: true),
                ),
            ]),
            'urls' => [
                'update' => route('branch.partload.main-challans.update', $main, absolute: false),
                'show' => route('branch.partload.main-challans.show', $main, absolute: false),
                'index' => route('branch.partload.main-challans.index', absolute: false),
                'stations_store' => route('branch.stations.store', absolute: false),
                'vehicles_store' => route('branch.vehicles.store', absolute: false),
                'vehicles_options' => route('branch.vehicles.options', absolute: false),
                'parties_store' => route('branch.parties.store', absolute: false),
                'parties_options' => route('branch.parties.options', absolute: false),
            ],
        ]);
    }

    public function update(Request $request, PartloadMainChallan $partloadMainChallan, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $main = $this->mainChallans->findForBranch($company, $branch, $partloadMainChallan->id);
        $main->loadMissing(['toAccountParty']);

        $validated = $request->validate([
            'main_challan_date' => ['nullable', 'date'],
            'from_station_id' => ['required', 'uuid'],
            'to_station_id' => ['required', 'uuid', 'different:from_station_id'],
            'vehicle_id' => ['required', 'uuid'],
            'driver_party_id' => ['required', 'uuid'],
            'partload_challan_ids' => ['required', 'array', 'min:1'],
            'partload_challan_ids.*' => ['uuid'],
            'truck_freight' => ['nullable', 'numeric', 'min:0'],
            'labour_charge' => ['nullable', 'numeric', 'min:0'],
            'kat' => ['nullable', 'numeric', 'min:0'],
            'home_delivery_charge' => ['nullable', 'numeric', 'min:0'],
            'other_charge' => ['nullable', 'numeric', 'min:0'],
            'cash_received' => ['nullable', 'numeric', 'min:0'],
            'cash_paid' => ['nullable', 'numeric', 'min:0'],
            'crossing_freight' => ['nullable', 'numeric', 'min:0'],
            'cartage_dalali_pf' => ['nullable', 'numeric', 'min:0'],
            'gst_amount' => ['nullable', 'numeric', 'min:0'],
            'to_account_party_id' => ['nullable', 'uuid'],
            'remark' => ['nullable', 'string', 'max:2000'],
            'dispatch' => ['sometimes', 'boolean'],
        ]);

        try {
            $updated = $this->mainChallans->update($main, $actor, $validated);
        } catch (PartloadAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (PartloadConflictException $e) {
            throw ValidationException::withMessages(['partload_challan_ids' => $e->getMessage()]);
        } catch (PartloadDomainException $e) {
            throw ValidationException::withMessages(['main_challan' => $e->getMessage()]);
        }

        return redirect()
            ->route('branch.partload.main-challans.show', $updated)
            ->with('success', 'Main Challan '.$updated->main_challan_number.' updated.');
    }

    public function show(Request $request, PartloadMainChallan $partloadMainChallan, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_CHALLAN_VIEW);
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        $main = $this->mainChallans->findForBranch($company, $branch, $partloadMainChallan->id);
        $main->loadMissing(['toAccountParty']);
        $main->loadMissing(['driver']);

        return Inertia::render('partload/main-challans/show', [
            'permissions' => $this->permissions($actor, $company, $branch, $maySeeFreight),
            'mainChallan' => $this->detailPayload($main, $maySeeFreight),
            'urls' => [
                'index' => route('branch.partload.main-challans.index', absolute: false),
                'edit' => $main->status === PartloadMainChallanStatus::Created
                    ? route('branch.partload.main-challans.edit', $main, absolute: false)
                    : null,
                'print' => route('branch.partload.main-challans.print', $main, absolute: false),
                'dispatch' => null,
                'cancel' => $main->status === PartloadMainChallanStatus::Created
                    ? route('branch.partload.main-challans.cancel', $main, absolute: false)
                    : null,
            ],
            'communication' => app(DocumentCommunicationSummaryService::class)->forSubject(
                actor: $actor,
                company: $company,
                branch: $branch,
                subjectType: 'partload_main_challan',
                subjectId: $main->id,
                documentLabel: 'Main Challan '.$main->main_challan_number,
                eventCode: 'partload.challan.created',
                candidateRecipients: [
                    ['role' => 'driver', 'label' => 'Driver', 'party' => $main->driver],
                ],
            ),
        ]);
    }

    public function print(Request $request, PartloadMainChallan $partloadMainChallan, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_CHALLAN_VIEW);
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        $main = $this->mainChallans->findForBranch($company, $branch, $partloadMainChallan->id);

        return $this->renderPrintPage(
            'partload/main-challans/print',
            $company,
            $branch,
            PrintDocumentType::MainChallan,
            [
                'company' => [
                    'id' => $company->id,
                    'name' => $company->name,
                    'gstin' => $company->gstin,
                    'registered_address' => $company->registered_address,
                    'mobile' => $company->mobile,
                    'logo_url' => $company->logo_file_id !== null
                        ? route('branch.company.logo', absolute: false)
                        : null,
                    'signature_url' => $company->signature_file_id !== null
                        ? route('branch.company.signature', absolute: false)
                        : null,
                ],
                'branch' => [
                    'id' => $branch->id,
                    'name' => $branch->name,
                    'address' => implode(', ', array_filter([$branch->address, $branch->city, $branch->state, $branch->pin])),
                    'contact_number' => $branch->contact_number,
                ],
                'permissions' => [
                    'can_view_freight' => $maySeeFreight,
                ],
                'mainChallan' => $this->printPresentation($main, $maySeeFreight),
                'urls' => [
                    'show' => route('branch.partload.main-challans.show', $main, absolute: false),
                    'pdf' => route('branch.documents.pdf', ['partload_main_challan', $main->id], absolute: false),
                ],
            ],
        );
    }

    public function dispatch(Request $request, PartloadMainChallan $partloadMainChallan, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        try {
            $main = $this->mainChallans->dispatch(
                $this->mainChallans->findForBranch($company, $branch, $partloadMainChallan->id),
                $actor,
            );
        } catch (PartloadAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (PartloadConflictException $e) {
            throw ValidationException::withMessages(['main_challan' => $e->getMessage()]);
        }

        return redirect()
            ->route('branch.partload.main-challans.show', $main)
            ->with('success', 'Main Challan dispatched.');
    }

    public function cancel(Request $request, PartloadMainChallan $partloadMainChallan, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $validated = $request->validate([
            'cancellation_remark' => ['required', 'string', 'max:2000'],
        ]);

        try {
            $main = $this->mainChallans->cancel(
                $this->mainChallans->findForBranch($company, $branch, $partloadMainChallan->id),
                $actor,
                $validated['cancellation_remark'],
            );
        } catch (PartloadAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (PartloadConflictException $e) {
            throw ValidationException::withMessages(['cancellation_remark' => $e->getMessage()]);
        }

        return redirect()
            ->route('branch.partload.main-challans.show', $main)
            ->with('success', 'Main Challan cancelled.');
    }

    /**
     * @return array<string, mixed>
     */
    private function listRow(PartloadMainChallan $main, bool $maySeeFreight): array
    {
        return [
            'id' => $main->id,
            'main_challan_number' => $main->main_challan_number,
            'main_challan_date' => $main->main_challan_date?->toDateString(),
            'status' => $main->status->value,
            'status_label' => $main->status->label(),
            'from_station_name' => $main->fromStation?->name,
            'to_station_name' => $main->toStation?->name,
            'to_account_party_name' => $main->toAccountParty?->name,
            'prepared_by' => $main->created_by_user_id ? User::query()->whereKey($main->created_by_user_id)->value('name') : null,
            'vehicle_registration' => $main->vehicle?->registration_number,
            'driver_name' => $main->driver?->name,
            'challan_count' => $main->lines->count(),
            'total_amount' => $this->freightPresentation->presentAmount($main->total_amount, $maySeeFreight),
            'urls' => [
                'show' => route('branch.partload.main-challans.show', $main, absolute: false),
                'edit' => $main->status === PartloadMainChallanStatus::Created
                    ? route('branch.partload.main-challans.edit', $main, absolute: false)
                    : null,
                'print' => route('branch.partload.main-challans.print', $main, absolute: false),
                'cancel' => $main->status === PartloadMainChallanStatus::Created
                    ? route('branch.partload.main-challans.cancel', $main, absolute: false)
                    : null,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * @return array<string, mixed>
     */
    private function presentEligibleChallan(PartloadChallan $challan, bool $maySeeFreight): array
    {
        $crossingFreight = app(PartloadChallanService::class)->resolvedCrossingFreight($challan);

        return [
            'id' => $challan->id,
            'challan_number' => $challan->challan_number,
            'challan_date' => $challan->challan_date?->toDateString(),
            'from_station_name' => $challan->fromStation?->name,
            'to_station_name' => $challan->toStation?->name,
            'vehicle_registration' => $challan->vehicle?->registration_number,
            'total_packages' => (string) $challan->total_packages,
            'total_weight_kg' => (string) $challan->total_weight_kg,
            'to_pay_amount' => $this->freightPresentation->presentAmount($challan->to_pay_amount, $maySeeFreight),
            'paid_amount' => $this->freightPresentation->presentAmount($challan->paid_amount, $maySeeFreight),
            'total_amount' => $this->freightPresentation->presentAmount($challan->total_amount, $maySeeFreight),
            'crossing_freight' => $this->freightPresentation->presentAmount($crossingFreight, $maySeeFreight),
            'cartage_dalali_pf' => $this->freightPresentation->presentAmount($challan->cartage_dalali_pf, $maySeeFreight),
            'labour_charge' => $this->freightPresentation->presentAmount($challan->labour_charge, $maySeeFreight),
            'kat' => $this->freightPresentation->presentAmount($challan->kat, $maySeeFreight),
            'home_delivery_charge' => $this->freightPresentation->presentAmount($challan->home_delivery_charge, $maySeeFreight),
            'truck_freight' => $this->freightPresentation->presentAmount($challan->truck_freight, $maySeeFreight),
            'cash_received' => $this->freightPresentation->presentAmount($challan->cash_received, $maySeeFreight),
            'cash_paid' => $this->freightPresentation->presentAmount($challan->cash_payment, $maySeeFreight),
            'gst_amount' => $this->freightPresentation->presentAmount($challan->gst_amount, $maySeeFreight),
        ];
    }

    /**
     * Print omits To Account and Cr/Dr settlement fields removed from the Main Challan print view.
     * Show and edit keep the operational settlement party name.
     *
     * @return array<string, mixed>
     */
    private function printPresentation(PartloadMainChallan $main, bool $maySeeFreight): array
    {
        $payload = $this->detailPayload($main, $maySeeFreight);
        unset(
            $payload['to_account_party_id'],
            $payload['to_account_party_name'],
            $payload['total_balance_type'],
            $payload['dr_cr_label'],
            $payload['net_settlement_amount'],
        );

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function detailPayload(PartloadMainChallan $main, bool $maySeeFreight): array
    {
        $main->loadMissing('creator');
        $totalAmountRaw = number_format((float) $main->total_amount, 2, '.', '');
        $totalBalanceType = bccomp($totalAmountRaw, '0.00', 2) >= 0 ? 'Dr' : 'Cr';

        return [
            'id' => $main->id,
            'main_challan_number' => $main->main_challan_number,
            'main_challan_date' => $main->main_challan_date?->toDateString(),
            'status' => $main->status->value,
            'status_label' => $main->status->label(),
            'from_station_id' => $main->from_station_id,
            'to_station_id' => $main->to_station_id,
            'vehicle_id' => $main->vehicle_id,
            'driver_party_id' => $main->driver_party_id,
            'from_station_name' => $main->fromStation?->name,
            'to_station_name' => $main->toStation?->name,
            'to_account_party_id' => $main->to_account_party_id,
            'to_account_party_name' => $main->toAccountParty?->name,
            'total_balance_type' => $totalBalanceType,
            'dr_cr_label' => $totalBalanceType,
            'prepared_by' => $main->created_by_user_id ? User::query()->whereKey($main->created_by_user_id)->value('name') : null,
            'vehicle_registration' => $main->vehicle?->registration_number,
            'driver_name' => $main->driver?->name,
            'ownership_mode' => $main->ownership_mode->value,
            'truck_freight' => $this->freightPresentation->presentAmount($main->truck_freight, $maySeeFreight),
            'labour_charge' => $this->freightPresentation->presentAmount($main->labour_charge, $maySeeFreight),
            'kat' => $this->freightPresentation->presentAmount($main->kat, $maySeeFreight),
            'home_delivery_charge' => $this->freightPresentation->presentAmount($main->home_delivery_charge, $maySeeFreight),
            'other_charge' => $this->freightPresentation->presentAmount($main->other_charge, $maySeeFreight),
            'cash_received' => $this->freightPresentation->presentAmount($main->cash_received, $maySeeFreight),
            'cash_paid' => $this->freightPresentation->presentAmount($main->cash_paid, $maySeeFreight),
            'crossing_freight' => $this->freightPresentation->presentAmount($main->crossing_freight, $maySeeFreight),
            'cartage_dalali_pf' => $this->freightPresentation->presentAmount($main->cartage_dalali_pf, $maySeeFreight),
            'gst_amount' => $this->freightPresentation->presentAmount($main->gst_amount, $maySeeFreight),
            'total_packages' => (string) $main->total_packages,
            'total_weight_kg' => (string) $main->total_weight_kg,
            'to_pay_amount' => $this->freightPresentation->presentAmount($main->to_pay_amount, $maySeeFreight),
            'paid_amount' => $this->freightPresentation->presentAmount($main->paid_amount, $maySeeFreight),
            'total_amount' => $this->freightPresentation->presentAmount($main->total_amount, $maySeeFreight),
            'remark' => $main->remark,
            'created_by_name' => $main->creator?->name,
            'lines' => $main->lines->map(fn ($line): array => [
                'id' => $line->id,
                'challan_id' => $line->partload_challan_id,
                'challan_number' => $line->challan?->challan_number,
                'challan_date' => $line->challan?->challan_date?->toDateString(),
                'challan_status' => $line->challan?->status?->value,
                'challan_status_label' => $line->challan?->status?->label(),
                'from_station_name' => $line->challan?->fromStation?->name,
                'to_station_name' => $line->challan?->toStation?->name,
                'vehicle_registration' => $line->challan?->vehicle?->registration_number,
                'total_packages' => (string) ($line->challan->total_packages ?? '0'),
                'total_weight_kg' => (string) ($line->challan->total_weight_kg ?? '0'),
                'paid_amount' => $this->freightPresentation->presentAmount($line->challan->paid_amount ?? '0.00', $maySeeFreight),
                'to_pay_amount' => $this->freightPresentation->presentAmount($line->challan->to_pay_amount ?? '0.00', $maySeeFreight),
                'labour_charge' => $this->freightPresentation->presentAmount($line->challan->labour_charge ?? '0.00', $maySeeFreight),
                'kat' => $this->freightPresentation->presentAmount($line->challan->kat ?? '0.00', $maySeeFreight),
                'home_delivery_charge' => $this->freightPresentation->presentAmount($line->challan->home_delivery_charge ?? '0.00', $maySeeFreight),
                'crossing_freight' => $this->freightPresentation->presentAmount($line->challan->crossing_freight ?? '0.00', $maySeeFreight),
                'truck_freight' => $this->freightPresentation->presentAmount($line->challan->truck_freight ?? '0.00', $maySeeFreight),
                'total_amount' => $this->freightPresentation->presentAmount($line->challan->total_amount ?? '0.00', $maySeeFreight),
                'urls' => [
                    'show' => $line->challan
                        ? route('branch.partload.challans.show', $line->challan, absolute: false)
                        : null,
                ],
            ])->values()->all(),
        ];
    }

    /**
     * @return array{can_create: bool, can_edit: bool, can_dispatch: bool, can_cancel: bool, can_view_freight: bool}
     */
    private function permissions(User $actor, Company $company, Branch $branch, bool $maySeeFreight): array
    {
        $owner = (int) $actor->id === (int) $company->owner_user_id;

        return [
            'can_create' => $owner || $this->authorizer->allowsCustomer($actor, PermissionCodes::PARTLOAD_CHALLAN_CREATE, $company, $branch),
            'can_edit' => $owner || $this->authorizer->allowsCustomer($actor, PermissionCodes::PARTLOAD_CHALLAN_CREATE, $company, $branch),
            'can_dispatch' => $owner || $this->authorizer->allowsCustomer($actor, PermissionCodes::PARTLOAD_CHALLAN_DISPATCH, $company, $branch),
            'can_cancel' => $owner || $this->authorizer->allowsCustomer($actor, PermissionCodes::PARTLOAD_CHALLAN_CANCEL, $company, $branch),
            'can_view_freight' => $maySeeFreight,
        ];
    }

    private function assertPermission(User $actor, Company $company, Branch $branch, string $code): void
    {
        if ((int) $actor->id === (int) $company->owner_user_id) {
            return;
        }

        if (! $this->authorizer->allowsCustomer($actor, $code, $company, $branch)) {
            abort(403);
        }
    }
}
