<?php

namespace App\Domains\Partload\Inward;

use App\Domains\Communications\OperationalNotificationBridge;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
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
use App\Models\DocumentNumberSequence;
use App\Models\LorryReceipt;
use App\Models\OwnerCatalogueItem;
use App\Models\PartloadChallan;
use App\Models\PartloadChallanLine;
use App\Models\PartloadInwardLine;
use App\Models\PartloadInwardRegister;
use App\Models\Party;
use App\Models\PartyRole;
use App\Models\Station;
use App\Models\User;
use App\Models\Vehicle;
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
                'lines.fromStation',
                'lines.toStation',
                'lines.consignor',
                'lines.consignee',
                'lines.goodsType',
                'lines.agent',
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

        $mayReceive = $challan->branch_id === $branch->id
            || in_array($challan->to_station_id, $this->receivingStationIdsForBranch($company, $branch), true);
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
            $disposition = $this->resolveDisposition($challanLine->to_station_id, $challan->to_station_id);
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

        $lineRows = $payload['lines'];
        if ($lineRows === []) {
            throw ValidationException::withMessages([
                'lines' => 'Add at least one GR / Bilty line.',
            ]);
        }

        $preparedLines = [];
        foreach ($lineRows as $index => $row) {
            $lrId = $row['lorry_receipt_id'];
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
                : $this->resolveDisposition($lr->to_station_id, $toStationId);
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
     * External GR Inward (no Partload Bilty / lorry_receipt_id on lines).
     *
     * @param  array{
     *     challan_number: string,
     *     challan_date: string,
     *     from_station_id: string,
     *     to_station_id: string,
     *     vehicle_id: string,
     *     driver_party_id?: string|null,
     *     driver_name?: string|null,
     *     inward_date?: string|null,
     *     remark?: string|null,
     *     lines: list<array{
     *         gr_number: string,
     *         gr_date: string,
     *         from_station_id: string,
     *         to_station_id: string,
     *         consignor_party_id: string,
     *         consignee_party_id: string,
     *         goods_type_id: string,
     *         packages: numeric-string|float|int,
     *         weight_kg: numeric-string|float|int,
     *         basis_of_booking: string,
     *         freight: numeric-string|float|int,
     *         home_delivery_charge?: numeric-string|float|int|null,
     *         private_marka?: string|null,
     *         agent_party_id?: string|null
     *     }>
     * }  $payload
     */
    public function createExternal(Company $company, Branch $branch, User $actor, array $payload): PartloadInwardRegister
    {
        $this->assertEntitled($company);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_INWARD_CREATE);
        $this->ensureTenantMatches($company, $branch);

        $challanNumber = trim((string) $payload['challan_number']);
        if ($challanNumber === '') {
            throw ValidationException::withMessages([
                'challan_number' => 'Challan number is required.',
            ]);
        }

        $fromStationId = (string) $payload['from_station_id'];
        $toStationId = (string) $payload['to_station_id'];
        $this->requireStation($company, $fromStationId, 'from_station_id');
        $this->requireStation($company, $toStationId, 'to_station_id');
        if ($fromStationId === $toStationId) {
            throw ValidationException::withMessages([
                'to_station_id' => 'From and To stations must differ.',
            ]);
        }

        $vehicle = $this->requireVehicle($company, $branch, (string) $payload['vehicle_id']);

        $driverPartyId = filled($payload['driver_party_id'] ?? null) ? (string) $payload['driver_party_id'] : null;
        $driverName = filled($payload['driver_name'] ?? null) ? trim((string) $payload['driver_name']) : null;
        if ($driverPartyId === null && ($driverName === null || $driverName === '')) {
            throw ValidationException::withMessages([
                'driver_name' => 'Driver name is required when no driver party is selected.',
            ]);
        }
        if ($driverPartyId !== null) {
            $this->assertDriverParty($company, $branch, $driverPartyId);
            $driverName = Party::query()->whereKey($driverPartyId)->value('name');
        }

        $lineRows = $payload['lines'] ?? [];
        if ($lineRows === []) {
            throw ValidationException::withMessages([
                'lines' => 'Add at least one Goods Receipt line.',
            ]);
        }

        $seenGrNumbers = [];
        $preparedLines = [];
        foreach ($lineRows as $index => $row) {
            $preparedLines[] = $this->prepareExternalLineRow($company, $index, $row, $toStationId, $seenGrNumbers);
        }

        return $this->auditedTransaction->run(function () use (
            $company,
            $branch,
            $actor,
            $payload,
            $challanNumber,
            $fromStationId,
            $toStationId,
            $vehicle,
            $driverPartyId,
            $driverName,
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
                $vehicle,
                $driverPartyId,
                $driverName,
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
                    'vehicle_id' => $vehicle->id,
                    'driver_party_id' => $driverPartyId,
                    'driver_name' => $driverName,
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
                        'lorry_receipt_id' => null,
                        'gr_number' => $lineData['gr_number'],
                        'gr_date' => $lineData['gr_date'],
                        'from_station_id' => $lineData['from_station_id'],
                        'to_station_id' => $lineData['to_station_id'],
                        'consignor_party_id' => $lineData['consignor_party_id'],
                        'consignee_party_id' => $lineData['consignee_party_id'],
                        'goods_type_id' => $lineData['goods_type_id'],
                        'agent_party_id' => $lineData['agent_party_id'],
                        'partload_challan_line_id' => null,
                        'position' => $position++,
                        'packages' => $lineData['packages'],
                        'weight_kg' => $lineData['weight_kg'],
                        'shortage_packages' => '0.000',
                        'shortage_weight_kg' => '0.000',
                        'is_damaged' => false,
                        'freight' => $lineData['freight'],
                        'basis_of_booking' => $lineData['basis_of_booking'],
                        'home_delivery_charge' => $lineData['home_delivery_charge'],
                        'private_marka' => $lineData['private_marka'],
                        'agent_name' => $lineData['agent_name'],
                        'disposition' => $lineData['disposition'],
                        'status' => PartloadInwardLineStatus::Pending,
                        'remark' => null,
                    ]);
                }

                $this->applyRegisterTotals($inward);

                $this->audit->write(
                    AuditAction::Created,
                    PartloadInwardRegister::class,
                    $inward->id,
                    remark: 'Partload external Inward Register created',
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

    public function previewNextInwardNumber(Company $company): string
    {
        $next = DocumentNumberSequence::query()
            ->where('company_id', $company->id)
            ->where('document_type', DocumentNumberType::PartloadInward->value)
            ->where('scope_type', DocumentNumberScopeType::Company->value)
            ->whereNull('branch_id')
            ->value('next_value');

        return (string) ($next ?? 1);
    }

    public function defaultReceivingStationId(Company $company, Branch $branch): ?string
    {
        $ids = $this->receivingStationIdsForBranch($company, $branch);

        return $ids[0] ?? null;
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

                $existingLines = PartloadInwardLine::query()
                    ->where('partload_inward_register_id', $locked->id)
                    ->whereNull('deleted_at')
                    ->with(['challanLine', 'deliveryReceipt'])
                    ->get()
                    ->keyBy('id');

                $isExternalRegister = $existingLines->contains(
                    static fn (PartloadInwardLine $line): bool => ! filled($line->lorry_receipt_id),
                );

                if ($isExternalRegister) {
                    $this->syncExternalInwardUpdate($company, $branch, $locked, $existingLines, $payload);
                } else {
                    foreach ($payload['lines'] ?? [] as $index => $row) {
                        $line = $existingLines->get($row['id'] ?? '');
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
                }

                $this->applyRegisterTotals($locked);

                $this->audit->write(
                    AuditAction::Updated,
                    PartloadInwardRegister::class,
                    $locked->id,
                    remark: filled($payload['edit_remark'] ?? null)
                        ? trim((string) $payload['edit_remark'])
                        : 'Partload Inward Register updated',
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

    public function destroy(Company $company, Branch $branch, User $actor, PartloadInwardRegister $inward, string $remark): void
    {
        $this->assertEntitled($company);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_INWARD_CREATE);
        $this->ensureTenantMatches($company, $branch);

        $remark = trim($remark);
        if ($remark === '') {
            throw ValidationException::withMessages([
                'remark' => 'Delete remark is required.',
            ]);
        }

        if ($inward->company_id !== $company->id || $inward->branch_id !== $branch->id || $inward->deleted_at !== null) {
            throw new PartloadDomainException('Inward Register was not found in this branch.');
        }

        $this->auditedTransaction->run(function () use ($company, $branch, $inward, $remark): void {
            $this->withTenant($company, $branch, function () use ($company, $branch, $inward, $remark): void {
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
                    ->with('deliveryReceipt')
                    ->get();

                foreach ($lines as $line) {
                    $hasDeliveryReceipt = $line->deliveryReceipt !== null && $line->deliveryReceipt->deleted_at === null;
                    if ($line->status === PartloadInwardLineStatus::Challaned || $hasDeliveryReceipt) {
                        throw new PartloadConflictException('Inward Register cannot be deleted while a line is challaned or has a Delivery Receipt.');
                    }
                }

                $now = now();
                PartloadInwardLine::query()
                    ->where('partload_inward_register_id', $locked->id)
                    ->whereNull('deleted_at')
                    ->update(['deleted_at' => $now]);

                $locked->forceFill([
                    'delete_remark' => $remark,
                    'deleted_at' => $now,
                ])->save();

                $this->audit->write(
                    AuditAction::Deleted,
                    PartloadInwardRegister::class,
                    $locked->id,
                    remark: $remark,
                    before: ['inward_number' => $locked->inward_number],
                    after: null,
                );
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

        return array_values($query->pluck('id')->map(static fn ($id): string => (string) $id)->all());
    }

    public function defaultDispositionForLine(
        ?string $lineToStationId,
        ?string $inwardToStationId,
    ): PartloadInwardDisposition {
        return $this->resolveDisposition($lineToStationId, $inwardToStationId);
    }

    private function resolveDisposition(
        ?string $lineToStationId,
        ?string $inwardToStationId,
    ): PartloadInwardDisposition {
        if ($lineToStationId !== null
            && $lineToStationId !== ''
            && $inwardToStationId !== null
            && $inwardToStationId !== ''
            && $lineToStationId === $inwardToStationId) {
            return PartloadInwardDisposition::Delivery;
        }

        if ($lineToStationId !== null
            && $inwardToStationId !== null
            && $lineToStationId !== $inwardToStationId) {
            return PartloadInwardDisposition::Forward;
        }

        return PartloadInwardDisposition::Delivery;
    }

    /**
     * @param  Collection<string, PartloadInwardLine>  $existingLines
     * @param  array<string, mixed>  $payload
     */
    private function syncExternalInwardUpdate(
        Company $company,
        Branch $branch,
        PartloadInwardRegister $locked,
        $existingLines,
        array $payload,
    ): void {
        $editRemark = trim((string) ($payload['edit_remark'] ?? ''));
        if ($editRemark === '') {
            throw ValidationException::withMessages([
                'edit_remark' => 'Edit remark is required.',
            ]);
        }

        $payloadLines = $payload['lines'] ?? [];
        if ($payloadLines === []) {
            throw ValidationException::withMessages([
                'lines' => 'Add at least one Goods Receipt line.',
            ]);
        }

        $fromStationId = filled($payload['from_station_id'] ?? null)
            ? (string) $payload['from_station_id']
            : (string) $locked->from_station_id;
        $toStationId = filled($payload['to_station_id'] ?? null)
            ? (string) $payload['to_station_id']
            : (string) $locked->to_station_id;
        $this->requireStation($company, $fromStationId, 'from_station_id');
        $this->requireStation($company, $toStationId, 'to_station_id');

        $vehicleId = filled($payload['vehicle_id'] ?? null)
            ? (string) $payload['vehicle_id']
            : (string) $locked->vehicle_id;
        $vehicle = $this->requireVehicle($company, $branch, $vehicleId);

        $driverPartyId = array_key_exists('driver_party_id', $payload)
            ? (filled($payload['driver_party_id']) ? (string) $payload['driver_party_id'] : null)
            : $locked->driver_party_id;
        $driverName = array_key_exists('driver_name', $payload)
            ? (filled($payload['driver_name']) ? trim((string) $payload['driver_name']) : null)
            : $locked->driver_name;

        if ($driverPartyId !== null) {
            $this->assertDriverParty($company, $branch, $driverPartyId);
            $driverName = Party::query()->whereKey($driverPartyId)->value('name');
        } elseif ($driverName === null || $driverName === '') {
            throw ValidationException::withMessages([
                'driver_name' => 'Driver name is required when no driver party is selected.',
            ]);
        }

        $seenGrNumbers = [];
        $payloadLineIds = [];
        foreach ($payloadLines as $index => $row) {
            $lineId = $row['id'] ?? null;
            if (filled($lineId)) {
                $payloadLineIds[] = (string) $lineId;
            }
        }

        foreach ($existingLines as $line) {
            if ($this->lineIsLocked($line) && ! in_array($line->id, $payloadLineIds, true)) {
                throw ValidationException::withMessages([
                    'lines' => 'Locked Goods Receipt lines must remain on the register.',
                ]);
            }
        }

        $position = 1;
        foreach ($payloadLines as $index => $row) {
            $lineId = $row['id'] ?? null;
            $existing = filled($lineId) ? $existingLines->get((string) $lineId) : null;

            if ($existing !== null && filled($existing->lorry_receipt_id)) {
                throw ValidationException::withMessages([
                    "lines.{$index}.id" => 'This register line is not an external Goods Receipt.',
                ]);
            }

            if ($existing !== null && $this->lineIsLocked($existing)) {
                $this->assertExternalIdentityUnchanged($existing, $row, $index);
                $existing->forceFill(['position' => $position++])->save();

                continue;
            }

            $prepared = $this->prepareExternalLineRow(
                $company,
                $index,
                $row,
                $toStationId,
                $seenGrNumbers,
            );

            if ($existing !== null) {
                $existing->forceFill([
                    'gr_number' => $prepared['gr_number'],
                    'gr_date' => $prepared['gr_date'],
                    'from_station_id' => $prepared['from_station_id'],
                    'to_station_id' => $prepared['to_station_id'],
                    'consignor_party_id' => $prepared['consignor_party_id'],
                    'consignee_party_id' => $prepared['consignee_party_id'],
                    'goods_type_id' => $prepared['goods_type_id'],
                    'agent_party_id' => $prepared['agent_party_id'],
                    'position' => $position++,
                    'packages' => $prepared['packages'],
                    'weight_kg' => $prepared['weight_kg'],
                    'freight' => $prepared['freight'],
                    'basis_of_booking' => $prepared['basis_of_booking'],
                    'home_delivery_charge' => $prepared['home_delivery_charge'],
                    'private_marka' => $prepared['private_marka'],
                    'agent_name' => $prepared['agent_name'],
                    'disposition' => $prepared['disposition'],
                ])->save();

                continue;
            }

            PartloadInwardLine::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $company->id,
                'partload_inward_register_id' => $locked->id,
                'lorry_receipt_id' => null,
                'gr_number' => $prepared['gr_number'],
                'gr_date' => $prepared['gr_date'],
                'from_station_id' => $prepared['from_station_id'],
                'to_station_id' => $prepared['to_station_id'],
                'consignor_party_id' => $prepared['consignor_party_id'],
                'consignee_party_id' => $prepared['consignee_party_id'],
                'goods_type_id' => $prepared['goods_type_id'],
                'agent_party_id' => $prepared['agent_party_id'],
                'partload_challan_line_id' => null,
                'position' => $position++,
                'packages' => $prepared['packages'],
                'weight_kg' => $prepared['weight_kg'],
                'shortage_packages' => '0.000',
                'shortage_weight_kg' => '0.000',
                'is_damaged' => false,
                'freight' => $prepared['freight'],
                'basis_of_booking' => $prepared['basis_of_booking'],
                'home_delivery_charge' => $prepared['home_delivery_charge'],
                'private_marka' => $prepared['private_marka'],
                'agent_name' => $prepared['agent_name'],
                'disposition' => $prepared['disposition'],
                'status' => PartloadInwardLineStatus::Pending,
                'remark' => null,
            ]);
        }

        $keptIds = collect($payloadLineIds);
        foreach ($existingLines as $line) {
            if ($keptIds->contains($line->id)) {
                continue;
            }

            if ($this->lineIsLocked($line)) {
                throw ValidationException::withMessages([
                    'lines' => 'Locked Goods Receipt lines cannot be removed.',
                ]);
            }

            $line->forceFill(['deleted_at' => now()])->save();
        }

        $locked->forceFill([
            'inward_date' => filled($payload['inward_date'] ?? null)
                ? CarbonImmutable::parse((string) $payload['inward_date'])->toDateString()
                : $locked->inward_date?->toDateString(),
            'challan_number' => filled($payload['challan_number'] ?? null)
                ? trim((string) $payload['challan_number'])
                : $locked->challan_number,
            'challan_date' => filled($payload['challan_date'] ?? null)
                ? CarbonImmutable::parse((string) $payload['challan_date'])->toDateString()
                : $locked->challan_date?->toDateString(),
            'from_station_id' => $fromStationId,
            'to_station_id' => $toStationId,
            'vehicle_id' => $vehicle->id,
            'driver_party_id' => $driverPartyId,
            'driver_name' => $driverName,
            'edit_remark' => $editRemark,
        ])->save();
    }

    private function lineIsLocked(PartloadInwardLine $line): bool
    {
        $hasDeliveryReceipt = $line->deliveryReceipt !== null && $line->deliveryReceipt->deleted_at === null;

        return $line->status === PartloadInwardLineStatus::Challaned || $hasDeliveryReceipt;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function assertExternalIdentityUnchanged(PartloadInwardLine $line, array $row, int $index): void
    {
        $checks = [
            'gr_number' => trim((string) ($row['gr_number'] ?? $line->gr_number)),
            'from_station_id' => (string) ($row['from_station_id'] ?? $line->from_station_id),
            'to_station_id' => (string) ($row['to_station_id'] ?? $line->to_station_id),
            'consignor_party_id' => (string) ($row['consignor_party_id'] ?? $line->consignor_party_id),
            'consignee_party_id' => (string) ($row['consignee_party_id'] ?? $line->consignee_party_id),
            'goods_type_id' => (string) ($row['goods_type_id'] ?? $line->goods_type_id),
            'agent_party_id' => (string) ($row['agent_party_id'] ?? $line->agent_party_id ?? ''),
            'basis_of_booking' => (string) ($row['basis_of_booking'] ?? $line->basis_of_booking),
        ];

        if (mb_strtolower(trim((string) $line->gr_number)) !== mb_strtolower($checks['gr_number'])
            || (string) $line->from_station_id !== $checks['from_station_id']
            || (string) $line->to_station_id !== $checks['to_station_id']
            || (string) $line->consignor_party_id !== $checks['consignor_party_id']
            || (string) $line->consignee_party_id !== $checks['consignee_party_id']
            || (string) $line->goods_type_id !== $checks['goods_type_id']
            || (string) ($line->agent_party_id ?? '') !== $checks['agent_party_id']
            || (string) $line->basis_of_booking !== $checks['basis_of_booking']) {
            throw ValidationException::withMessages([
                "lines.{$index}.id" => 'This Goods Receipt line is locked and its identity fields cannot change.',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, bool>  $seenGrNumbers
     * @return array{
     *     gr_number: string,
     *     gr_date: string,
     *     from_station_id: string,
     *     to_station_id: string,
     *     consignor_party_id: string,
     *     consignee_party_id: string,
     *     goods_type_id: string,
     *     agent_party_id: string|null,
     *     packages: string,
     *     weight_kg: string,
     *     freight: string,
     *     basis_of_booking: string,
     *     home_delivery_charge: string,
     *     private_marka: string|null,
     *     agent_name: string,
     *     disposition: PartloadInwardDisposition
     * }
     */
    private function prepareExternalLineRow(
        Company $company,
        int $index,
        array $row,
        string $registerToStationId,
        array &$seenGrNumbers,
    ): array {
        $grNumber = trim((string) ($row['gr_number'] ?? ''));
        if ($grNumber === '') {
            throw ValidationException::withMessages([
                "lines.{$index}.gr_number" => 'G.R. number is required.',
            ]);
        }

        $normalizedGrKey = mb_strtolower($grNumber);
        if (isset($seenGrNumbers[$normalizedGrKey])) {
            throw ValidationException::withMessages([
                "lines.{$index}.gr_number" => 'Duplicate G.R. number within this Inward Register.',
            ]);
        }
        $seenGrNumbers[$normalizedGrKey] = true;

        $basis = trim((string) ($row['basis_of_booking'] ?? ''));
        if (! in_array($basis, ['Paid', 'To Pay'], true)) {
            throw ValidationException::withMessages([
                "lines.{$index}.basis_of_booking" => 'Basis of booking must be Paid or To Pay.',
            ]);
        }

        $fromStationId = (string) ($row['from_station_id'] ?? '');
        $toStationId = (string) ($row['to_station_id'] ?? '');
        $this->requireStation($company, $fromStationId, "lines.{$index}.from_station_id");
        $this->requireStation($company, $toStationId, "lines.{$index}.to_station_id");

        $consignorId = (string) ($row['consignor_party_id'] ?? '');
        $consigneeId = (string) ($row['consignee_party_id'] ?? '');
        $this->requireParty($company, $consignorId, "lines.{$index}.consignor_party_id", PartyRoleType::Consignor);
        $this->requireParty($company, $consigneeId, "lines.{$index}.consignee_party_id", PartyRoleType::Consignee);

        $goodsTypeId = (string) ($row['goods_type_id'] ?? '');
        $this->requireGoodsType($company, $goodsTypeId, "lines.{$index}.goods_type_id");

        $agentPartyId = filled($row['agent_party_id'] ?? null) ? (string) $row['agent_party_id'] : '';
        if ($agentPartyId === '') {
            throw ValidationException::withMessages([
                "lines.{$index}.agent_party_id" => 'Agent is required.',
            ]);
        }
        $agent = $this->requireParty($company, $agentPartyId, "lines.{$index}.agent_party_id", PartyRoleType::Transporter);
        $agentName = trim((string) $agent->name);

        $packages = number_format((float) ($row['packages'] ?? 0), 3, '.', '');
        $weight = number_format((float) ($row['weight_kg'] ?? 0), 3, '.', '');
        $freight = DecimalMoney::normalize($row['freight'] ?? 0, 2);
        if (bccomp($packages, '0.000', 3) !== 1 || bccomp($weight, '0.000', 3) !== 1 || bccomp($freight, '0.00', 2) !== 1) {
            throw ValidationException::withMessages([
                "lines.{$index}.packages" => 'Packages, weight and freight must be greater than zero.',
            ]);
        }

        $grDate = filled($row['gr_date'] ?? null)
            ? CarbonImmutable::parse((string) $row['gr_date'])->toDateString()
            : null;
        if ($grDate === null) {
            throw ValidationException::withMessages([
                "lines.{$index}.gr_date" => 'G.R. date is required.',
            ]);
        }

        return [
            'gr_number' => $grNumber,
            'gr_date' => $grDate,
            'from_station_id' => $fromStationId,
            'to_station_id' => $toStationId,
            'consignor_party_id' => $consignorId,
            'consignee_party_id' => $consigneeId,
            'goods_type_id' => $goodsTypeId,
            'agent_party_id' => $agentPartyId,
            'packages' => $packages,
            'weight_kg' => $weight,
            'freight' => $freight,
            'basis_of_booking' => $basis,
            'home_delivery_charge' => DecimalMoney::normalize($row['home_delivery_charge'] ?? 0, 2),
            'private_marka' => filled($row['private_marka'] ?? null) ? trim((string) $row['private_marka']) : null,
            'agent_name' => $agentName,
            'disposition' => $this->resolveDisposition($toStationId, $registerToStationId),
        ];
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
                'vehicle_id' => 'Vehicle ownership is invalid for Partload Inward.',
            ]);
        }

        if (! app(CompanyCapabilityResolver::class)->allowsVehicleOwnership($company, $vehicle->ownership, forMutation: true)) {
            throw ValidationException::withMessages([
                'vehicle_id' => 'Selected vehicle ownership is not included in this Company subscription.',
            ]);
        }

        return $vehicle;
    }

    private function requireParty(Company $company, string $partyId, string $field, PartyRoleType $role): Party
    {
        $party = Party::query()
            ->where('company_id', $company->id)
            ->whereKey($partyId)
            ->whereNull('deleted_at')
            ->first();

        if ($party === null) {
            throw ValidationException::withMessages([
                $field => 'Party was not found.',
            ]);
        }

        $hasRole = PartyRole::query()
            ->where('company_id', $company->id)
            ->where('party_id', $partyId)
            ->where('role', $role->value)
            ->whereNull('deleted_at')
            ->exists();

        if (! $hasRole) {
            throw ValidationException::withMessages([
                $field => 'Party does not have the required role.',
            ]);
        }

        return $party;
    }

    private function requireGoodsType(Company $company, string $goodsTypeId, string $field): OwnerCatalogueItem
    {
        $item = OwnerCatalogueItem::query()
            ->where('owner_user_id', $company->owner_user_id)
            ->whereKey($goodsTypeId)
            ->where('catalogue_type', OwnerCatalogueType::GoodsType->value)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->first();

        if ($item === null) {
            throw ValidationException::withMessages([
                $field => 'Goods type was not found.',
            ]);
        }

        return $item;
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
