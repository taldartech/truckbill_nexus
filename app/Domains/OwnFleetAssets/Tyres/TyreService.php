<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Tyres;

use App\Domains\Document\DocumentAttachmentService;
use App\Domains\Document\DocumentParentTypes;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Support\MasterAccess;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Numbering\Enums\DocumentNumberType;
use App\Domains\OwnFleetAssets\Accounting\FleetAssetAccountingPoster;
use App\Domains\OwnFleetAssets\Enums\StockTransactionType;
use App\Domains\OwnFleetAssets\Enums\TyreDisposalType;
use App\Domains\OwnFleetAssets\Enums\TyreStatus;
use App\Domains\OwnFleetAssets\Inventory\StockLedgerService;
use App\Domains\OwnFleetAssets\Odometer\VehicleOdometerService;
use App\Domains\OwnFleetAssets\Support\FleetAssetAccess;
use App\Domains\OwnFleetAssets\Support\FleetDecimal;
use App\Domains\OwnFleetAssets\Support\FleetDocumentNumberGenerator;
use App\Domains\Rbac\PermissionCodes;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FleetStore;
use App\Models\OwnerTyreLayout;
use App\Models\OwnerTyreLayoutPosition;
use App\Models\Party;
use App\Models\PartyRole;
use App\Models\SparePart;
use App\Models\Tyre;
use App\Models\TyreFitment;
use App\Models\TyreLifecycleEvent;
use App\Models\TyreRepair;
use App\Models\TyreRetread;
use App\Models\TyreWarrantyClaim;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Database\CaseInsensitiveLike;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Complete individual Tyre lifecycle service (§21–§34, §71, §95, §123, §126).
 */
final class TyreService
{
    public function __construct(
        private readonly FleetAssetAccess $fleetAccess = new FleetAssetAccess,
        private readonly MasterAccess $masterAccess = new MasterAccess,
        private readonly StockLedgerService $stockLedger = new StockLedgerService,
        private readonly VehicleOdometerService $odometer = new VehicleOdometerService,
        private readonly FleetDocumentNumberGenerator $numbers = new FleetDocumentNumberGenerator,
        private readonly DocumentAttachmentService $attachments = new DocumentAttachmentService,
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly FleetAssetAccountingPoster $accounting = new FleetAssetAccountingPoster,
    ) {}

    /**
     * @param  array{
     *     search?: string|null,
     *     status?: string|null,
     *     brand?: string|null,
     *     store_id?: string|null,
     *     vehicle_id?: string|null,
     * }  $filters
     * @return LengthAwarePaginator<int, Tyre>
     */
    public function paginate(User $actor, Company $company, ?Branch $branch, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_TYRE_VIEW,
            'tyre_management',
            requireMutation: false,
        );

        $query = Tyre::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->with(['store', 'currentVehicle', 'supplier', 'activeFitment', 'retreads', 'repairs', 'warrantyClaims'])
            ->orderByDesc('created_at');

        $accessible = $this->fleetAccess->accessibleBranchIds($actor, $company);
        if ($accessible !== null) {
            $query->where(function ($q) use ($accessible): void {
                $q->whereNull('branch_id')
                    ->orWhereIn('branch_id', $accessible)
                    ->orWhereHas('store', function ($storeQuery) use ($accessible): void {
                        $storeQuery->whereNull('branch_id')->orWhereIn('branch_id', $accessible);
                    })
                    ->orWhereHas('currentVehicle', function ($vehicleQuery) use ($accessible): void {
                        $vehicleQuery->whereNull('branch_id')->orWhereIn('branch_id', $accessible);
                    });
            });
        }
        unset($resolvedBranch);

        if (filled($filters['search'] ?? null)) {
            $pattern = CaseInsensitiveLike::containsPattern(trim((string) $filters['search']));
            $query->where(function ($q) use ($pattern): void {
                $q->whereRaw('LOWER(internal_number) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(serial_number) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(brand) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(size) LIKE ?', [$pattern]);
            });
        }

        if (filled($filters['status'] ?? null)) {
            $query->where('status', (string) $filters['status']);
        }
        if (filled($filters['brand'] ?? null)) {
            $query->where('brand', (string) $filters['brand']);
        }
        if (filled($filters['store_id'] ?? null)) {
            $query->where('store_id', (string) $filters['store_id']);
        }
        if (filled($filters['vehicle_id'] ?? null)) {
            $query->where('current_vehicle_id', (string) $filters['vehicle_id']);
        }

        return $query->paginate($perPage);
    }

    /**
     * Register a new individual physical tyre (§22, §23, §71).
     *
     * @param  array{
     *     internal_number?: string|null,
     *     serial_number: string,
     *     barcode_qr_code?: string|null,
     *     spare_part_id?: string|null,
     *     store_id?: string|null,
     *     record_store_receipt?: bool,
     *     brand: string,
     *     model?: string|null,
     *     size: string,
     *     tyre_type?: string|null,
     *     manufacturing_date?: string|null,
     *     purchase_date?: string|null,
     *     supplier_party_id?: string|null,
     *     inventory_purchase_id?: string|null,
     *     purchase_cost?: numeric-string|float|int|null,
     *     warranty_expiry_date?: string|null,
     *     warranty_km?: numeric-string|float|int|null,
     *     expected_life_km?: numeric-string|float|int|null,
     *     initial_tread_depth_mm?: numeric-string|float|int|null,
     *     initial_condition?: string|null,
     *     remarks?: string|null,
     * }  $payload
     */
    public function registerTyre(User $actor, Company $company, ?Branch $branch, array $payload): Tyre
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_TYRE_MANAGE,
            'tyre_management',
            requireMutation: true,
        );

        $serial = strtoupper(trim((string) $payload['serial_number']));
        if ($serial === '') {
            throw ValidationException::withMessages(['serial_number' => 'Manufacturer serial number is required.']);
        }

        if (Tyre::query()->where('company_id', $company->id)->where('serial_normalized', $serial)->whereNull('deleted_at')->exists()) {
            throw ValidationException::withMessages(['serial_number' => "Tyre serial [{$serial}] already exists for this company."]);
        }

        $store = null;
        if (filled($payload['store_id'] ?? null)) {
            /** @var FleetStore|null $store */
            $store = FleetStore::query()->where('company_id', $company->id)->whereNull('deleted_at')->find((string) $payload['store_id']);
            if ($store === null || ! $store->is_active) {
                throw ValidationException::withMessages(['store_id' => 'Selected store is invalid or inactive.']);
            }
            $this->fleetAccess->assertStoreAccessible($actor, $company, $resolvedBranch, $store);
        }

        $part = null;
        if (filled($payload['spare_part_id'] ?? null)) {
            /** @var SparePart|null $part */
            $part = SparePart::query()->where('company_id', $company->id)->whereNull('deleted_at')->find((string) $payload['spare_part_id']);
            if ($part === null) {
                throw ValidationException::withMessages(['spare_part_id' => 'Selected tyre SKU not found.']);
            }
        }

        $purchaseDate = filled($payload['purchase_date'] ?? null)
            ? CarbonImmutable::parse((string) $payload['purchase_date'])->toDateString()
            : CompanyBusinessClock::today($company);
        $purchaseCost = FleetDecimal::scale((string) ($payload['purchase_cost'] ?? '0'), 2);
        if (bccomp($purchaseCost, '0.00', 2) === -1) {
            throw ValidationException::withMessages(['purchase_cost' => 'Purchase cost cannot be negative.']);
        }

        $initialCondition = filled($payload['initial_condition'] ?? null) ? trim((string) $payload['initial_condition']) : 'New';
        $treadDepth = filled($payload['initial_tread_depth_mm'] ?? null)
            ? FleetDecimal::scale((string) $payload['initial_tread_depth_mm'], 2)
            : null;

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use (
            $actor,
            $company,
            $resolvedBranch,
            $payload,
            $serial,
            $store,
            $part,
            $purchaseDate,
            $purchaseCost,
            $initialCondition,
            $treadDepth,
        ): Tyre {
            return $this->auditedTransaction->run(function () use (
                $actor,
                $company,
                $resolvedBranch,
                $payload,
                $serial,
                $store,
                $part,
                $purchaseDate,
                $purchaseCost,
                $initialCondition,
                $treadDepth,
            ): Tyre {
                $internalNumber = filled($payload['internal_number'] ?? null)
                    ? strtoupper(trim((string) $payload['internal_number']))
                    : $this->numbers->next(
                        $company->id,
                        DocumentNumberType::TyreAsset,
                        documentDate: $purchaseDate,
                    );

                if (Tyre::query()->where('company_id', $company->id)->where('internal_number', $internalNumber)->whereNull('deleted_at')->exists()) {
                    throw ValidationException::withMessages(['internal_number' => "Internal tyre number [{$internalNumber}] already exists."]);
                }

                $tyreId = (string) Str::uuid();
                try {
                    /** @var Tyre $tyre */
                    $tyre = DB::transaction(function () use (
                        $tyreId,
                        $company,
                        $store,
                        $part,
                        $internalNumber,
                        $serial,
                        $payload,
                        $purchaseDate,
                        $purchaseCost,
                        $initialCondition,
                        $treadDepth,
                        $actor,
                    ): Tyre {
                        return Tyre::query()->create([
                            'id' => $tyreId,
                            'company_id' => $company->id,
                            'branch_id' => $store?->branch_id,
                            'internal_number' => $internalNumber,
                            'serial_number' => $serial,
                            'serial_normalized' => $serial,
                            'barcode_qr_code' => filled($payload['barcode_qr_code'] ?? null) ? trim((string) $payload['barcode_qr_code']) : $internalNumber,
                            'spare_part_id' => $part?->id,
                            'store_id' => $store?->id,
                            'brand' => trim((string) $payload['brand']),
                            'model' => filled($payload['model'] ?? null) ? trim((string) $payload['model']) : null,
                            'size' => trim((string) $payload['size']),
                            'tyre_type' => filled($payload['tyre_type'] ?? null) ? trim((string) $payload['tyre_type']) : 'Radial',
                            'manufacturing_date' => filled($payload['manufacturing_date'] ?? null)
                                ? CarbonImmutable::parse((string) $payload['manufacturing_date'])->toDateString()
                                : null,
                            'purchase_date' => $purchaseDate,
                            'supplier_party_id' => filled($payload['supplier_party_id'] ?? null) ? (string) $payload['supplier_party_id'] : null,
                            'inventory_purchase_id' => filled($payload['inventory_purchase_id'] ?? null) ? (string) $payload['inventory_purchase_id'] : null,
                            'purchase_cost' => $purchaseCost,
                            'warranty_expiry_date' => filled($payload['warranty_expiry_date'] ?? null)
                                ? CarbonImmutable::parse((string) $payload['warranty_expiry_date'])->toDateString()
                                : null,
                            'warranty_km' => filled($payload['warranty_km'] ?? null) ? FleetDecimal::scale((string) $payload['warranty_km'], 1) : null,
                            'expected_life_km' => filled($payload['expected_life_km'] ?? null) ? FleetDecimal::scale((string) $payload['expected_life_km'], 1) : null,
                            'initial_tread_depth_mm' => $treadDepth,
                            'current_tread_depth_mm' => $treadDepth,
                            'initial_condition' => $initialCondition,
                            'current_condition' => $initialCondition,
                            'status' => TyreStatus::InStock->value,
                            'remarks' => filled($payload['remarks'] ?? null) ? trim((string) $payload['remarks']) : null,
                            'created_by_user_id' => (int) $actor->id,
                        ]);
                    });
                } catch (QueryException $e) {
                    if ($this->isUniqueConstraint($e)) {
                        throw ValidationException::withMessages(['serial_number' => 'Duplicate tyre serial or internal number detected.']);
                    }
                    throw $e;
                }

                if (($payload['record_store_receipt'] ?? false) === true && $part !== null && $store !== null) {
                    $this->stockLedger->postInbound(
                        actor: $actor,
                        company: $company,
                        branch: $resolvedBranch,
                        store: $store,
                        part: $part,
                        transactionType: StockTransactionType::PurchaseReceipt,
                        quantity: '1.000',
                        unitCost: FleetDecimal::scale($purchaseCost, 6),
                        transactionDate: $purchaseDate,
                        sourceType: Tyre::class,
                        sourceId: $tyre->id,
                        sourceDocumentNumber: $tyre->internal_number,
                        remarks: "Serialized tyre received: {$tyre->serial_number}",
                    );
                }

                $this->logEvent(
                    company: $company,
                    branch: $resolvedBranch,
                    tyre: $tyre,
                    vehicle: null,
                    eventType: 'purchased',
                    eventDate: $purchaseDate,
                    amount: $purchaseCost,
                    vendorId: $tyre->supplier_party_id,
                    sourceType: Tyre::class,
                    sourceId: $tyre->id,
                    actor: $actor,
                    remarks: "Registered {$tyre->brand} {$tyre->size} ({$tyre->serial_number})",
                );

                $this->audit->write(
                    action: AuditAction::Created,
                    subjectType: Tyre::class,
                    subjectId: $tyre->id,
                    remark: "Registered tyre {$tyre->internal_number} ({$tyre->serial_number})",
                    before: null,
                    after: $tyre->toArray(),
                );

                return $tyre->fresh(['store']) ?? $tyre;
            });
        });
    }

    /**
     * Resolve valid axle positions for an Own vehicle from OwnerTyreLayout (§24).
     *
     * @return list<array{id: string|null, position_key: string, label: string, axle_sequence: int, side: string, ring: string}>
     */
    public function positionsForVehicle(Vehicle $vehicle): array
    {
        if ($vehicle->tyre_layout_id !== null) {
            /** @var OwnerTyreLayout|null $layout */
            $layout = OwnerTyreLayout::query()->with(['positions' => fn ($q) => $q->where('is_active', true)->orderBy('axle_sequence')->orderBy('position_key')])
                ->find($vehicle->tyre_layout_id);

            if ($layout !== null && $layout->positions->isNotEmpty()) {
                return array_values($layout->positions->map(static fn (OwnerTyreLayoutPosition $pos): array => [
                    'id' => $pos->id,
                    'position_key' => $pos->position_key,
                    'label' => $pos->label,
                    'axle_sequence' => $pos->axle_sequence,
                    'side' => $pos->side,
                    'ring' => (string) ($pos->ring ?? 'single'),
                ])->all());
            }
        }

        // Standard fallback layout if vehicle has no custom OwnerTyreLayout linked
        return [
            ['id' => null, 'position_key' => 'FL', 'label' => 'Front Left', 'axle_sequence' => 1, 'side' => 'left', 'ring' => 'single'],
            ['id' => null, 'position_key' => 'FR', 'label' => 'Front Right', 'axle_sequence' => 1, 'side' => 'right', 'ring' => 'single'],
            ['id' => null, 'position_key' => 'RL-O', 'label' => 'Rear Left Outer', 'axle_sequence' => 2, 'side' => 'left', 'ring' => 'outer'],
            ['id' => null, 'position_key' => 'RL-I', 'label' => 'Rear Left Inner', 'axle_sequence' => 2, 'side' => 'left', 'ring' => 'inner'],
            ['id' => null, 'position_key' => 'RR-I', 'label' => 'Rear Right Inner', 'axle_sequence' => 2, 'side' => 'right', 'ring' => 'inner'],
            ['id' => null, 'position_key' => 'RR-O', 'label' => 'Rear Right Outer', 'axle_sequence' => 2, 'side' => 'right', 'ring' => 'outer'],
            ['id' => null, 'position_key' => 'SPARE-1', 'label' => 'Spare Wheel', 'axle_sequence' => 99, 'side' => 'center', 'ring' => 'spare'],
        ];
    }

    /**
     * Install an eligible in-stock tyre onto an Own vehicle position atomically (§8, §26, §95, §123).
     *
     * @param  array{
     *     installed_at?: string|null,
     *     odometer_km: numeric-string|float|int,
     *     condition?: string|null,
     *     tread_depth_mm?: numeric-string|float|int|null,
     *     job_card_id?: string|null,
     *     remarks?: string|null,
     * }  $payload
     */
    public function install(
        User $actor,
        Company $company,
        ?Branch $branch,
        Tyre $tyre,
        Vehicle $vehicle,
        string $positionKey,
        array $payload,
    ): TyreFitment {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_TYRE_MANAGE,
            'tyre_management',
            requireMutation: true,
        );

        $this->assertOwnActiveVehicle($company, $vehicle);
        $this->fleetAccess->assertVehicleAccessible($actor, $company, $resolvedBranch, $vehicle);
        $this->fleetAccess->assertTyreAccessible($actor, $company, $resolvedBranch, $tyre);
        $position = $this->resolveAndValidatePosition($vehicle, $positionKey);

        $installDate = filled($payload['installed_at'] ?? null)
            ? CarbonImmutable::parse((string) $payload['installed_at'])->toDateString()
            : CompanyBusinessClock::today($company);
        $odoKm = FleetDecimal::scale((string) $payload['odometer_km'], 1);

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $resolvedBranch, $tyre, $vehicle, $position, $installDate, $odoKm, $payload): TyreFitment {
            return $this->auditedTransaction->run(function () use ($actor, $company, $resolvedBranch, $tyre, $vehicle, $position, $installDate, $odoKm, $payload): TyreFitment {
                /** @var Tyre $lockedTyre */
                $lockedTyre = Tyre::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($tyre->id);

                if ($lockedTyre->status->isTerminal()) {
                    throw ValidationException::withMessages(['tyre_id' => "Disposed/scrapped tyre [{$lockedTyre->internal_number}] cannot be installed."]);
                }
                if ($lockedTyre->status !== TyreStatus::InStock) {
                    throw ValidationException::withMessages(['tyre_id' => "Tyre [{$lockedTyre->internal_number}] is currently [{$lockedTyre->status->label()}] and not available in stock."]);
                }

                $this->assertPositionVacant($company, $vehicle, $position['position_key']);

                $this->odometer->recordReading(
                    company: $company,
                    branch: $resolvedBranch,
                    vehicle: $vehicle,
                    actor: $actor,
                    odometerKm: $odoKm,
                    eventType: 'tyre_install',
                    sourceType: Tyre::class,
                    sourceId: $lockedTyre->id,
                    remark: "Install tyre {$lockedTyre->internal_number} at {$position['position_key']}",
                );

                // Deduct 1 unit from store stock if linked to an inventory SKU & store (no duplicate expense!)
                if ($lockedTyre->spare_part_id !== null && $lockedTyre->store_id !== null) {
                    $store = FleetStore::query()->where('company_id', $company->id)->find($lockedTyre->store_id);
                    $part = SparePart::query()->where('company_id', $company->id)->find($lockedTyre->spare_part_id);
                    if ($store !== null && $part !== null) {
                        $this->fleetAccess->assertStoreAccessible($actor, $company, $resolvedBranch, $store);
                        $movement = $this->stockLedger->postOutbound(
                            actor: $actor,
                            company: $company,
                            branch: $resolvedBranch,
                            store: $store,
                            part: $part,
                            transactionType: StockTransactionType::AssetInstallation,
                            quantity: '1.000',
                            transactionDate: $installDate,
                            sourceType: Tyre::class,
                            sourceId: $lockedTyre->id,
                            sourceDocumentNumber: $lockedTyre->internal_number,
                            remarks: "Issued tyre {$lockedTyre->serial_number} to {$vehicle->registration_number} ({$position['position_key']})",
                            explicitUnitCost: FleetDecimal::scale((string) $lockedTyre->purchase_cost, 6),
                        );
                        $this->accounting->recognizeSerializedAssetInstall(
                            movement: $movement,
                            actor: $actor,
                            asset: $lockedTyre,
                            vehicleId: $vehicle->id,
                        );
                    }
                }

                $condition = filled($payload['condition'] ?? null) ? trim((string) $payload['condition']) : $lockedTyre->current_condition;
                $tread = filled($payload['tread_depth_mm'] ?? null)
                    ? FleetDecimal::scale((string) $payload['tread_depth_mm'], 2)
                    : $lockedTyre->current_tread_depth_mm;

                try {
                    /** @var TyreFitment $fitment */
                    $fitment = DB::transaction(function () use ($company, $vehicle, $lockedTyre, $position, $installDate, $odoKm, $condition, $tread, $payload, $actor): TyreFitment {
                        return TyreFitment::query()->create([
                            'id' => (string) Str::uuid(),
                            'company_id' => $company->id,
                            'branch_id' => $vehicle->branch_id,
                            'tyre_id' => $lockedTyre->id,
                            'vehicle_id' => $vehicle->id,
                            'tyre_layout_position_id' => $position['id'],
                            'position_key' => $position['position_key'],
                            'position_label' => $position['label'],
                            'installed_at' => $installDate,
                            'install_odometer_km' => $odoKm,
                            'install_condition' => $condition,
                            'install_tread_depth_mm' => $tread,
                            'install_job_card_id' => $payload['job_card_id'] ?? null,
                            'install_remarks' => filled($payload['remarks'] ?? null) ? trim((string) $payload['remarks']) : null,
                            'distance_run_km' => '0.0',
                            'installed_by_user_id' => (int) $actor->id,
                        ]);
                    });
                } catch (QueryException $e) {
                    if ($this->isUniqueConstraint($e)) {
                        throw ValidationException::withMessages(['position_key' => 'Tyre or target vehicle position is already occupied by a concurrent operation.']);
                    }
                    throw $e;
                }

                $lockedTyre->forceFill([
                    'status' => TyreStatus::Installed->value,
                    'store_id' => null,
                    'current_vehicle_id' => $vehicle->id,
                    'current_position_id' => $position['id'],
                    'current_position_key' => $position['position_key'],
                    'current_condition' => $condition,
                    'current_tread_depth_mm' => $tread,
                ])->save();

                $this->logEvent(
                    company: $company,
                    branch: $resolvedBranch,
                    tyre: $lockedTyre,
                    vehicle: $vehicle,
                    eventType: 'installed',
                    eventDate: $installDate,
                    odometerKm: $odoKm,
                    toPos: $position['position_key'],
                    sourceType: TyreFitment::class,
                    sourceId: $fitment->id,
                    actor: $actor,
                    remarks: $payload['remarks'] ?? "Installed at {$position['position_key']}",
                );

                $this->audit->write(
                    action: AuditAction::Created,
                    subjectType: TyreFitment::class,
                    subjectId: $fitment->id,
                    remark: "Installed tyre {$lockedTyre->internal_number} on {$vehicle->registration_number} [{$position['position_key']}]",
                    before: null,
                    after: $fitment->toArray(),
                );

                return $fitment;
            });
        });
    }

    /**
     * Remove an active tyre from a vehicle position and route to destination (§28).
     *
     * @param  array{
     *     removed_at?: string|null,
     *     odometer_km: numeric-string|float|int,
     *     removal_reason: string,
     *     condition?: string|null,
     *     tread_depth_mm?: numeric-string|float|int|null,
     *     next_destination: string,
     *     return_store_id?: string|null,
     *     job_card_id?: string|null,
     *     remarks?: string|null,
     * }  $payload
     */
    public function remove(
        User $actor,
        Company $company,
        ?Branch $branch,
        Tyre $tyre,
        array $payload,
    ): TyreFitment {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_TYRE_MANAGE,
            'tyre_management',
            requireMutation: true,
        );

        $removalDate = filled($payload['removed_at'] ?? null)
            ? CarbonImmutable::parse((string) $payload['removed_at'])->toDateString()
            : CompanyBusinessClock::today($company);
        $odoKm = FleetDecimal::scale((string) $payload['odometer_km'], 1);
        $destination = (string) $payload['next_destination'];
        $targetStatus = $this->statusForDestination($destination);

        $returnStore = null;
        if ($targetStatus === TyreStatus::InStock) {
            /** @var FleetStore|null $returnStore */
            $returnStore = FleetStore::query()
                ->where('company_id', $company->id)
                ->whereNull('deleted_at')
                ->find((string) ($payload['return_store_id'] ?? ''));

            if ($returnStore === null || ! $returnStore->is_active) {
                throw ValidationException::withMessages(['return_store_id' => 'Select a destination store when returning tyre to available stock.']);
            }
            $this->fleetAccess->assertStoreAccessible($actor, $company, $resolvedBranch, $returnStore);
        }

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $resolvedBranch, $tyre, $removalDate, $odoKm, $destination, $targetStatus, $returnStore, $payload): TyreFitment {
            return $this->auditedTransaction->run(function () use ($actor, $company, $resolvedBranch, $tyre, $removalDate, $odoKm, $destination, $targetStatus, $returnStore, $payload): TyreFitment {
                /** @var Tyre $lockedTyre */
                $lockedTyre = Tyre::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($tyre->id);

                /** @var TyreFitment|null $activeFitment */
                $activeFitment = TyreFitment::query()
                    ->where('company_id', $company->id)
                    ->where('tyre_id', $lockedTyre->id)
                    ->whereNull('removed_at')
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->first();

                if ($activeFitment === null) {
                    throw ValidationException::withMessages(['tyre_id' => "Tyre [{$lockedTyre->internal_number}] does not have an active vehicle fitment."]);
                }

                /** @var Vehicle $vehicle */
                $vehicle = Vehicle::query()->where('company_id', $company->id)->findOrFail($activeFitment->vehicle_id);

                $installOdo = FleetDecimal::scale((string) $activeFitment->install_odometer_km, 1);
                if (bccomp($odoKm, $installOdo, 1) === -1) {
                    throw ValidationException::withMessages([
                        'odometer_km' => "Removal odometer ({$odoKm} km) cannot be below fitment odometer ({$installOdo} km).",
                    ]);
                }

                $this->odometer->recordReading(
                    company: $company,
                    branch: $resolvedBranch,
                    vehicle: $vehicle,
                    actor: $actor,
                    odometerKm: $odoKm,
                    eventType: 'tyre_remove',
                    sourceType: TyreFitment::class,
                    sourceId: $activeFitment->id,
                    remark: "Remove tyre {$lockedTyre->internal_number} from {$activeFitment->position_key}",
                );

                $stintKm = bcsub($odoKm, $installOdo, 1);
                $condition = filled($payload['condition'] ?? null) ? trim((string) $payload['condition']) : $lockedTyre->current_condition;
                $tread = filled($payload['tread_depth_mm'] ?? null)
                    ? FleetDecimal::scale((string) $payload['tread_depth_mm'], 2)
                    : $lockedTyre->current_tread_depth_mm;

                $activeFitment->forceFill([
                    'removed_at' => $removalDate,
                    'removal_odometer_km' => $odoKm,
                    'removal_reason' => trim((string) $payload['removal_reason']),
                    'removal_condition' => $condition,
                    'removal_tread_depth_mm' => $tread,
                    'next_destination' => $destination,
                    'removal_job_card_id' => $payload['job_card_id'] ?? null,
                    'distance_run_km' => $stintKm,
                    'removal_remarks' => filled($payload['remarks'] ?? null) ? trim((string) $payload['remarks']) : null,
                    'removed_by_user_id' => (int) $actor->id,
                ])->save();

                if ($targetStatus === TyreStatus::InStock && $lockedTyre->spare_part_id !== null) {
                    $part = SparePart::query()->where('company_id', $company->id)->find($lockedTyre->spare_part_id);
                    if ($part !== null) {
                        $this->stockLedger->postInbound(
                            actor: $actor,
                            company: $company,
                            branch: $resolvedBranch,
                            store: $returnStore,
                            part: $part,
                            transactionType: StockTransactionType::AssetRemoval,
                            quantity: '1.000',
                            unitCost: FleetDecimal::scale((string) $lockedTyre->purchase_cost, 6),
                            transactionDate: $removalDate,
                            sourceType: Tyre::class,
                            sourceId: $lockedTyre->id,
                            sourceDocumentNumber: $lockedTyre->internal_number,
                            remarks: "Returned tyre {$lockedTyre->serial_number} from {$vehicle->registration_number}",
                        );
                    }
                }

                $newCumulativeKm = bcadd(FleetDecimal::scale((string) $lockedTyre->cumulative_km, 1), $stintKm, 1);

                $lockedTyre->forceFill([
                    'status' => $targetStatus->value,
                    'store_id' => $returnStore?->id,
                    'current_vehicle_id' => null,
                    'current_position_id' => null,
                    'current_position_key' => null,
                    'current_condition' => $condition,
                    'current_tread_depth_mm' => $tread,
                    'cumulative_km' => $newCumulativeKm,
                    'disposed_at' => $targetStatus->isTerminal() ? $removalDate : $lockedTyre->disposed_at,
                    'disposal_reason' => $targetStatus->isTerminal() ? trim((string) $payload['removal_reason']) : $lockedTyre->disposal_reason,
                ])->save();

                $this->logEvent(
                    company: $company,
                    branch: $resolvedBranch,
                    tyre: $lockedTyre,
                    vehicle: $vehicle,
                    eventType: 'removed',
                    eventDate: $removalDate,
                    odometerKm: $odoKm,
                    fromPos: $activeFitment->position_key,
                    sourceType: TyreFitment::class,
                    sourceId: $activeFitment->id,
                    actor: $actor,
                    remarks: "Removed ({$payload['removal_reason']}) -> {$targetStatus->label()}; run {$stintKm} km",
                );

                $this->audit->write(
                    action: AuditAction::Updated,
                    subjectType: TyreFitment::class,
                    subjectId: $activeFitment->id,
                    remark: "Removed tyre {$lockedTyre->internal_number} after {$stintKm} km",
                    before: null,
                    after: $activeFitment->toArray(),
                );

                return $activeFitment->fresh() ?? $activeFitment;
            });
        });
    }

    /**
     * Atomic Replace Tyre operation: removes old tyre and installs new tyre on exact freed position (§29).
     *
     * @param  array{
     *     removed_at?: string|null,
     *     odometer_km: numeric-string|float|int,
     *     removal_reason: string,
     *     condition?: string|null,
     *     tread_depth_mm?: numeric-string|float|int|null,
     *     next_destination: string,
     *     return_store_id?: string|null,
     *     job_card_id?: string|null,
     *     remarks?: string|null,
     * }  $removePayload
     * @param  array{
     *     installed_at?: string|null,
     *     odometer_km: numeric-string|float|int,
     *     condition?: string|null,
     *     tread_depth_mm?: numeric-string|float|int|null,
     *     job_card_id?: string|null,
     *     remarks?: string|null,
     * }  $installPayload
     * @return array{removed_fitment: TyreFitment, installed_fitment: TyreFitment}
     */
    public function replace(
        User $actor,
        Company $company,
        ?Branch $branch,
        Vehicle $vehicle,
        Tyre $oldTyre,
        Tyre $newTyre,
        array $removePayload,
        array $installPayload,
    ): array {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_TYRE_MANAGE,
            'tyre_management',
            requireMutation: true,
        );

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $resolvedBranch, $vehicle, $oldTyre, $newTyre, $removePayload, $installPayload): array {
            return $this->auditedTransaction->run(function () use ($actor, $company, $resolvedBranch, $vehicle, $oldTyre, $newTyre, $removePayload, $installPayload): array {
                $oldFitment = TyreFitment::query()
                    ->where('company_id', $company->id)
                    ->where('vehicle_id', $vehicle->id)
                    ->where('tyre_id', $oldTyre->id)
                    ->whereNull('removed_at')
                    ->whereNull('deleted_at')
                    ->firstOrFail();

                $posKey = $oldFitment->position_key;
                $removed = $this->remove($actor, $company, $resolvedBranch, $oldTyre, $removePayload);
                $installed = $this->install($actor, $company, $resolvedBranch, $newTyre, $vehicle, $posKey, $installPayload);

                return [
                    'removed_fitment' => $removed,
                    'installed_fitment' => $installed,
                ];
            });
        });
    }

    /**
     * Atomic same-vehicle Tyre Rotation (move to vacant slot OR simultaneous 2-tyre swap §27).
     * Preserves accumulated lifetime kilometres without resetting.
     *
     * @param  array{
     *     rotation_date?: string|null,
     *     odometer_km: numeric-string|float|int,
     *     from_position_key: string,
     *     to_position_key: string,
     *     condition?: string|null,
     *     remarks?: string|null,
     * }  $payload
     */
    public function rotate(User $actor, Company $company, ?Branch $branch, Vehicle $vehicle, array $payload): void
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_TYRE_MANAGE,
            'tyre_management',
            requireMutation: true,
        );

        $this->assertOwnActiveVehicle($company, $vehicle);

        $fromKey = strtoupper(trim((string) $payload['from_position_key']));
        $toKey = strtoupper(trim((string) $payload['to_position_key']));
        if ($fromKey === $toKey) {
            throw ValidationException::withMessages(['to_position_key' => 'Source and destination tyre positions must differ.']);
        }

        $this->resolveAndValidatePosition($vehicle, $fromKey);
        $toPosition = $this->resolveAndValidatePosition($vehicle, $toKey);
        $fromPosition = $this->resolveAndValidatePosition($vehicle, $fromKey);

        $rotDate = filled($payload['rotation_date'] ?? null)
            ? CarbonImmutable::parse((string) $payload['rotation_date'])->toDateString()
            : CompanyBusinessClock::today($company);
        $odoKm = FleetDecimal::scale((string) $payload['odometer_km'], 1);

        $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $resolvedBranch, $vehicle, $fromPosition, $toPosition, $rotDate, $odoKm, $payload): void {
            $this->auditedTransaction->run(function () use ($actor, $company, $resolvedBranch, $vehicle, $fromPosition, $toPosition, $rotDate, $odoKm, $payload): void {
                /** @var TyreFitment|null $fitA */
                $fitA = TyreFitment::query()
                    ->where('company_id', $company->id)
                    ->where('vehicle_id', $vehicle->id)
                    ->where('position_key', $fromPosition['position_key'])
                    ->whereNull('removed_at')
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->first();

                if ($fitA === null) {
                    throw ValidationException::withMessages(['from_position_key' => "No active tyre installed at position [{$fromPosition['position_key']}]."]);
                }

                /** @var TyreFitment|null $fitB */
                $fitB = TyreFitment::query()
                    ->where('company_id', $company->id)
                    ->where('vehicle_id', $vehicle->id)
                    ->where('position_key', $toPosition['position_key'])
                    ->whereNull('removed_at')
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->first();

                $this->odometer->recordReading(
                    company: $company,
                    branch: $resolvedBranch,
                    vehicle: $vehicle,
                    actor: $actor,
                    odometerKm: $odoKm,
                    eventType: 'tyre_rotation',
                    sourceType: Vehicle::class,
                    sourceId: $vehicle->id,
                    remark: "Rotate {$fromPosition['position_key']} <-> {$toPosition['position_key']}",
                );

                // Close active stint(s) BEFORE inserting new fitments so DB unique position constraints stay clean
                $moves = [];
                $moves[] = $this->closeFitmentForRotation($fitA, $odoKm, $rotDate, $toPosition, $actor, $payload['remarks'] ?? null);
                if ($fitB !== null) {
                    $moves[] = $this->closeFitmentForRotation($fitB, $odoKm, $rotDate, $fromPosition, $actor, $payload['remarks'] ?? null);
                }

                foreach ($moves as $m) {
                    /** @var Tyre $tyre */
                    $tyre = $m['tyre'];
                    $targetPos = $m['target_pos'];
                    $prevPosKey = $m['from_pos_key'];

                    $newFitment = TyreFitment::query()->create([
                        'id' => (string) Str::uuid(),
                        'company_id' => $company->id,
                        'branch_id' => $vehicle->branch_id,
                        'tyre_id' => $tyre->id,
                        'vehicle_id' => $vehicle->id,
                        'tyre_layout_position_id' => $targetPos['id'],
                        'position_key' => $targetPos['position_key'],
                        'position_label' => $targetPos['label'],
                        'installed_at' => $rotDate,
                        'install_odometer_km' => $odoKm,
                        'install_condition' => filled($payload['condition'] ?? null) ? trim((string) $payload['condition']) : $tyre->current_condition,
                        'install_tread_depth_mm' => $tyre->current_tread_depth_mm,
                        'install_remarks' => 'Rotated from '.$prevPosKey.(filled($payload['remarks'] ?? null) ? ' · '.$payload['remarks'] : ''),
                        'distance_run_km' => '0.0',
                        'installed_by_user_id' => (int) $actor->id,
                    ]);

                    $tyre->forceFill([
                        'current_position_id' => $targetPos['id'],
                        'current_position_key' => $targetPos['position_key'],
                    ])->save();

                    $this->logEvent(
                        company: $company,
                        branch: $resolvedBranch,
                        tyre: $tyre,
                        vehicle: $vehicle,
                        eventType: 'rotated',
                        eventDate: $rotDate,
                        odometerKm: $odoKm,
                        fromPos: $prevPosKey,
                        toPos: $targetPos['position_key'],
                        sourceType: TyreFitment::class,
                        sourceId: $newFitment->id,
                        actor: $actor,
                        remarks: $payload['remarks'] ?? "Rotated {$prevPosKey} -> {$targetPos['position_key']}",
                    );
                }
            });
        });
    }

    /**
     * Inter-vehicle Tyre Transfer between two Own vehicles preserving cumulative km (§30, §34).
     *
     * @param  array{
     *     transfer_date?: string|null,
     *     source_odometer_km: numeric-string|float|int,
     *     target_odometer_km: numeric-string|float|int,
     *     target_position_key: string,
     *     condition?: string|null,
     *     remarks?: string|null,
     * }  $payload
     */
    public function transferBetweenVehicles(
        User $actor,
        Company $company,
        ?Branch $branch,
        Tyre $tyre,
        Vehicle $targetVehicle,
        array $payload,
    ): TyreFitment {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_TYRE_MANAGE,
            'tyre_management',
            requireMutation: true,
        );

        $this->assertOwnActiveVehicle($company, $targetVehicle);
        $targetPos = $this->resolveAndValidatePosition($targetVehicle, (string) $payload['target_position_key']);
        $transferDate = filled($payload['transfer_date'] ?? null)
            ? CarbonImmutable::parse((string) $payload['transfer_date'])->toDateString()
            : CompanyBusinessClock::today($company);
        $sourceOdo = FleetDecimal::scale((string) $payload['source_odometer_km'], 1);
        $targetOdo = FleetDecimal::scale((string) $payload['target_odometer_km'], 1);

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $resolvedBranch, $tyre, $targetVehicle, $targetPos, $transferDate, $sourceOdo, $targetOdo, $payload): TyreFitment {
            return $this->auditedTransaction->run(function () use ($actor, $company, $resolvedBranch, $tyre, $targetVehicle, $targetPos, $transferDate, $sourceOdo, $targetOdo, $payload): TyreFitment {
                /** @var Tyre $lockedTyre */
                $lockedTyre = Tyre::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($tyre->id);

                /** @var TyreFitment|null $activeFitment */
                $activeFitment = TyreFitment::query()
                    ->where('company_id', $company->id)
                    ->where('tyre_id', $lockedTyre->id)
                    ->whereNull('removed_at')
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->first();

                if ($activeFitment === null) {
                    throw ValidationException::withMessages(['tyre_id' => 'Only currently installed tyres can be transferred directly between vehicles.']);
                }
                if ($activeFitment->vehicle_id === $targetVehicle->id) {
                    throw ValidationException::withMessages(['target_vehicle_id' => 'Use Tyre Rotation for same-vehicle position moves.']);
                }

                /** @var Vehicle $sourceVehicle */
                $sourceVehicle = Vehicle::query()->where('company_id', $company->id)->findOrFail($activeFitment->vehicle_id);
                $installOdo = FleetDecimal::scale((string) $activeFitment->install_odometer_km, 1);
                if (bccomp($sourceOdo, $installOdo, 1) === -1) {
                    throw ValidationException::withMessages(['source_odometer_km' => "Source removal odometer ({$sourceOdo}) cannot be less than install odometer ({$installOdo})."]);
                }

                $this->assertPositionVacant($company, $targetVehicle, $targetPos['position_key']);

                $this->odometer->recordReading($company, $resolvedBranch, $sourceVehicle, $actor, $sourceOdo, 'tyre_transfer_out', Tyre::class, $lockedTyre->id, remark: "Transfer out to {$targetVehicle->registration_number}");
                $this->odometer->recordReading($company, $resolvedBranch, $targetVehicle, $actor, $targetOdo, 'tyre_transfer_in', Tyre::class, $lockedTyre->id, remark: "Transfer in from {$sourceVehicle->registration_number}");

                $stintKm = bcsub($sourceOdo, $installOdo, 1);
                $cond = filled($payload['condition'] ?? null) ? trim((string) $payload['condition']) : $lockedTyre->current_condition;

                $activeFitment->forceFill([
                    'removed_at' => $transferDate,
                    'removal_odometer_km' => $sourceOdo,
                    'removal_reason' => "Transferred to {$targetVehicle->registration_number}",
                    'removal_condition' => $cond,
                    'next_destination' => 'vehicle_transfer',
                    'distance_run_km' => $stintKm,
                    'removal_remarks' => $payload['remarks'] ?? null,
                    'removed_by_user_id' => (int) $actor->id,
                ])->save();

                $newCumulativeKm = bcadd(FleetDecimal::scale((string) $lockedTyre->cumulative_km, 1), $stintKm, 1);

                $newFitment = TyreFitment::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'branch_id' => $targetVehicle->branch_id,
                    'tyre_id' => $lockedTyre->id,
                    'vehicle_id' => $targetVehicle->id,
                    'tyre_layout_position_id' => $targetPos['id'],
                    'position_key' => $targetPos['position_key'],
                    'position_label' => $targetPos['label'],
                    'installed_at' => $transferDate,
                    'install_odometer_km' => $targetOdo,
                    'install_condition' => $cond,
                    'install_tread_depth_mm' => $lockedTyre->current_tread_depth_mm,
                    'install_remarks' => "Transferred from {$sourceVehicle->registration_number} [{$activeFitment->position_key}]",
                    'distance_run_km' => '0.0',
                    'installed_by_user_id' => (int) $actor->id,
                ]);

                $lockedTyre->forceFill([
                    'status' => TyreStatus::Installed->value,
                    'current_vehicle_id' => $targetVehicle->id,
                    'current_position_id' => $targetPos['id'],
                    'current_position_key' => $targetPos['position_key'],
                    'current_condition' => $cond,
                    'cumulative_km' => $newCumulativeKm,
                ])->save();

                $this->logEvent(
                    company: $company,
                    branch: $resolvedBranch,
                    tyre: $lockedTyre,
                    vehicle: $targetVehicle,
                    eventType: 'transferred',
                    eventDate: $transferDate,
                    odometerKm: $targetOdo,
                    fromPos: "{$sourceVehicle->registration_number}:{$activeFitment->position_key}",
                    toPos: "{$targetVehicle->registration_number}:{$targetPos['position_key']}",
                    sourceType: TyreFitment::class,
                    sourceId: $newFitment->id,
                    actor: $actor,
                    remarks: "Inter-vehicle transfer (+{$stintKm} km on {$sourceVehicle->registration_number})",
                );

                return $newFitment;
            });
        });
    }

    /**
     * Send an eligible tyre (in stock or under repair) for retreading (§31).
     * Preserves original physical tyre identity!
     *
     * @param  array{
     *     vendor_party_id: string,
     *     retread_type: string,
     *     dispatch_date?: string|null,
     *     expected_return_date?: string|null,
     *     dispatch_condition?: string|null,
     *     remarks?: string|null,
     * }  $payload
     */
    public function sendForRetread(User $actor, Company $company, ?Branch $branch, Tyre $tyre, array $payload): TyreRetread
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_TYRE_MANAGE,
            'tyre_management',
            requireMutation: true,
        );

        $vendor = $this->assertValidVendor($company, (string) $payload['vendor_party_id']);
        $dispatchDate = filled($payload['dispatch_date'] ?? null)
            ? CarbonImmutable::parse((string) $payload['dispatch_date'])->toDateString()
            : CompanyBusinessClock::today($company);

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $resolvedBranch, $tyre, $vendor, $dispatchDate, $payload): TyreRetread {
            return $this->auditedTransaction->run(function () use ($actor, $company, $resolvedBranch, $tyre, $vendor, $dispatchDate, $payload): TyreRetread {
                /** @var Tyre $locked */
                $locked = Tyre::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($tyre->id);

                if ($locked->status->isTerminal() || $locked->status === TyreStatus::Installed) {
                    throw ValidationException::withMessages(['tyre_id' => 'Remove installed tyre or select a non-disposed stock/repair tyre before sending for retread.']);
                }

                // If leaving store stock, deduct from SKU ledger cleanly (same physical tyre — receipt must not double-count).
                $storeStockDeducted = false;
                if ($locked->status === TyreStatus::InStock && $locked->spare_part_id !== null && $locked->store_id !== null) {
                    $store = FleetStore::query()->where('company_id', $company->id)->find($locked->store_id);
                    $part = SparePart::query()->where('company_id', $company->id)->find($locked->spare_part_id);
                    if ($store !== null && $part !== null) {
                        $storeStockDeducted = true;
                        $this->stockLedger->postOutbound(
                            actor: $actor,
                            company: $company,
                            branch: $resolvedBranch,
                            store: $store,
                            part: $part,
                            transactionType: StockTransactionType::AssetRemoval,
                            quantity: '1.000',
                            transactionDate: $dispatchDate,
                            sourceType: Tyre::class,
                            sourceId: $locked->id,
                            sourceDocumentNumber: $locked->internal_number,
                            remarks: "Dispatched tyre {$locked->serial_number} for retread",
                            explicitUnitCost: FleetDecimal::scale((string) $locked->purchase_cost, 6),
                        );
                    }
                }

                $cond = filled($payload['dispatch_condition'] ?? null) ? trim((string) $payload['dispatch_condition']) : $locked->current_condition;

                $retread = TyreRetread::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'branch_id' => $resolvedBranch->id,
                    'tyre_id' => $locked->id,
                    'vendor_party_id' => $vendor->id,
                    'retread_type' => trim((string) $payload['retread_type']),
                    'dispatch_date' => $dispatchDate,
                    'expected_return_date' => filled($payload['expected_return_date'] ?? null)
                        ? CarbonImmutable::parse((string) $payload['expected_return_date'])->toDateString()
                        : null,
                    'dispatch_condition' => $cond,
                    'store_stock_deducted_on_dispatch' => $storeStockDeducted,
                    'status' => 'dispatched',
                    'remarks' => filled($payload['remarks'] ?? null) ? trim((string) $payload['remarks']) : null,
                    'created_by_user_id' => (int) $actor->id,
                ]);

                $locked->forceFill([
                    'status' => TyreStatus::Retreading->value,
                    'store_id' => null,
                    'current_condition' => $cond,
                ])->save();

                $this->logEvent(
                    company: $company,
                    branch: $resolvedBranch,
                    tyre: $locked,
                    vehicle: null,
                    eventType: 'retread_sent',
                    eventDate: $dispatchDate,
                    vendorId: $vendor->id,
                    sourceType: TyreRetread::class,
                    sourceId: $retread->id,
                    actor: $actor,
                    remarks: "Sent for {$retread->retread_type} to {$vendor->name}",
                );

                return $retread;
            });
        });
    }

    /**
     * Receive retreaded tyre back into available stock, incrementing retread count & total cost (§31).
     *
     * @param  array{
     *     received_date?: string|null,
     *     return_store_id: string,
     *     retread_cost: numeric-string|float|int,
     *     received_condition?: string|null,
     *     tread_depth_mm?: numeric-string|float|int|null,
     *     warranty_months?: int|null,
     *     warranty_km?: numeric-string|float|int|null,
     *     remarks?: string|null,
     * }  $payload
     */
    public function receiveFromRetread(User $actor, Company $company, ?Branch $branch, TyreRetread $retread, array $payload): TyreRetread
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_TYRE_MANAGE,
            'tyre_management',
            requireMutation: true,
        );

        if ($retread->company_id !== $company->id || $retread->status !== 'dispatched') {
            throw ValidationException::withMessages(['retread' => 'Retread job is not awaiting receipt.']);
        }

        /** @var FleetStore|null $store */
        $store = FleetStore::query()->where('company_id', $company->id)->whereNull('deleted_at')->find((string) $payload['return_store_id']);
        if ($store === null || ! $store->is_active) {
            throw ValidationException::withMessages(['return_store_id' => 'Selected return store is invalid or inactive.']);
        }
        $this->fleetAccess->assertStoreAccessible($actor, $company, $resolvedBranch, $store);

        $receivedDate = filled($payload['received_date'] ?? null)
            ? CarbonImmutable::parse((string) $payload['received_date'])->toDateString()
            : CompanyBusinessClock::today($company);
        $cost = FleetDecimal::scale((string) $payload['retread_cost'], 2);
        if (bccomp($cost, '0.00', 2) === -1) {
            throw ValidationException::withMessages(['retread_cost' => 'Retread cost cannot be negative.']);
        }

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $resolvedBranch, $retread, $store, $receivedDate, $cost, $payload): TyreRetread {
            return $this->auditedTransaction->run(function () use ($actor, $company, $resolvedBranch, $retread, $store, $receivedDate, $cost, $payload): TyreRetread {
                /** @var TyreRetread $lockedRetread */
                $lockedRetread = TyreRetread::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($retread->id);
                /** @var Tyre $tyre */
                $tyre = Tyre::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($lockedRetread->tyre_id);

                $cond = filled($payload['received_condition'] ?? null) ? trim((string) $payload['received_condition']) : 'Retreaded';
                $warrantyMonths = isset($payload['warranty_months']) ? max(0, (int) $payload['warranty_months']) : null;

                $lockedRetread->forceFill([
                    'received_date' => $receivedDate,
                    'received_condition' => $cond,
                    'retread_cost' => $cost,
                    'warranty_months' => $warrantyMonths,
                    'warranty_km' => filled($payload['warranty_km'] ?? null) ? FleetDecimal::scale((string) $payload['warranty_km'], 1) : null,
                    'return_store_id' => $store->id,
                    'status' => 'received',
                    'remarks' => filled($payload['remarks'] ?? null) ? trim((string) $payload['remarks']) : $lockedRetread->remarks,
                ])->save();

                if ($tyre->spare_part_id !== null) {
                    $part = SparePart::query()->where('company_id', $company->id)->find($tyre->spare_part_id);
                    $balance = $part !== null
                        ? $this->stockLedger->getBalanceSnapshot($company, $store, $part)
                        : null;
                    $physicalQty = FleetDecimal::scale(
                        (string) ($balance !== null ? $balance->physical_qty : '0'),
                        3,
                    );
                    $shouldReceiptStock = $lockedRetread->store_stock_deducted_on_dispatch
                        || bccomp($physicalQty, '0.000', 3) !== 1;

                    if ($part !== null && $shouldReceiptStock) {
                        $this->stockLedger->postInbound(
                            actor: $actor,
                            company: $company,
                            branch: $resolvedBranch,
                            store: $store,
                            part: $part,
                            transactionType: StockTransactionType::AssetRemoval,
                            quantity: '1.000',
                            unitCost: FleetDecimal::scale((string) $tyre->purchase_cost, 6),
                            transactionDate: $receivedDate,
                            sourceType: TyreRetread::class,
                            sourceId: $lockedRetread->id,
                            sourceDocumentNumber: $tyre->internal_number,
                            remarks: "Retreaded tyre {$tyre->serial_number} received into store",
                        );
                    }
                }

                $tyre->forceFill([
                    'status' => TyreStatus::InStock->value,
                    'store_id' => $store->id,
                    'current_condition' => $cond,
                    'current_tread_depth_mm' => filled($payload['tread_depth_mm'] ?? null)
                        ? FleetDecimal::scale((string) $payload['tread_depth_mm'], 2)
                        : $tyre->current_tread_depth_mm,
                    'retread_count' => $tyre->retread_count + 1,
                    'retread_cost_total' => bcadd(FleetDecimal::scale((string) $tyre->retread_cost_total, 2), $cost, 2),
                ])->save();

                $this->accounting->postTyreRetreadExpense($lockedRetread->fresh() ?? $lockedRetread, $actor);

                $this->logEvent(
                    company: $company,
                    branch: $resolvedBranch,
                    tyre: $tyre,
                    vehicle: null,
                    eventType: 'retread_received',
                    eventDate: $receivedDate,
                    amount: $cost,
                    vendorId: $lockedRetread->vendor_party_id,
                    sourceType: TyreRetread::class,
                    sourceId: $lockedRetread->id,
                    actor: $actor,
                    remarks: "Retread #{$tyre->retread_count} received into {$store->name} (Cost {$cost})",
                );

                return $lockedRetread->fresh() ?? $lockedRetread;
            });
        });
    }

    /**
     * Record tyre puncture or repair (§32).
     *
     * @param  array{
     *     repair_type: string,
     *     repair_date?: string|null,
     *     vendor_party_id?: string|null,
     *     cost?: numeric-string|float|int|null,
     *     return_store_id?: string|null,
     *     mark_returned_to_stock?: bool,
     *     description: string,
     *     remarks?: string|null,
     * }  $payload
     */
    public function recordRepair(User $actor, Company $company, ?Branch $branch, Tyre $tyre, array $payload): TyreRepair
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_TYRE_MANAGE,
            'tyre_management',
            requireMutation: true,
        );

        $repairDate = filled($payload['repair_date'] ?? null)
            ? CarbonImmutable::parse((string) $payload['repair_date'])->toDateString()
            : CompanyBusinessClock::today($company);
        $cost = FleetDecimal::scale((string) ($payload['cost'] ?? '0'), 2);
        if (bccomp($cost, '0.00', 2) === -1) {
            throw ValidationException::withMessages(['cost' => 'Repair cost cannot be negative.']);
        }

        $returnStore = null;
        if (($payload['mark_returned_to_stock'] ?? false) === true && filled($payload['return_store_id'] ?? null)) {
            /** @var FleetStore|null $returnStore */
            $returnStore = FleetStore::query()->where('company_id', $company->id)->whereNull('deleted_at')->find((string) $payload['return_store_id']);
            if ($returnStore === null || ! $returnStore->is_active) {
                throw ValidationException::withMessages(['return_store_id' => 'Selected return store is invalid.']);
            }
            $this->fleetAccess->assertStoreAccessible($actor, $company, $resolvedBranch, $returnStore);
        }

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $resolvedBranch, $tyre, $repairDate, $cost, $returnStore, $payload): TyreRepair {
            return $this->auditedTransaction->run(function () use ($actor, $company, $resolvedBranch, $tyre, $repairDate, $cost, $returnStore, $payload): TyreRepair {
                /** @var Tyre $locked */
                $locked = Tyre::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($tyre->id);
                if ($locked->status->isTerminal()) {
                    throw ValidationException::withMessages(['tyre_id' => 'Disposed tyres cannot be repaired.']);
                }

                $repair = TyreRepair::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'branch_id' => $resolvedBranch->id,
                    'tyre_id' => $locked->id,
                    'repair_type' => trim((string) $payload['repair_type']),
                    'repair_date' => $repairDate,
                    'vendor_party_id' => filled($payload['vendor_party_id'] ?? null) ? (string) $payload['vendor_party_id'] : null,
                    'cost' => $cost,
                    'return_store_id' => $returnStore?->id,
                    'status' => 'completed',
                    'description' => trim((string) $payload['description']),
                    'remarks' => filled($payload['remarks'] ?? null) ? trim((string) $payload['remarks']) : null,
                    'created_by_user_id' => (int) $actor->id,
                ]);

                $locked->repair_cost_total = bcadd(FleetDecimal::scale((string) $locked->repair_cost_total, 2), $cost, 2);
                if ($returnStore !== null && $locked->status === TyreStatus::UnderRepair) {
                    $locked->status = TyreStatus::InStock;
                    $locked->store_id = $returnStore->id;
                }
                $locked->save();

                $this->accounting->postTyreRepairExpense($repair, $actor);

                $this->logEvent(
                    company: $company,
                    branch: $resolvedBranch,
                    tyre: $locked,
                    vehicle: $locked->current_vehicle_id !== null ? Vehicle::query()->find($locked->current_vehicle_id) : null,
                    eventType: 'repaired',
                    eventDate: $repairDate,
                    amount: $cost,
                    vendorId: $repair->vendor_party_id,
                    sourceType: TyreRepair::class,
                    sourceId: $repair->id,
                    actor: $actor,
                    remarks: "{$repair->repair_type}: {$repair->description}",
                );

                return $repair;
            });
        });
    }

    /**
     * Submit and explicitly resolve tyre warranty claims without auto-assuming reimbursement (§32).
     *
     * @param  array{
     *     vendor_party_id?: string|null,
     *     claim_date?: string|null,
     *     claim_reason: string,
     *     claimed_amount?: numeric-string|float|int|null,
     * }  $payload
     */
    public function submitWarrantyClaim(User $actor, Company $company, ?Branch $branch, Tyre $tyre, array $payload): TyreWarrantyClaim
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_TYRE_MANAGE,
            'tyre_management',
            requireMutation: true,
        );

        $claimDate = filled($payload['claim_date'] ?? null)
            ? CarbonImmutable::parse((string) $payload['claim_date'])->toDateString()
            : CompanyBusinessClock::today($company);
        $claimedAmount = FleetDecimal::scale((string) ($payload['claimed_amount'] ?? '0'), 2);

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $resolvedBranch, $tyre, $claimDate, $claimedAmount, $payload): TyreWarrantyClaim {
            return $this->auditedTransaction->run(function () use ($actor, $company, $resolvedBranch, $tyre, $claimDate, $claimedAmount, $payload): TyreWarrantyClaim {
                /** @var Tyre $locked */
                $locked = Tyre::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($tyre->id);
                if ($locked->status === TyreStatus::Installed) {
                    throw ValidationException::withMessages(['tyre_id' => 'Remove tyre from vehicle before submitting a warranty claim.']);
                }

                $claim = TyreWarrantyClaim::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'branch_id' => $resolvedBranch->id,
                    'tyre_id' => $locked->id,
                    'vendor_party_id' => filled($payload['vendor_party_id'] ?? null) ? (string) $payload['vendor_party_id'] : $locked->supplier_party_id,
                    'claim_number' => 'TWC-'.strtoupper(substr((string) Str::uuid(), 0, 8)),
                    'claim_date' => $claimDate,
                    'claim_reason' => trim((string) $payload['claim_reason']),
                    'status' => 'submitted',
                    'claimed_amount' => $claimedAmount,
                    'approved_credit_amount' => '0.00',
                    'created_by_user_id' => (int) $actor->id,
                ]);

                $locked->forceFill([
                    'status' => TyreStatus::WarrantyClaim->value,
                    'store_id' => null,
                ])->save();

                $this->logEvent(
                    company: $company,
                    branch: $resolvedBranch,
                    tyre: $locked,
                    vehicle: null,
                    eventType: 'warranty_claimed',
                    eventDate: $claimDate,
                    amount: $claimedAmount,
                    vendorId: $claim->vendor_party_id,
                    sourceType: TyreWarrantyClaim::class,
                    sourceId: $claim->id,
                    actor: $actor,
                    remarks: "Warranty claim {$claim->claim_number} submitted: {$claim->claim_reason}",
                );

                return $claim;
            });
        });
    }

    /**
     * @param  array{
     *     status: string,
     *     resolved_date?: string|null,
     *     approved_credit_amount?: numeric-string|float|int|null,
     *     return_store_id?: string|null,
     *     resolution_notes?: string|null,
     * }  $payload
     */
    public function resolveWarrantyClaim(User $actor, Company $company, ?Branch $branch, TyreWarrantyClaim $claim, array $payload): TyreWarrantyClaim
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_TYRE_MANAGE,
            'tyre_management',
            requireMutation: true,
        );

        if ($claim->company_id !== $company->id || $claim->status !== 'submitted') {
            throw ValidationException::withMessages(['claim' => 'Warranty claim is already resolved or invalid.']);
        }

        $status = (string) $payload['status'];
        if (! in_array($status, ['approved_credit', 'replacement_issued', 'rejected'], true)) {
            throw ValidationException::withMessages(['status' => 'Invalid warranty resolution outcome.']);
        }

        $resolvedDate = filled($payload['resolved_date'] ?? null)
            ? CarbonImmutable::parse((string) $payload['resolved_date'])->toDateString()
            : CompanyBusinessClock::today($company);
        $credit = FleetDecimal::scale((string) ($payload['approved_credit_amount'] ?? '0'), 2);

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $resolvedBranch, $claim, $status, $resolvedDate, $credit, $payload): TyreWarrantyClaim {
            return $this->auditedTransaction->run(function () use ($actor, $company, $resolvedBranch, $claim, $status, $resolvedDate, $credit, $payload): TyreWarrantyClaim {
                /** @var TyreWarrantyClaim $lockedClaim */
                $lockedClaim = TyreWarrantyClaim::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($claim->id);
                /** @var Tyre $tyre */
                $tyre = Tyre::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($lockedClaim->tyre_id);

                $lockedClaim->forceFill([
                    'status' => $status,
                    'approved_credit_amount' => $status === 'approved_credit' ? $credit : '0.00',
                    'resolved_date' => $resolvedDate,
                    'resolution_notes' => filled($payload['resolution_notes'] ?? null) ? trim((string) $payload['resolution_notes']) : null,
                ])->save();

                if ($status === 'approved_credit' && bccomp($credit, '0.00', 2) === 1) {
                    $tyre->disposal_recovery = bcadd(FleetDecimal::scale((string) $tyre->disposal_recovery, 2), $credit, 2);
                }

                if ($status === 'rejected' && filled($payload['return_store_id'] ?? null)) {
                    $store = FleetStore::query()->where('company_id', $company->id)->whereNull('deleted_at')->find((string) $payload['return_store_id']);
                    if ($store !== null && $store->is_active) {
                        $tyre->status = TyreStatus::InStock;
                        $tyre->store_id = $store->id;
                    }
                } elseif ($status !== 'rejected') {
                    $tyre->status = TyreStatus::Disposed;
                    $tyre->disposed_at = CarbonImmutable::parse($resolvedDate);
                    $tyre->disposal_reason = "Warranty {$status}: {$lockedClaim->claim_number}";
                }
                $tyre->save();

                $this->logEvent(
                    company: $company,
                    branch: $resolvedBranch,
                    tyre: $tyre,
                    vehicle: null,
                    eventType: 'warranty_resolved',
                    eventDate: $resolvedDate,
                    amount: $status === 'approved_credit' ? $credit : null,
                    vendorId: $lockedClaim->vendor_party_id,
                    sourceType: TyreWarrantyClaim::class,
                    sourceId: $lockedClaim->id,
                    actor: $actor,
                    remarks: "Warranty {$lockedClaim->claim_number} resolved as {$status}",
                );

                return $lockedClaim->fresh() ?? $lockedClaim;
            });
        });
    }

    /**
     * Permanently dispose / scrap / sell a non-installed tyre (§33).
     *
     * @param  array{
     *     disposal_date?: string|null,
     *     disposal_type: string,
     *     disposal_reason: string,
     *     disposal_recovery?: numeric-string|float|int|null,
     *     disposal_buyer_party_id?: string|null,
     *     condition?: string|null,
     *     remarks?: string|null,
     * }  $payload
     */
    public function dispose(
        User $actor,
        Company $company,
        ?Branch $branch,
        Tyre $tyre,
        array $payload,
        ?UploadedFile $supportingFile = null,
    ): Tyre {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_TYRE_MANAGE,
            'tyre_management',
            requireMutation: true,
        );

        $disposalType = TyreDisposalType::tryFrom((string) $payload['disposal_type']);
        if ($disposalType === null) {
            throw ValidationException::withMessages(['disposal_type' => 'Invalid disposal type.']);
        }

        $disposalDate = filled($payload['disposal_date'] ?? null)
            ? CarbonImmutable::parse((string) $payload['disposal_date'])->toDateString()
            : CompanyBusinessClock::today($company);
        $recovery = FleetDecimal::scale((string) ($payload['disposal_recovery'] ?? '0'), 2);
        if (bccomp($recovery, '0.00', 2) === -1) {
            throw ValidationException::withMessages(['disposal_recovery' => 'Disposal recovery cannot be negative.']);
        }

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $resolvedBranch, $tyre, $disposalType, $disposalDate, $recovery, $payload, $supportingFile): Tyre {
            return $this->auditedTransaction->run(function () use ($actor, $company, $resolvedBranch, $tyre, $disposalType, $disposalDate, $recovery, $payload, $supportingFile): Tyre {
                /** @var Tyre $locked */
                $locked = Tyre::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($tyre->id);

                if ($locked->status === TyreStatus::Installed) {
                    throw ValidationException::withMessages(['tyre_id' => 'Remove installed tyre from vehicle before disposal.']);
                }
                if ($locked->status->isTerminal()) {
                    throw ValidationException::withMessages(['tyre_id' => 'Tyre is already disposed/scrapped.']);
                }

                // Deduct from store SKU balance if leaving stock
                if ($locked->status === TyreStatus::InStock && $locked->spare_part_id !== null && $locked->store_id !== null) {
                    $store = FleetStore::query()->where('company_id', $company->id)->find($locked->store_id);
                    $part = SparePart::query()->where('company_id', $company->id)->find($locked->spare_part_id);
                    if ($store !== null && $part !== null) {
                        $this->stockLedger->postOutbound(
                            actor: $actor,
                            company: $company,
                            branch: $resolvedBranch,
                            store: $store,
                            part: $part,
                            transactionType: $disposalType === TyreDisposalType::Scrap ? StockTransactionType::Scrap : StockTransactionType::Disposal,
                            quantity: '1.000',
                            transactionDate: $disposalDate,
                            sourceType: Tyre::class,
                            sourceId: $locked->id,
                            sourceDocumentNumber: $locked->internal_number,
                            remarks: "Disposed tyre {$locked->serial_number}: {$payload['disposal_reason']}",
                            explicitUnitCost: FleetDecimal::scale((string) $locked->purchase_cost, 6),
                        );
                    }
                }

                $before = $locked->toArray();
                $terminalStatus = $disposalType === TyreDisposalType::Scrap
                    ? TyreStatus::Scrapped->value
                    : TyreStatus::Disposed->value;

                $locked->forceFill([
                    'status' => $terminalStatus,
                    'store_id' => null,
                    'disposed_at' => $disposalDate,
                    'disposal_type' => $disposalType->value,
                    'disposal_reason' => trim((string) $payload['disposal_reason']),
                    'disposal_recovery' => bcadd(FleetDecimal::scale((string) $locked->disposal_recovery, 2), $recovery, 2),
                    'disposal_buyer_party_id' => filled($payload['disposal_buyer_party_id'] ?? null) ? (string) $payload['disposal_buyer_party_id'] : null,
                    'current_condition' => filled($payload['condition'] ?? null) ? trim((string) $payload['condition']) : 'Disposed',
                    'disposal_notes' => filled($payload['remarks'] ?? null) ? trim((string) $payload['remarks']) : null,
                ])->save();

                if ($supportingFile !== null) {
                    $this->attachments->uploadAndAttach(
                        actor: $actor,
                        company: $company,
                        branch: $resolvedBranch,
                        parentType: DocumentParentTypes::TYRE_ASSET,
                        parentId: $locked->id,
                        upload: $supportingFile,
                        documentType: 'tyre_disposal',
                        label: "Tyre Disposal {$locked->internal_number}",
                        remark: trim((string) $payload['disposal_reason']),
                    );
                }

                $this->accounting->postAssetDisposalRecovery(
                    company: $company,
                    branch: $resolvedBranch,
                    actor: $actor,
                    sourceType: Tyre::class,
                    sourceId: $locked->id,
                    recoveryAmount: $recovery,
                    bankCashAccountId: null,
                    voucherDate: $disposalDate,
                    narration: "Tyre disposal {$locked->internal_number}",
                );

                $this->logEvent(
                    company: $company,
                    branch: $resolvedBranch,
                    tyre: $locked,
                    vehicle: null,
                    eventType: 'disposed',
                    eventDate: $disposalDate,
                    amount: $recovery,
                    vendorId: $locked->disposal_buyer_party_id,
                    sourceType: Tyre::class,
                    sourceId: $locked->id,
                    actor: $actor,
                    remarks: "{$disposalType->label()}: {$locked->disposal_reason} (Recovery {$recovery})",
                );

                $this->audit->write(
                    action: AuditAction::Updated,
                    subjectType: Tyre::class,
                    subjectId: $locked->id,
                    remark: "Disposed tyre {$locked->internal_number}: {$locked->disposal_reason}",
                    before: $before,
                    after: $locked->toArray(),
                );

                return $locked->fresh() ?? $locked;
            });
        });
    }

    /**
     * Authoritative lifecycle cost & km/cost-per-km analytics (§34).
     * Never divides by zero — returns null cost_per_km when total_km <= 0.
     *
     * @return array{
     *     total_km: numeric-string,
     *     active_stint_km: numeric-string,
     *     purchase_cost: numeric-string,
     *     retread_cost: numeric-string,
     *     repair_cost: numeric-string,
     *     disposal_recovery: numeric-string,
     *     total_lifecycle_cost: numeric-string,
     *     cost_per_km: numeric-string|null,
     *     age_days: int
     * }
     */
    public function lifecycleAnalytics(Tyre $tyre, ?string $today = null): array
    {
        $activeStintKm = '0.0';
        $active = $tyre->relationLoaded('activeFitment')
            ? $tyre->activeFitment
            : $tyre->activeFitment()->first();

        if ($active !== null && $tyre->current_vehicle_id !== null) {
            $vehicle = $tyre->relationLoaded('currentVehicle')
                ? $tyre->currentVehicle
                : Vehicle::query()->find($tyre->current_vehicle_id);

            if ($vehicle !== null) {
                $curOdo = $this->odometer->currentOdometer($vehicle);
                $instOdo = FleetDecimal::scale((string) $active->install_odometer_km, 1);
                if ($curOdo !== null && bccomp($curOdo, $instOdo, 1) === 1) {
                    $activeStintKm = bcsub($curOdo, $instOdo, 1);
                }
            }
        }

        $totalKm = bcadd(FleetDecimal::scale((string) $tyre->cumulative_km, 1), $activeStintKm, 1);
        $purchaseCost = FleetDecimal::scale((string) $tyre->purchase_cost, 2);
        $retreadCost = FleetDecimal::scale((string) $tyre->retread_cost_total, 2);
        $repairCost = FleetDecimal::scale((string) $tyre->repair_cost_total, 2);
        $recovery = FleetDecimal::scale((string) $tyre->disposal_recovery, 2);

        $grossCost = bcadd(bcadd($purchaseCost, $retreadCost, 2), $repairCost, 2);
        $netCost = bcsub($grossCost, $recovery, 2);

        $costPerKm = bccomp($totalKm, '0.0', 1) === 1
            ? FleetDecimal::round(bcdiv($netCost, $totalKm, 6), 2)
            : null;

        $refDate = $tyre->purchase_date ?? $tyre->manufacturing_date ?? ($tyre->created_at ?? CarbonImmutable::now());
        $endDate = $tyre->disposed_at ?? ($today !== null ? CarbonImmutable::parse($today) : CarbonImmutable::now());
        $ageDays = max(0, (int) $refDate->diffInDays($endDate));

        return [
            'total_km' => $totalKm,
            'active_stint_km' => $activeStintKm,
            'purchase_cost' => $purchaseCost,
            'retread_cost' => $retreadCost,
            'repair_cost' => $repairCost,
            'disposal_recovery' => $recovery,
            'total_lifecycle_cost' => $netCost,
            'cost_per_km' => $costPerKm,
            'age_days' => $ageDays,
        ];
    }

    /**
     * @param  numeric-string  $odoKm
     * @param  array{id: string|null, position_key: string, label: string, axle_sequence: int, side: string, ring: string}  $targetPosition
     * @return array{tyre: Tyre, target_pos: array{id: string|null, position_key: string, label: string, axle_sequence: int, side: string, ring: string}, from_pos_key: string}
     */
    private function closeFitmentForRotation(
        TyreFitment $fitment,
        string $odoKm,
        string $rotDate,
        array $targetPosition,
        User $actor,
        ?string $remarks,
    ): array {
        /** @var Tyre $tyre */
        $tyre = Tyre::query()->where('company_id', $fitment->company_id)->lockForUpdate()->findOrFail($fitment->tyre_id);
        $installOdo = FleetDecimal::scale((string) $fitment->install_odometer_km, 1);

        if (bccomp($odoKm, $installOdo, 1) === -1) {
            throw ValidationException::withMessages([
                'odometer_km' => "Rotation odometer ({$odoKm} km) cannot be below fitment odometer ({$installOdo} km) on [{$tyre->internal_number}].",
            ]);
        }

        $stintKm = bcsub($odoKm, $installOdo, 1);
        $fromPosKey = $fitment->position_key;

        $fitment->forceFill([
            'removed_at' => $rotDate,
            'removal_odometer_km' => $odoKm,
            'removal_reason' => "Rotated to {$targetPosition['position_key']}",
            'removal_condition' => $tyre->current_condition,
            'next_destination' => 'rotation',
            'distance_run_km' => $stintKm,
            'removal_remarks' => $remarks,
            'removed_by_user_id' => (int) $actor->id,
        ])->save();

        $tyre->forceFill([
            'cumulative_km' => bcadd(FleetDecimal::scale((string) $tyre->cumulative_km, 1), $stintKm, 1),
        ])->save();

        return [
            'tyre' => $tyre,
            'target_pos' => $targetPosition,
            'from_pos_key' => $fromPosKey,
        ];
    }

    /**
     * @return array{id: string|null, position_key: string, label: string, axle_sequence: int, side: string, ring: string}
     */
    private function resolveAndValidatePosition(Vehicle $vehicle, string $rawKey): array
    {
        $needle = strtoupper(trim($rawKey));
        foreach ($this->positionsForVehicle($vehicle) as $pos) {
            if (strtoupper($pos['position_key']) === $needle) {
                return $pos;
            }
        }

        throw ValidationException::withMessages([
            'position_key' => "Position [{$rawKey}] is not a valid wheel position for [{$vehicle->registration_number}].",
        ]);
    }

    private function assertOwnActiveVehicle(Company $company, Vehicle $vehicle): void
    {
        if ($vehicle->company_id !== $company->id || $vehicle->deleted_at !== null) {
            throw ValidationException::withMessages(['vehicle_id' => 'Vehicle does not belong to active company.']);
        }
        if ($vehicle->ownership !== VehicleOwnership::Own) {
            throw ValidationException::withMessages(['vehicle_id' => 'Company-owned tyres can only be assigned to Own vehicles (Market vehicles rejected).']);
        }
        if (! $vehicle->is_active) {
            throw ValidationException::withMessages(['vehicle_id' => 'Inactive vehicles cannot receive new tyre fitments.']);
        }
    }

    private function assertPositionVacant(Company $company, Vehicle $vehicle, string $positionKey): void
    {
        $occupied = TyreFitment::query()
            ->where('company_id', $company->id)
            ->where('vehicle_id', $vehicle->id)
            ->where('position_key', $positionKey)
            ->whereNull('removed_at')
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->exists();

        if ($occupied) {
            throw ValidationException::withMessages([
                'position_key' => "Position [{$positionKey}] on [{$vehicle->registration_number}] already holds an active tyre.",
            ]);
        }
    }

    private function statusForDestination(string $destination): TyreStatus
    {
        return match ($destination) {
            'in_stock', 'store' => TyreStatus::InStock,
            'repair', 'under_repair' => TyreStatus::UnderRepair,
            'retread', 'retreading' => TyreStatus::Retreading,
            'warranty', 'warranty_claim' => TyreStatus::WarrantyClaim,
            'scrap', 'scrapped' => TyreStatus::Scrapped,
            'disposal', 'disposed' => TyreStatus::Disposed,
            default => throw ValidationException::withMessages(['next_destination' => "Unsupported destination [{$destination}]."]),
        };
    }

    private function assertValidVendor(Company $company, string $partyId): Party
    {
        /** @var Party|null $party */
        $party = Party::query()->where('company_id', $company->id)->whereNull('deleted_at')->find($partyId);
        $hasRole = $party !== null && PartyRole::query()
            ->where('party_id', $party->id)
            ->whereIn('role', [PartyRoleType::GeneralVendor->value, PartyRoleType::Transporter->value])
            ->exists();

        if (! $hasRole) {
            throw ValidationException::withMessages(['vendor_party_id' => 'Selected vendor must be an active vendor party.']);
        }

        return $party;
    }

    private function logEvent(
        Company $company,
        ?Branch $branch,
        Tyre $tyre,
        ?Vehicle $vehicle,
        string $eventType,
        string $eventDate,
        ?string $odometerKm = null,
        ?string $fromPos = null,
        ?string $toPos = null,
        ?string $amount = null,
        ?string $vendorId = null,
        ?string $sourceType = null,
        ?string $sourceId = null,
        ?User $actor = null,
        ?string $remarks = null,
    ): void {
        TyreLifecycleEvent::query()->create([
            'id' => (string) Str::uuid(),
            'company_id' => $company->id,
            'branch_id' => $branch !== null ? $branch->id : ($vehicle !== null ? $vehicle->branch_id : $tyre->branch_id),
            'tyre_id' => $tyre->id,
            'vehicle_id' => $vehicle?->id,
            'event_type' => $eventType,
            'event_date' => $eventDate,
            'odometer_km' => $odometerKm,
            'from_position_key' => $fromPos,
            'to_position_key' => $toPos,
            'amount' => $amount,
            'vendor_party_id' => $vendorId,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'remarks' => $remarks,
            'created_by_user_id' => $actor !== null ? (int) $actor->id : null,
        ]);
    }

    private function isUniqueConstraint(QueryException $e): bool
    {
        $sqlState = $e->errorInfo[0] ?? null;
        $driverCode = $e->errorInfo[1] ?? null;

        return $sqlState === '23505' || $sqlState === '23000' || $driverCode === 1062;
    }
}
