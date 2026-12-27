<?php

namespace App\Http\Controllers\Branch;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyOptionQuery;
use App\Domains\Master\Vehicle\VehicleOptionQuery;
use App\Domains\Partload\Challan\PartloadChallanService;
use App\Domains\Partload\Enums\PartloadInwardDisposition;
use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Branch\Concerns\ResolvesBranchPrintTemplate;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\PartloadInwardLine;
use App\Models\Party;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Ephemeral on-the-fly Loading Report — prints a station-grouped loading manifest
 * without persisting DB records or altering LR / Inward loading statuses.
 */
class PartloadLoadingReportController extends Controller
{
    use AuthorizesBranchPanel;
    use ResolvesBranchPrintTemplate;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer,
        private readonly PartloadChallanService $challans,
        private readonly PartyOptionQuery $partyOptions = new PartyOptionQuery,
        private readonly VehicleOptionQuery $vehicleOptions = new VehicleOptionQuery,
    ) {}

    public function create(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_CHALLAN_VIEW);

        // Full eligible pool for the form — route query params only prefill From/To
        // fields on the client. Filtering the pool by those params froze Add For → ALL
        // after Pending Loading deep-links.
        $eligible = $this->challans->eligibleBilties($company, $branch, null, null);
        $eligible->loadMissing(['goodsRows.goodsType', 'consignor', 'consignee', 'fromStation', 'toStation', 'partloadInwardLines.inwardRegister']);

        $bilties = [];
        $inwardDetails = [];

        foreach ($eligible as $lr) {
            $qty = $this->challans->effectiveLoadingQuantities($lr);
            $goodsName = $this->goodsNamesForLr($lr);

            if ($qty['is_transshipment']) {
                $latestForward = $lr->partloadInwardLines
                    ->whereNull('deleted_at')
                    ->where('disposition', PartloadInwardDisposition::Forward)
                    ->sortByDesc('created_at')
                    ->first();

                if ($latestForward !== null) {
                    $inwardDetails[] = [
                        'id' => $latestForward->id,
                        'partload_inward_line_id' => $latestForward->id,
                        'lorry_receipt_id' => $lr->id,
                        'lr_number' => $lr->lr_number,
                        'lr_date' => $lr->lr_date?->toDateString(),
                        'from_station_id' => $lr->from_station_id,
                        'from_station_name' => $lr->fromStation?->name,
                        'to_station_id' => $lr->to_station_id,
                        'to_station_name' => $lr->toStation?->name,
                        'consignee_name' => $lr->consignee?->name,
                        'goods_name' => $goodsName,
                        'packages' => $qty['packages'],
                        'weight_kg' => $qty['weight_kg'],
                        'private_marka' => filled($latestForward->private_marka)
                            ? (string) $latestForward->private_marka
                            : (string) ($lr->external_gr_number ?? ''),
                    ];
                }

                continue;
            }

            $bilties[] = [
                'id' => $lr->id,
                'lorry_receipt_id' => $lr->id,
                'lr_number' => $lr->lr_number,
                'lr_date' => $lr->lr_date?->toDateString(),
                'from_station_id' => $lr->from_station_id,
                'from_station_name' => $lr->fromStation?->name,
                'to_station_id' => $lr->to_station_id,
                'to_station_name' => $lr->toStation?->name,
                'consignee_name' => $lr->consignee?->name,
                'goods_name' => $goodsName,
                'packages' => $qty['packages'],
                'weight_kg' => $qty['weight_kg'],
                'private_marka' => (string) ($lr->external_gr_number ?? ''),
            ];
        }

        foreach ($this->challans->eligibleExternalForwardLines($company, $branch) as $externalLine) {
            $inwardDetails[] = [
                'id' => $externalLine->id,
                'partload_inward_line_id' => $externalLine->id,
                'lorry_receipt_id' => null,
                'lr_number' => $externalLine->displayGrNumber(),
                'lr_date' => $this->optionalDateString($externalLine->gr_date),
                'from_station_id' => $externalLine->from_station_id,
                'from_station_name' => $externalLine->fromStation?->name,
                'to_station_id' => $externalLine->to_station_id,
                'to_station_name' => $externalLine->toStation?->name,
                'consignee_name' => $externalLine->consignee?->name,
                'goods_name' => $externalLine->goodsType?->name,
                'packages' => (string) $externalLine->packages,
                'weight_kg' => (string) $externalLine->weight_kg,
                'private_marka' => (string) ($externalLine->private_marka ?? ''),
            ];
        }

        $capabilities = app(CompanyCapabilityResolver::class);

        return Inertia::render('partload/loading-reports/create', [
            'stations' => Station::query()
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
            'trucks' => $this->vehicleOptions->forBranch(
                $company,
                $branch,
                ownerships: $capabilities->allowedVehicleOwnerships($company, forMutation: false),
            ),
            'drivers' => $this->partyOptions->forRoles($company, $branch, PartyRoleType::Driver),
            'bilties' => $bilties,
            'inwardDetails' => $inwardDetails,
            'defaultDate' => CompanyBusinessClock::today($company),
            'defaults' => [
                'from_station_id' => $request->string('from_station_id')->toString(),
                'to_station_id' => $request->string('to_station_id')->toString(),
            ],
            'urls' => [
                'print' => route('branch.partload.loading-reports.print', absolute: false),
                'pending_loading' => route('branch.partload.pending-loading.index', absolute: false),
                'vehicles_options' => route('branch.vehicles.options', absolute: false),
                'parties_options' => route('branch.parties.options', absolute: false),
            ],
        ]);
    }

    public function print(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_CHALLAN_VIEW);

        $validated = $request->validate([
            'from_station_id' => ['required', 'uuid'],
            'to_station_id' => ['required', 'uuid'],
            'vehicle_id' => ['required_without:truck_id', 'nullable', 'uuid'],
            'truck_id' => ['nullable', 'uuid'],
            'driver_party_id' => ['nullable', 'uuid'],
            'driver_name' => ['required_without:driver_party_id', 'nullable', 'string', 'max:255'],
            'date' => ['required', 'date'],
            'remark' => ['nullable', 'string', 'max:2000'],
            'details' => ['required', 'array', 'min:1'],
            'details.*.lorry_receipt_id' => ['nullable', 'uuid'],
            'details.*.partload_inward_line_id' => ['nullable', 'uuid'],
            'details.*.private_marka' => ['nullable', 'string', 'max:255'],
        ]);

        $vehicleId = $validated['vehicle_id'] ?? $validated['truck_id'] ?? null;

        $fromStation = Station::query()
            ->where('owner_user_id', $company->owner_user_id)
            ->whereNull('deleted_at')
            ->whereKey((string) $validated['from_station_id'])
            ->first();
        $toStation = Station::query()
            ->where('owner_user_id', $company->owner_user_id)
            ->whereNull('deleted_at')
            ->whereKey((string) $validated['to_station_id'])
            ->first();
        $vehicle = filled($vehicleId)
            ? Vehicle::query()
                ->where('company_id', $company->id)
                ->whereNull('deleted_at')
                ->whereKey((string) $vehicleId)
                ->first()
            : null;

        if ($fromStation === null || $toStation === null) {
            throw ValidationException::withMessages(['from_station_id' => 'Selected loading/destination station is invalid.']);
        }

        if ($vehicle === null) {
            throw ValidationException::withMessages(['vehicle_id' => 'Selected vehicle is invalid.']);
        }

        $grouped = [];
        $grandNugs = 0.0;
        $grandWeight = 0.0;
        $validRowsCount = 0;

        foreach ($validated['details'] as $detail) {
            $lr = null;
            $nugs = 0.0;
            $weight = 0.0;

            $resolvedMarka = null;

            if (filled($detail['partload_inward_line_id'] ?? null)) {
                $inwardLine = PartloadInwardLine::query()
                    ->where('company_id', $company->id)
                    ->whereKey((string) $detail['partload_inward_line_id'])
                    ->whereNull('deleted_at')
                    ->where('disposition', PartloadInwardDisposition::Forward->value)
                    ->with([
                        'lorryReceipt.consignee',
                        'lorryReceipt.toStation',
                        'lorryReceipt.goodsRows.goodsType',
                        'consignee',
                        'toStation',
                        'goodsType',
                        'inwardRegister',
                    ])
                    ->first();

                if ($inwardLine === null || $inwardLine->inwardRegister?->branch_id !== $branch->id) {
                    throw ValidationException::withMessages(['details' => 'Selected inward item was not found in this branch.']);
                }

                $lr = $inwardLine->lorryReceipt;
                $nugs = (float) $inwardLine->packages;
                $weight = (float) $inwardLine->weight_kg;
                $resolvedMarka = filled($inwardLine->private_marka)
                    ? (string) $inwardLine->private_marka
                    : (string) ($lr !== null ? ($lr->external_gr_number ?? '') : '');

                if ($lr === null) {
                    $validRowsCount++;
                    $stationName = $inwardLine->toStation?->name ?: 'Unassigned';
                    $goodsName = $inwardLine->goodsType?->name ?: '—';

                    if (! isset($grouped[$stationName])) {
                        $grouped[$stationName] = [
                            'station_name' => $stationName,
                            'rows' => [],
                            'subtotal' => ['nugs' => 0.0, 'weight' => 0.0],
                        ];
                    }

                    $grouped[$stationName]['rows'][] = [
                        'serial' => count($grouped[$stationName]['rows']) + 1,
                        'lorry_receipt_id' => null,
                        'partload_inward_line_id' => $inwardLine->id,
                        'lr_number' => $inwardLine->displayGrNumber(),
                        'private_marka' => filled($detail['private_marka'] ?? null)
                            ? trim((string) $detail['private_marka'])
                            : $resolvedMarka,
                        'nugs' => round($nugs, 3),
                        'goods_name' => $goodsName,
                        'to_station_name' => $stationName,
                        'consignee_name' => $inwardLine->consignee?->name ?: '-',
                        'weight' => round($weight, 3),
                    ];

                    $grouped[$stationName]['subtotal']['nugs'] = round($grouped[$stationName]['subtotal']['nugs'] + $nugs, 3);
                    $grouped[$stationName]['subtotal']['weight'] = round($grouped[$stationName]['subtotal']['weight'] + $weight, 3);
                    $grandNugs = round($grandNugs + $nugs, 3);
                    $grandWeight = round($grandWeight + $weight, 3);

                    continue;
                }
            } elseif (filled($detail['lorry_receipt_id'] ?? null)) {
                $lr = LorryReceipt::query()
                    ->where('company_id', $company->id)
                    ->where('branch_id', $branch->id)
                    ->where('workflow_context', LrWorkflowContext::Partload->value)
                    ->where('status', LrStatus::Pending->value)
                    ->whereKey((string) $detail['lorry_receipt_id'])
                    ->whereNull('deleted_at')
                    ->with(['consignee', 'toStation', 'goodsRows.goodsType'])
                    ->first();

                if ($lr === null) {
                    throw ValidationException::withMessages(['details' => 'Selected Bilty was not found in this branch.']);
                }

                $qty = $this->challans->effectiveLoadingQuantities($lr);
                if ($qty['is_transshipment']) {
                    throw ValidationException::withMessages(['details' => 'Selected Bilty must be loaded from its forward inward line.']);
                }
                $nugs = (float) $qty['packages'];
                $weight = (float) $qty['weight_kg'];
                $resolvedMarka = (string) ($lr->external_gr_number ?? '');
            } else {
                continue;
            }

            $validRowsCount++;
            $stationName = $lr->toStation->name ?? 'Unassigned';
            $goodsName = $this->goodsNamesForLr($lr);

            if (! isset($grouped[$stationName])) {
                $grouped[$stationName] = [
                    'station_name' => $stationName,
                    'rows' => [],
                    'subtotal' => ['nugs' => 0.0, 'weight' => 0.0],
                ];
            }

            $grouped[$stationName]['rows'][] = [
                'serial' => count($grouped[$stationName]['rows']) + 1,
                'lorry_receipt_id' => $lr->id,
                'lr_number' => $lr->lr_number,
                'private_marka' => filled($detail['private_marka'] ?? null)
                    ? trim((string) $detail['private_marka'])
                    : $resolvedMarka,
                'nugs' => round($nugs, 3),
                'goods_name' => $goodsName,
                'to_station_name' => $stationName,
                'consignee_name' => $lr->consignee->name ?? '-',
                'weight' => round($weight, 3),
            ];

            $grouped[$stationName]['subtotal']['nugs'] = round($grouped[$stationName]['subtotal']['nugs'] + $nugs, 3);
            $grouped[$stationName]['subtotal']['weight'] = round($grouped[$stationName]['subtotal']['weight'] + $weight, 3);
            $grandNugs = round($grandNugs + $nugs, 3);
            $grandWeight = round($grandWeight + $weight, 3);
        }

        if ($validRowsCount === 0) {
            throw ValidationException::withMessages(['details' => 'Select at least one Bilty or Inward line for the Loading Report.']);
        }

        ksort($grouped);

        $driverName = filled($validated['driver_name'] ?? null) ? trim((string) $validated['driver_name']) : null;
        if ($driverName === null && filled($validated['driver_party_id'] ?? null)) {
            $driverName = Party::query()
                ->where('company_id', $company->id)
                ->whereKey((string) $validated['driver_party_id'])
                ->value('name');
        }

        return $this->renderPrintPage(
            'partload/loading-reports/print',
            $company,
            $branch,
            PrintDocumentType::LoadingReport,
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
                ],
                'branch' => [
                    'id' => $branch->id,
                    'name' => $branch->name,
                ],
                'printData' => [
                    'from_station_name' => $fromStation->name,
                    'to_station_name' => $toStation->name,
                    'vehicle_registration' => $vehicle->registration_number,
                    'driver_name' => $driverName ?? '-',
                    'date' => Carbon::parse((string) $validated['date'])->format('d-m-Y'),
                    'remark' => $validated['remark'] ?? null,
                    'groups' => array_values($grouped),
                    'grand_total' => [
                        'nugs' => $grandNugs,
                        'weight' => $grandWeight,
                    ],
                ],
                'urls' => [
                    'create' => route('branch.partload.loading-reports.create', absolute: false),
                ],
            ],
        );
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

    private function goodsNamesForLr(LorryReceipt $lr): string
    {
        $names = $lr->goodsRows
            ->map(function ($row): string {
                $name = filled($row->goodsType?->name)
                    ? (string) $row->goodsType->name
                    : (string) ($row->goods_description ?? '');

                return trim($name);
            })
            ->filter(fn (string $name): bool => $name !== '')
            ->unique()
            ->values();

        return $names->isEmpty() ? 'Goods' : $names->implode(', ');
    }
}
