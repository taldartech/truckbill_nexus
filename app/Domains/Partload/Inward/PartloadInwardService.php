<?php

namespace App\Domains\Partload\Inward;

use App\Domains\Communications\OperationalNotificationBridge;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Numbering\DocumentNumberAllocator;
use App\Domains\Numbering\Enums\DocumentNumberScopeType;
use App\Domains\Numbering\Enums\DocumentNumberType;
use App\Domains\Partload\Enums\PartloadChallanStatus;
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
use App\Models\PartloadInwardRegister;
use App\Models\Station;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Money\DecimalMoney;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Inward Registers for Partload receiving (Rules §12).
 *
 * Electronic path: one register per In Progress Challan FK.
 * Manual path (legacy): typed challan_number / challan_date without FK.
 */
final class PartloadInwardService
{
    public function __construct(
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly CoreModuleEntitlementResolver $entitlements = new CoreModuleEntitlementResolver,
        private readonly SubscriptionEntitlementGate $entitlementGate = new SubscriptionEntitlementGate,
        private readonly DocumentNumberAllocator $numbers = new DocumentNumberAllocator,
    ) {}

    /**
     * @return LengthAwarePaginator<int, PartloadInwardRegister>
     */
    public function search(
        Company $company,
        Branch $branch,
        ?string $search = null,
        ?string $fromDate = null,
        ?string $toDate = null,
        ?string $fromStationId = null,
        ?string $vehicleId = null,
        int $perPage = 15,
    ): LengthAwarePaginator {
        $this->ensureTenantMatches($company, $branch);

        return $this->withTenant($company, $branch, function () use (
            $company,
            $branch,
            $search,
            $fromDate,
            $toDate,
            $fromStationId,
            $vehicleId,
            $perPage,
        ): LengthAwarePaginator {
            $query = PartloadInwardRegister::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->whereNull('deleted_at')
                ->with(['challan', 'fromStation', 'toStation', 'vehicle', 'driver', 'lines'])
                ->orderByDesc('inward_date')
                ->orderByDesc('created_at');

            $term = trim((string) $search);
            if ($term !== '') {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $query->where(function ($inner) use ($like): void {
                    $inner->where('inward_number', 'like', $like)
                        ->orWhere('challan_number', 'like', $like)
                        ->orWhere('driver_name', 'like', $like)
                        ->orWhereHas('challan', fn ($c) => $c->where('challan_number', 'like', $like))
                        ->orWhereHas('vehicle', fn ($v) => $v->where('registration_number', 'like', $like))
                        ->orWhereHas('driver', fn ($d) => $d->where('name', 'like', $like));
                });
            }

            if (filled($fromDate)) {
                $query->whereDate('inward_date', '>=', (string) $fromDate);
            }
            if (filled($toDate)) {
                $query->whereDate('inward_date', '<=', (string) $toDate);
            }
            if (filled($fromStationId)) {
                $query->where('from_station_id', $fromStationId);
            }
            if (filled($vehicleId)) {
                $query->where('vehicle_id', $vehicleId);
            }

            return $query->paginate($perPage)->withQueryString();
        });
    }

    /**
     * In Progress Challans ready to be received into an Inward Register.
     *
     * Legacy: inward is recorded at the receiving branch. Nexus electronic path therefore
     * includes origin-branch challans and destination-station challans for this branch
     * (stations sharing the branch city / city_id when geography is configured).
     *
     * @return Collection<int, PartloadChallan>
     */
    public function eligibleChallansForInward(Company $company, Branch $branch): Collection
    {
        $this->ensureTenantMatches($company, $branch);

        return $this->withTenant($company, $branch, function () use ($company, $branch): Collection {
            $receivingStationIds = $this->receivingStationIdsForBranch($company, $branch);

            return PartloadChallan::query()
                ->where('company_id', $company->id)
                ->where('status', PartloadChallanStatus::InProgress->value)
                ->whereNull('deleted_at')
                ->where(function ($scope) use ($branch, $receivingStationIds): void {
                    $scope->where('branch_id', $branch->id);
                    if ($receivingStationIds !== []) {
                        $scope->orWhereIn('to_station_id', $receivingStationIds);
                    }
                })
                ->whereDoesntHave('inwardRegister', fn ($q) => $q->whereNull('deleted_at'))
                ->with([
                    'fromStation',
                    'toStation',
                    'vehicle',
                    'driver',
                    'lines' => fn ($q) => $q->whereNull('deleted_at')->with([
                        'toStation',
                        'lorryReceipt.consignor',
                        'lorryReceipt.consignee',
                        'lorryReceipt.billingCustomer',
                        'lorryReceipt.fromStation',
                        'lorryReceipt.toStation',
                        'lorryReceipt.goodsRows.goodsType',
                    ]),
                ])
                ->orderByDesc('dispatched_at')
                ->orderByDesc('challan_date')
                ->limit(100)
                ->get();
        });
    }

    public function findForBranch(Company $company, Branch $branch, string $inwardId): PartloadInwardRegister
    {
        $this->ensureTenantMatches($company, $branch);

        $inward = PartloadInwardRegister::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->with([
                'challan.vehicle',
                'challan.driver',
                'fromStation',
                'toStation',
                'vehicle',
                'driver',
                'lines.lorryReceipt.consignor',
                'lines.lorryReceipt.consignee',
                'lines.lorryReceipt.billingCustomer',
                'lines.lorryReceipt.fromStation',
                'lines.lorryReceipt.toStation',
                'lines.lorryReceipt.goodsRows.goodsType',
                'lines.deliveryReceipt',
            ])
            ->find($inwardId);

        if ($inward === null) {
            throw new PartloadDomainException('Inward Register was not found in this branch.');
        }

        return $inward;
    }

    /**
     * @param  array{
     *     partload_challan_id: string,
     *     inward_date?: string|null,
     *     remark?: string|null,
     *     lines?: list<array{lorry_receipt_id: string, disposition?: string, packages?: numeric-string|float|int|null, received_packages?: numeric-string|float|int|null, weight_kg?: numeric-string|float|int|null, received_weight_kg?: numeric-string|float|int|null, is_damaged?: bool, remark?: string|null}>
     * }  $payload
     */
    public function createFromChallan(Company $company, Branch $branch, User $actor, array $payload): PartloadInwardRegister
    {
        $this->assertEntitled($company);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_INWARD_CREATE);
        $this->ensureTenantMatches($company, $branch);

        $challan = PartloadChallan::query()
            ->where('company_id', $company->id)
            ->whereKey((string) $payload['partload_challan_id'])
            ->whereNull('deleted_at')
            ->with([
                'driver',
                'lines' => fn ($q) => $q->whereNull('deleted_at')->with([
                    'lorryReceipt.billingCustomer',
                    'lorryReceipt.goodsRows.goodsType',
                ]),
            ])
            ->first();

        if ($challan === null) {
            throw ValidationException::withMessages([
                'partload_challan_id' => 'Challan was not found.',
            ]);
        }

        if ($challan->status !== PartloadChallanStatus::InProgress) {
            throw new PartloadConflictException('Only In Progress Challans can be received into an Inward Register.');
        }

        $receivingStationIds = $this->receivingStationIdsForBranch($company, $branch);
        $mayReceive = $challan->branch_id === $branch->id
            || ($receivingStationIds !== [] && in_array($challan->to_station_id, $receivingStationIds, true));
        if (! $mayReceive) {
            throw new PartloadAuthorizationException('This Challan is not eligible for Inward at the active branch.');
        }

        if ($challan->inwardRegister()->whereNull('deleted_at')->exists()) {
            throw new PartloadConflictException('This Challan already has an Inward Register.');
        }

        $lineOverrides = collect($payload['lines'] ?? [])->keyBy('lorry_receipt_id');

        /** @var list<array{challan_line: PartloadChallanLine, packages: numeric-string, weight_kg: numeric-string, shortage_packages: numeric-string, shortage_weight_kg: numeric-string, is_damaged: bool, disposition: PartloadInwardDisposition, remark: string|null, freight: numeric-string, basis_of_booking: string, home_delivery_charge: numeric-string, private_marka: string|null, agent_name: string|null}> $preparedLines */
        $preparedLines = [];
        /** @var PartloadChallanLine $challanLine */
        foreach ($challan->lines as $challanLine) {
            $override = $lineOverrides->get($challanLine->lorry_receipt_id);
            // Legacy resolveDisposition: delivery when line to_station matches receiving branch station set.
            $disposition = $this->resolveDisposition($challanLine->to_station_id, $receivingStationIds, $challan->to_station_id);
            if (is_array($override) && filled($override['disposition'] ?? null)) {
                $disposition = PartloadInwardDisposition::from((string) $override['disposition']);
            }

            $dispatchedPackages = number_format((float) $challanLine->packages, 3, '.', '');
            $dispatchedWeight = number_format((float) $challanLine->weight_kg, 3, '.', '');

            $pkgOverride = is_array($override) ? ($override['packages'] ?? $override['received_packages'] ?? null) : null;
            $wtOverride = is_array($override) ? ($override['weight_kg'] ?? $override['received_weight_kg'] ?? null) : null;
            $receivedPackagesRaw = $pkgOverride !== null
                ? (float) $pkgOverride
                : (float) $dispatchedPackages;
            $receivedWeightRaw = $wtOverride !== null
                ? (float) $wtOverride
                : (float) $dispatchedWeight;

            $receivedPackages = number_format($receivedPackagesRaw, 3, '.', '');
            $receivedWeight = number_format($receivedWeightRaw, 3, '.', '');

            if (bccomp($receivedPackages, '0.000', 3) === -1 || bccomp($receivedPackages, $dispatchedPackages, 3) === 1) {
                throw ValidationException::withMessages([
                    'lines' => "Received packages ({$receivedPackages}) must be between 0 and dispatched packages ({$dispatchedPackages}).",
                ]);
            }

            if (bccomp($receivedWeight, '0.000', 3) === -1 || bccomp($receivedWeight, $dispatchedWeight, 3) === 1) {
                throw ValidationException::withMessages([
                    'lines' => "Received weight ({$receivedWeight} kg) must be between 0 and dispatched weight ({$dispatchedWeight} kg).",
                ]);
            }

            $lorryReceipt = $challanLine->lorryReceipt;
            if ($lorryReceipt === null) {
                throw ValidationException::withMessages([
                    'lines' => 'A Challan line is missing its Bilty.',
                ]);
            }
            $receipt = $this->goodsReceiptSnapshot($lorryReceipt);

            $preparedLines[] = [
                'challan_line' => $challanLine,
                'packages' => $receivedPackages,
                'weight_kg' => $receivedWeight,
                'shortage_packages' => bcsub($dispatchedPackages, $receivedPackages, 3),
                'shortage_weight_kg' => bcsub($dispatchedWeight, $receivedWeight, 3),
                'is_damaged' => (bool) (is_array($override) ? ($override['is_damaged'] ?? false) : false),
                'disposition' => $disposition,
                'remark' => is_array($override) && filled($override['remark'] ?? null)
                    ? trim((string) $override['remark'])
                    : null,
                ...$receipt,
            ];
        }

        try {
            return $this->auditedTransaction->run(function () use (
                $company,
                $branch,
                $actor,
                $payload,
                $challan,
                $preparedLines,
            ): PartloadInwardRegister {
                return $this->withTenant($company, $branch, function () use (
                    $company,
                    $branch,
                    $actor,
                    $payload,
                    $challan,
                    $preparedLines,
                ): PartloadInwardRegister {
                    $allocation = $this->numbers->allocateNext(
                        companyId: $company->id,
                        documentType: DocumentNumberType::PartloadInward,
                        scopeType: DocumentNumberScopeType::Company,
                        branchId: null,
                    );

                    $inward = PartloadInwardRegister::query()->create([
                        'id' => (string) Str::uuid(),
                        'company_id' => $company->id,
                        'branch_id' => $branch->id,
                        'inward_number' => $allocation['number'],
                        'inward_date' => filled($payload['inward_date'] ?? null)
                            ? CarbonImmutable::parse((string) $payload['inward_date'])->toDateString()
                            : CompanyBusinessClock::today($company),
                        'partload_challan_id' => $challan->id,
                        'challan_number' => $challan->challan_number,
                        'challan_date' => $challan->challan_date?->toDateString(),
                        'from_station_id' => $challan->from_station_id,
                        'to_station_id' => $challan->to_station_id,
                        'vehicle_id' => $challan->vehicle_id,
                        'driver_party_id' => $challan->driver_party_id,
                        'driver_name' => $challan->driver?->name,
                        'status' => 'received',
                        'remark' => filled($payload['remark'] ?? null) ? trim((string) $payload['remark']) : null,
                        'created_by_user_id' => $actor->id,
                    ]);

                    $position = 1;
                    foreach ($preparedLines as $lineData) {
                        $challanLine = $lineData['challan_line'];
                        PartloadInwardLine::query()->create([
                            'id' => (string) Str::uuid(),
                            'company_id' => $company->id,
                            'partload_inward_register_id' => $inward->id,
                            'lorry_receipt_id' => $challanLine->lorry_receipt_id,
                            'partload_challan_line_id' => $challanLine->id,
                            'position' => $position++,
                            'packages' => $lineData['packages'],
                            'weight_kg' => $lineData['weight_kg'],
                            'shortage_packages' => $lineData['shortage_packages'],
                            'shortage_weight_kg' => $lineData['shortage_weight_kg'],
                            'is_damaged' => $lineData['is_damaged'],
                            'freight' => $lineData['freight'],
                            'basis_of_booking' => $lineData['basis_of_booking'],
                            'home_delivery_charge' => $lineData['home_delivery_charge'],
                            'private_marka' => $lineData['private_marka'],
                            'agent_name' => $lineData['agent_name'],
                            'disposition' => $lineData['disposition'],
                            'status' => PartloadInwardLineStatus::Pending,
                            'remark' => $lineData['remark'],
                        ]);
                    }

                    $this->applyRegisterTotals($inward);

                    $challan->forceFill([
                        'status' => PartloadChallanStatus::Completed,
                    ])->save();

                    $this->audit->write(
                        AuditAction::Created,
                        PartloadInwardRegister::class,
                        $inward->id,
                        remark: 'Partload Inward Register created',
                        before: null,
                        after: [
                            'inward_number' => $inward->inward_number,
                            'challan_id' => $challan->id,
                        ],
                    );

                    $fresh = $inward->fresh(['lines', 'challan']) ?? $inward;
                    app(OperationalNotificationBridge::class)->partloadInwardRecorded($company, $branch, $fresh, $actor);

                    return $fresh;
                });
            });
        } catch (UniqueConstraintViolationException $e) {
            throw new PartloadConflictException(
                'An Inward Register already exists for this Challan.',
                previous: $e,
            );
        }
    }

    /**
     * Legacy-style manual Inward: typed challan meta + existing Partload Bilty lines.
     *
     * @param  array{
     *     challan_number: string,
     *     challan_date: string,
     *     from_station_id: string,
     *     to_station_id: string,
     *     vehicle_id?: string|null,
     *     driver_party_id?: string|null,
     *     driver_name?: string|null,
     *     inward_date?: string|null,
     *     remark?: string|null,
     *     lines: list<array{lorry_receipt_id: string, disposition?: string, packages: numeric-string|float|int, weight_kg: numeric-string|float|int, is_damaged?: bool, remark?: string|null}>
     * }  $payload
     */
    public function createManual(Company $company, Branch $branch, User $actor, array $payload): PartloadInwardRegister
    {
        $this->assertEntitled($company);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_INWARD_CREATE);
        $this->ensureTenantMatches($company, $branch);

        $challanNumber = trim((string) $payload['challan_number']);
        if ($challanNumber === '') {
            throw ValidationException::withMessages([
                'challan_number' => 'Challan number is required for manual Inward.',
            ]);
        }

        $fromStationId = (string) $payload['from_station_id'];
        $toStationId = (string) $payload['to_station_id'];
        if ($fromStationId === $toStationId) {
            throw ValidationException::withMessages([
                'to_station_id' => 'From and To stations must differ.',
            ]);
        }

        $lineRows = array_values($payload['lines'] ?? []);
        if ($lineRows === []) {
            throw ValidationException::withMessages([
                'lines' => 'Add at least one GR / Bilty line.',
            ]);
        }

        $receivingStationIds = $this->receivingStationIdsForBranch($company, $branch);
        $preparedLines = [];
        foreach ($lineRows as $index => $row) {
            $lrId = (string) ($row['lorry_receipt_id'] ?? '');
            $lr = LorryReceipt::query()
                ->where('company_id', $company->id)
                ->whereKey($lrId)
                ->where('workflow_context', LrWorkflowContext::Partload->value)
                ->whereNull('deleted_at')
                ->with(['billingCustomer', 'goodsRows.goodsType'])
                ->first();

            if ($lr === null) {
                throw ValidationException::withMessages([
                    "lines.{$index}.lorry_receipt_id" => 'Partload Bilty was not found.',
                ]);
            }

            if (in_array($lr->status, [LrStatus::Cancelled, LrStatus::Invoiced], true)) {
                throw new PartloadConflictException('Cancelled or invoiced Bilties cannot be received on Inward.');
            }

            if ($lr->partloadDeliveryReceipt()->whereNull('deleted_at')->exists()) {
                throw new PartloadConflictException('Bilty '.$lr->lr_number.' already has a Delivery Receipt.');
            }

            if ($lr->partloadInwardLines()->whereNull('deleted_at')->exists()) {
                throw new PartloadConflictException('Bilty '.$lr->lr_number.' is already on an Inward Register.');
            }

            $packages = number_format((float) $row['packages'], 3, '.', '');
            $weight = number_format((float) $row['weight_kg'], 3, '.', '');
            if (bccomp($packages, '0.000', 3) !== 1 || bccomp($weight, '0.000', 3) !== 1) {
                throw ValidationException::withMessages([
                    'lines' => 'Received packages and weight must be greater than zero.',
                ]);
            }

            $disposition = isset($row['disposition']) && filled($row['disposition'])
                ? PartloadInwardDisposition::from((string) $row['disposition'])
                : $this->resolveDisposition($lr->to_station_id, $receivingStationIds, $toStationId);
            $receipt = $this->goodsReceiptSnapshot($lr);

            $preparedLines[] = [
                'lorry_receipt_id' => $lr->id,
                'packages' => $packages,
                'weight_kg' => $weight,
                'shortage_packages' => '0.000',
                'shortage_weight_kg' => '0.000',
                'is_damaged' => (bool) ($row['is_damaged'] ?? false),
                'disposition' => $disposition,
                'remark' => filled($row['remark'] ?? null) ? trim((string) $row['remark']) : null,
                ...$receipt,
            ];
        }

        return $this->auditedTransaction->run(function () use (
            $company,
            $branch,
            $actor,
            $payload,
            $challanNumber,
            $fromStationId,
            $toStationId,
            $preparedLines,
        ): PartloadInwardRegister {
            return $this->withTenant($company, $branch, function () use (
                $company,
                $branch,
                $actor,
                $payload,
                $challanNumber,
                $fromStationId,
                $toStationId,
                $preparedLines,
            ): PartloadInwardRegister {
                $allocation = $this->numbers->allocateNext(
                    companyId: $company->id,
                    documentType: DocumentNumberType::PartloadInward,
                    scopeType: DocumentNumberScopeType::Company,
                    branchId: null,
                );

                $inward = PartloadInwardRegister::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'branch_id' => $branch->id,
                    'inward_number' => $allocation['number'],
                    'inward_date' => filled($payload['inward_date'] ?? null)
                        ? CarbonImmutable::parse((string) $payload['inward_date'])->toDateString()
                        : CompanyBusinessClock::today($company),
                    'partload_challan_id' => null,
                    'challan_number' => $challanNumber,
                    'challan_date' => CarbonImmutable::parse((string) $payload['challan_date'])->toDateString(),
                    'from_station_id' => $fromStationId,
                    'to_station_id' => $toStationId,
                    'vehicle_id' => filled($payload['vehicle_id'] ?? null) ? (string) $payload['vehicle_id'] : null,
                    'driver_party_id' => filled($payload['driver_party_id'] ?? null) ? (string) $payload['driver_party_id'] : null,
                    'driver_name' => filled($payload['driver_name'] ?? null) ? trim((string) $payload['driver_name']) : null,
                    'status' => 'received',
                    'remark' => filled($payload['remark'] ?? null) ? trim((string) $payload['remark']) : null,
                    'created_by_user_id' => $actor->id,
                ]);

                $position = 1;
                foreach ($preparedLines as $lineData) {
                    PartloadInwardLine::query()->create([
                        'id' => (string) Str::uuid(),
                        'company_id' => $company->id,
                        'partload_inward_register_id' => $inward->id,
                        'lorry_receipt_id' => $lineData['lorry_receipt_id'],
                        'partload_challan_line_id' => null,
                        'position' => $position++,
                        'packages' => $lineData['packages'],
                        'weight_kg' => $lineData['weight_kg'],
                        'shortage_packages' => $lineData['shortage_packages'],
                        'shortage_weight_kg' => $lineData['shortage_weight_kg'],
                        'is_damaged' => $lineData['is_damaged'],
                        'freight' => $lineData['freight'],
                        'basis_of_booking' => $lineData['basis_of_booking'],
                        'home_delivery_charge' => $lineData['home_delivery_charge'],
                        'private_marka' => $lineData['private_marka'],
                        'agent_name' => $lineData['agent_name'],
                        'disposition' => $lineData['disposition'],
                        'status' => PartloadInwardLineStatus::Pending,
                        'remark' => $lineData['remark'],
                    ]);
                }

                $this->applyRegisterTotals($inward);

                $this->audit->write(
                    AuditAction::Created,
                    PartloadInwardRegister::class,
                    $inward->id,
                    remark: 'Partload manual Inward Register created',
                    before: null,
                    after: [
                        'inward_number' => $inward->inward_number,
                        'challan_number' => $challanNumber,
                    ],
                );

                $fresh = $inward->fresh(['lines']) ?? $inward;
                app(OperationalNotificationBridge::class)->partloadInwardRecorded($company, $branch, $fresh, $actor);

                return $fresh;
            });
        });
    }

    /**
     * Edit received quantities, discrepancies, disposition, and remark.
     * A line already placed on an onward Challan, or already used by a Delivery Receipt, keeps its quantities and disposition.
     *
     * @param  array{
     *     inward_date?: string|null,
     *     remark?: string|null,
     *     challan_number?: string|null,
     *     challan_date?: string|null,
     *     driver_name?: string|null,
     *     lines?: list<array{id: string, disposition?: string, packages?: numeric-string|float|int|null, weight_kg?: numeric-string|float|int|null, is_damaged?: bool, remark?: string|null}>
     * }  $payload
     */
    public function update(Company $company, Branch $branch, User $actor, PartloadInwardRegister $inward, array $payload): PartloadInwardRegister
    {
        $this->assertEntitled($company);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_INWARD_CREATE);
        $this->ensureTenantMatches($company, $branch);

        if ($inward->company_id !== $company->id || $inward->branch_id !== $branch->id || $inward->deleted_at !== null) {
            throw new PartloadDomainException('Inward Register was not found in this branch.');
        }

        return $this->auditedTransaction->run(function () use ($company, $branch, $inward, $payload): PartloadInwardRegister {
            return $this->withTenant($company, $branch, function () use ($company, $branch, $inward, $payload): PartloadInwardRegister {
                $locked = PartloadInwardRegister::query()
                    ->whereKey($inward->id)
                    ->where('company_id', $company->id)
                    ->where('branch_id', $branch->id)
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->first();

                if ($locked === null) {
                    throw new PartloadDomainException('Inward Register was not found in this branch.');
                }

                $lines = PartloadInwardLine::query()
                    ->where('partload_inward_register_id', $locked->id)
                    ->whereNull('deleted_at')
                    ->with(['challanLine', 'deliveryReceipt'])
                    ->get()
                    ->keyBy('id');

                foreach ($payload['lines'] ?? [] as $index => $row) {
                    $line = $lines->get((string) ($row['id'] ?? ''));
                    if ($line === null) {
                        throw ValidationException::withMessages([
                            "lines.{$index}.id" => 'Inward line was not found on this register.',
                        ]);
                    }

                    $this->applyLineEdit($line, $row, $index);
                }

                $header = [
                    'inward_date' => filled($payload['inward_date'] ?? null)
                        ? CarbonImmutable::parse((string) $payload['inward_date'])->toDateString()
                        : $locked->inward_date?->toDateString(),
                    'remark' => array_key_exists('remark', $payload)
                        ? (filled($payload['remark']) ? trim((string) $payload['remark']) : null)
                        : $locked->remark,
                ];

                if ($locked->partload_challan_id === null) {
                    if (filled($payload['challan_number'] ?? null)) {
                        $header['challan_number'] = trim((string) $payload['challan_number']);
                    }
                    if (filled($payload['challan_date'] ?? null)) {
                        $header['challan_date'] = CarbonImmutable::parse((string) $payload['challan_date'])->toDateString();
                    }
                    if (array_key_exists('driver_name', $payload)) {
                        $header['driver_name'] = filled($payload['driver_name'])
                            ? trim((string) $payload['driver_name'])
                            : null;
                    }
                }

                $locked->forceFill($header)->save();
                $this->applyRegisterTotals($locked);

                $this->audit->write(
                    AuditAction::Updated,
                    PartloadInwardRegister::class,
                    $locked->id,
                    remark: 'Partload Inward Register updated',
                    before: null,
                    after: [
                        'inward_number' => $locked->inward_number,
                        'total_packages' => $locked->total_packages,
                        'total_delivery_freight' => $locked->total_delivery_freight,
                        'total_crossing_freight' => $locked->total_crossing_freight,
                    ],
                );

                return $locked->fresh(['lines', 'challan']) ?? $locked;
            });
        });
    }

    /**
     * @param  array{id?: string, disposition?: string, packages?: numeric-string|float|int|null, weight_kg?: numeric-string|float|int|null, is_damaged?: bool, remark?: string|null}  $row
     */
    private function applyLineEdit(PartloadInwardLine $line, array $row, int $index): void
    {
        $hasDeliveryReceipt = $line->deliveryReceipt !== null && $line->deliveryReceipt->deleted_at === null;
        $allocated = $line->status === PartloadInwardLineStatus::Challaned || $hasDeliveryReceipt;

        $nextDisposition = filled($row['disposition'] ?? null)
            ? PartloadInwardDisposition::from((string) $row['disposition'])
            : $line->disposition;
        $nextDamaged = array_key_exists('is_damaged', $row) ? (bool) $row['is_damaged'] : (bool) $line->is_damaged;
        $nextRemark = array_key_exists('remark', $row)
            ? (filled($row['remark']) ? trim((string) $row['remark']) : null)
            : $line->remark;

        $tiedToChallan = filled($line->partload_challan_line_id);
        $dispatchedPackages = bcadd(
            DecimalMoney::normalize($line->packages, 3),
            DecimalMoney::normalize($line->shortage_packages, 3),
            3,
        );
        $dispatchedWeight = bcadd(
            DecimalMoney::normalize($line->weight_kg, 3),
            DecimalMoney::normalize($line->shortage_weight_kg, 3),
            3,
        );
        $nextPackages = array_key_exists('packages', $row) && $row['packages'] !== null
            ? DecimalMoney::normalize($row['packages'], 3)
            : DecimalMoney::normalize($line->packages, 3);
        $nextWeight = array_key_exists('weight_kg', $row) && $row['weight_kg'] !== null
            ? DecimalMoney::normalize($row['weight_kg'], 3)
            : DecimalMoney::normalize($line->weight_kg, 3);

        if ($allocated && (
            $nextDisposition !== $line->disposition
            || bccomp($nextPackages, DecimalMoney::normalize($line->packages, 3), 3) !== 0
            || bccomp($nextWeight, DecimalMoney::normalize($line->weight_kg, 3), 3) !== 0
            || $nextDamaged !== (bool) $line->is_damaged
        )) {
            throw ValidationException::withMessages([
                "lines.{$index}.id" => 'This Goods Receipt line is already forwarded or delivered and cannot change quantity or disposition.',
            ]);
        }

        if ($tiedToChallan) {
            if (bccomp($nextPackages, '0.000', 3) === -1 || bccomp($nextPackages, $dispatchedPackages, 3) === 1) {
                throw ValidationException::withMessages([
                    "lines.{$index}.packages" => "Received packages ({$nextPackages}) must be between 0 and dispatched packages ({$dispatchedPackages}).",
                ]);
            }
            if (bccomp($nextWeight, '0.000', 3) === -1 || bccomp($nextWeight, $dispatchedWeight, 3) === 1) {
                throw ValidationException::withMessages([
                    "lines.{$index}.weight_kg" => "Received weight ({$nextWeight} kg) must be between 0 and dispatched weight ({$dispatchedWeight} kg).",
                ]);
            }
        } elseif (bccomp($nextPackages, '0.000', 3) !== 1 || bccomp($nextWeight, '0.000', 3) !== 1) {
            throw ValidationException::withMessages([
                "lines.{$index}.packages" => 'Received packages and weight must be greater than zero.',
            ]);
        }

        $line->forceFill([
            'packages' => $nextPackages,
            'weight_kg' => $nextWeight,
            'shortage_packages' => $tiedToChallan ? bcsub($dispatchedPackages, $nextPackages, 3) : '0.000',
            'shortage_weight_kg' => $tiedToChallan ? bcsub($dispatchedWeight, $nextWeight, 3) : '0.000',
            'is_damaged' => $nextDamaged,
            'disposition' => $nextDisposition,
            'remark' => $nextRemark,
        ])->save();
    }

    private function applyRegisterTotals(PartloadInwardRegister $inward): void
    {
        $lines = PartloadInwardLine::query()
            ->where('partload_inward_register_id', $inward->id)
            ->whereNull('deleted_at')
            ->get();

        $packages = '0.000';
        $delivery = '0.00';
        $crossing = '0.00';
        foreach ($lines as $line) {
            $packages = bcadd($packages, DecimalMoney::normalize($line->packages, 3), 3);
            $freight = DecimalMoney::normalize($line->freight, 2);
            if ($line->disposition === PartloadInwardDisposition::Delivery) {
                $delivery = bcadd($delivery, $freight, 2);
            } else {
                $crossing = bcadd($crossing, $freight, 2);
            }
        }

        $inward->forceFill([
            'total_packages' => $packages,
            'total_delivery_freight' => $delivery,
            'total_crossing_freight' => $crossing,
        ])->save();
    }

    /**
     * @return array{freight: numeric-string, basis_of_booking: string, home_delivery_charge: numeric-string, private_marka: string|null, agent_name: string}
     */
    private function goodsReceiptSnapshot(LorryReceipt $lr): array
    {
        $this->assertGoodsReceiptComplete($lr);

        return [
            'freight' => DecimalMoney::normalize($lr->freight_total, 2),
            'basis_of_booking' => $lr->freight_payment_term->label(),
            'home_delivery_charge' => '0.00',
            'private_marka' => filled($lr->reference_by) ? trim((string) $lr->reference_by) : null,
            'agent_name' => trim((string) $lr->billingCustomer?->name),
        ];
    }

    private function assertGoodsReceiptComplete(LorryReceipt $lr): void
    {
        $missing = [];
        if (! filled($lr->lr_number)) {
            $missing[] = 'G.R. No.';
        }
        if ($lr->lr_date === null) {
            $missing[] = 'Date';
        }
        if (! filled($lr->from_station_id)) {
            $missing[] = 'From Station';
        }
        if (! filled($lr->to_station_id)) {
            $missing[] = 'To Station';
        }
        if (! filled($lr->consignor_party_id)) {
            $missing[] = 'Consignor';
        }
        if (! filled($lr->consignee_party_id)) {
            $missing[] = 'Consignee';
        }
        if ($this->goodsName($lr) === null) {
            $missing[] = 'Goods Name';
        }
        if ($lr->freight_payment_term === null) {
            $missing[] = 'Basis of Booking';
        }
        if ($lr->freight_total === null) {
            $missing[] = 'Freight';
        }
        if (! filled($lr->billing_customer_party_id) || ! filled($lr->billingCustomer?->name)) {
            $missing[] = 'Agent';
        }

        if ($missing === []) {
            return;
        }

        $number = filled($lr->lr_number) ? $lr->lr_number : 'line';
        throw ValidationException::withMessages([
            'lines' => 'Bilty '.$number.' is missing Goods Receipt fields: '.implode(', ', $missing).'.',
        ]);
    }

    private function goodsName(LorryReceipt $lr): ?string
    {
        $row = $lr->goodsRows->whereNull('deleted_at')->sortBy('position')->first();
        if ($row === null) {
            return null;
        }

        $name = $row->goodsType?->name ?: $row->goods_description;
        $name = is_string($name) ? trim($name) : '';

        return $name !== '' ? $name : null;
    }

    private function assertEntitled(Company $company): void
    {
        $this->entitlementGate->assertBranchMutationAllowed($company);

        if (! $this->entitlements->isEntitled($company, SubscriptionModule::Partload)) {
            throw new PartloadAuthorizationException('Partload module is not entitled for this company.');
        }

        $capabilities = app(CompanyCapabilityResolver::class);
        if (! $capabilities->allowsMutate($company, CompanyCapabilities::PARTLOAD_INWARDS)) {
            throw new PartloadAuthorizationException($capabilities->denyMessage($company, CompanyCapabilities::PARTLOAD_INWARDS));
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
     * Station ids that represent this branch as a receiving location.
     * Prefer city_id match to owner stations; fall back to case-insensitive city name.
     *
     * @return list<string>
     */
    private function receivingStationIdsForBranch(Company $company, Branch $branch): array
    {
        $query = Station::query()
            ->where('owner_user_id', $company->owner_user_id)
            ->where('is_active', true)
            ->whereNull('deleted_at');

        if (filled($branch->city_id)) {
            $query->where('city_id', $branch->city_id);
        } elseif (filled($branch->city)) {
            $query->whereRaw('LOWER(city) = ?', [mb_strtolower(trim((string) $branch->city))]);
        } else {
            return [];
        }

        return $query->pluck('id')->map(static fn ($id): string => (string) $id)->all();
    }

    public function defaultDispositionForLine(
        Company $company,
        Branch $branch,
        ?string $lineToStationId,
        ?string $challanToStationId,
    ): PartloadInwardDisposition {
        return $this->resolveDisposition(
            $lineToStationId,
            $this->receivingStationIdsForBranch($company, $branch),
            $challanToStationId,
        );
    }

    /**
     * @param  list<string>  $receivingStationIds
     */
    private function resolveDisposition(
        ?string $lineToStationId,
        array $receivingStationIds,
        ?string $challanToStationId,
    ): PartloadInwardDisposition {
        if ($lineToStationId !== null && $lineToStationId !== '' && $receivingStationIds !== []) {
            return in_array($lineToStationId, $receivingStationIds, true)
                ? PartloadInwardDisposition::Delivery
                : PartloadInwardDisposition::Forward;
        }

        // Fallback when branch has no geography-linked stations: compare to challan header destination.
        if ($lineToStationId !== null && $challanToStationId !== null && $lineToStationId !== $challanToStationId) {
            return PartloadInwardDisposition::Forward;
        }

        return PartloadInwardDisposition::Delivery;
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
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
