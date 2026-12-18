<?php

namespace App\Http\Controllers\Branch;

use App\Domains\Communications\DocumentCommunicationSummaryService;
use App\Domains\Company\CompanyAccessService;
use App\Domains\Consignment\BiltyPrintConfig;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyOptionQuery;
use App\Domains\Master\Vehicle\VehicleOptionQuery;
use App\Domains\Partload\Challan\PartloadChallanService;
use App\Domains\Partload\Enums\PartloadChallanStatus;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\Exceptions\PartloadAuthorizationException;
use App\Domains\Partload\Exceptions\PartloadConflictException;
use App\Domains\Partload\Exceptions\PartloadDomainException;
use App\Domains\Partload\PartloadPrimaryOperationResolver;
use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Tax\EffectiveGstConfigurationResolver;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Branch\Concerns\ResolvesBranchPrintTemplate;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\PartloadChallan;
use App\Models\PartloadChallanLine;
use App\Models\PartloadInwardLine;
use App\Models\Station;
use App\Models\User;
use App\Support\Money\DecimalMoney;
use App\Support\Presentation\FreightAmountPresentation;
use Carbon\CarbonInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PartloadChallanController extends Controller
{
    use AuthorizesBranchPanel;
    use ResolvesBranchPrintTemplate;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer,
        private readonly PartloadChallanService $challans,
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

        $page = $this->challans->search(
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

        return Inertia::render('partload/challans/index', [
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
            'statusOptions' => collect(PartloadChallanStatus::cases())->map(fn (PartloadChallanStatus $status): array => [
                'value' => $status->value,
                'label' => $status->label(),
            ])->values()->all(),
            'challans' => [
                'data' => collect($page->items())->map(fn (PartloadChallan $challan): array => $this->listRow($challan, $maySeeFreight, $actor, $company, $branch))->values()->all(),
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'total' => $page->total(),
                    'per_page' => $page->perPage(),
                ],
            ],
            'urls' => [
                'index' => route('branch.partload.challans.index', absolute: false),
                'create' => route('branch.partload.challans.create', absolute: false),
                'vehicles_options' => route('branch.vehicles.options', absolute: false),
            ],
        ]);
    }

    public function create(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_CHALLAN_CREATE);
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        $fromStationId = $request->string('from_station_id')->toString() ?: null;
        $toStationId = $request->string('to_station_id')->toString() ?: null;

        $eligible = $this->challans->eligibleBilties($company, $branch, $fromStationId, $toStationId);
        $externalForward = $this->challans->eligibleExternalForwardLines($company, $branch, $fromStationId);

        $capabilities = app(CompanyCapabilityResolver::class);

        return Inertia::render('partload/challans/create', [
            'eligibleBilties' => $eligible
                ->map(fn (LorryReceipt $lr): array => $this->eligibleBiltyRow($lr, null, $maySeeFreight, $company, $branch))
                ->concat($externalForward->map(
                    fn (PartloadInwardLine $line): array => $this->eligibleExternalInwardRow($line, null, $maySeeFreight),
                ))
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
            'deliveryAtPartyOptions' => $this->partyOptions->forRoles($company, $branch, [
                PartyRoleType::Transporter,
                PartyRoleType::Customer,
                PartyRoleType::GeneralVendor,
                PartyRoleType::Consignee,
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
                'store' => route('branch.partload.challans.store', absolute: false),
                'index' => route('branch.partload.challans.index', absolute: false),
                'create' => route('branch.partload.challans.create', absolute: false),
                'stations_store' => route('branch.stations.store', absolute: false),
                'vehicles_store' => route('branch.vehicles.store', absolute: false),
                'vehicles_options' => route('branch.vehicles.options', absolute: false),
                'parties_store' => route('branch.parties.store', absolute: false),
                'parties_options' => route('branch.parties.options', absolute: false),
            ],
            'filters' => [
                'from_station_id' => $fromStationId,
                'to_station_id' => $toStationId,
            ],
        ]);
    }

    public function store(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $validated = $this->validateChallanPayload($request);

        try {
            $challan = $this->challans->create($company, $branch, $actor, $validated);
        } catch (PartloadAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (PartloadConflictException $e) {
            throw ValidationException::withMessages(['lorry_receipt_ids' => $e->getMessage()]);
        } catch (PartloadDomainException $e) {
            throw ValidationException::withMessages(['challan' => $e->getMessage()]);
        }

        return redirect()
            ->route('branch.partload.challans.show', $challan)
            ->with('success', 'Challan '.$challan->challan_number.' created.');
    }

    public function edit(Request $request, PartloadChallan $partloadChallan, Company $company, Branch $branch): Response|RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_CHALLAN_CREATE);
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        $challan = $this->challans->findForBranch($company, $branch, $partloadChallan->id);
        $challan->loadMissing([
            'toAccountParty',
            'deliveryAtParty',
            'lines.lorryReceipt.goodsRows.goodsType',
            'lines.inwardLine.fromStation',
            'lines.inwardLine.toStation',
            'lines.inwardLine.consignee',
            'lines.inwardLine.goodsType',
        ]);
        if (! in_array($challan->status, [PartloadChallanStatus::Created, PartloadChallanStatus::InProgress], true)) {
            return redirect()
                ->route('branch.partload.challans.show', $challan)
                ->with('error', 'Only Created or In Progress Challans can be edited.');
        }

        $eligible = $this->challans->eligibleBilties($company, $branch);
        $externalForward = $this->challans->eligibleExternalForwardLines($company, $branch);
        $currentBilties = $challan->lines->map(fn ($line) => $line->lorryReceipt)->filter();
        $currentExternalLines = $challan->lines->map(fn ($line) => $line->inwardLine)->filter();
        $loadedLinesByLr = $challan->lines
            ->filter(fn ($line) => filled($line->lorry_receipt_id))
            ->keyBy('lorry_receipt_id');
        $loadedLinesByInward = $challan->lines
            ->filter(fn ($line) => filled($line->partload_inward_line_id))
            ->keyBy('partload_inward_line_id');
        $mergedBilties = $currentBilties->concat($eligible)->unique('id')->values();
        $mergedExternal = $currentExternalLines->concat($externalForward)->unique('id')->values();
        $capabilities = app(CompanyCapabilityResolver::class);

        return Inertia::render('partload/challans/edit', [
            'challan' => $this->detailPayload($challan, $maySeeFreight),
            'selectedBiltyIds' => $challan->lines->map(function ($line): string {
                if (filled($line->partload_inward_line_id)) {
                    return 'inward:'.$line->partload_inward_line_id;
                }

                return (string) $line->lorry_receipt_id;
            })->filter()->values()->all(),
            'eligibleBilties' => $mergedBilties
                ->map(fn (LorryReceipt $lr): array => $this->eligibleBiltyRow(
                    $lr,
                    $loadedLinesByLr->get($lr->id),
                    $maySeeFreight,
                    $company,
                    $branch,
                ))
                ->concat($mergedExternal->map(
                    fn (PartloadInwardLine $line): array => $this->eligibleExternalInwardRow(
                        $line,
                        $loadedLinesByInward->get($line->id),
                        $maySeeFreight,
                    ),
                ))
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
            'deliveryAtPartyOptions' => $this->partyOptions->forRoles($company, $branch, [
                PartyRoleType::Transporter,
                PartyRoleType::Customer,
                PartyRoleType::GeneralVendor,
                PartyRoleType::Consignee,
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
                'update' => route('branch.partload.challans.update', $challan, absolute: false),
                'show' => route('branch.partload.challans.show', $challan, absolute: false),
                'index' => route('branch.partload.challans.index', absolute: false),
                'stations_store' => route('branch.stations.store', absolute: false),
                'vehicles_store' => route('branch.vehicles.store', absolute: false),
                'vehicles_options' => route('branch.vehicles.options', absolute: false),
                'parties_store' => route('branch.parties.store', absolute: false),
                'parties_options' => route('branch.parties.options', absolute: false),
            ],
        ]);
    }

    public function update(Request $request, PartloadChallan $partloadChallan, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $challan = $this->challans->findForBranch($company, $branch, $partloadChallan->id);
        $challan->loadMissing([
            'toAccountParty',
            'deliveryAtParty',
            'lines.lorryReceipt.goodsRows.goodsType',
        ]);

        $validated = $this->validateChallanPayload($request);

        try {
            $updated = $this->challans->update($challan, $actor, $validated);
        } catch (PartloadAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (PartloadConflictException $e) {
            throw ValidationException::withMessages(['lorry_receipt_ids' => $e->getMessage()]);
        } catch (PartloadDomainException $e) {
            throw ValidationException::withMessages(['challan' => $e->getMessage()]);
        }

        return redirect()
            ->route('branch.partload.challans.show', $updated)
            ->with('success', 'Challan '.$updated->challan_number.' updated.');
    }

    public function show(Request $request, PartloadChallan $partloadChallan, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_CHALLAN_VIEW);
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        $challan = $this->challans->findForBranch($company, $branch, $partloadChallan->id);
        $challan->loadMissing([
            'driver',
            'toAccountParty',
            'deliveryAtParty',
            'mainChallan',
            'lines.lorryReceipt.goodsRows.goodsType',
            'lines.lorryReceipt.partloadInwardLines.inwardRegister',
            'lines.inwardLine.consignee',
        ]);

        $primaryOperation = app(PartloadPrimaryOperationResolver::class)->forChallan(
            $challan,
            $actor,
            $company,
            $branch,
        );

        return Inertia::render('partload/challans/show', [
            'permissions' => $this->permissions($actor, $company, $branch, $maySeeFreight),
            'challan' => $this->detailPayload($challan, $maySeeFreight),
            'primaryOperation' => $primaryOperation,
            'urls' => [
                'index' => route('branch.partload.challans.index', absolute: false),
                'edit' => in_array($challan->status, [PartloadChallanStatus::Created, PartloadChallanStatus::InProgress], true)
                    ? route('branch.partload.challans.edit', $challan, absolute: false)
                    : null,
                'print' => route('branch.partload.challans.print', $challan, absolute: false),
                'dispatch' => null,
                'cancel' => in_array($challan->status, [PartloadChallanStatus::Created, PartloadChallanStatus::InProgress], true)
                    ? route('branch.partload.challans.cancel', $challan, absolute: false)
                    : null,
                'create_main_challan' => $challan->status === PartloadChallanStatus::Created
                    && blank($challan->partload_main_challan_id)
                    ? route('branch.partload.main-challans.create', [
                        'partload_challan_id' => $challan->id,
                    ], absolute: false)
                    : null,
            ],
            'communication' => app(DocumentCommunicationSummaryService::class)->forSubject(
                actor: $actor,
                company: $company,
                branch: $branch,
                subjectType: 'partload_challan',
                subjectId: $challan->id,
                documentLabel: 'Challan '.$challan->challan_number,
                eventCode: 'partload.challan.created',
                candidateRecipients: [
                    ['role' => 'driver', 'label' => 'Driver', 'party' => $challan->driver],
                    ['role' => 'transporter', 'label' => 'To Account Party', 'party' => $challan->toAccountParty],
                ],
            ),
        ]);
    }

    public function print(Request $request, PartloadChallan $partloadChallan, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_CHALLAN_VIEW);
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        $challan = $this->challans->findForBranch($company, $branch, $partloadChallan->id);
        $challan->loadMissing([
            'toAccountParty',
            'deliveryAtParty',
            'lines.lorryReceipt.goodsRows.goodsType',
        ]);

        return $this->renderPrintPage(
            'partload/challans/print',
            $company,
            $branch,
            PrintDocumentType::Challan,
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
                'challan' => $this->detailPayload($challan, $maySeeFreight),
                'urls' => [
                    'show' => route('branch.partload.challans.show', $challan, absolute: false),
                    'pdf' => route('branch.documents.pdf', ['partload_challan', $challan->id], absolute: false),
                ],
            ],
        );
    }

    public function dispatch(Request $request, PartloadChallan $partloadChallan, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        try {
            $challan = $this->challans->dispatch(
                $this->challans->findForBranch($company, $branch, $partloadChallan->id),
                $actor,
            );
        } catch (PartloadAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (PartloadConflictException $e) {
            throw ValidationException::withMessages(['challan' => $e->getMessage()]);
        }

        return redirect()
            ->route('branch.partload.challans.show', $challan)
            ->with('success', 'Challan dispatched.');
    }

    public function cancel(Request $request, PartloadChallan $partloadChallan, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $validated = $request->validate([
            'cancellation_remark' => ['required', 'string', 'max:2000'],
        ]);

        try {
            $challan = $this->challans->cancel(
                $this->challans->findForBranch($company, $branch, $partloadChallan->id),
                $actor,
                $validated['cancellation_remark'],
            );
        } catch (PartloadAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (PartloadConflictException $e) {
            throw ValidationException::withMessages(['cancellation_remark' => $e->getMessage()]);
        }

        return redirect()
            ->route('branch.partload.challans.show', $challan)
            ->with('success', 'Challan cancelled.');
    }

    /**
     * Bilty offered for loading; a Bilty already on this Challan shows its loaded quantities.
     *
     * @return array<string, mixed>
     */
    private function eligibleBiltyRow(
        LorryReceipt $lr,
        ?PartloadChallanLine $loadedLine = null,
        bool $maySeeFreight = true,
        ?Company $company = null,
        ?Branch $branch = null,
    ): array {
        if ($loadedLine !== null) {
            $quantities = [
                'packages' => (string) $loadedLine->packages,
                'weight_kg' => (string) $loadedLine->weight_kg,
                'is_transshipment' => $this->challans->effectiveLoadingQuantities($lr)['is_transshipment'],
            ];
        } else {
            $quantities = $this->challans->effectiveLoadingQuantities($lr);
        }

        $firstGoodsRow = $lr->goodsRows->first();
        $goodsName = $firstGoodsRow !== null
            ? ($firstGoodsRow->goodsType?->name ?: $firstGoodsRow->goods_description ?? 'Goods')
            : 'Goods';

        return [
            'id' => $lr->id,
            'source' => 'bilty',
            'partload_inward_line_id' => null,
            'lr_number' => $lr->lr_number,
            'lr_date' => $lr->lr_date?->toDateString(),
            'billing_customer_name' => $lr->billingCustomer?->name,
            'consignee_name' => $lr->consignee?->name,
            'goods_name' => $goodsName,
            'from_station_name' => $lr->fromStation?->name,
            'to_station_id' => $lr->to_station_id,
            'to_station_name' => $lr->toStation?->name,
            'packages' => $quantities['packages'],
            'weight_kg' => $quantities['weight_kg'],
            'is_transshipment' => (bool) $quantities['is_transshipment'],
            'freight_total' => $this->freightPresentation->presentAmount($lr->freight_total, $maySeeFreight),
            'freight_payment_term' => $lr->freight_payment_term?->value,
            'freight_payment_term_label' => $lr->freight_payment_term?->label(),
            'cartage_amount' => $this->freightPresentation->presentAmount(
                $company !== null && $branch !== null
                    ? $this->biltyCartageAmount($lr)
                    : '0',
                $maySeeFreight,
            ),
            'gst_amount' => $this->freightPresentation->presentAmount(
                $company !== null && $branch !== null
                    ? $this->biltyGstAmount($lr, $company, $branch)
                    : '0',
                $maySeeFreight,
            ),
        ];
    }

    /**
     * External Forward inward GR offered for onward Challan loading.
     *
     * @return array<string, mixed>
     */
    private function eligibleExternalInwardRow(
        PartloadInwardLine $line,
        ?PartloadChallanLine $loadedLine = null,
        bool $maySeeFreight = true,
    ): array {
        $quantities = $loadedLine !== null
            ? ['packages' => (string) $loadedLine->packages, 'weight_kg' => (string) $loadedLine->weight_kg]
            : ['packages' => (string) $line->packages, 'weight_kg' => (string) $line->weight_kg];

        $term = match (trim((string) $line->basis_of_booking)) {
            'Paid' => PartloadFreightPaymentTerm::Paid,
            'To Pay' => PartloadFreightPaymentTerm::ToPay,
            default => null,
        };

        $goodsName = $line->goodsType?->name ?: 'Goods';

        return [
            'id' => 'inward:'.$line->id,
            'source' => 'inward',
            'partload_inward_line_id' => $line->id,
            'lr_number' => $line->displayGrNumber(),
            'lr_date' => $this->optionalDateString($line->gr_date),
            'billing_customer_name' => null,
            'consignee_name' => $line->consignee?->name,
            'goods_name' => $goodsName,
            'from_station_name' => $line->fromStation?->name,
            'to_station_id' => $line->to_station_id,
            'to_station_name' => $line->toStation?->name,
            'packages' => $quantities['packages'],
            'weight_kg' => $quantities['weight_kg'],
            'is_transshipment' => true,
            'freight_total' => $this->freightPresentation->presentAmount($line->freight, $maySeeFreight),
            'freight_payment_term' => $term?->value,
            'freight_payment_term_label' => $term?->label() ?: $line->basis_of_booking,
            'cartage_amount' => $this->freightPresentation->presentAmount('0', $maySeeFreight),
            'gst_amount' => $this->freightPresentation->presentAmount('0', $maySeeFreight),
        ];
    }

    /**
     * @return array{
     *     challan_date?: string|null,
     *     from_station_id: string,
     *     to_station_id: string,
     *     vehicle_id: string,
     *     driver_party_id?: string|null,
     *     lorry_receipt_ids?: list<string>,
     *     partload_inward_line_ids?: list<string>,
     *     truck_freight?: float|int|numeric-string|null,
     *     labour_charge?: float|int|numeric-string|null,
     *     kat?: float|int|numeric-string|null,
     *     home_delivery_charge?: float|int|numeric-string|null,
     *     cash_received?: float|int|numeric-string|null,
     *     cash_payment?: float|int|numeric-string|null,
     *     crossing_freight?: float|int|numeric-string|null,
     *     cartage_dalali_pf?: float|int|numeric-string|null,
     *     gst_amount?: float|int|numeric-string|null,
     *     to_account_party_id?: string|null,
     *     delivery_at_party_id?: string|null,
     *     remark?: string|null,
     *     dispatch?: bool
     * }
     */
    private function validateChallanPayload(Request $request): array
    {
        $validated = $request->validate([
            'challan_date' => ['nullable', 'date'],
            'from_station_id' => ['required', 'uuid'],
            'to_station_id' => ['required', 'uuid', 'different:from_station_id'],
            'vehicle_id' => ['required', 'uuid'],
            'driver_party_id' => ['nullable', 'uuid'],
            'lorry_receipt_ids' => ['nullable', 'array'],
            'lorry_receipt_ids.*' => ['uuid'],
            'partload_inward_line_ids' => ['nullable', 'array'],
            'partload_inward_line_ids.*' => ['uuid'],
            'truck_freight' => ['nullable', 'numeric', 'min:0'],
            'labour_charge' => ['nullable', 'numeric', 'min:0'],
            'kat' => ['nullable', 'numeric', 'min:0'],
            'home_delivery_charge' => ['nullable', 'numeric', 'min:0'],
            'cash_received' => ['nullable', 'numeric', 'min:0'],
            'cash_payment' => ['nullable', 'numeric', 'min:0'],
            'crossing_freight' => ['nullable', 'numeric', 'min:0'],
            'cartage_dalali_pf' => ['nullable', 'numeric', 'min:0'],
            'gst_amount' => ['nullable', 'numeric', 'min:0'],
            'to_account_party_id' => ['nullable', 'uuid'],
            'delivery_at_party_id' => ['nullable', 'uuid'],
            'remark' => ['nullable', 'string', 'max:2000'],
            'dispatch' => ['sometimes', 'boolean'],
        ]);

        $lrIds = array_filter($validated['lorry_receipt_ids'] ?? []);
        $inwardLineIds = array_filter($validated['partload_inward_line_ids'] ?? []);
        if ($lrIds === [] && $inwardLineIds === []) {
            throw ValidationException::withMessages([
                'lorry_receipt_ids' => 'Select at least one eligible GR or Bilty.',
            ]);
        }

        $validated['lorry_receipt_ids'] = array_values($lrIds);
        $validated['partload_inward_line_ids'] = array_values($inwardLineIds);

        return $validated;
    }

    private function optionalDateString(mixed $value): ?string
    {
        if ($value instanceof CarbonInterface) {
            return $value->toDateString();
        }

        if (is_string($value) && $value !== '') {
            return $value;
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function listRow(PartloadChallan $challan, bool $maySeeFreight, User $actor, Company $company, Branch $branch): array
    {
        $challan->loadMissing(['mainChallan']);

        return [
            'id' => $challan->id,
            'challan_number' => $challan->challan_number,
            'challan_date' => $challan->challan_date?->toDateString(),
            'status' => $challan->status->value,
            'status_label' => $challan->status->label(),
            'from_station_name' => $challan->fromStation?->name,
            'to_station_name' => $challan->toStation?->name,
            'vehicle_registration' => $challan->vehicle?->registration_number,
            'driver_name' => $challan->driver?->name,
            'line_count' => $challan->lines->count(),
            'total_packages' => (string) $challan->total_packages,
            'total_amount' => $this->freightPresentation->presentAmount($challan->total_amount, $maySeeFreight),
            'truck_freight' => $this->freightPresentation->presentAmount($challan->truck_freight, $maySeeFreight),
            'cash_payment' => $this->freightPresentation->presentAmount($challan->cash_payment, $maySeeFreight),
            'can_cancel' => $this->rowMayCancel($challan, $actor, $company, $branch),
            'primary_operation' => app(PartloadPrimaryOperationResolver::class)->forChallan(
                $challan,
                $actor,
                $company,
                $branch,
            ),
            'urls' => [
                'show' => route('branch.partload.challans.show', $challan, absolute: false),
                'edit' => in_array($challan->status, [PartloadChallanStatus::Created, PartloadChallanStatus::InProgress], true)
                    ? route('branch.partload.challans.edit', $challan, absolute: false)
                    : null,
                'print' => route('branch.partload.challans.print', $challan, absolute: false),
                'cancel' => $this->rowMayCancel($challan, $actor, $company, $branch)
                    ? route('branch.partload.challans.cancel', $challan, absolute: false)
                    : null,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function detailPayload(PartloadChallan $challan, bool $maySeeFreight): array
    {
        return [
            'id' => $challan->id,
            'challan_number' => $challan->challan_number,
            'challan_date' => $challan->challan_date?->toDateString(),
            'status' => $challan->status->value,
            'status_label' => $challan->status->label(),
            'ownership_mode' => $challan->ownership_mode->value,
            'from_station_id' => $challan->from_station_id,
            'to_station_id' => $challan->to_station_id,
            'vehicle_id' => $challan->vehicle_id,
            'driver_party_id' => $challan->driver_party_id,
            'to_account_party_id' => $challan->to_account_party_id,
            'to_account_party_name' => $challan->toAccountParty?->name,
            'delivery_at_party_id' => $challan->delivery_at_party_id,
            'delivery_at_party_name' => $challan->deliveryAtParty?->name,
            'prepared_by' => $challan->created_by_user_id ? User::query()->whereKey($challan->created_by_user_id)->value('name') : null,
            'from_station_name' => $challan->fromStation?->name,
            'to_station_name' => $challan->toStation?->name,
            'vehicle_registration' => $challan->vehicle?->registration_number,
            'driver_name' => $challan->driver?->name,
            'truck_freight' => $this->freightPresentation->presentAmount($challan->truck_freight, $maySeeFreight),
            'labour_charge' => $this->freightPresentation->presentAmount($challan->labour_charge, $maySeeFreight),
            'kat' => $this->freightPresentation->presentAmount($challan->kat, $maySeeFreight),
            'home_delivery_charge' => $this->freightPresentation->presentAmount($challan->home_delivery_charge, $maySeeFreight),
            'cash_received' => $this->freightPresentation->presentAmount($challan->cash_received, $maySeeFreight),
            'cash_payment' => $this->freightPresentation->presentAmount($challan->cash_payment, $maySeeFreight),
            'crossing_freight' => $this->freightPresentation->presentAmount($challan->crossing_freight, $maySeeFreight),
            'cartage_dalali_pf' => $this->freightPresentation->presentAmount($challan->cartage_dalali_pf, $maySeeFreight),
            'gst_amount' => $this->freightPresentation->presentAmount($challan->gst_amount, $maySeeFreight),
            'to_pay_amount' => $this->freightPresentation->presentAmount($challan->to_pay_amount, $maySeeFreight),
            'paid_amount' => $this->freightPresentation->presentAmount($challan->paid_amount, $maySeeFreight),
            'total_packages' => (string) $challan->total_packages,
            'total_weight_kg' => (string) $challan->total_weight_kg,
            'total_amount' => $this->freightPresentation->presentAmount($challan->total_amount, $maySeeFreight),
            'remark' => $challan->remark,
            'lines' => $challan->lines->map(function ($line) use ($maySeeFreight): array {
                $itemNames = $line->lorryReceipt?->goodsRows
                    ?->map(fn ($r) => $r->goods_description ?: $r->goodsType?->name)
                    ->filter()
                    ->unique()
                    ->implode(', ');

                $lineType = filled($line->partload_inward_line_id)
                    ? 'Crossing'
                    : ($line->lorryReceipt !== null
                        && $this->challans->effectiveLoadingQuantities($line->lorryReceipt)['is_transshipment']
                        ? 'Crossing'
                        : 'Booking');

                return [
                    'id' => $line->id,
                    'lorry_receipt_id' => $line->lorry_receipt_id,
                    'partload_inward_line_id' => $line->partload_inward_line_id,
                    'line_type' => $lineType,
                    'lr_number' => $line->lorryReceipt !== null
                        ? $line->lorryReceipt->lr_number
                        : $line->inwardLine?->displayGrNumber(),
                    'private_marka' => $line->lorryReceipt?->reference_by,
                    'item_name' => filled($itemNames) ? $itemNames : null,
                    'billing_customer_name' => $line->lorryReceipt?->billingCustomer?->name,
                    'consignee_name' => ($line->lorryReceipt !== null ? $line->lorryReceipt->consignee?->name : null)
                        ?? ($line->inwardLine !== null ? $line->inwardLine->consignee?->name : null),
                    'to_station_id' => $line->to_station_id,
                    'to_station_name' => $line->toStation?->name,
                    'packages' => (string) $line->packages,
                    'weight_kg' => (string) $line->weight_kg,
                    'freight_amount' => $this->freightPresentation->presentAmount($line->freight_amount, $maySeeFreight),
                    'freight_payment_term' => $line->freight_payment_term?->value,
                    'freight_payment_term_label' => $line->freight_payment_term?->label(),
                ];
            })->values()->all(),
            'partload_main_challan_id' => $challan->partload_main_challan_id,
            'main_challan' => $challan->mainChallan !== null ? [
                'number' => $challan->mainChallan->main_challan_number,
                'status_label' => $challan->mainChallan->status->label(),
                'url' => route('branch.partload.main-challans.show', [$challan->mainChallan], absolute: false),
            ] : null,
        ];
    }

    /**
     * @return array{can_view: bool, can_create: bool, can_edit: bool, can_dispatch: bool, can_cancel: bool, can_view_freight: bool}
     */
    private function permissions(User $actor, Company $company, Branch $branch, bool $maySeeFreight): array
    {
        $isOwner = (int) $actor->id === (int) $company->owner_user_id;

        return [
            'can_view' => $isOwner || $this->authorizer->allowsCustomer($actor, PermissionCodes::PARTLOAD_CHALLAN_VIEW, $company, $branch),
            'can_create' => $isOwner || $this->authorizer->allowsCustomer($actor, PermissionCodes::PARTLOAD_CHALLAN_CREATE, $company, $branch),
            'can_edit' => $isOwner || $this->authorizer->allowsCustomer($actor, PermissionCodes::PARTLOAD_CHALLAN_CREATE, $company, $branch),
            'can_dispatch' => $isOwner || $this->authorizer->allowsCustomer($actor, PermissionCodes::PARTLOAD_CHALLAN_DISPATCH, $company, $branch),
            'can_cancel' => $isOwner || $this->authorizer->allowsCustomer($actor, PermissionCodes::PARTLOAD_CHALLAN_CANCEL, $company, $branch),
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

    private function rowMayCancel(PartloadChallan $challan, User $actor, Company $company, Branch $branch): bool
    {
        if (! in_array($challan->status, [PartloadChallanStatus::Created, PartloadChallanStatus::InProgress], true)) {
            return false;
        }

        if ((int) $actor->id === (int) $company->owner_user_id) {
            return true;
        }

        return $this->authorizer->allowsCustomer($actor, PermissionCodes::PARTLOAD_CHALLAN_CANCEL, $company, $branch);
    }

    private function biltyCartageAmount(LorryReceipt $lr): string
    {
        $sum = '0.00';
        $lr->loadMissing('additionalCharges');

        foreach ($lr->additionalCharges->whereNull('deleted_at') as $charge) {
            if (strtolower(trim((string) $charge->description)) === 'cartage') {
                $sum = bcadd($sum, DecimalMoney::normalize($charge->amount, 2), 2);
            }
        }

        return $sum;
    }

    private function biltyGstAmount(LorryReceipt $lr, Company $company, Branch $branch): string
    {
        $effectiveGst = app(EffectiveGstConfigurationResolver::class)->resolve($company, $branch);
        $subtotalAmount = bcadd(
            DecimalMoney::normalize($lr->freight_total, 2),
            DecimalMoney::normalize($lr->additional_charges_total, 2),
            2,
        );
        $gstSummary = BiltyPrintConfig::calculatePrintGstSummary(
            subtotalAmount: $subtotalAmount,
            gstRatePercent: DecimalMoney::normalize($effectiveGst->gstRateSnapshot['rate_percent'] ?? 0, 4),
            exemptionLimit: DecimalMoney::normalize($effectiveGst->gstExemptionLimit, 2),
            gstLiabilityBy: $lr->gst_liability_by,
        );

        return DecimalMoney::normalize($gstSummary['gst_amount'], 2);
    }
}
