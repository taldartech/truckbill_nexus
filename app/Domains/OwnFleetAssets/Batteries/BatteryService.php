<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Batteries;

use App\Domains\Document\DocumentAttachmentService;
use App\Domains\Document\DocumentParentTypes;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Support\MasterAccess;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Numbering\Enums\DocumentNumberType;
use App\Domains\OwnFleetAssets\Accounting\FleetAssetAccountingPoster;
use App\Domains\OwnFleetAssets\Enums\BatteryDisposalType;
use App\Domains\OwnFleetAssets\Enums\BatteryStatus;
use App\Domains\OwnFleetAssets\Enums\StockTransactionType;
use App\Domains\OwnFleetAssets\Inventory\StockLedgerService;
use App\Domains\OwnFleetAssets\Odometer\VehicleOdometerService;
use App\Domains\OwnFleetAssets\Support\FleetAssetAccess;
use App\Domains\OwnFleetAssets\Support\FleetDecimal;
use App\Domains\OwnFleetAssets\Support\FleetDocumentNumberGenerator;
use App\Domains\Rbac\PermissionCodes;
use App\Models\Battery;
use App\Models\BatteryFitment;
use App\Models\BatteryInspection;
use App\Models\BatteryLifecycleEvent;
use App\Models\BatteryRepair;
use App\Models\BatteryWarrantyClaim;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FleetStore;
use App\Models\Party;
use App\Models\PartyRole;
use App\Models\SparePart;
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
 * Complete individual Battery lifecycle service (§35–§43, §71, §95, §123, §126).
 */
final class BatteryService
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
     * @return LengthAwarePaginator<int, Battery>
     */
    public function paginate(User $actor, Company $company, ?Branch $branch, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_BATTERY_VIEW,
            'battery_management',
            requireMutation: false,
        );

        $query = Battery::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->with(['store', 'currentVehicle', 'supplier', 'activeFitment', 'inspections', 'repairs', 'warrantyClaims'])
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

        if (filled($filters['search'] ?? null)) {
            $pattern = CaseInsensitiveLike::containsPattern(trim((string) $filters['search']));
            $query->where(function ($q) use ($pattern): void {
                $q->whereRaw('LOWER(internal_number) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(serial_number) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(brand) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(capacity_ah) LIKE ?', [$pattern]);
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
     * Valid battery slots for an Own vehicle based on configured `battery_slot_count` (§38).
     *
     * @return list<array{position_key: string, label: string}>
     */
    public function positionsForVehicle(Vehicle $vehicle): array
    {
        $count = max(1, min(6, (int) ($vehicle->battery_slot_count ?: 1)));
        $positions = [];
        for ($i = 1; $i <= $count; $i++) {
            $positions[] = [
                'position_key' => "BAT-{$i}",
                'label' => $count === 1 ? 'Primary Battery' : "Battery Bank Slot {$i}",
            ];
        }

        return $positions;
    }

    /**
     * Configure multi-battery bank count on an Own vehicle (§38).
     */
    public function updateVehicleSlotCount(
        User $actor,
        Company $company,
        ?Branch $branch,
        Vehicle $vehicle,
        int $slotCount,
    ): Vehicle {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_BATTERY_MANAGE,
            'battery_management',
            requireMutation: true,
        );
        $this->assertOwnActiveVehicle($company, $vehicle);

        if ($slotCount < 1 || $slotCount > 6) {
            throw ValidationException::withMessages(['battery_slot_count' => 'Battery slot count must be between 1 and 6.']);
        }

        $activeFitments = BatteryFitment::query()
            ->where('company_id', $company->id)
            ->where('vehicle_id', $vehicle->id)
            ->whereNull('removed_at')
            ->whereNull('deleted_at')
            ->pluck('position_key')
            ->all();

        foreach ($activeFitments as $posKey) {
            $slotNum = (int) str_replace('BAT-', '', (string) $posKey);
            if ($slotNum > $slotCount) {
                throw ValidationException::withMessages([
                    'battery_slot_count' => "Remove installed battery at [{$posKey}] before reducing vehicle slot count to {$slotCount}.",
                ]);
            }
        }

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($vehicle, $slotCount): Vehicle {
            return $this->auditedTransaction->run(function () use ($vehicle, $slotCount): Vehicle {
                $before = ['battery_slot_count' => $vehicle->battery_slot_count];
                $vehicle->forceFill(['battery_slot_count' => $slotCount])->save();
                $fresh = $vehicle->fresh() ?? $vehicle;

                $this->audit->write(
                    action: AuditAction::Updated,
                    subjectType: Vehicle::class,
                    subjectId: $vehicle->id,
                    remark: "Configured battery bank slots to {$slotCount}",
                    before: $before,
                    after: ['battery_slot_count' => $fresh->battery_slot_count],
                );

                return $fresh;
            });
        });
    }

    /**
     * Register an individual physical battery (§36, §37).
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
     *     battery_type?: string|null,
     *     voltage?: string|null,
     *     capacity_ah?: string|null,
     *     manufacturing_date?: string|null,
     *     purchase_date?: string|null,
     *     supplier_party_id?: string|null,
     *     inventory_purchase_id?: string|null,
     *     purchase_cost?: numeric-string|float|int|null,
     *     warranty_start_date?: string|null,
     *     warranty_expiry_date?: string|null,
     *     expected_life_months?: int|null,
     *     expected_life_km?: numeric-string|float|int|null,
     *     initial_condition?: string|null,
     *     replaced_from_battery_id?: string|null,
     *     remarks?: string|null,
     * }  $payload
     */
    public function registerBattery(User $actor, Company $company, ?Branch $branch, array $payload): Battery
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_BATTERY_MANAGE,
            'battery_management',
            requireMutation: true,
        );

        $serial = strtoupper(trim((string) $payload['serial_number']));
        if ($serial === '') {
            throw ValidationException::withMessages(['serial_number' => 'Manufacturer serial number is required.']);
        }

        if (Battery::query()->where('company_id', $company->id)->where('serial_normalized', $serial)->whereNull('deleted_at')->exists()) {
            throw ValidationException::withMessages(['serial_number' => "Battery serial [{$serial}] already exists for this company."]);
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
                throw ValidationException::withMessages(['spare_part_id' => 'Selected battery SKU not found.']);
            }
        }

        $purchaseDate = filled($payload['purchase_date'] ?? null)
            ? CarbonImmutable::parse((string) $payload['purchase_date'])->toDateString()
            : CompanyBusinessClock::today($company);
        $purchaseCost = FleetDecimal::scale((string) ($payload['purchase_cost'] ?? '0'), 2);
        if (bccomp($purchaseCost, '0.00', 2) === -1) {
            throw ValidationException::withMessages(['purchase_cost' => 'Purchase cost cannot be negative.']);
        }

        $warrantyStart = filled($payload['warranty_start_date'] ?? null)
            ? CarbonImmutable::parse((string) $payload['warranty_start_date'])->toDateString()
            : $purchaseDate;

        $initialCondition = filled($payload['initial_condition'] ?? null) ? trim((string) $payload['initial_condition']) : 'New';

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
            $warrantyStart,
            $initialCondition,
        ): Battery {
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
                $warrantyStart,
                $initialCondition,
            ): Battery {
                $internalNumber = filled($payload['internal_number'] ?? null)
                    ? strtoupper(trim((string) $payload['internal_number']))
                    : $this->numbers->next(
                        $company->id,
                        DocumentNumberType::BatteryAsset,
                        documentDate: $purchaseDate,
                    );

                if (Battery::query()->where('company_id', $company->id)->where('internal_number', $internalNumber)->whereNull('deleted_at')->exists()) {
                    throw ValidationException::withMessages(['internal_number' => "Internal battery number [{$internalNumber}] already exists."]);
                }

                $batId = (string) Str::uuid();
                try {
                    /** @var Battery $battery */
                    $battery = DB::transaction(function () use (
                        $batId,
                        $company,
                        $store,
                        $part,
                        $internalNumber,
                        $serial,
                        $payload,
                        $purchaseDate,
                        $purchaseCost,
                        $warrantyStart,
                        $initialCondition,
                        $actor,
                    ): Battery {
                        return Battery::query()->create([
                            'id' => $batId,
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
                            'battery_type' => filled($payload['battery_type'] ?? null) ? trim((string) $payload['battery_type']) : 'Lead-Acid Flooded',
                            'voltage' => filled($payload['voltage'] ?? null) ? trim((string) $payload['voltage']) : '12V',
                            'capacity_ah' => filled($payload['capacity_ah'] ?? null) ? trim((string) $payload['capacity_ah']) : '150Ah',
                            'manufacturing_date' => filled($payload['manufacturing_date'] ?? null)
                                ? CarbonImmutable::parse((string) $payload['manufacturing_date'])->toDateString()
                                : null,
                            'purchase_date' => $purchaseDate,
                            'supplier_party_id' => filled($payload['supplier_party_id'] ?? null) ? (string) $payload['supplier_party_id'] : null,
                            'inventory_purchase_id' => filled($payload['inventory_purchase_id'] ?? null) ? (string) $payload['inventory_purchase_id'] : null,
                            'purchase_cost' => $purchaseCost,
                            'warranty_start_date' => $warrantyStart,
                            'warranty_expiry_date' => filled($payload['warranty_expiry_date'] ?? null)
                                ? CarbonImmutable::parse((string) $payload['warranty_expiry_date'])->toDateString()
                                : null,
                            'expected_life_months' => isset($payload['expected_life_months']) ? max(1, (int) $payload['expected_life_months']) : null,
                            'expected_life_km' => filled($payload['expected_life_km'] ?? null) ? FleetDecimal::scale((string) $payload['expected_life_km'], 1) : null,
                            'initial_condition' => $initialCondition,
                            'current_condition' => $initialCondition,
                            'status' => BatteryStatus::InStock->value,
                            'replaced_from_battery_id' => $payload['replaced_from_battery_id'] ?? null,
                            'remarks' => filled($payload['remarks'] ?? null) ? trim((string) $payload['remarks']) : null,
                            'created_by_user_id' => (int) $actor->id,
                        ]);
                    });
                } catch (QueryException $e) {
                    if ($this->isUniqueConstraint($e)) {
                        throw ValidationException::withMessages(['serial_number' => 'Duplicate battery serial or internal number detected.']);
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
                        sourceType: Battery::class,
                        sourceId: $battery->id,
                        sourceDocumentNumber: $battery->internal_number,
                        remarks: "Serialized battery received: {$battery->serial_number}",
                    );
                }

                $this->logEvent(
                    company: $company,
                    branch: $resolvedBranch,
                    battery: $battery,
                    vehicle: null,
                    eventType: 'purchased',
                    eventDate: $purchaseDate,
                    amount: $purchaseCost,
                    vendorId: $battery->supplier_party_id,
                    sourceType: Battery::class,
                    sourceId: $battery->id,
                    actor: $actor,
                    remarks: "Registered {$battery->brand} {$battery->voltage} {$battery->capacity_ah} ({$battery->serial_number})",
                );

                $this->audit->write(
                    action: AuditAction::Created,
                    subjectType: Battery::class,
                    subjectId: $battery->id,
                    remark: "Registered battery {$battery->internal_number} ({$battery->serial_number})",
                    before: null,
                    after: $battery->toArray(),
                );

                return $battery->fresh(['store']) ?? $battery;
            });
        });
    }

    /**
     * Install an available battery into an Own vehicle slot atomically (§39).
     *
     * @param  array{
     *     installed_at?: string|null,
     *     odometer_km: numeric-string|float|int,
     *     condition?: string|null,
     *     job_card_id?: string|null,
     *     remarks?: string|null,
     * }  $payload
     */
    public function install(
        User $actor,
        Company $company,
        ?Branch $branch,
        Battery $battery,
        Vehicle $vehicle,
        string $positionKey,
        array $payload,
    ): BatteryFitment {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_BATTERY_MANAGE,
            'battery_management',
            requireMutation: true,
        );

        $this->assertOwnActiveVehicle($company, $vehicle);
        $this->fleetAccess->assertVehicleAccessible($actor, $company, $resolvedBranch, $vehicle);
        $this->fleetAccess->assertBatteryAccessible($actor, $company, $resolvedBranch, $battery);
        $position = $this->resolveAndValidatePosition($vehicle, $positionKey);

        $installDate = filled($payload['installed_at'] ?? null)
            ? CarbonImmutable::parse((string) $payload['installed_at'])->toDateString()
            : CompanyBusinessClock::today($company);
        $odoKm = FleetDecimal::scale((string) $payload['odometer_km'], 1);

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $resolvedBranch, $battery, $vehicle, $position, $installDate, $odoKm, $payload): BatteryFitment {
            return $this->auditedTransaction->run(function () use ($actor, $company, $resolvedBranch, $battery, $vehicle, $position, $installDate, $odoKm, $payload): BatteryFitment {
                /** @var Battery $lockedBat */
                $lockedBat = Battery::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($battery->id);

                if ($lockedBat->status->isTerminal()) {
                    throw ValidationException::withMessages(['battery_id' => "Disposed battery [{$lockedBat->internal_number}] cannot be installed."]);
                }
                if ($lockedBat->status !== BatteryStatus::InStock) {
                    throw ValidationException::withMessages(['battery_id' => "Battery [{$lockedBat->internal_number}] is currently [{$lockedBat->status->label()}] and not in stock."]);
                }

                $this->assertPositionVacant($company, $vehicle, $position['position_key']);

                $this->odometer->recordReading(
                    company: $company,
                    branch: $resolvedBranch,
                    vehicle: $vehicle,
                    actor: $actor,
                    odometerKm: $odoKm,
                    eventType: 'battery_install',
                    sourceType: Battery::class,
                    sourceId: $lockedBat->id,
                    remark: "Install battery {$lockedBat->internal_number} at {$position['position_key']}",
                );

                if ($lockedBat->spare_part_id !== null && $lockedBat->store_id !== null) {
                    $store = FleetStore::query()->where('company_id', $company->id)->find($lockedBat->store_id);
                    $part = SparePart::query()->where('company_id', $company->id)->find($lockedBat->spare_part_id);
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
                            sourceType: Battery::class,
                            sourceId: $lockedBat->id,
                            sourceDocumentNumber: $lockedBat->internal_number,
                            remarks: "Issued battery {$lockedBat->serial_number} to {$vehicle->registration_number} ({$position['position_key']})",
                            explicitUnitCost: FleetDecimal::scale((string) $lockedBat->purchase_cost, 6),
                        );
                        $this->accounting->recognizeSerializedAssetInstall(
                            movement: $movement,
                            actor: $actor,
                            asset: $lockedBat,
                            vehicleId: $vehicle->id,
                        );
                    }
                }

                $condition = filled($payload['condition'] ?? null) ? trim((string) $payload['condition']) : $lockedBat->current_condition;

                try {
                    /** @var BatteryFitment $fitment */
                    $fitment = DB::transaction(function () use ($company, $vehicle, $lockedBat, $position, $installDate, $odoKm, $condition, $payload, $actor): BatteryFitment {
                        return BatteryFitment::query()->create([
                            'id' => (string) Str::uuid(),
                            'company_id' => $company->id,
                            'branch_id' => $vehicle->branch_id,
                            'battery_id' => $lockedBat->id,
                            'vehicle_id' => $vehicle->id,
                            'position_key' => $position['position_key'],
                            'position_label' => $position['label'],
                            'installed_at' => $installDate,
                            'install_odometer_km' => $odoKm,
                            'install_condition' => $condition,
                            'install_job_card_id' => $payload['job_card_id'] ?? null,
                            'install_remarks' => filled($payload['remarks'] ?? null) ? trim((string) $payload['remarks']) : null,
                            'distance_run_km' => '0.0',
                            'installed_days' => 0,
                            'installed_by_user_id' => (int) $actor->id,
                        ]);
                    });
                } catch (QueryException $e) {
                    if ($this->isUniqueConstraint($e)) {
                        throw ValidationException::withMessages(['position_key' => 'Battery or vehicle slot already occupied by a concurrent operation.']);
                    }
                    throw $e;
                }

                $lockedBat->forceFill([
                    'status' => BatteryStatus::Installed->value,
                    'store_id' => null,
                    'current_vehicle_id' => $vehicle->id,
                    'current_position_key' => $position['position_key'],
                    'current_condition' => $condition,
                ])->save();

                $this->logEvent(
                    company: $company,
                    branch: $resolvedBranch,
                    battery: $lockedBat,
                    vehicle: $vehicle,
                    eventType: 'installed',
                    eventDate: $installDate,
                    odometerKm: $odoKm,
                    toPos: $position['position_key'],
                    sourceType: BatteryFitment::class,
                    sourceId: $fitment->id,
                    actor: $actor,
                    remarks: $payload['remarks'] ?? "Installed at {$position['position_key']}",
                );

                return $fitment;
            });
        });
    }

    /**
     * Record periodic battery inspection without inventing arbitrary fault diagnoses (§40).
     *
     * @param  array{
     *     inspection_date?: string|null,
     *     odometer_km?: numeric-string|float|int|null,
     *     voltage_reading?: numeric-string|float|int|null,
     *     battery_condition?: string|null,
     *     condition?: string|null,
     *     charging_condition?: string|null,
     *     observed_issues?: string|null,
     *     recommended_action?: string|null,
     *     next_inspection_date?: string|null,
     * }  $payload
     */
    public function recordInspection(User $actor, Company $company, ?Branch $branch, Battery $battery, array $payload): BatteryInspection
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_BATTERY_MANAGE,
            'battery_management',
            requireMutation: true,
        );

        $inspDate = filled($payload['inspection_date'] ?? null)
            ? CarbonImmutable::parse((string) $payload['inspection_date'])->toDateString()
            : CompanyBusinessClock::today($company);
        $voltage = filled($payload['voltage_reading'] ?? null)
            ? FleetDecimal::scale((string) $payload['voltage_reading'], 2)
            : null;
        $nextDate = filled($payload['next_inspection_date'] ?? null)
            ? CarbonImmutable::parse((string) $payload['next_inspection_date'])->toDateString()
            : null;

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $resolvedBranch, $battery, $inspDate, $voltage, $nextDate, $payload): BatteryInspection {
            return $this->auditedTransaction->run(function () use ($actor, $company, $resolvedBranch, $battery, $inspDate, $voltage, $nextDate, $payload): BatteryInspection {
                /** @var Battery $locked */
                $locked = Battery::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($battery->id);
                if ($locked->status->isTerminal()) {
                    throw ValidationException::withMessages(['battery_id' => 'Disposed batteries cannot be inspected.']);
                }

                $vehicle = $locked->current_vehicle_id !== null ? Vehicle::query()->find($locked->current_vehicle_id) : null;
                $odoKm = null;
                if (filled($payload['odometer_km'] ?? null)) {
                    $odoKm = FleetDecimal::scale((string) $payload['odometer_km'], 1);
                    if ($vehicle !== null) {
                        $this->odometer->recordReading(
                            company: $company,
                            branch: $resolvedBranch,
                            vehicle: $vehicle,
                            actor: $actor,
                            odometerKm: $odoKm,
                            eventType: 'battery_inspection',
                            sourceType: Battery::class,
                            sourceId: $locked->id,
                            remark: "Battery {$locked->internal_number} inspection",
                        );
                    }
                }

                $cond = trim((string) ($payload['battery_condition'] ?? $payload['condition'] ?? $locked->current_condition));

                $inspection = BatteryInspection::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'branch_id' => $resolvedBranch->id,
                    'battery_id' => $locked->id,
                    'vehicle_id' => $vehicle?->id,
                    'inspection_date' => $inspDate,
                    'odometer_km' => $odoKm,
                    'voltage_reading' => $voltage,
                    'battery_condition' => $cond,
                    'charging_condition' => filled($payload['charging_condition'] ?? null) ? trim((string) $payload['charging_condition']) : null,
                    'observed_issues' => filled($payload['observed_issues'] ?? null) ? trim((string) $payload['observed_issues']) : null,
                    'recommended_action' => filled($payload['recommended_action'] ?? null) ? trim((string) $payload['recommended_action']) : null,
                    'next_inspection_date' => $nextDate,
                    'inspected_by_user_id' => (int) $actor->id,
                ]);

                $locked->forceFill([
                    'current_condition' => $cond,
                    'last_inspection_date' => CarbonImmutable::parse($inspDate),
                    'next_inspection_date' => $nextDate !== null ? CarbonImmutable::parse($nextDate) : null,
                ])->save();

                $this->logEvent(
                    company: $company,
                    branch: $resolvedBranch,
                    battery: $locked,
                    vehicle: $vehicle,
                    eventType: 'inspected',
                    eventDate: $inspDate,
                    odometerKm: $odoKm,
                    sourceType: BatteryInspection::class,
                    sourceId: $inspection->id,
                    actor: $actor,
                    remarks: "Condition: {$cond}".($voltage !== null ? " · {$voltage}V" : '').($inspection->recommended_action ? " · {$inspection->recommended_action}" : ''),
                );

                return $inspection;
            });
        });
    }

    /**
     * Remove an active battery from a vehicle slot (§41, §42).
     *
     * @param  array{
     *     removed_at?: string|null,
     *     odometer_km: numeric-string|float|int,
     *     removal_reason: string,
     *     condition?: string|null,
     *     next_destination: string,
     *     return_store_id?: string|null,
     *     job_card_id?: string|null,
     *     replaced_by_battery_id?: string|null,
     *     exchange_recovery?: numeric-string|float|int|null,
     *     remarks?: string|null,
     * }  $payload
     */
    public function remove(User $actor, Company $company, ?Branch $branch, Battery $battery, array $payload): BatteryFitment
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_BATTERY_MANAGE,
            'battery_management',
            requireMutation: true,
        );

        $removalDate = filled($payload['removed_at'] ?? null)
            ? CarbonImmutable::parse((string) $payload['removed_at'])->toDateString()
            : CompanyBusinessClock::today($company);
        $odoKm = FleetDecimal::scale((string) $payload['odometer_km'], 1);
        $destination = (string) $payload['next_destination'];
        $targetStatus = $this->statusForDestination($destination);

        $returnStore = null;
        if ($targetStatus === BatteryStatus::InStock) {
            /** @var FleetStore|null $returnStore */
            $returnStore = FleetStore::query()->where('company_id', $company->id)->whereNull('deleted_at')->find((string) ($payload['return_store_id'] ?? ''));
            if ($returnStore === null || ! $returnStore->is_active) {
                throw ValidationException::withMessages(['return_store_id' => 'Select a destination store when returning battery to stock.']);
            }
            $this->fleetAccess->assertStoreAccessible($actor, $company, $resolvedBranch, $returnStore);
        }

        $recovery = FleetDecimal::scale((string) ($payload['exchange_recovery'] ?? '0'), 2);
        if (bccomp($recovery, '0.00', 2) === -1) {
            throw ValidationException::withMessages(['exchange_recovery' => 'Exchange recovery cannot be negative.']);
        }

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $resolvedBranch, $battery, $removalDate, $odoKm, $destination, $targetStatus, $returnStore, $recovery, $payload): BatteryFitment {
            return $this->auditedTransaction->run(function () use ($actor, $company, $resolvedBranch, $battery, $removalDate, $odoKm, $destination, $targetStatus, $returnStore, $recovery, $payload): BatteryFitment {
                /** @var Battery $lockedBat */
                $lockedBat = Battery::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($battery->id);

                /** @var BatteryFitment|null $activeFitment */
                $activeFitment = BatteryFitment::query()
                    ->where('company_id', $company->id)
                    ->where('battery_id', $lockedBat->id)
                    ->whereNull('removed_at')
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->first();

                if ($activeFitment === null) {
                    throw ValidationException::withMessages(['battery_id' => "Battery [{$lockedBat->internal_number}] does not have an active vehicle fitment."]);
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
                    eventType: 'battery_remove',
                    sourceType: BatteryFitment::class,
                    sourceId: $activeFitment->id,
                    remark: "Remove battery {$lockedBat->internal_number} from {$activeFitment->position_key}",
                );

                $stintKm = bcsub($odoKm, $installOdo, 1);
                $stintDays = max(0, (int) $activeFitment->installed_at->diffInDays(CarbonImmutable::parse($removalDate)));
                $condition = filled($payload['condition'] ?? null) ? trim((string) $payload['condition']) : $lockedBat->current_condition;

                $activeFitment->forceFill([
                    'removed_at' => $removalDate,
                    'removal_odometer_km' => $odoKm,
                    'removal_reason' => trim((string) $payload['removal_reason']),
                    'removal_condition' => $condition,
                    'next_destination' => $destination,
                    'removal_job_card_id' => $payload['job_card_id'] ?? null,
                    'replaced_by_battery_id' => $payload['replaced_by_battery_id'] ?? null,
                    'distance_run_km' => $stintKm,
                    'installed_days' => $stintDays,
                    'removal_remarks' => filled($payload['remarks'] ?? null) ? trim((string) $payload['remarks']) : null,
                    'removed_by_user_id' => (int) $actor->id,
                ])->save();

                if ($targetStatus === BatteryStatus::InStock && $lockedBat->spare_part_id !== null) {
                    $part = SparePart::query()->where('company_id', $company->id)->find($lockedBat->spare_part_id);
                    if ($part !== null) {
                        $this->stockLedger->postInbound(
                            actor: $actor,
                            company: $company,
                            branch: $resolvedBranch,
                            store: $returnStore,
                            part: $part,
                            transactionType: StockTransactionType::AssetRemoval,
                            quantity: '1.000',
                            unitCost: FleetDecimal::scale((string) $lockedBat->purchase_cost, 6),
                            transactionDate: $removalDate,
                            sourceType: Battery::class,
                            sourceId: $lockedBat->id,
                            sourceDocumentNumber: $lockedBat->internal_number,
                            remarks: "Returned battery {$lockedBat->serial_number} from {$vehicle->registration_number}",
                        );
                    }
                }

                $lockedBat->forceFill([
                    'status' => $targetStatus->value,
                    'store_id' => $returnStore?->id,
                    'current_vehicle_id' => null,
                    'current_position_key' => null,
                    'current_condition' => $condition,
                    'cumulative_km' => bcadd(FleetDecimal::scale((string) $lockedBat->cumulative_km, 1), $stintKm, 1),
                    'cumulative_installed_days' => $lockedBat->cumulative_installed_days + $stintDays,
                    'disposed_at' => $targetStatus->isTerminal() ? CarbonImmutable::parse($removalDate) : $lockedBat->disposed_at,
                    'disposal_type' => $destination === 'exchange' ? BatteryDisposalType::Exchange->value : ($targetStatus === BatteryStatus::Scrapped ? BatteryDisposalType::Scrap->value : ($targetStatus === BatteryStatus::Disposed ? BatteryDisposalType::Disposal->value : $lockedBat->disposal_type)),
                    'disposal_reason' => $targetStatus->isTerminal() ? trim((string) $payload['removal_reason']) : $lockedBat->disposal_reason,
                    'disposal_recovery' => bccomp($recovery, '0.00', 2) === 1
                        ? bcadd(FleetDecimal::scale((string) $lockedBat->disposal_recovery, 2), $recovery, 2)
                        : $lockedBat->disposal_recovery,
                ])->save();

                $this->logEvent(
                    company: $company,
                    branch: $resolvedBranch,
                    battery: $lockedBat,
                    vehicle: $vehicle,
                    eventType: 'removed',
                    eventDate: $removalDate,
                    odometerKm: $odoKm,
                    fromPos: $activeFitment->position_key,
                    amount: bccomp($recovery, '0.00', 2) === 1 ? $recovery : null,
                    sourceType: BatteryFitment::class,
                    sourceId: $activeFitment->id,
                    actor: $actor,
                    remarks: "Removed ({$payload['removal_reason']}) -> {$targetStatus->label()}; run {$stintKm} km",
                );

                return $activeFitment->fresh() ?? $activeFitment;
            });
        });
    }

    /**
     * Atomic Replace Battery operation (supports old-battery exchange or warranty replacement §41).
     *
     * @param  array{
     *     removed_at?: string|null,
     *     odometer_km: numeric-string|float|int,
     *     removal_reason: string,
     *     condition?: string|null,
     *     next_destination: string,
     *     return_store_id?: string|null,
     *     job_card_id?: string|null,
     *     exchange_recovery?: numeric-string|float|int|null,
     *     remarks?: string|null,
     * }  $removePayload
     * @param  array{
     *     installed_at?: string|null,
     *     odometer_km: numeric-string|float|int,
     *     condition?: string|null,
     *     job_card_id?: string|null,
     *     remarks?: string|null,
     * }  $installPayload
     * @return array{removed_fitment: BatteryFitment, installed_fitment: BatteryFitment}
     */
    public function replace(
        User $actor,
        Company $company,
        ?Branch $branch,
        Vehicle $vehicle,
        Battery $oldBattery,
        Battery $newBattery,
        array $removePayload,
        array $installPayload,
    ): array {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_BATTERY_MANAGE,
            'battery_management',
            requireMutation: true,
        );

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $resolvedBranch, $vehicle, $oldBattery, $newBattery, $removePayload, $installPayload): array {
            return $this->auditedTransaction->run(function () use ($actor, $company, $resolvedBranch, $vehicle, $oldBattery, $newBattery, $removePayload, $installPayload): array {
                $oldFitment = BatteryFitment::query()
                    ->where('company_id', $company->id)
                    ->where('vehicle_id', $vehicle->id)
                    ->where('battery_id', $oldBattery->id)
                    ->whereNull('removed_at')
                    ->whereNull('deleted_at')
                    ->firstOrFail();

                $posKey = $oldFitment->position_key;
                $removePayload['replaced_by_battery_id'] = $newBattery->id;
                $removed = $this->remove($actor, $company, $resolvedBranch, $oldBattery, $removePayload);
                $installed = $this->install($actor, $company, $resolvedBranch, $newBattery, $vehicle, $posKey, $installPayload);

                Battery::query()->whereKey($newBattery->id)->update(['replaced_from_battery_id' => $oldBattery->id]);

                return [
                    'removed_fitment' => $removed,
                    'installed_fitment' => $installed,
                ];
            });
        });
    }

    /**
     * Inter-vehicle transfer preserving cumulative lifecycle history (§42).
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
        Battery $battery,
        Vehicle $targetVehicle,
        array $payload,
    ): BatteryFitment {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_BATTERY_MANAGE,
            'battery_management',
            requireMutation: true,
        );

        $this->assertOwnActiveVehicle($company, $targetVehicle);
        $targetPos = $this->resolveAndValidatePosition($targetVehicle, (string) $payload['target_position_key']);
        $transferDate = filled($payload['transfer_date'] ?? null)
            ? CarbonImmutable::parse((string) $payload['transfer_date'])->toDateString()
            : CompanyBusinessClock::today($company);
        $sourceOdo = FleetDecimal::scale((string) $payload['source_odometer_km'], 1);
        $targetOdo = FleetDecimal::scale((string) $payload['target_odometer_km'], 1);

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $resolvedBranch, $battery, $targetVehicle, $targetPos, $transferDate, $sourceOdo, $targetOdo, $payload): BatteryFitment {
            return $this->auditedTransaction->run(function () use ($actor, $company, $resolvedBranch, $battery, $targetVehicle, $targetPos, $transferDate, $sourceOdo, $targetOdo, $payload): BatteryFitment {
                /** @var Battery $lockedBat */
                $lockedBat = Battery::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($battery->id);

                /** @var BatteryFitment|null $activeFitment */
                $activeFitment = BatteryFitment::query()
                    ->where('company_id', $company->id)
                    ->where('battery_id', $lockedBat->id)
                    ->whereNull('removed_at')
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->first();

                if ($activeFitment === null) {
                    throw ValidationException::withMessages(['battery_id' => 'Only currently installed batteries can be transferred between vehicles.']);
                }
                if ($activeFitment->vehicle_id === $targetVehicle->id) {
                    throw ValidationException::withMessages(['target_vehicle_id' => 'Target vehicle must differ from source vehicle.']);
                }

                /** @var Vehicle $sourceVehicle */
                $sourceVehicle = Vehicle::query()->where('company_id', $company->id)->findOrFail($activeFitment->vehicle_id);
                $installOdo = FleetDecimal::scale((string) $activeFitment->install_odometer_km, 1);
                if (bccomp($sourceOdo, $installOdo, 1) === -1) {
                    throw ValidationException::withMessages(['source_odometer_km' => "Source odometer ({$sourceOdo}) cannot be less than install odometer ({$installOdo})."]);
                }

                $this->assertPositionVacant($company, $targetVehicle, $targetPos['position_key']);
                $this->odometer->recordReading($company, $resolvedBranch, $sourceVehicle, $actor, $sourceOdo, 'battery_transfer_out', Battery::class, $lockedBat->id, remark: "Transfer out to {$targetVehicle->registration_number}");
                $this->odometer->recordReading($company, $resolvedBranch, $targetVehicle, $actor, $targetOdo, 'battery_transfer_in', Battery::class, $lockedBat->id, remark: "Transfer in from {$sourceVehicle->registration_number}");

                $stintKm = bcsub($sourceOdo, $installOdo, 1);
                $stintDays = max(0, (int) $activeFitment->installed_at->diffInDays(CarbonImmutable::parse($transferDate)));
                $cond = filled($payload['condition'] ?? null) ? trim((string) $payload['condition']) : $lockedBat->current_condition;

                $activeFitment->forceFill([
                    'removed_at' => $transferDate,
                    'removal_odometer_km' => $sourceOdo,
                    'removal_reason' => "Transferred to {$targetVehicle->registration_number}",
                    'removal_condition' => $cond,
                    'next_destination' => 'vehicle_transfer',
                    'distance_run_km' => $stintKm,
                    'installed_days' => $stintDays,
                    'removal_remarks' => $payload['remarks'] ?? null,
                    'removed_by_user_id' => (int) $actor->id,
                ])->save();

                $newFitment = BatteryFitment::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'branch_id' => $targetVehicle->branch_id,
                    'battery_id' => $lockedBat->id,
                    'vehicle_id' => $targetVehicle->id,
                    'position_key' => $targetPos['position_key'],
                    'position_label' => $targetPos['label'],
                    'installed_at' => $transferDate,
                    'install_odometer_km' => $targetOdo,
                    'install_condition' => $cond,
                    'install_remarks' => "Transferred from {$sourceVehicle->registration_number} [{$activeFitment->position_key}]",
                    'distance_run_km' => '0.0',
                    'installed_days' => 0,
                    'installed_by_user_id' => (int) $actor->id,
                ]);

                $lockedBat->forceFill([
                    'status' => BatteryStatus::Installed->value,
                    'current_vehicle_id' => $targetVehicle->id,
                    'current_position_key' => $targetPos['position_key'],
                    'current_condition' => $cond,
                    'cumulative_km' => bcadd(FleetDecimal::scale((string) $lockedBat->cumulative_km, 1), $stintKm, 1),
                    'cumulative_installed_days' => $lockedBat->cumulative_installed_days + $stintDays,
                ])->save();

                $this->logEvent(
                    company: $company,
                    branch: $resolvedBranch,
                    battery: $lockedBat,
                    vehicle: $targetVehicle,
                    eventType: 'transferred',
                    eventDate: $transferDate,
                    odometerKm: $targetOdo,
                    fromPos: "{$sourceVehicle->registration_number}:{$activeFitment->position_key}",
                    toPos: "{$targetVehicle->registration_number}:{$targetPos['position_key']}",
                    sourceType: BatteryFitment::class,
                    sourceId: $newFitment->id,
                    actor: $actor,
                    remarks: "Inter-vehicle transfer (+{$stintKm} km on {$sourceVehicle->registration_number})",
                );

                return $newFitment;
            });
        });
    }

    /**
     * Record battery charging or repair (§42).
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
    public function recordRepair(User $actor, Company $company, ?Branch $branch, Battery $battery, array $payload): BatteryRepair
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_BATTERY_MANAGE,
            'battery_management',
            requireMutation: true,
        );

        $repairDate = filled($payload['repair_date'] ?? null)
            ? CarbonImmutable::parse((string) $payload['repair_date'])->toDateString()
            : CompanyBusinessClock::today($company);
        $cost = FleetDecimal::scale((string) ($payload['cost'] ?? '0'), 2);
        if (bccomp($cost, '0.00', 2) === -1) {
            throw ValidationException::withMessages(['cost' => 'Cost cannot be negative.']);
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

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $resolvedBranch, $battery, $repairDate, $cost, $returnStore, $payload): BatteryRepair {
            return $this->auditedTransaction->run(function () use ($actor, $company, $resolvedBranch, $battery, $repairDate, $cost, $returnStore, $payload): BatteryRepair {
                /** @var Battery $locked */
                $locked = Battery::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($battery->id);
                if ($locked->status->isTerminal()) {
                    throw ValidationException::withMessages(['battery_id' => 'Disposed batteries cannot be repaired or charged.']);
                }

                $repair = BatteryRepair::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'branch_id' => $resolvedBranch->id,
                    'battery_id' => $locked->id,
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
                if ($returnStore !== null && in_array($locked->status, [BatteryStatus::UnderCharging, BatteryStatus::UnderRepair], true)) {
                    $locked->status = BatteryStatus::InStock;
                    $locked->store_id = $returnStore->id;
                }
                $locked->save();

                $this->logEvent(
                    company: $company,
                    branch: $resolvedBranch,
                    battery: $locked,
                    vehicle: $locked->current_vehicle_id !== null ? Vehicle::query()->find($locked->current_vehicle_id) : null,
                    eventType: $repair->repair_type === 'charging' ? 'charged' : 'repaired',
                    eventDate: $repairDate,
                    amount: $cost,
                    vendorId: $repair->vendor_party_id,
                    sourceType: BatteryRepair::class,
                    sourceId: $repair->id,
                    actor: $actor,
                    remarks: "{$repair->repair_type}: {$repair->description}",
                );

                return $repair;
            });
        });
    }

    /**
     * Submit and explicitly resolve battery warranty claim (§42).
     * When `replacement_issued`, registers or links the replacement battery while preserving original battery history!
     *
     * @param  array{
     *     vendor_party_id?: string|null,
     *     claim_date?: string|null,
     *     claim_reason: string,
     *     claimed_amount?: numeric-string|float|int|null,
     * }  $payload
     */
    public function submitWarrantyClaim(User $actor, Company $company, ?Branch $branch, Battery $battery, array $payload): BatteryWarrantyClaim
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_BATTERY_MANAGE,
            'battery_management',
            requireMutation: true,
        );

        $claimDate = filled($payload['claim_date'] ?? null)
            ? CarbonImmutable::parse((string) $payload['claim_date'])->toDateString()
            : CompanyBusinessClock::today($company);
        $claimedAmount = FleetDecimal::scale((string) ($payload['claimed_amount'] ?? '0'), 2);

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $resolvedBranch, $battery, $claimDate, $claimedAmount, $payload): BatteryWarrantyClaim {
            return $this->auditedTransaction->run(function () use ($actor, $company, $resolvedBranch, $battery, $claimDate, $claimedAmount, $payload): BatteryWarrantyClaim {
                /** @var Battery $locked */
                $locked = Battery::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($battery->id);
                if ($locked->status === BatteryStatus::Installed) {
                    throw ValidationException::withMessages(['battery_id' => 'Remove battery from vehicle before submitting a warranty claim.']);
                }

                $claim = BatteryWarrantyClaim::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'branch_id' => $resolvedBranch->id,
                    'battery_id' => $locked->id,
                    'vendor_party_id' => filled($payload['vendor_party_id'] ?? null) ? (string) $payload['vendor_party_id'] : $locked->supplier_party_id,
                    'claim_number' => 'BWC-'.strtoupper(substr((string) Str::uuid(), 0, 8)),
                    'claim_date' => $claimDate,
                    'claim_reason' => trim((string) $payload['claim_reason']),
                    'status' => 'submitted',
                    'claimed_amount' => $claimedAmount,
                    'approved_credit_amount' => '0.00',
                    'created_by_user_id' => (int) $actor->id,
                ]);

                $locked->forceFill([
                    'status' => BatteryStatus::WarrantyClaim->value,
                    'store_id' => null,
                ])->save();

                $this->logEvent(
                    company: $company,
                    branch: $resolvedBranch,
                    battery: $locked,
                    vehicle: null,
                    eventType: 'warranty_claimed',
                    eventDate: $claimDate,
                    amount: $claimedAmount,
                    vendorId: $claim->vendor_party_id,
                    sourceType: BatteryWarrantyClaim::class,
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
     *     replacement_serial_number?: string|null,
     *     resolution_notes?: string|null,
     * }  $payload
     */
    public function resolveWarrantyClaim(User $actor, Company $company, ?Branch $branch, BatteryWarrantyClaim $claim, array $payload): BatteryWarrantyClaim
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_BATTERY_MANAGE,
            'battery_management',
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

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $resolvedBranch, $claim, $status, $resolvedDate, $credit, $payload): BatteryWarrantyClaim {
            return $this->auditedTransaction->run(function () use ($actor, $company, $resolvedBranch, $claim, $status, $resolvedDate, $credit, $payload): BatteryWarrantyClaim {
                /** @var BatteryWarrantyClaim $lockedClaim */
                $lockedClaim = BatteryWarrantyClaim::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($claim->id);
                /** @var Battery $battery */
                $battery = Battery::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($lockedClaim->battery_id);

                $replacementId = null;
                if ($status === 'replacement_issued') {
                    if (! filled($payload['replacement_serial_number'] ?? null)) {
                        throw ValidationException::withMessages(['replacement_serial_number' => 'Enter serial number of replacement battery received from manufacturer/vendor.']);
                    }

                    $replacement = $this->registerBattery($actor, $company, $resolvedBranch, [
                        'serial_number' => (string) $payload['replacement_serial_number'],
                        'store_id' => $payload['return_store_id'] ?? null,
                        'spare_part_id' => $battery->spare_part_id,
                        'record_store_receipt' => filled($payload['return_store_id'] ?? null),
                        'brand' => $battery->brand,
                        'model' => $battery->model,
                        'battery_type' => $battery->battery_type,
                        'voltage' => $battery->voltage,
                        'capacity_ah' => $battery->capacity_ah,
                        'purchase_date' => $resolvedDate,
                        'supplier_party_id' => $lockedClaim->vendor_party_id,
                        'purchase_cost' => '0.00',
                        'warranty_start_date' => $resolvedDate,
                        'warranty_expiry_date' => $battery->warranty_expiry_date?->toDateString(),
                        'replaced_from_battery_id' => $battery->id,
                        'remarks' => "Warranty replacement for {$battery->internal_number} (Claim {$lockedClaim->claim_number})",
                    ]);
                    $replacementId = $replacement->id;
                }

                $lockedClaim->forceFill([
                    'status' => $status,
                    'approved_credit_amount' => $status === 'approved_credit' ? $credit : '0.00',
                    'replacement_battery_id' => $replacementId,
                    'resolved_date' => $resolvedDate,
                    'resolution_notes' => filled($payload['resolution_notes'] ?? null) ? trim((string) $payload['resolution_notes']) : null,
                ])->save();

                if ($status === 'approved_credit' && bccomp($credit, '0.00', 2) === 1) {
                    $battery->disposal_recovery = bcadd(FleetDecimal::scale((string) $battery->disposal_recovery, 2), $credit, 2);
                }

                if ($status === 'rejected' && filled($payload['return_store_id'] ?? null)) {
                    $store = FleetStore::query()->where('company_id', $company->id)->whereNull('deleted_at')->find((string) $payload['return_store_id']);
                    if ($store !== null && $store->is_active) {
                        $battery->status = BatteryStatus::InStock;
                        $battery->store_id = $store->id;
                    }
                } elseif ($status !== 'rejected') {
                    $battery->status = BatteryStatus::Disposed;
                    $battery->disposed_at = CarbonImmutable::parse($resolvedDate);
                    $battery->disposal_reason = "Warranty {$status}: {$lockedClaim->claim_number}";
                }
                $battery->save();

                $this->logEvent(
                    company: $company,
                    branch: $resolvedBranch,
                    battery: $battery,
                    vehicle: null,
                    eventType: 'warranty_resolved',
                    eventDate: $resolvedDate,
                    amount: $status === 'approved_credit' ? $credit : null,
                    vendorId: $lockedClaim->vendor_party_id,
                    sourceType: BatteryWarrantyClaim::class,
                    sourceId: $lockedClaim->id,
                    actor: $actor,
                    remarks: "Warranty {$lockedClaim->claim_number} resolved as {$status}",
                );

                return $lockedClaim->fresh() ?? $lockedClaim;
            });
        });
    }

    /**
     * Dispose / scrap / sell / exchange a non-installed battery (§42).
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
        Battery $battery,
        array $payload,
        ?UploadedFile $supportingFile = null,
    ): Battery {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_BATTERY_MANAGE,
            'battery_management',
            requireMutation: true,
        );

        $disposalType = BatteryDisposalType::tryFrom((string) $payload['disposal_type']);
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

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $resolvedBranch, $battery, $disposalType, $disposalDate, $recovery, $payload, $supportingFile): Battery {
            return $this->auditedTransaction->run(function () use ($actor, $company, $resolvedBranch, $battery, $disposalType, $disposalDate, $recovery, $payload, $supportingFile): Battery {
                /** @var Battery $locked */
                $locked = Battery::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($battery->id);

                if ($locked->status === BatteryStatus::Installed) {
                    throw ValidationException::withMessages(['battery_id' => 'Remove installed battery from vehicle before disposal.']);
                }
                if ($locked->status->isTerminal()) {
                    throw ValidationException::withMessages(['battery_id' => 'Battery is already disposed/scrapped.']);
                }

                if ($locked->status === BatteryStatus::InStock && $locked->spare_part_id !== null && $locked->store_id !== null) {
                    $store = FleetStore::query()->where('company_id', $company->id)->find($locked->store_id);
                    $part = SparePart::query()->where('company_id', $company->id)->find($locked->spare_part_id);
                    if ($store !== null && $part !== null) {
                        $this->stockLedger->postOutbound(
                            actor: $actor,
                            company: $company,
                            branch: $resolvedBranch,
                            store: $store,
                            part: $part,
                            transactionType: $disposalType === BatteryDisposalType::Scrap ? StockTransactionType::Scrap : StockTransactionType::Disposal,
                            quantity: '1.000',
                            transactionDate: $disposalDate,
                            sourceType: Battery::class,
                            sourceId: $locked->id,
                            sourceDocumentNumber: $locked->internal_number,
                            remarks: "Disposed battery {$locked->serial_number}: {$payload['disposal_reason']}",
                            explicitUnitCost: FleetDecimal::scale((string) $locked->purchase_cost, 6),
                        );
                    }
                }

                $before = $locked->toArray();
                $terminalStatus = $disposalType === BatteryDisposalType::Scrap
                    ? BatteryStatus::Scrapped->value
                    : BatteryStatus::Disposed->value;

                $locked->forceFill([
                    'status' => $terminalStatus,
                    'store_id' => null,
                    'disposed_at' => CarbonImmutable::parse($disposalDate),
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
                        parentType: DocumentParentTypes::BATTERY_ASSET,
                        parentId: $locked->id,
                        upload: $supportingFile,
                        documentType: 'battery_disposal',
                        label: "Battery Disposal {$locked->internal_number}",
                        remark: trim((string) $payload['disposal_reason']),
                    );
                }

                $this->accounting->postAssetDisposalRecovery(
                    company: $company,
                    branch: $resolvedBranch,
                    actor: $actor,
                    sourceType: Battery::class,
                    sourceId: $locked->id,
                    recoveryAmount: $recovery,
                    bankCashAccountId: null,
                    voucherDate: $disposalDate,
                    narration: "Battery disposal {$locked->internal_number}",
                );

                $this->logEvent(
                    company: $company,
                    branch: $resolvedBranch,
                    battery: $locked,
                    vehicle: null,
                    eventType: 'disposed',
                    eventDate: $disposalDate,
                    amount: $recovery,
                    vendorId: $locked->disposal_buyer_party_id,
                    sourceType: Battery::class,
                    sourceId: $locked->id,
                    actor: $actor,
                    remarks: "{$disposalType->label()}: {$locked->disposal_reason} (Recovery {$recovery})",
                );

                $this->audit->write(
                    action: AuditAction::Updated,
                    subjectType: Battery::class,
                    subjectId: $locked->id,
                    remark: "Disposed battery {$locked->internal_number}: {$locked->disposal_reason}",
                    before: $before,
                    after: $locked->toArray(),
                );

                return $locked->fresh() ?? $locked;
            });
        });
    }

    /**
     * Authoritative battery lifecycle metrics & warranty status (§43).
     *
     * @return array{
     *     total_km: numeric-string,
     *     installed_days: int,
     *     age_days: int,
     *     warranty_status: string,
     *     warranty_status_label: string,
     *     warranty_days_remaining: int|null,
     *     purchase_cost: numeric-string,
     *     repair_cost: numeric-string,
     *     disposal_recovery: numeric-string,
     *     total_lifecycle_cost: numeric-string,
     * }
     */
    public function lifecycleAnalytics(Battery $battery, ?string $today = null): array
    {
        $todayDate = $today !== null ? CarbonImmutable::parse($today) : CarbonImmutable::now();
        $activeKm = '0.0';
        $activeDays = 0;

        $active = $battery->relationLoaded('activeFitment')
            ? $battery->activeFitment
            : $battery->activeFitment()->first();

        if ($active !== null && $battery->current_vehicle_id !== null) {
            $vehicle = $battery->relationLoaded('currentVehicle')
                ? $battery->currentVehicle
                : Vehicle::query()->find($battery->current_vehicle_id);

            if ($vehicle !== null) {
                $curOdo = $this->odometer->currentOdometer($vehicle);
                $instOdo = FleetDecimal::scale((string) $active->install_odometer_km, 1);
                if ($curOdo !== null && bccomp($curOdo, $instOdo, 1) === 1) {
                    $activeKm = bcsub($curOdo, $instOdo, 1);
                }
            }
            $activeDays = max(0, (int) $active->installed_at->diffInDays($todayDate));
        }

        $totalKm = bcadd(FleetDecimal::scale((string) $battery->cumulative_km, 1), $activeKm, 1);
        $installedDays = $battery->cumulative_installed_days + $activeDays;
        $refDate = $battery->purchase_date ?? $battery->manufacturing_date ?? ($battery->created_at ?? CarbonImmutable::now());
        $endDate = $battery->disposed_at ?? $todayDate;
        $ageDays = max(0, (int) $refDate->diffInDays($endDate));

        $warrantyStatus = 'none';
        $warrantyLabel = 'No Warranty';
        $warrantyDaysRemaining = null;
        if ($battery->warranty_expiry_date !== null) {
            $exp = $battery->warranty_expiry_date->startOfDay();
            $todayStart = $todayDate->startOfDay();
            $warrantyDaysRemaining = (int) $todayStart->diffInDays($exp, false);
            if ($exp->lessThan($todayStart)) {
                $warrantyStatus = 'expired';
                $warrantyLabel = 'Expired';
            } elseif ($exp->lessThanOrEqualTo($todayStart->addDays(30))) {
                $warrantyStatus = 'expiring_soon';
                $warrantyLabel = 'Expiring Soon';
            } else {
                $warrantyStatus = 'active';
                $warrantyLabel = 'Under Warranty';
            }
        }

        $purchaseCost = FleetDecimal::scale((string) $battery->purchase_cost, 2);
        $repairCost = FleetDecimal::scale((string) $battery->repair_cost_total, 2);
        $recovery = FleetDecimal::scale((string) $battery->disposal_recovery, 2);
        $netCost = bcsub(bcadd($purchaseCost, $repairCost, 2), $recovery, 2);

        return [
            'total_km' => $totalKm,
            'installed_days' => $installedDays,
            'age_days' => $ageDays,
            'warranty_status' => $warrantyStatus,
            'warranty_status_label' => $warrantyLabel,
            'warranty_days_remaining' => $warrantyDaysRemaining,
            'purchase_cost' => $purchaseCost,
            'repair_cost' => $repairCost,
            'disposal_recovery' => $recovery,
            'total_lifecycle_cost' => $netCost,
        ];
    }

    /**
     * @return array{position_key: string, label: string}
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
            'position_key' => "Position [{$rawKey}] exceeds configured battery slot count ({$vehicle->battery_slot_count}) for [{$vehicle->registration_number}].",
        ]);
    }

    private function assertOwnActiveVehicle(Company $company, Vehicle $vehicle): void
    {
        if ($vehicle->company_id !== $company->id || $vehicle->deleted_at !== null) {
            throw ValidationException::withMessages(['vehicle_id' => 'Vehicle does not belong to active company.']);
        }
        if ($vehicle->ownership !== VehicleOwnership::Own) {
            throw ValidationException::withMessages(['vehicle_id' => 'Company-owned batteries can only be assigned to Own vehicles (Market vehicles rejected).']);
        }
        if (! $vehicle->is_active) {
            throw ValidationException::withMessages(['vehicle_id' => 'Inactive vehicles cannot receive new battery installations.']);
        }
    }

    private function assertPositionVacant(Company $company, Vehicle $vehicle, string $positionKey): void
    {
        $occupied = BatteryFitment::query()
            ->where('company_id', $company->id)
            ->where('vehicle_id', $vehicle->id)
            ->where('position_key', $positionKey)
            ->whereNull('removed_at')
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->exists();

        if ($occupied) {
            throw ValidationException::withMessages([
                'position_key' => "Battery slot [{$positionKey}] on [{$vehicle->registration_number}] already holds an active battery.",
            ]);
        }
    }

    private function statusForDestination(string $destination): BatteryStatus
    {
        return match ($destination) {
            'in_stock', 'store' => BatteryStatus::InStock,
            'charging', 'under_charging' => BatteryStatus::UnderCharging,
            'repair', 'under_repair' => BatteryStatus::UnderRepair,
            'warranty', 'warranty_claim' => BatteryStatus::WarrantyClaim,
            'scrap', 'scrapped' => BatteryStatus::Scrapped,
            'exchange', 'disposal', 'disposed' => BatteryStatus::Disposed,
            default => throw ValidationException::withMessages(['next_destination' => "Unsupported destination [{$destination}]."]),
        };
    }

    private function logEvent(
        Company $company,
        ?Branch $branch,
        Battery $battery,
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
        BatteryLifecycleEvent::query()->create([
            'id' => (string) Str::uuid(),
            'company_id' => $company->id,
            'branch_id' => $branch !== null ? $branch->id : ($vehicle !== null ? $vehicle->branch_id : $battery->branch_id),
            'battery_id' => $battery->id,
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

    /**
     * Kept for vendor role assertion reuse if extended.
     */
    protected function hasVendorRole(Company $company, string $partyId): bool
    {
        /** @var Party|null $party */
        $party = Party::query()->where('company_id', $company->id)->whereNull('deleted_at')->find($partyId);

        return $party !== null && PartyRole::query()
            ->where('party_id', $party->id)
            ->whereIn('role', [PartyRoleType::GeneralVendor->value, PartyRoleType::Transporter->value])
            ->exists();
    }
}
