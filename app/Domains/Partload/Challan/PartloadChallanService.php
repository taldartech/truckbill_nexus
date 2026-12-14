<?php

namespace App\Domains\Partload\Challan;

use App\Domains\Accounting\OperationalAccountingPoster;
use App\Domains\Communications\OperationalNotificationBridge;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Numbering\DocumentNumberAllocator;
use App\Domains\Numbering\Enums\DocumentNumberScopeType;
use App\Domains\Numbering\Enums\DocumentNumberType;
use App\Domains\Partload\Enums\PartloadChallanStatus;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\Enums\PartloadInwardDisposition;
use App\Domains\Partload\Enums\PartloadInwardLineStatus;
use App\Domains\Partload\Exceptions\PartloadAuthorizationException;
use App\Domains\Partload\Exceptions\PartloadConflictException;
use App\Domains\Partload\Exceptions\PartloadDomainException;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Entitlement\CoreModuleEntitlementResolver;
use App\Domains\Subscription\Entitlement\SubscriptionEntitlementGate;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\PartloadChallan;
use App\Models\PartloadChallanLine;
use App\Models\PartloadInwardLine;
use App\Models\Party;
use App\Models\PartyRole;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Database\CaseInsensitiveLike;
use App\Support\Money\DecimalMoney;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Partload Challan consolidation — groups eligible Partload Bilties onto one vehicle movement (Rules §12).
 */
final class PartloadChallanService
{
    public function __construct(
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly CoreModuleEntitlementResolver $entitlements = new CoreModuleEntitlementResolver,
        private readonly SubscriptionEntitlementGate $entitlementGate = new SubscriptionEntitlementGate,
        private readonly DocumentNumberAllocator $numbers = new DocumentNumberAllocator,
        private readonly OperationalAccountingPoster $accounting = new OperationalAccountingPoster,
    ) {}

    /**
     * @return LengthAwarePaginator<int, PartloadChallan>
     */
    public function search(
        Company $company,
        Branch $branch,
        ?string $status = null,
        int $perPage = 15,
        ?string $search = null,
        ?string $fromDate = null,
        ?string $toDate = null,
        ?string $vehicleId = null,
        ?string $fromStationId = null,
    ): LengthAwarePaginator {
        $this->ensureTenantMatches($company, $branch);

        $builder = PartloadChallan::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->with(['fromStation', 'toStation', 'vehicle', 'driver', 'lines'])
            ->orderByDesc('challan_date')
            ->orderByDesc('created_at');

        if (filled($status)) {
            $builder->where('status', $status);
        }

        $q = trim((string) $search);
        if ($q !== '') {
            $builder->where(function (Builder $query) use ($q): void {
                CaseInsensitiveLike::whereContains($query, 'challan_number', $q)
                    ->orWhereHas('vehicle', fn (Builder $v) => CaseInsensitiveLike::whereContains($v, 'registration_number', $q))
                    ->orWhereHas('driver', fn (Builder $d) => CaseInsensitiveLike::whereContains($d, 'name', $q));
            });
        }

        if (filled($fromDate)) {
            $builder->whereDate('challan_date', '>=', trim((string) $fromDate));
        }

        if (filled($toDate)) {
            $builder->whereDate('challan_date', '<=', trim((string) $toDate));
        }

        if (filled($vehicleId)) {
            $builder->where('vehicle_id', trim((string) $vehicleId));
        }

        if (filled($fromStationId)) {
            $builder->where('from_station_id', trim((string) $fromStationId));
        }

        return $builder->paginate($perPage);
    }

    public function findForBranch(Company $company, Branch $branch, string $challanId): PartloadChallan
    {
        $this->ensureTenantMatches($company, $branch);

        $challan = PartloadChallan::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->with([
                'fromStation',
                'toStation',
                'vehicle',
                'driver',
                'toAccountParty',
                'lines.lorryReceipt.billingCustomer',
                'lines.lorryReceipt.consignee',
                'lines.toStation',
                'inwardRegister',
            ])
            ->find($challanId);

        if ($challan === null) {
            throw new PartloadDomainException('Challan was not found in this branch.');
        }

        return $challan;
    }

    /**
     * Update a Created or In Progress Partload Challan (route, vehicle, driver, charges, selected Bilties).
     *
     * @param  array{
     *     challan_date?: string|null,
     *     from_station_id: string,
     *     to_station_id: string,
     *     vehicle_id: string,
     *     driver_party_id?: string|null,
     *     lorry_receipt_ids?: list<string>,
     *     partload_inward_line_ids?: list<string>,
     *     truck_freight?: numeric-string|float|int|null,
     *     labour_charge?: numeric-string|float|int|null,
     *     kat?: numeric-string|float|int|null,
     *     home_delivery_charge?: numeric-string|float|int|null,
     *     cash_received?: numeric-string|float|int|null,
     *     cash_payment?: numeric-string|float|int|null,
     *     crossing_freight?: numeric-string|float|int|null,
     *     cartage_dalali_pf?: numeric-string|float|int|null,
     *     gst_amount?: numeric-string|float|int|null,
     *     to_account_party_id?: string|null,
     *     remark?: string|null,
     *     dispatch?: bool,
     * }  $payload
     */
    public function update(PartloadChallan $challan, User $actor, array $payload): PartloadChallan
    {
        $company = Company::query()->findOrFail($challan->company_id);
        $branch = Branch::query()->findOrFail($challan->branch_id);
        $this->assertEntitled($company);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_CHALLAN_CREATE);
        $this->ensureTenantMatches($company, $branch);

        $fromStation = $this->requireStation($company, (string) $payload['from_station_id'], 'from_station_id');
        $toStation = $this->requireStation($company, (string) $payload['to_station_id'], 'to_station_id');
        if ($fromStation->id === $toStation->id) {
            throw ValidationException::withMessages([
                'to_station_id' => 'From and To stations must differ.',
            ]);
        }

        $vehicle = $this->requireVehicle($company, $branch, (string) $payload['vehicle_id']);
        $driverId = filled($payload['driver_party_id'] ?? null)
            ? (string) $payload['driver_party_id']
            : (string) ($vehicle->primary_driver_party_id ?? '');
        if ($driverId === '') {
            throw ValidationException::withMessages([
                'driver_party_id' => 'Driver is required for Challan.',
            ]);
        }
        $this->assertDriverParty($company, $branch, $driverId);

        [$lrIds, $inwardLineIds] = $this->resolveSelectedLineIds($payload);

        try {
            return $this->auditedTransaction->run(function () use (
                $challan,
                $company,
                $branch,
                $actor,
                $payload,
                $fromStation,
                $toStation,
                $vehicle,
                $driverId,
                $lrIds,
                $inwardLineIds,
            ): PartloadChallan {
                return $this->withTenant($company, $branch, function () use (
                    $challan,
                    $company,
                    $branch,
                    $actor,
                    $payload,
                    $fromStation,
                    $toStation,
                    $vehicle,
                    $driverId,
                    $lrIds,
                    $inwardLineIds,
                ): PartloadChallan {
                    $locked = PartloadChallan::query()
                        ->whereKey($challan->id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    if (! in_array($locked->status, [PartloadChallanStatus::Created, PartloadChallanStatus::InProgress], true)) {
                        throw new PartloadConflictException('Only Created or In Progress Challans can be edited.');
                    }

                    $before = [
                        'total_amount' => (string) $locked->total_amount,
                        'line_count' => $locked->lines()->whereNull('deleted_at')->count(),
                    ];

                    $previousLrIds = PartloadChallanLine::query()
                        ->where('partload_challan_id', $locked->id)
                        ->whereNull('deleted_at')
                        ->pluck('lorry_receipt_id')
                        ->filter(static fn (?string $id): bool => filled($id))
                        ->values();

                    $previousInwardLineIds = PartloadChallanLine::query()
                        ->where('partload_challan_id', $locked->id)
                        ->whereNull('deleted_at')
                        ->pluck('partload_inward_line_id')
                        ->filter(static fn (?string $id): bool => filled($id))
                        ->values();

                    PartloadChallanLine::query()
                        ->where('partload_challan_id', $locked->id)
                        ->whereNull('deleted_at')
                        ->update(['deleted_at' => now()]);

                    $removedLrIds = $previousLrIds->diff($lrIds)->values();
                    if ($removedLrIds->isNotEmpty()) {
                        LorryReceipt::query()
                            ->whereIn('id', $removedLrIds)
                            ->where('status', LrStatus::InProgress->value)
                            ->update(['status' => LrStatus::Pending->value]);
                    }

                    $this->syncForwardInwardAllocation($branch, $previousLrIds);
                    $this->syncExternalForwardInwardAllocation($branch, $previousInwardLineIds);

                    $bilties = $lrIds !== []
                        ? $this->loadEligibleBiltiesForCreate($company, $branch, $lrIds, allowReleasedInTransit: true)
                        : collect();
                    $externalLines = $inwardLineIds !== []
                        ? $this->loadEligibleExternalForwardLinesForCreate(
                            $company,
                            $branch,
                            $inwardLineIds,
                            allowReleasedOnChallanId: $locked->id,
                        )
                        : collect();
                    $lineSnapshots = [
                        ...$this->buildLineSnapshots($bilties),
                        ...$this->buildExternalLineSnapshots($externalLines),
                    ];
                    $aggregates = $this->aggregateLines($lineSnapshots);
                    $amounts = $this->normalizeHeaderAmounts($payload);
                    $amounts['crossing_freight'] = $this->sumCrossingFreightFromLineSnapshots(
                        $lineSnapshots,
                        $bilties,
                    );
                    $totalAmount = PartloadChallanTotals::computeTotal([
                        ...$amounts,
                        'to_pay_amount' => $aggregates['to_pay_amount'],
                    ]);

                    $locked->forceFill([
                        'challan_date' => filled($payload['challan_date'] ?? null)
                            ? CarbonImmutable::parse((string) $payload['challan_date'])->toDateString()
                            : $locked->challan_date?->toDateString(),
                        'from_station_id' => $fromStation->id,
                        'to_station_id' => $toStation->id,
                        'vehicle_id' => $vehicle->id,
                        'driver_party_id' => $driverId,
                        'ownership_mode' => $vehicle->ownership,
                        'truck_freight' => $amounts['truck_freight'],
                        'labour_charge' => $amounts['labour_charge'],
                        'kat' => $amounts['kat'],
                        'home_delivery_charge' => $amounts['home_delivery_charge'],
                        'cash_received' => $amounts['cash_received'],
                        'cash_payment' => $amounts['cash_payment'],
                        'total_packages' => $aggregates['total_packages'],
                        'total_weight_kg' => $aggregates['total_weight_kg'],
                        'to_pay_amount' => $aggregates['to_pay_amount'],
                        'paid_amount' => $aggregates['paid_amount'],
                        'crossing_freight' => $amounts['crossing_freight'],
                        'cartage_dalali_pf' => $amounts['cartage_dalali_pf'],
                        'gst_amount' => $amounts['gst_amount'],
                        'total_amount' => $totalAmount,
                        'to_account_party_id' => filled($payload['to_account_party_id'] ?? null)
                            ? (string) $payload['to_account_party_id']
                            : null,
                        'delivery_at_party_id' => filled($payload['delivery_at_party_id'] ?? null)
                            ? (string) $payload['delivery_at_party_id']
                            : null,
                        'remark' => filled($payload['remark'] ?? null) ? trim((string) $payload['remark']) : null,
                    ])->save();

                    foreach ($lineSnapshots as $index => $snapshot) {
                        PartloadChallanLine::query()->create([
                            'id' => (string) Str::uuid(),
                            'company_id' => $company->id,
                            'partload_challan_id' => $locked->id,
                            'lorry_receipt_id' => $snapshot['lorry_receipt_id'],
                            'partload_inward_line_id' => $snapshot['partload_inward_line_id'],
                            'to_station_id' => $snapshot['to_station_id'],
                            'position' => $index + 1,
                            'packages' => $snapshot['packages'],
                            'weight_kg' => $snapshot['weight_kg'],
                            'freight_amount' => $snapshot['freight_amount'],
                            'freight_payment_term' => $snapshot['freight_payment_term'],
                        ]);
                    }

                    $this->syncForwardInwardAllocation($branch, $bilties->pluck('id'));
                    $this->syncExternalForwardInwardAllocation($branch, $inwardLineIds);

                    $this->audit->write(
                        AuditAction::Updated,
                        PartloadChallan::class,
                        $locked->id,
                        remark: 'Partload Challan updated',
                        before: $before,
                        after: [
                            'total_amount' => $locked->total_amount,
                            'line_count' => count($lineSnapshots),
                        ],
                    );

                    $fresh = $locked->fresh(['lines', 'fromStation', 'toStation', 'vehicle', 'driver']) ?? $locked;
                    $this->applyTransitSideEffects($fresh, $actor);

                    return $fresh->fresh(['lines', 'fromStation', 'toStation', 'vehicle', 'driver']) ?? $fresh;
                });
            });
        } catch (UniqueConstraintViolationException $e) {
            throw new PartloadConflictException(
                'One or more selected Bilties are already loaded on an active Challan.',
                previous: $e,
            );
        }
    }

    /**
     * Eligible Pending Partload Bilties + transshipment Forward-disposition Bilties in this branch.
     *
     * @return EloquentCollection<int, LorryReceipt>
     */
    public function eligibleBilties(
        Company $company,
        Branch $branch,
        ?string $fromStationId = null,
        ?string $toStationId = null,
    ): EloquentCollection {
        $this->ensureTenantMatches($company, $branch);

        $loadedIds = PartloadChallanLine::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->whereHas('challan', function (Builder $query): void {
                $query->whereNull('deleted_at')
                    ->whereIn('status', PartloadChallanStatus::occupyingValues());
            })
            ->pluck('lorry_receipt_id');

        $pendingBuilder = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('workflow_context', LrWorkflowContext::Partload->value)
            ->where('status', LrStatus::Pending->value)
            ->whereNull('deleted_at')
            ->whereNull('cancelled_at')
            ->with(['billingCustomer', 'consignor', 'consignee', 'fromStation', 'toStation', 'goodsRows.goodsType', 'additionalCharges'])
            ->orderBy('lr_date')
            ->orderBy('lr_number');

        if ($loadedIds->isNotEmpty()) {
            $pendingBuilder->whereNotIn('id', $loadedIds->all());
        }

        if (filled($fromStationId)) {
            $pendingBuilder->where('from_station_id', $fromStationId);
        }

        if (filled($toStationId)) {
            $pendingBuilder->where('to_station_id', $toStationId);
        }

        $pending = $pendingBuilder->limit(200)->get();

        $activeOpenLoadingIds = PartloadChallanLine::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->whereHas('challan', function (Builder $query): void {
                $query->whereNull('deleted_at')
                    ->whereIn('status', PartloadChallanStatus::openLoadingValues());
            })
            ->pluck('lorry_receipt_id');

        $transshipBuilder = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('workflow_context', LrWorkflowContext::Partload->value)
            ->where('status', LrStatus::InProgress->value)
            ->whereNull('deleted_at')
            ->whereNull('cancelled_at')
            ->whereDoesntHave('partloadDeliveryReceipt', fn (Builder $q) => $q->whereNull('deleted_at'))
            ->whereHas('partloadInwardLines', function (Builder $q) use ($branch, $fromStationId): void {
                $q->whereNull('deleted_at')
                    ->where('disposition', PartloadInwardDisposition::Forward->value)
                    ->where('status', PartloadInwardLineStatus::Pending->value)
                    ->whereHas('inwardRegister', function (Builder $reg) use ($branch, $fromStationId): void {
                        $reg->where('branch_id', $branch->id)->whereNull('deleted_at');
                        if (filled($fromStationId)) {
                            $reg->where('to_station_id', $fromStationId);
                        }
                    });
            })
            ->with([
                'billingCustomer',
                'consignor',
                'consignee',
                'fromStation',
                'toStation',
                'goodsRows.goodsType',
                'additionalCharges',
                'partloadChallanLines' => fn ($q) => $q->whereNull('deleted_at')->whereHas('challan', fn (Builder $c) => $c->whereNull('deleted_at')->whereIn('status', PartloadChallanStatus::occupyingValues())),
                'partloadInwardLines' => fn ($q) => $q->whereNull('deleted_at')->with('inwardRegister')->orderByDesc('created_at'),
            ])
            ->orderBy('lr_date')
            ->orderBy('lr_number');

        if ($activeOpenLoadingIds->isNotEmpty()) {
            $transshipBuilder->whereNotIn('id', $activeOpenLoadingIds->all());
        }

        if (filled($toStationId)) {
            $transshipBuilder->where('to_station_id', $toStationId);
        }

        $transshipment = $transshipBuilder->limit(200)->get()->filter(
            fn (LorryReceipt $lr): bool => $this->isTransshippableAtBranch($lr, $branch, $fromStationId)
        );

        return $pending->concat($transshipment)->values();
    }

    /**
     * Pending Forward external inward lines (no Partload Bilty) at this branch.
     *
     * @return EloquentCollection<int, PartloadInwardLine>
     */
    public function eligibleExternalForwardLines(
        Company $company,
        Branch $branch,
        ?string $fromStationId = null,
    ): EloquentCollection {
        $this->ensureTenantMatches($company, $branch);

        $allocatedLineIds = PartloadChallanLine::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->whereNotNull('partload_inward_line_id')
            ->whereHas('challan', function (Builder $query): void {
                $query->whereNull('deleted_at')
                    ->whereIn('status', PartloadChallanStatus::occupyingValues());
            })
            ->pluck('partload_inward_line_id');

        $builder = PartloadInwardLine::query()
            ->where('company_id', $company->id)
            ->whereNull('lorry_receipt_id')
            ->whereNull('deleted_at')
            ->where('disposition', PartloadInwardDisposition::Forward->value)
            ->where('status', PartloadInwardLineStatus::Pending->value)
            ->whereHas('inwardRegister', function (Builder $reg) use ($branch, $fromStationId): void {
                $reg->where('branch_id', $branch->id)->whereNull('deleted_at');
                if (filled($fromStationId)) {
                    $reg->where('to_station_id', $fromStationId);
                }
            })
            ->with(['fromStation', 'toStation', 'consignee', 'goodsType', 'inwardRegister'])
            ->orderByDesc('created_at');

        if ($allocatedLineIds->isNotEmpty()) {
            $builder->whereNotIn('id', $allocatedLineIds->all());
        }

        return $builder->limit(200)->get();
    }

    /**
     * @return array{packages: numeric-string, weight_kg: numeric-string, is_transshipment: bool}
     */
    public function effectiveLoadingQuantities(LorryReceipt $lr): array
    {
        if ($lr->status === LrStatus::InProgress) {
            /** @var PartloadInwardLine|null $latestForward */
            $latestForward = $lr->partloadInwardLines
                ->whereNull('deleted_at')
                ->sortByDesc('created_at')
                ->first();

            if ($latestForward !== null
                && $latestForward->disposition === PartloadInwardDisposition::Forward
                && $latestForward->status === PartloadInwardLineStatus::Pending) {
                return [
                    'packages' => DecimalMoney::normalize($latestForward->packages, 3),
                    'weight_kg' => DecimalMoney::normalize($latestForward->weight_kg, 3),
                    'is_transshipment' => true,
                ];
            }
        }

        $packages = '0.000';
        $weight = '0.000';
        foreach ($lr->goodsRows->whereNull('deleted_at') as $row) {
            $packages = bcadd($packages, DecimalMoney::normalize($row->package_count ?? 0, 3), 3);
            $weight = bcadd($weight, DecimalMoney::normalize($row->charged_weight ?? $row->actual_weight ?? 0, 3), 3);
        }

        return [
            'packages' => $packages,
            'weight_kg' => $weight,
            'is_transshipment' => false,
        ];
    }

    private function isTransshippableAtBranch(LorryReceipt $lr, Branch $branch, ?string $fromStationId = null): bool
    {
        $inwardLines = $lr->partloadInwardLines->whereNull('deleted_at')->sortByDesc('created_at')->values();
        if ($inwardLines->isEmpty()) {
            return false;
        }

        /** @var PartloadInwardLine $latest */
        $latest = $inwardLines->first();
        if ($latest->disposition !== PartloadInwardDisposition::Forward) {
            return false;
        }

        if ($latest->status !== PartloadInwardLineStatus::Pending) {
            return false;
        }

        if ($latest->inwardRegister->branch_id !== $branch->id) {
            return false;
        }

        if (filled($fromStationId) && $latest->inwardRegister->to_station_id !== $fromStationId) {
            return false;
        }

        return true;
    }

    /**
     * @param  array{
     *     challan_date?: string|null,
     *     from_station_id: string,
     *     to_station_id: string,
     *     vehicle_id: string,
     *     driver_party_id?: string|null,
     *     lorry_receipt_ids?: list<string>,
     *     partload_inward_line_ids?: list<string>,
     *     truck_freight?: numeric-string|float|int|null,
     *     labour_charge?: numeric-string|float|int|null,
     *     kat?: numeric-string|float|int|null,
     *     home_delivery_charge?: numeric-string|float|int|null,
     *     cash_received?: numeric-string|float|int|null,
     *     cash_payment?: numeric-string|float|int|null,
     *     crossing_freight?: numeric-string|float|int|null,
     *     cartage_dalali_pf?: numeric-string|float|int|null,
     *     gst_amount?: numeric-string|float|int|null,
     *     to_account_party_id?: string|null,
     *     remark?: string|null,
     *     dispatch?: bool,
     * }  $payload
     */
    public function create(Company $company, Branch $branch, User $actor, array $payload): PartloadChallan
    {
        $this->assertEntitled($company);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_CHALLAN_CREATE);
        $this->ensureTenantMatches($company, $branch);

        $fromStation = $this->requireStation($company, (string) $payload['from_station_id'], 'from_station_id');
        $toStation = $this->requireStation($company, (string) $payload['to_station_id'], 'to_station_id');
        if ($fromStation->id === $toStation->id) {
            throw ValidationException::withMessages([
                'to_station_id' => 'From and To stations must differ.',
            ]);
        }

        $vehicle = $this->requireVehicle($company, $branch, (string) $payload['vehicle_id']);
        $driverId = filled($payload['driver_party_id'] ?? null)
            ? (string) $payload['driver_party_id']
            : (string) ($vehicle->primary_driver_party_id ?? '');
        if ($driverId === '') {
            throw ValidationException::withMessages([
                'driver_party_id' => 'Driver is required for Challan creation.',
            ]);
        }
        $this->assertDriverParty($company, $branch, $driverId);

        [$lrIds, $inwardLineIds] = $this->resolveSelectedLineIds($payload);

        $bilties = $lrIds !== []
            ? $this->loadEligibleBiltiesForCreate($company, $branch, $lrIds)
            : collect();
        $externalLines = $inwardLineIds !== []
            ? $this->loadEligibleExternalForwardLinesForCreate($company, $branch, $inwardLineIds)
            : collect();

        try {
            return $this->auditedTransaction->run(function () use (
                $company,
                $branch,
                $actor,
                $payload,
                $fromStation,
                $toStation,
                $vehicle,
                $driverId,
                $bilties,
                $externalLines,
                $inwardLineIds,
            ): PartloadChallan {
                return $this->withTenant($company, $branch, function () use (
                    $company,
                    $branch,
                    $actor,
                    $payload,
                    $fromStation,
                    $toStation,
                    $vehicle,
                    $driverId,
                    $bilties,
                    $externalLines,
                    $inwardLineIds,
                ): PartloadChallan {
                    $allocation = $this->numbers->allocateNext(
                        companyId: $company->id,
                        documentType: DocumentNumberType::PartloadChallan,
                        scopeType: DocumentNumberScopeType::Company,
                        branchId: null,
                    );

                    $lineSnapshots = [
                        ...$this->buildLineSnapshots($bilties),
                        ...$this->buildExternalLineSnapshots($externalLines),
                    ];
                    $aggregates = $this->aggregateLines($lineSnapshots);
                    $amounts = $this->normalizeHeaderAmounts($payload);
                    $amounts['crossing_freight'] = $this->sumCrossingFreightFromLineSnapshots(
                        $lineSnapshots,
                        $bilties,
                    );
                    $totalAmount = PartloadChallanTotals::computeTotal([
                        ...$amounts,
                        'to_pay_amount' => $aggregates['to_pay_amount'],
                    ]);

                    $challan = PartloadChallan::query()->create([
                        'id' => (string) Str::uuid(),
                        'company_id' => $company->id,
                        'branch_id' => $branch->id,
                        'challan_number' => $allocation['number'],
                        'challan_date' => filled($payload['challan_date'] ?? null)
                            ? CarbonImmutable::parse((string) $payload['challan_date'])->toDateString()
                            : CompanyBusinessClock::today($company),
                        'from_station_id' => $fromStation->id,
                        'to_station_id' => $toStation->id,
                        'vehicle_id' => $vehicle->id,
                        'driver_party_id' => $driverId,
                        'ownership_mode' => $vehicle->ownership,
                        'status' => PartloadChallanStatus::Created,
                        'truck_freight' => $amounts['truck_freight'],
                        'labour_charge' => $amounts['labour_charge'],
                        'kat' => $amounts['kat'],
                        'home_delivery_charge' => $amounts['home_delivery_charge'],
                        'cash_received' => $amounts['cash_received'],
                        'cash_payment' => $amounts['cash_payment'],
                        'total_packages' => $aggregates['total_packages'],
                        'total_weight_kg' => $aggregates['total_weight_kg'],
                        'to_pay_amount' => $aggregates['to_pay_amount'],
                        'paid_amount' => $aggregates['paid_amount'],
                        'crossing_freight' => $amounts['crossing_freight'],
                        'cartage_dalali_pf' => $amounts['cartage_dalali_pf'],
                        'gst_amount' => $amounts['gst_amount'],
                        'total_amount' => $totalAmount,
                        'to_account_party_id' => filled($payload['to_account_party_id'] ?? null)
                            ? (string) $payload['to_account_party_id']
                            : null,
                        'delivery_at_party_id' => filled($payload['delivery_at_party_id'] ?? null)
                            ? (string) $payload['delivery_at_party_id']
                            : null,
                        'remark' => filled($payload['remark'] ?? null) ? trim((string) $payload['remark']) : null,
                        'created_by_user_id' => $actor->id,
                    ]);

                    foreach ($lineSnapshots as $index => $snapshot) {
                        PartloadChallanLine::query()->create([
                            'id' => (string) Str::uuid(),
                            'company_id' => $company->id,
                            'partload_challan_id' => $challan->id,
                            'lorry_receipt_id' => $snapshot['lorry_receipt_id'],
                            'partload_inward_line_id' => $snapshot['partload_inward_line_id'],
                            'to_station_id' => $snapshot['to_station_id'],
                            'position' => $index + 1,
                            'packages' => $snapshot['packages'],
                            'weight_kg' => $snapshot['weight_kg'],
                            'freight_amount' => $snapshot['freight_amount'],
                            'freight_payment_term' => $snapshot['freight_payment_term'],
                        ]);
                    }

                    $this->syncForwardInwardAllocation($branch, $bilties->pluck('id'));
                    $this->syncExternalForwardInwardAllocation($branch, $inwardLineIds);

                    $this->audit->write(
                        AuditAction::Created,
                        PartloadChallan::class,
                        $challan->id,
                        remark: 'Partload Challan created',
                        before: null,
                        after: [
                            'challan_number' => $challan->challan_number,
                            'status' => $challan->status->value,
                            'line_count' => count($lineSnapshots),
                        ],
                    );

                    $fresh = $challan->fresh(['lines', 'fromStation', 'toStation', 'vehicle', 'driver'])
                        ?? $challan;
                    $fresh = $this->applyTransitSideEffects($fresh, $actor);
                    app(OperationalNotificationBridge::class)->partloadChallanCreated($company, $branch, $fresh, $actor);

                    return $fresh;
                });
            });
        } catch (UniqueConstraintViolationException $e) {
            throw new PartloadConflictException(
                'One or more selected Bilties are already loaded on an active Challan.',
                previous: $e,
            );
        }
    }

    public function dispatch(PartloadChallan $challan, User $actor): PartloadChallan
    {
        $company = Company::query()->findOrFail($challan->company_id);
        $branch = Branch::query()->findOrFail($challan->branch_id);
        $this->assertEntitled($company);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_CHALLAN_DISPATCH);
        $this->ensureTenantMatches($company, $branch);

        return $this->auditedTransaction->run(function () use ($challan, $actor, $company, $branch): PartloadChallan {
            return $this->withTenant($company, $branch, function () use ($challan, $actor): PartloadChallan {
                return $this->dispatchWithinTenant($challan->fresh(['lines']) ?? $challan, $actor, false);
            });
        });
    }

    /**
     * Dispatch a child Challan while its Main Challan is being dispatched (tenant already active).
     */
    public function dispatchFromMain(PartloadChallan $challan, User $actor): PartloadChallan
    {
        return $this->dispatchWithinTenant($challan->fresh(['lines']) ?? $challan, $actor, true);
    }

    public function cancel(PartloadChallan $challan, User $actor, string $remark): PartloadChallan
    {
        $company = Company::query()->findOrFail($challan->company_id);
        $branch = Branch::query()->findOrFail($challan->branch_id);
        $this->assertEntitled($company);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_CHALLAN_CANCEL);
        $this->ensureTenantMatches($company, $branch);

        $remark = trim($remark);
        if ($remark === '') {
            throw ValidationException::withMessages([
                'cancellation_remark' => 'Cancellation remark is required.',
            ]);
        }

        return $this->auditedTransaction->run(function () use ($challan, $actor, $company, $branch, $remark): PartloadChallan {
            return $this->withTenant($company, $branch, function () use ($challan, $company, $branch, $actor, $remark): PartloadChallan {
                $locked = PartloadChallan::query()
                    ->whereKey($challan->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($locked->status === PartloadChallanStatus::Cancelled) {
                    return $locked;
                }

                if ($locked->status === PartloadChallanStatus::Completed) {
                    throw new PartloadConflictException('Completed Challans cannot be cancelled.');
                }

                if ($locked->inwardRegister()->whereNull('deleted_at')->exists()) {
                    throw new PartloadConflictException('Challan already has an Inward Register and cannot be cancelled.');
                }

                $before = ['status' => $locked->status->value];

                $cancelledInwardLineIds = PartloadChallanLine::query()
                    ->where('partload_challan_id', $locked->id)
                    ->whereNull('deleted_at')
                    ->pluck('partload_inward_line_id')
                    ->filter(static fn (?string $id): bool => filled($id))
                    ->values();

                if (in_array($locked->status, [PartloadChallanStatus::Created, PartloadChallanStatus::InProgress], true)) {
                    $lineLrIds = PartloadChallanLine::query()
                        ->where('partload_challan_id', $locked->id)
                        ->whereNull('deleted_at')
                        ->pluck('lorry_receipt_id')
                        ->filter(static fn (?string $id): bool => filled($id))
                        ->values();

                    $priorInwardLrIds = PartloadInwardLine::query()
                        ->where('company_id', $locked->company_id)
                        ->whereIn('lorry_receipt_id', $lineLrIds)
                        ->whereNull('deleted_at')
                        ->pluck('lorry_receipt_id');

                    $revertableIds = $lineLrIds->diff($priorInwardLrIds)->values();
                    if ($revertableIds->isNotEmpty()) {
                        LorryReceipt::query()
                            ->whereIn('id', $revertableIds)
                            ->where('status', LrStatus::InProgress->value)
                            ->update(['status' => LrStatus::Pending->value]);
                    }
                }

                $cancelledLineIds = PartloadChallanLine::query()
                    ->where('partload_challan_id', $locked->id)
                    ->whereNull('deleted_at')
                    ->pluck('lorry_receipt_id')
                    ->filter(static fn (?string $id): bool => filled($id))
                    ->values();

                PartloadChallanLine::query()
                    ->where('partload_challan_id', $locked->id)
                    ->whereNull('deleted_at')
                    ->update(['deleted_at' => now()]);

                $this->syncForwardInwardAllocation($branch, $cancelledLineIds);
                $this->syncExternalForwardInwardAllocation($branch, $cancelledInwardLineIds);

                $locked->forceFill([
                    'status' => PartloadChallanStatus::Cancelled,
                    'cancelled_at' => now(),
                    'cancellation_remark' => $remark,
                ])->save();

                $this->audit->write(
                    AuditAction::Cancelled,
                    PartloadChallan::class,
                    $locked->id,
                    remark: $remark,
                    before: $before,
                    after: ['status' => PartloadChallanStatus::Cancelled->value],
                    cancellationReason: $remark,
                    cancellationAt: $locked->cancelled_at ?? now(),
                );

                $this->accounting->postPartloadChallanCancelled($locked, $actor, $remark);
                $fresh = $locked->fresh() ?? $locked;
                app(OperationalNotificationBridge::class)->partloadCancelled(
                    $company,
                    $branch,
                    'Partload Challan '.$fresh->challan_number,
                    'partload_challan',
                    $fresh->id,
                    $remark,
                    $actor,
                );

                return $fresh;
            });
        });
    }

    /**
     * Legacy save places Bilties In Transit immediately. Status stays Created until a Main Challan
     * moves the Challan to In Progress. Accounting posts once, on the first operational save.
     */
    private function applyTransitSideEffects(PartloadChallan $challan, User $actor): PartloadChallan
    {
        $locked = PartloadChallan::query()
            ->whereKey($challan->id)
            ->lockForUpdate()
            ->with('lines')
            ->firstOrFail();

        $alreadyPosted = $locked->dispatched_at !== null;
        if (! $alreadyPosted) {
            $locked->forceFill(['dispatched_at' => now()])->save();
        }

        $lrIds = $locked->lines
            ->whereNull('deleted_at')
            ->pluck('lorry_receipt_id')
            ->filter(static fn (?string $id): bool => filled($id))
            ->values();
        if ($lrIds->isNotEmpty()) {
            LorryReceipt::query()
                ->whereIn('id', $lrIds)
                ->where('status', LrStatus::Pending->value)
                ->update(['status' => LrStatus::InProgress->value]);
        }

        $fresh = $locked->fresh(['lines', 'fromStation', 'toStation', 'vehicle', 'driver']) ?? $locked;
        if (! $alreadyPosted) {
            $this->accounting->postPartloadChallanDispatched($fresh, $actor);
            $dispatchCompany = Company::query()->find($fresh->company_id);
            $dispatchBranch = Branch::query()->find($fresh->branch_id);
            if ($dispatchCompany !== null && $dispatchBranch !== null) {
                app(OperationalNotificationBridge::class)->partloadChallanDispatched($dispatchCompany, $dispatchBranch, $fresh, $actor);
            }
        }

        return $fresh;
    }

    private function dispatchWithinTenant(PartloadChallan $challan, User $actor, bool $fromMain = false): PartloadChallan
    {
        $locked = PartloadChallan::query()
            ->whereKey($challan->id)
            ->lockForUpdate()
            ->with('lines')
            ->firstOrFail();

        if (in_array($locked->status, [PartloadChallanStatus::InProgress, PartloadChallanStatus::Completed], true)) {
            return $locked;
        }

        if ($locked->status === PartloadChallanStatus::Cancelled) {
            throw new PartloadConflictException('Cancelled Challans cannot be dispatched.');
        }

        if (filled($locked->partload_main_challan_id) && ! $fromMain) {
            return $locked;
        }

        return $this->applyTransitSideEffects($locked, $actor);
    }

    /**
     * @param  list<string>  $lrIds
     * @return Collection<int, LorryReceipt>
     */
    private function loadEligibleBiltiesForCreate(Company $company, Branch $branch, array $lrIds, bool $allowReleasedInTransit = false): Collection
    {
        $bilties = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('workflow_context', LrWorkflowContext::Partload->value)
            ->whereIn('id', $lrIds)
            ->whereNull('deleted_at')
            ->with([
                'goodsRows',
                'partloadDeliveryReceipt',
                'partloadChallanLines' => fn ($q) => $q->whereNull('deleted_at')->whereHas('challan', fn (Builder $c) => $c->whereNull('deleted_at')->whereIn('status', PartloadChallanStatus::occupyingValues())),
                'partloadInwardLines' => fn ($q) => $q->whereNull('deleted_at')->with('inwardRegister')->orderByDesc('created_at'),
            ])
            ->get();

        if ($bilties->count() !== count($lrIds)) {
            throw ValidationException::withMessages([
                'lorry_receipt_ids' => 'One or more Bilties were not found in this company.',
            ]);
        }

        foreach ($bilties as $bilty) {
            if ($bilty->cancelled_at !== null) {
                throw ValidationException::withMessages([
                    'lorry_receipt_ids' => "Bilty {$bilty->lr_number} is cancelled.",
                ]);
            }

            if ($bilty->from_station_id === null || $bilty->to_station_id === null) {
                throw ValidationException::withMessages([
                    'lorry_receipt_ids' => "Bilty {$bilty->lr_number} requires From and To stations.",
                ]);
            }

            if ($bilty->status === LrStatus::Pending) {
                if ($bilty->branch_id !== $branch->id) {
                    throw ValidationException::withMessages([
                        'lorry_receipt_ids' => "Bilty {$bilty->lr_number} does not belong to this branch.",
                    ]);
                }

                if ($bilty->partloadChallanLines->isNotEmpty()) {
                    throw new PartloadConflictException(
                        "Bilty {$bilty->lr_number} is already loaded on an active Challan.",
                    );
                }

                continue;
            }

            if ($bilty->status === LrStatus::InProgress
                && $bilty->partloadDeliveryReceipt === null
                && $this->isTransshippableAtBranch($bilty, $branch)
            ) {
                continue;
            }

            if (
                $allowReleasedInTransit
                && $bilty->status === LrStatus::InProgress
                && $bilty->partloadDeliveryReceipt === null
                && $bilty->partloadChallanLines->isEmpty()
            ) {
                continue;
            }

            if ($bilty->partloadChallanLines->isNotEmpty()) {
                throw new PartloadConflictException(
                    "Bilty {$bilty->lr_number} is already loaded on an active Challan.",
                );
            }

            throw ValidationException::withMessages([
                'lorry_receipt_ids' => "Bilty {$bilty->lr_number} is not eligible for loading.",
            ]);
        }

        return $bilties->values();
    }

    /**
     * @param  Collection<int, LorryReceipt>  $bilties
     * @return list<array{
     *     lorry_receipt_id: string|null,
     *     partload_inward_line_id: string|null,
     *     to_station_id: string,
     *     packages: string,
     *     weight_kg: string,
     *     freight_amount: string,
     *     freight_payment_term: string|null
     * }>
     */
    private function buildLineSnapshots(Collection $bilties): array
    {
        $snapshots = [];

        foreach ($bilties as $bilty) {
            $quantities = $this->effectiveLoadingQuantities($bilty);
            $term = $bilty->freight_payment_term?->value;

            $snapshots[] = [
                'lorry_receipt_id' => $bilty->id,
                'partload_inward_line_id' => null,
                'to_station_id' => (string) $bilty->to_station_id,
                'packages' => $quantities['packages'],
                'weight_kg' => $quantities['weight_kg'],
                'freight_amount' => DecimalMoney::normalize($bilty->freight_total, 2),
                'freight_payment_term' => $term,
            ];
        }

        return $snapshots;
    }

    /**
     * @param  Collection<int, PartloadInwardLine>  $inwardLines
     * @return list<array{
     *     lorry_receipt_id: string|null,
     *     partload_inward_line_id: string,
     *     to_station_id: string,
     *     packages: string,
     *     weight_kg: string,
     *     freight_amount: string,
     *     freight_payment_term: string|null
     * }>
     */
    private function buildExternalLineSnapshots(Collection $inwardLines): array
    {
        $snapshots = [];

        foreach ($inwardLines as $line) {
            $snapshots[] = [
                'lorry_receipt_id' => null,
                'partload_inward_line_id' => $line->id,
                'to_station_id' => (string) $line->to_station_id,
                'packages' => DecimalMoney::normalize($line->packages, 3),
                'weight_kg' => DecimalMoney::normalize($line->weight_kg, 3),
                'freight_amount' => DecimalMoney::normalize($line->freight, 2),
                'freight_payment_term' => $this->mapBasisOfBookingToFreightTerm($line->basis_of_booking),
            ];
        }

        return $snapshots;
    }

    /**
     * @param  list<string>  $inwardLineIds
     * @return Collection<int, PartloadInwardLine>
     */
    private function loadEligibleExternalForwardLinesForCreate(
        Company $company,
        Branch $branch,
        array $inwardLineIds,
        ?string $allowReleasedOnChallanId = null,
    ): Collection {
        $lines = PartloadInwardLine::query()
            ->where('company_id', $company->id)
            ->whereIn('id', $inwardLineIds)
            ->whereNull('lorry_receipt_id')
            ->whereNull('deleted_at')
            ->where('disposition', PartloadInwardDisposition::Forward->value)
            ->where('status', PartloadInwardLineStatus::Pending->value)
            ->whereHas('inwardRegister', fn (Builder $query) => $query
                ->where('branch_id', $branch->id)
                ->whereNull('deleted_at'))
            ->with(['inwardRegister', 'fromStation', 'toStation', 'consignee', 'goodsType'])
            ->get();

        if ($lines->count() !== count($inwardLineIds)) {
            throw ValidationException::withMessages([
                'partload_inward_line_ids' => 'One or more external Forward GR lines were not found or are not eligible.',
            ]);
        }

        foreach ($lines as $line) {
            if ($line->to_station_id === null) {
                throw ValidationException::withMessages([
                    'partload_inward_line_ids' => "GR {$line->displayGrNumber()} requires a To station.",
                ]);
            }

            $occupied = PartloadChallanLine::query()
                ->where('partload_inward_line_id', $line->id)
                ->whereNull('deleted_at')
                ->when(
                    filled($allowReleasedOnChallanId),
                    fn (Builder $query) => $query->where('partload_challan_id', '!=', $allowReleasedOnChallanId),
                )
                ->whereHas('challan', function (Builder $query): void {
                    $query->whereNull('deleted_at')
                        ->whereIn('status', PartloadChallanStatus::occupyingValues());
                })
                ->exists();

            if ($occupied) {
                throw new PartloadConflictException(
                    "GR {$line->displayGrNumber()} is already loaded on an active Challan.",
                );
            }
        }

        return $lines->values();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{0: list<string>, 1: list<string>}
     */
    private function resolveSelectedLineIds(array $payload): array
    {
        $lrIds = array_values(array_unique(array_filter(
            $payload['lorry_receipt_ids'] ?? [],
            static fn (mixed $id): bool => filled($id),
        )));

        $inwardLineIds = array_values(array_unique(array_filter(
            $payload['partload_inward_line_ids'] ?? [],
            static fn (mixed $id): bool => filled($id),
        )));

        if ($lrIds === [] && $inwardLineIds === []) {
            throw ValidationException::withMessages([
                'lorry_receipt_ids' => 'Select at least one eligible GR or Bilty.',
            ]);
        }

        return [$lrIds, $inwardLineIds];
    }

    private function mapBasisOfBookingToFreightTerm(?string $basis): ?string
    {
        return match (trim((string) $basis)) {
            'Paid' => PartloadFreightPaymentTerm::Paid->value,
            'To Pay' => PartloadFreightPaymentTerm::ToPay->value,
            default => null,
        };
    }

    /**
     * @param  list<array{packages: string, weight_kg: string, freight_amount: string, freight_payment_term: string|null}>  $lines
     * @return array{total_packages: string, total_weight_kg: string, to_pay_amount: string, paid_amount: string}
     */
    private function aggregateLines(array $lines): array
    {
        $packages = '0.000';
        $weight = '0.000';
        $toPay = '0.00';
        $paid = '0.00';

        foreach ($lines as $line) {
            $packages = bcadd($packages, DecimalMoney::normalize($line['packages'], 3), 3);
            $weight = bcadd($weight, DecimalMoney::normalize($line['weight_kg'], 3), 3);
            $freight = DecimalMoney::normalize($line['freight_amount'], 2);
            // Legacy Paid Amt / Adv. Rec. includes Paid and TBB freight; To Pay is To Pay only.
            if ($line['freight_payment_term'] === PartloadFreightPaymentTerm::ToPay->value) {
                $toPay = bcadd($toPay, $freight, 2);
            } elseif (in_array($line['freight_payment_term'], [
                PartloadFreightPaymentTerm::Paid->value,
                PartloadFreightPaymentTerm::ToBeBilled->value,
            ], true)) {
                $paid = bcadd($paid, $freight, 2);
            }
        }

        return [
            'total_packages' => $packages,
            'total_weight_kg' => $weight,
            'to_pay_amount' => $toPay,
            'paid_amount' => $paid,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{
     *     truck_freight: string,
     *     labour_charge: string,
     *     kat: string,
     *     home_delivery_charge: string,
     *     cash_received: string,
     *     cash_payment: string,
     *     crossing_freight: string,
     *     cartage_dalali_pf: string,
     *     gst_amount: string
     * }
     */
    private function normalizeHeaderAmounts(array $payload): array
    {
        $keys = [
            'truck_freight',
            'labour_charge',
            'kat',
            'home_delivery_charge',
            'cash_received',
            'cash_payment',
            'crossing_freight',
            'cartage_dalali_pf',
            'gst_amount',
        ];

        $out = [];
        foreach ($keys as $key) {
            $out[$key] = number_format((float) ($payload[$key] ?? 0), 2, '.', '');
        }

        return $out;
    }

    /**
     * @param  list<array{
     *     lorry_receipt_id: string|null,
     *     partload_inward_line_id: string|null,
     *     freight_amount: string
     * }>  $lineSnapshots
     * @param  Collection<int, LorryReceipt>  $bilties
     */
    /**
     * Stored crossing on the Challan header, or line-derived crossing when the header is zero.
     */
    public function resolvedCrossingFreight(PartloadChallan $challan): string
    {
        $stored = number_format((float) $challan->crossing_freight, 2, '.', '');
        if (bccomp($stored, '0.00', 2) !== 0) {
            return $stored;
        }

        $challan->loadMissing([
            'lines.lorryReceipt.partloadInwardLines',
            'lines.lorryReceipt.goodsRows',
        ]);

        $lineSnapshots = [];
        foreach ($challan->lines->whereNull('deleted_at') as $line) {
            $lineSnapshots[] = [
                'lorry_receipt_id' => $line->lorry_receipt_id,
                'partload_inward_line_id' => $line->partload_inward_line_id,
                'freight_amount' => (string) $line->freight_amount,
            ];
        }

        $bilties = $challan->lines
            ->map(fn ($line) => $line->lorryReceipt)
            ->filter()
            ->unique('id')
            ->values();

        return $this->sumCrossingFreightFromLineSnapshots($lineSnapshots, $bilties);
    }

    private function sumCrossingFreightFromLineSnapshots(array $lineSnapshots, Collection $bilties): string
    {
        $biltyById = $bilties->keyBy('id');
        $sum = '0.00';

        foreach ($lineSnapshots as $snapshot) {
            $isCrossing = false;

            if (filled($snapshot['partload_inward_line_id'] ?? null)) {
                $isCrossing = true;
            } elseif (filled($snapshot['lorry_receipt_id'] ?? null)) {
                /** @var LorryReceipt|null $bilty */
                $bilty = $biltyById->get($snapshot['lorry_receipt_id']);
                if ($bilty !== null) {
                    $isCrossing = $this->effectiveLoadingQuantities($bilty)['is_transshipment'];
                }
            }

            if ($isCrossing) {
                $sum = bcadd($sum, DecimalMoney::normalize($snapshot['freight_amount'], 2), 2);
            }
        }

        return $sum;
    }

    private function requireStation(Company $company, string $stationId, string $field): Station
    {
        $station = Station::query()
            ->whereKey($stationId)
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->where(function ($query) use ($company): void {
                $query->where('owner_user_id', $company->owner_user_id)
                    ->orWhereNull('owner_user_id');
            })
            ->first();

        if ($station === null) {
            throw ValidationException::withMessages([
                $field => 'Station was not found.',
            ]);
        }

        return $station;
    }

    private function requireVehicle(Company $company, Branch $branch, string $vehicleId): Vehicle
    {
        $vehicle = Vehicle::query()
            ->where('company_id', $company->id)
            ->whereKey($vehicleId)
            ->whereNull('deleted_at')
            ->first();

        if ($vehicle === null) {
            throw ValidationException::withMessages([
                'vehicle_id' => 'Vehicle was not found.',
            ]);
        }

        if ($vehicle->branch_id !== null && $vehicle->branch_id !== $branch->id) {
            throw ValidationException::withMessages([
                'vehicle_id' => 'Vehicle is not visible in this branch.',
            ]);
        }

        if (! in_array($vehicle->ownership, [VehicleOwnership::Own, VehicleOwnership::Market], true)) {
            throw ValidationException::withMessages([
                'vehicle_id' => 'Vehicle ownership is invalid for Partload Challan.',
            ]);
        }

        if (! app(CompanyCapabilityResolver::class)->allowsVehicleOwnership($company, $vehicle->ownership, forMutation: true)) {
            throw ValidationException::withMessages([
                'vehicle_id' => $vehicle->ownership === VehicleOwnership::Own
                    ? 'Own vehicles require an active OwnFleet subscription.'
                    : 'Selected vehicle ownership is not included in this Company subscription.',
            ]);
        }

        return $vehicle;
    }

    private function assertDriverParty(Company $company, Branch $branch, string $partyId): void
    {
        $party = Party::query()
            ->where('company_id', $company->id)
            ->whereKey($partyId)
            ->whereNull('deleted_at')
            ->first();

        if ($party === null) {
            throw ValidationException::withMessages([
                'driver_party_id' => 'Driver party was not found.',
            ]);
        }

        $isDriver = PartyRole::query()
            ->where('company_id', $company->id)
            ->where('party_id', $partyId)
            ->where('role', PartyRoleType::Driver->value)
            ->whereNull('deleted_at')
            ->exists();

        if (! $isDriver) {
            throw ValidationException::withMessages([
                'driver_party_id' => 'Selected party is not a Driver.',
            ]);
        }

        if ($party->branch_id !== null && $party->branch_id !== $branch->id) {
            throw ValidationException::withMessages([
                'driver_party_id' => 'Driver is not visible in this branch.',
            ]);
        }
    }

    private function assertEntitled(Company $company): void
    {
        $this->entitlementGate->assertBranchMutationAllowed($company);

        if (! $this->entitlements->isEntitled($company, SubscriptionModule::Partload)) {
            throw new PartloadAuthorizationException('Partload module is not entitled for this company.');
        }

        $capabilities = app(CompanyCapabilityResolver::class);
        if (! $capabilities->allowsMutate($company, CompanyCapabilities::PARTLOAD_CHALLANS)) {
            throw new PartloadAuthorizationException($capabilities->denyMessage($company, CompanyCapabilities::PARTLOAD_CHALLANS));
        }
    }

    private function assertPermission(User $actor, Company $company, Branch $branch, string $code): void
    {
        if ((int) $actor->id === (int) $company->owner_user_id) {
            return;
        }

        if (! $this->authorizer->allowsCustomer($actor, $code, $company, $branch)) {
            throw new PartloadAuthorizationException('You are not authorized for this Partload action.');
        }
    }

    private function ensureTenantMatches(Company $company, Branch $branch): void
    {
        if ($branch->company_id !== $company->id) {
            throw new PartloadDomainException('Branch does not belong to company.');
        }
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    /**
     * Forward inward lines stay pending until another occupying Challan holds them.
     * The inbound Challan recorded on the inward register does not count as that onward allocation.
     *
     * @param  iterable<int, mixed>  $lorryReceiptIds
     */
    private function syncForwardInwardAllocation(Branch $branch, iterable $lorryReceiptIds): void
    {
        $ids = collect($lorryReceiptIds)
            ->filter(static fn (mixed $id): bool => filled($id))
            ->map(static fn (mixed $id): string => (string) $id)
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return;
        }

        $lines = PartloadInwardLine::query()
            ->whereIn('lorry_receipt_id', $ids->all())
            ->where('disposition', PartloadInwardDisposition::Forward->value)
            ->whereNull('deleted_at')
            ->whereHas('inwardRegister', fn (Builder $query) => $query
                ->where('branch_id', $branch->id)
                ->whereNull('deleted_at'))
            ->with('inwardRegister')
            ->orderByDesc('created_at')
            ->get()
            ->unique('lorry_receipt_id');

        foreach ($lines as $line) {
            $sourceChallanId = $line->inwardRegister?->partload_challan_id;
            $allocated = PartloadChallanLine::query()
                ->where('lorry_receipt_id', $line->lorry_receipt_id)
                ->whereNull('deleted_at')
                ->when(
                    filled($sourceChallanId),
                    fn (Builder $query) => $query->where('partload_challan_id', '!=', $sourceChallanId),
                )
                ->whereHas('challan', function (Builder $query): void {
                    $query->whereNull('deleted_at')
                        ->whereIn('status', PartloadChallanStatus::occupyingValues());
                })
                ->exists();

            $status = $allocated
                ? PartloadInwardLineStatus::Challaned
                : PartloadInwardLineStatus::Pending;

            if ($line->status !== $status) {
                $line->forceFill(['status' => $status])->save();
            }
        }
    }

    /**
     * External forward inward lines (no Bilty) stay pending until an occupying Challan references them.
     *
     * @param  iterable<int, mixed>  $inwardLineIds
     */
    private function syncExternalForwardInwardAllocation(Branch $branch, iterable $inwardLineIds): void
    {
        $ids = collect($inwardLineIds)
            ->filter(static fn (mixed $id): bool => filled($id))
            ->map(static fn (mixed $id): string => (string) $id)
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return;
        }

        $lines = PartloadInwardLine::query()
            ->whereIn('id', $ids->all())
            ->whereNull('lorry_receipt_id')
            ->where('disposition', PartloadInwardDisposition::Forward->value)
            ->whereNull('deleted_at')
            ->whereHas('inwardRegister', fn (Builder $query) => $query
                ->where('branch_id', $branch->id)
                ->whereNull('deleted_at'))
            ->get();

        foreach ($lines as $line) {
            $allocated = PartloadChallanLine::query()
                ->where('partload_inward_line_id', $line->id)
                ->whereNull('deleted_at')
                ->whereHas('challan', function (Builder $query): void {
                    $query->whereNull('deleted_at')
                        ->whereIn('status', PartloadChallanStatus::occupyingValues());
                })
                ->exists();

            $status = $allocated
                ? PartloadInwardLineStatus::Challaned
                : PartloadInwardLineStatus::Pending;

            if ($line->status !== $status) {
                $line->forceFill(['status' => $status])->save();
            }
        }
    }

    private function withTenant(Company $company, Branch $branch, callable $callback): mixed
    {
        $previous = TenantContextHolder::get();
        TenantContextHolder::inject(new TenantContext(
            companyId: $company->id,
            branchId: $branch->id,
            ownerId: (string) $company->owner_user_id,
            isInternal: false,
            isOwnerScope: false,
        ));

        try {
            return $callback();
        } finally {
            if ($previous === null) {
                TenantContextHolder::clear();
            } else {
                TenantContextHolder::inject($previous);
            }
        }
    }
}
