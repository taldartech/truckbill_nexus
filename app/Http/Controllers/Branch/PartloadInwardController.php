<?php

namespace App\Http\Controllers\Branch;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Master\Vehicle\VehicleOptionQuery;
use App\Domains\Partload\Exceptions\PartloadAuthorizationException;
use App\Domains\Partload\Exceptions\PartloadConflictException;
use App\Domains\Partload\Exceptions\PartloadDomainException;
use App\Domains\Partload\Inward\PartloadInwardService;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\LrGoodsRow;
use App\Models\PartloadChallan;
use App\Models\PartloadInwardRegister;
use App\Models\Station;
use App\Models\User;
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
                            'edit' => route('branch.partload.inwards.edit', $inward, absolute: false),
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
                'can_create' => $this->canCreate($actor, $company, $branch),
            ],
            'urls' => [
                'index' => route('branch.partload.inwards.index', absolute: false),
                'create' => route('branch.partload.inwards.create', absolute: false),
            ],
        ]);
    }

    public function create(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_INWARD_CREATE);

        $preselectedChallanId = $request->string('challan_id')->toString() ?: null;
        $eligibleChallans = $this->inwards->eligibleChallansForInward($company, $branch);
        $entryMode = $request->string('mode')->toString() === 'manual' || $eligibleChallans->isEmpty()
            ? 'manual'
            : 'electronic';

        $manualEligibleBilties = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('workflow_context', LrWorkflowContext::Partload->value)
            ->whereIn('status', [LrStatus::Pending->value, LrStatus::InProgress->value])
            ->whereNull('deleted_at')
            ->whereNull('cancelled_at')
            ->whereDoesntHave('partloadInwardLines', fn ($q) => $q->whereNull('deleted_at'))
            ->whereDoesntHave('partloadDeliveryReceipt', fn ($q) => $q->whereNull('deleted_at'))
            ->with(['consignor', 'consignee', 'billingCustomer', 'fromStation', 'toStation', 'goodsRows.goodsType'])
            ->orderByDesc('lr_date')
            ->limit(100)
            ->get();

        return Inertia::render('partload/inwards/create', [
            'preselectedChallanId' => $preselectedChallanId,
            'entryMode' => $entryMode,
            'eligibleChallans' => $eligibleChallans->map(fn (PartloadChallan $challan): array => [
                'id' => $challan->id,
                'challan_number' => $challan->challan_number,
                'challan_date' => $challan->challan_date?->toDateString(),
                'from_station_name' => $challan->fromStation?->name,
                'to_station_id' => $challan->to_station_id,
                'to_station_name' => $challan->toStation?->name,
                'vehicle_registration' => $challan->vehicle?->registration_number,
                'driver_name' => $challan->driver?->name,
                'lines' => $challan->lines->map(fn ($line): array => [
                    'lorry_receipt_id' => $line->lorry_receipt_id,
                    'lr_number' => $line->lorryReceipt?->lr_number,
                    ...$this->goodsReceiptFields($line->lorryReceipt),
                    'to_station_id' => $line->to_station_id,
                    'to_station_name' => $line->toStation->name ?? $line->lorryReceipt?->toStation?->name,
                    'packages' => (string) $line->packages,
                    'weight_kg' => (string) $line->weight_kg,
                    'default_disposition' => $this->inwards->defaultDispositionForLine(
                        $company,
                        $branch,
                        $line->to_station_id,
                        $challan->to_station_id,
                    )->value,
                ])->values()->all(),
            ])->values()->all(),
            'stationOptions' => Station::query()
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
                ->all(),
            'manualEligibleBilties' => $manualEligibleBilties->map(function (LorryReceipt $lr) use ($company, $branch): array {
                $packages = (string) $lr->goodsRows->sum(fn (LrGoodsRow $row): float => (float) $row->package_count);
                $weight = (string) $lr->goodsRows->sum(fn (LrGoodsRow $row): float => (float) $row->charged_weight);

                return [
                    'id' => $lr->id,
                    'lr_number' => $lr->lr_number,
                    'consignor_name' => $lr->consignor?->name,
                    'consignee_name' => $lr->consignee?->name,
                    ...$this->goodsReceiptFields($lr),
                    'from_station_name' => $lr->fromStation?->name,
                    'to_station_id' => $lr->to_station_id,
                    'to_station_name' => $lr->toStation?->name,
                    'packages' => $packages,
                    'weight_kg' => $weight,
                    'default_disposition' => $this->inwards->defaultDispositionForLine(
                        $company,
                        $branch,
                        $lr->to_station_id,
                        $lr->to_station_id,
                    )->value,
                ];
            })->values()->all(),
            'urls' => [
                'index' => route('branch.partload.inwards.index', absolute: false),
                'store' => route('branch.partload.inwards.store', absolute: false),
                'in_transit' => route('branch.partload.in-transit.index', absolute: false),
                'create_electronic' => route('branch.partload.inwards.create', absolute: false),
                'create_manual' => route('branch.partload.inwards.create', ['mode' => 'manual'], absolute: false),
            ],
        ]);
    }

    public function store(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);

        $mode = filled($request->input('partload_challan_id')) ? 'electronic' : 'manual';

        try {
            if ($mode === 'electronic') {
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
            } else {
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
            }
        } catch (PartloadAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (PartloadConflictException $e) {
            throw ValidationException::withMessages([
                $mode === 'electronic' ? 'partload_challan_id' : 'challan_number' => $e->getMessage(),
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

        return Inertia::render('partload/inwards/edit', [
            'inward' => $this->presentInward($inward, true),
            'urls' => [
                'index' => route('branch.partload.inwards.index', absolute: false),
                'show' => route('branch.partload.inwards.show', $inward, absolute: false),
                'update' => route('branch.partload.inwards.update', $inward, absolute: false),
            ],
        ]);
    }

    public function update(Request $request, PartloadInwardRegister $partloadInward, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);

        $validated = $request->validate([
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
            'from_station_name' => $inward->fromStation?->name,
            'to_station_name' => $inward->toStation?->name,
            'vehicle_registration' => $vehicleRegistration ?? $challanVehicleRegistration,
            'driver_name' => $driverName ?? $inward->driver_name ?? $challanDriverName,
            'remark' => $inward->remark,
            'manual' => $inward->partload_challan_id === null,
            'total_packages' => (string) ($inward->total_packages ?? '0.000'),
            'total_delivery_freight' => (string) ($inward->total_delivery_freight ?? '0.00'),
            'total_crossing_freight' => (string) ($inward->total_crossing_freight ?? '0.00'),
            'can_edit' => $canEdit,
            'lines' => $inward->lines->map(function ($line): array {
                $receipt = $this->goodsReceiptFields($line->lorryReceipt);
                $hasDeliveryReceipt = $line->deliveryReceipt !== null && $line->deliveryReceipt->deleted_at === null;
                $locked = $line->status->value === 'challaned' || $hasDeliveryReceipt;

                return [
                    'id' => $line->id,
                    'lorry_receipt_id' => $line->lorry_receipt_id,
                    'lr_number' => $line->lorryReceipt?->lr_number,
                    'consignor_name' => $line->lorryReceipt?->consignor?->name,
                    'consignee_name' => $line->lorryReceipt?->consignee?->name,
                    'goods_name' => $line->lorryReceipt ? ($receipt['goods_name'] ?? null) : null,
                    'goods_type_name' => $line->lorryReceipt?->goodsRows->first()?->goodsType->name
                        ?? $line->lorryReceipt?->goodsRows->first()?->goods_description,
                    'gr_date' => $receipt['gr_date'] ?? null,
                    'basis_of_booking' => $line->basis_of_booking ?: ($receipt['basis_of_booking'] ?? null),
                    'freight' => (string) ($line->freight ?? '0.00'),
                    'home_delivery_charge' => (string) ($line->home_delivery_charge ?? '0.00'),
                    'private_marka' => $line->private_marka,
                    'agent_name' => $line->agent_name ?: ($receipt['agent_name'] ?? null),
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
                    'packages' => (string) $line->packages,
                    'weight_kg' => (string) $line->weight_kg,
                    'shortage_packages' => (string) ($line->shortage_packages ?? '0.000'),
                    'shortage_weight_kg' => (string) ($line->shortage_weight_kg ?? '0.000'),
                    'is_damaged' => (bool) $line->is_damaged,
                    'disposition' => $line->disposition->value,
                    'disposition_label' => $line->disposition->label(),
                    'status' => $line->status->value,
                    'status_label' => $line->status->label(),
                    'locked' => $locked,
                    'remark' => $line->remark,
                    'create_dr_url' => $line->disposition->value === 'delivery' && $line->status->value === 'pending' && ! $hasDeliveryReceipt
                        ? route('branch.partload.delivery-receipts.create', [
                            'lorry_receipt_id' => $line->lorry_receipt_id,
                            'partload_inward_line_id' => $line->id,
                        ], absolute: false)
                        : null,
                ];
            })->values()->all(),
        ];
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
