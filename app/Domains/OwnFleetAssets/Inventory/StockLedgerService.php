<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Inventory;

use App\Domains\Accounting\AccountingPeriodService;
use App\Domains\Accounting\Exceptions\AccountingDomainException;
use App\Domains\Master\Support\MasterAccess;
use App\Domains\OwnFleetAssets\Accounting\FleetAssetAccountingPoster;
use App\Domains\OwnFleetAssets\Enums\StockTransactionType;
use App\Domains\OwnFleetAssets\Support\FleetAssetAccess;
use App\Domains\OwnFleetAssets\Support\FleetDecimal;
use App\Domains\Rbac\PermissionCodes;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FleetStore;
use App\Models\JobCard;
use App\Models\SparePart;
use App\Models\StockMovement;
use App\Models\StockReservation;
use App\Models\StoreStockBalance;
use App\Models\User;
use App\Models\VehicleMaintenanceRecord;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Database\CaseInsensitiveLike;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Authoritative append-only inventory stock ledger & deterministic weighted-average valuation engine.
 *
 * Uses bcmath decimal arithmetic exclusively (quantities at 3 dp, values at 4 dp, unit costs at 6 dp)
 * with row-level pessimistic locking (`lockForUpdate()`) to guarantee zero negative stock,
 * concurrency safety, and exact reconciliation between ledger movements and StoreStockBalance.
 */
final class StockLedgerService
{
    public function __construct(
        private readonly FleetAssetAccess $fleetAccess = new FleetAssetAccess,
        private readonly MasterAccess $masterAccess = new MasterAccess,
        private readonly AccountingPeriodService $accountingPeriods = new AccountingPeriodService,
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly FleetAssetAccountingPoster $accounting = new FleetAssetAccountingPoster,
    ) {}

    /**
     * Record an authorized Opening Stock entry (§78).
     */
    public function recordOpeningStock(
        User $actor,
        Company $company,
        ?Branch $branch,
        FleetStore $store,
        SparePart $part,
        string $quantity,
        string $unitCost,
        string $effectiveDate,
        ?string $supportingReference = null,
        ?string $remarks = null,
    ): StockMovement {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_INVENTORY_ADJUST,
            'spare_parts_inventory',
            requireMutation: true,
        );
        $this->fleetAccess->assertStoreAccessible($actor, $company, $resolvedBranch, $store);

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $resolvedBranch, $store, $part, $quantity, $unitCost, $effectiveDate, $supportingReference, $remarks): StockMovement {
            return $this->auditedTransaction->run(function () use ($actor, $company, $resolvedBranch, $store, $part, $quantity, $unitCost, $effectiveDate, $supportingReference, $remarks): StockMovement {
                $movement = $this->postInbound(
                    actor: $actor,
                    company: $company,
                    branch: $resolvedBranch,
                    store: $store,
                    part: $part,
                    transactionType: StockTransactionType::OpeningStock,
                    quantity: $quantity,
                    unitCost: $unitCost,
                    transactionDate: $effectiveDate,
                    sourceType: 'opening_stock',
                    sourceId: (string) Str::uuid(),
                    sourceDocumentNumber: $supportingReference,
                    remarks: $remarks ?? 'Opening stock entry',
                );

                $this->audit->write(
                    action: AuditAction::Created,
                    subjectType: StockMovement::class,
                    subjectId: $movement->id,
                    remark: $remarks ?? 'Recorded opening stock entry',
                    before: null,
                    after: $movement->toArray(),
                );

                $this->accounting->postOpeningOrStandaloneInventoryReceipt($movement, $actor);

                return $movement;
            });
        });
    }

    /**
     * Post an inbound stock movement and recalculate moving weighted-average cost atomically (§89).
     */
    public function postInbound(
        User $actor,
        Company $company,
        ?Branch $branch,
        FleetStore $store,
        SparePart $part,
        StockTransactionType $transactionType,
        string $quantity,
        string $unitCost,
        string $transactionDate,
        string $sourceType,
        string $sourceId,
        ?string $sourceDocumentNumber = null,
        ?string $remarks = null,
        ?string $reversedMovementId = null,
        ?string $explicitLineTotal = null,
    ): StockMovement {
        if (! $transactionType->isInbound() && $transactionType !== StockTransactionType::Reversal) {
            throw ValidationException::withMessages(['transaction_type' => "Transaction type [{$transactionType->value}] is not inbound."]);
        }

        $this->validateStoreAndPart($company, $store, $part);
        $this->fleetAccess->assertStoreAccessible($actor, $company, $branch, $store);
        $qty = $this->normalizePositiveQty($part, $quantity);
        $cost = $this->normalizeNonNegativeCost($unitCost);
        $day = $this->normalizeTransactionDate($company, $transactionDate);

        $lineTotal = $explicitLineTotal !== null
            ? FleetDecimal::scale($explicitLineTotal, 4)
            : FleetDecimal::round(bcmul($qty, $cost, 10), 4);
        if ($explicitLineTotal !== null && bccomp($lineTotal, '0.0000', 4) === -1) {
            throw ValidationException::withMessages(['total_value' => 'Line total cannot be negative.']);
        }
        $recordedUnitCost = bccomp($qty, '0.000', 3) === 1
            ? FleetDecimal::round(bcdiv($lineTotal, $qty, 10), 6)
            : $cost;
        $dayCarbon = CarbonImmutable::parse($day);
        $movementBranchId = $branch !== null ? $branch->id : $store->branch_id;

        return DB::transaction(function () use ($actor, $company, $movementBranchId, $store, $part, $transactionType, $qty, $recordedUnitCost, $lineTotal, $day, $dayCarbon, $sourceType, $sourceId, $sourceDocumentNumber, $remarks, $reversedMovementId): StockMovement {
            $balance = $this->lockOrCreateBalance($company, $store, $part);
            $this->assertAuthoritativeDateUnderBalanceLock($company, $store, $part, $day, $balance);

            $prevQty = FleetDecimal::scale($balance->physical_qty, 3);
            $prevValue = FleetDecimal::scale($balance->total_value, 4);

            $newQty = bcadd($prevQty, $qty, 3);
            $newValue = bcadd($prevValue, $lineTotal, 4);
            $newAvgCost = bccomp($newQty, '0.000', 3) === 1
                ? FleetDecimal::round(bcdiv($newValue, $newQty, 10), 6)
                : '0.000000';

            $balance->physical_qty = $newQty;
            $balance->total_value = $newValue;
            $balance->weighted_avg_cost = $newAvgCost;
            $balance->last_transaction_date = $dayCarbon;
            $balance->last_movement_at = CarbonImmutable::now();
            $balance->save();

            return StockMovement::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $company->id,
                'branch_id' => $movementBranchId,
                'store_id' => $store->id,
                'spare_part_id' => $part->id,
                'transaction_type' => $transactionType->value,
                'transaction_date' => $day,
                'qty_in' => $qty,
                'qty_out' => '0.000',
                'unit_cost' => $recordedUnitCost,
                'total_value' => $lineTotal,
                'running_qty' => $newQty,
                'running_value' => $newValue,
                'running_avg_cost' => $newAvgCost,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'source_document_number' => $sourceDocumentNumber,
                'reversed_movement_id' => $reversedMovementId,
                'created_by_user_id' => (int) $actor->id,
                'remarks' => $remarks,
            ]);
        });
    }

    /**
     * Post an outbound stock movement under pessimistic balance lock (§90, §95).
     * Uses authoritative weighted-average cost unless an explicit cost snapshot is supplied
     * (e.g., original purchase rate on Purchase Return or original movement reversal).
     */
    public function postOutbound(
        User $actor,
        Company $company,
        ?Branch $branch,
        FleetStore $store,
        SparePart $part,
        StockTransactionType $transactionType,
        string $quantity,
        string $transactionDate,
        string $sourceType,
        string $sourceId,
        ?string $sourceDocumentNumber = null,
        ?string $remarks = null,
        ?string $explicitUnitCost = null,
        ?string $reservationId = null,
        ?string $reversedMovementId = null,
    ): StockMovement {
        if ($transactionType->isInbound() && $transactionType !== StockTransactionType::Reversal) {
            throw ValidationException::withMessages(['transaction_type' => "Transaction type [{$transactionType->value}] is not outbound."]);
        }

        $this->validateStoreAndPart($company, $store, $part);
        $this->fleetAccess->assertStoreAccessible($actor, $company, $branch, $store);
        $qty = $this->normalizePositiveQty($part, $quantity);
        $day = $this->normalizeTransactionDate($company, $transactionDate);
        $dayCarbon = CarbonImmutable::parse($day);
        $movementBranchId = $branch !== null ? $branch->id : $store->branch_id;

        return DB::transaction(function () use ($actor, $company, $movementBranchId, $store, $part, $transactionType, $qty, $day, $dayCarbon, $sourceType, $sourceId, $sourceDocumentNumber, $remarks, $explicitUnitCost, $reservationId, $reversedMovementId): StockMovement {
            // P10-CON-002: always acquire store balance lock before reservation lock to prevent deadlocks.
            $balance = $this->lockOrCreateBalance($company, $store, $part);
            $this->assertAuthoritativeDateUnderBalanceLock($company, $store, $part, $day, $balance);

            $prevQty = FleetDecimal::scale($balance->physical_qty, 3);
            $reservedQty = FleetDecimal::scale($balance->reserved_qty, 3);
            $prevValue = FleetDecimal::scale($balance->total_value, 4);
            $currentAvgCost = FleetDecimal::scale($balance->weighted_avg_cost, 6);

            if (bccomp($prevQty, $qty, 3) === -1) {
                throw ValidationException::withMessages([
                    'quantity' => "Insufficient stock for [{$part->part_code}] in store [{$store->name}]. Available physical: {$prevQty}, requested: {$qty}.",
                ]);
            }

            $releasedFromReservation = '0.000';
            if ($reservationId !== null) {
                /** @var StockReservation|null $reservation */
                $reservation = StockReservation::query()
                    ->where('company_id', $company->id)
                    ->where('store_id', $store->id)
                    ->where('spare_part_id', $part->id)
                    ->lockForUpdate()
                    ->find($reservationId);

                if ($reservation === null || $reservation->status !== 'active') {
                    throw ValidationException::withMessages(['reservation_id' => 'Referenced stock reservation is not active.']);
                }

                $this->assertReservationSourceBinding($reservation, $sourceType, $sourceId);

                $remainingRes = $reservation->remainingQty();
                if (bccomp($remainingRes, $qty, 3) === -1) {
                    throw ValidationException::withMessages(['quantity' => "Reserved quantity remaining ({$remainingRes}) is less than requested ({$qty})."]);
                }

                $reservation->consumed_qty = bcadd(FleetDecimal::scale($reservation->consumed_qty, 3), $qty, 3);
                if (bccomp($reservation->remainingQty(), '0.000', 3) === 0) {
                    $reservation->status = 'fulfilled';
                }
                $reservation->save();
                $releasedFromReservation = $qty;
            } else {
                $availableQty = bcsub($prevQty, $reservedQty, 3);
                if (bccomp($availableQty, $qty, 3) === -1) {
                    throw ValidationException::withMessages([
                        'quantity' => "Insufficient unreserved stock for [{$part->part_code}] in store [{$store->name}]. Available: {$availableQty} (physical {$prevQty}, reserved {$reservedQty}), requested: {$qty}.",
                    ]);
                }
            }

            $unitCost = $explicitUnitCost !== null
                ? $this->normalizeNonNegativeCost($explicitUnitCost)
                : $currentAvgCost;

            $newQty = bcsub($prevQty, $qty, 3);

            // When stock clears exactly to zero, consume exact remaining value so residual rounding never leaves phantom balance.
            if (bccomp($newQty, '0.000', 3) === 0) {
                $lineTotal = $prevValue;
                $unitCost = bccomp($qty, '0.000', 3) === 1
                    ? FleetDecimal::round(bcdiv($lineTotal, $qty, 10), 6)
                    : '0.000000';
                $newValue = '0.0000';
                $newAvgCost = '0.000000';
            } else {
                $lineTotal = FleetDecimal::round(bcmul($qty, $unitCost, 10), 4);
                if (bccomp($lineTotal, $prevValue, 4) === 1) {
                    $lineTotal = $prevValue;
                }
                $newValue = bcsub($prevValue, $lineTotal, 4);
                $newAvgCost = FleetDecimal::round(bcdiv($newValue, $newQty, 10), 6);
            }

            $newReserved = bcsub($reservedQty, $releasedFromReservation, 3);
            if (bccomp($newReserved, '0.000', 3) === -1) {
                $newReserved = '0.000';
            }

            $balance->physical_qty = $newQty;
            $balance->reserved_qty = $newReserved;
            $balance->total_value = $newValue;
            $balance->weighted_avg_cost = $newAvgCost;
            $balance->last_transaction_date = $dayCarbon;
            $balance->last_movement_at = CarbonImmutable::now();
            $balance->save();

            return StockMovement::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $company->id,
                'branch_id' => $movementBranchId,
                'store_id' => $store->id,
                'spare_part_id' => $part->id,
                'transaction_type' => $transactionType->value,
                'transaction_date' => $day,
                'qty_in' => '0.000',
                'qty_out' => $qty,
                'unit_cost' => $unitCost,
                'total_value' => $lineTotal,
                'running_qty' => $newQty,
                'running_value' => $newValue,
                'running_avg_cost' => $newAvgCost,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'source_document_number' => $sourceDocumentNumber,
                'reversed_movement_id' => $reversedMovementId,
                'created_by_user_id' => (int) $actor->id,
                'remarks' => $remarks,
            ]);
        });
    }

    /**
     * Reserve available stock for an approved Job Card or maintenance task without deducting physical balance (§79).
     */
    public function reserve(
        User $actor,
        Company $company,
        ?Branch $branch,
        FleetStore $store,
        SparePart $part,
        string $quantity,
        string $sourceType,
        string $sourceId,
        ?string $remarks = null,
    ): StockReservation {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_INVENTORY_ISSUE,
            'spare_parts_inventory',
            requireMutation: true,
        );
        $this->fleetAccess->assertStoreAccessible($actor, $company, $resolvedBranch, $store);
        $this->validateStoreAndPart($company, $store, $part);

        $qty = $this->normalizePositiveQty($part, $quantity);

        return DB::transaction(function () use ($actor, $company, $store, $part, $qty, $sourceType, $sourceId, $remarks): StockReservation {
            $balance = $this->lockOrCreateBalance($company, $store, $part);
            $available = $balance->availableQty();
            if (bccomp($available, $qty, 3) === -1) {
                throw ValidationException::withMessages([
                    'quantity' => "Cannot reserve {$qty} of [{$part->part_code}]; unreserved available stock is {$available}.",
                ]);
            }

            $balance->reserved_qty = bcadd(FleetDecimal::scale($balance->reserved_qty, 3), $qty, 3);
            $balance->save();

            return StockReservation::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $company->id,
                'store_id' => $store->id,
                'spare_part_id' => $part->id,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'reserved_qty' => $qty,
                'consumed_qty' => '0.000',
                'released_qty' => '0.000',
                'status' => 'active',
                'remarks' => $remarks,
                'created_by_user_id' => (int) $actor->id,
            ]);
        });
    }

    /**
     * Release any remaining reserved stock on cancellation or completion (§79).
     */
    public function releaseReservation(User $actor, Company $company, ?Branch $branch, StockReservation $reservation, ?string $remarks = null): StockReservation
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_INVENTORY_ISSUE,
            'spare_parts_inventory',
            requireMutation: true,
        );

        if ($reservation->company_id !== $company->id) {
            throw ValidationException::withMessages(['reservation' => 'Reservation does not belong to this company.']);
        }

        /** @var FleetStore $store */
        $store = FleetStore::query()->findOrFail($reservation->store_id);
        $this->fleetAccess->assertStoreAccessible($actor, $company, $resolvedBranch, $store);

        return DB::transaction(function () use ($company, $store, $reservation, $remarks): StockReservation {
            /** @var StockReservation $lockedRes */
            $lockedRes = StockReservation::query()->lockForUpdate()->findOrFail($reservation->id);
            if ($lockedRes->status !== 'active') {
                return $lockedRes;
            }

            $remaining = $lockedRes->remainingQty();
            if (bccomp($remaining, '0.000', 3) === 1) {
                /** @var SparePart $part */
                $part = SparePart::query()->findOrFail($lockedRes->spare_part_id);
                $balance = $this->lockOrCreateBalance($company, $store, $part);
                $newReserved = bcsub(FleetDecimal::scale($balance->reserved_qty, 3), $remaining, 3);
                $balance->reserved_qty = bccomp($newReserved, '0.000', 3) === -1 ? '0.000' : $newReserved;
                $balance->save();

                $lockedRes->released_qty = bcadd(FleetDecimal::scale($lockedRes->released_qty, 3), $remaining, 3);
            }

            $lockedRes->status = 'released';
            if ($remarks !== null) {
                $lockedRes->remarks = $remarks;
            }
            $lockedRes->save();

            return $lockedRes;
        });
    }

    /**
     * Reconcile physical balances against ledger totals for a company (and optional store).
     *
     * @return array{reconciled: bool, mismatches: list<array<string, mixed>>, checked_balances: int, total_stock_value: string}
     */
    public function reconcileStockLedger(Company $company, ?string $storeId = null): array
    {
        $balanceQuery = StoreStockBalance::query()
            ->where('company_id', $company->id)
            ->when($storeId !== null, fn ($q) => $q->where('store_id', $storeId))
            ->with(['store:id,store_code,name', 'sparePart:id,part_code,name']);

        $balances = $balanceQuery->get();
        $mismatches = [];
        $totalStockValue = '0.0000';

        foreach ($balances as $balance) {
            /** @var object{net_qty: mixed, net_value: mixed}|null $ledgerSums */
            $ledgerSums = StockMovement::query()
                ->where('company_id', $company->id)
                ->where('store_id', $balance->store_id)
                ->where('spare_part_id', $balance->spare_part_id)
                ->selectRaw('COALESCE(SUM(qty_in - qty_out), 0) as net_qty')
                ->selectRaw('COALESCE(SUM(CASE WHEN qty_in > 0 THEN total_value ELSE -total_value END), 0) as net_value')
                ->first();

            $ledgerQty = FleetDecimal::scale($ledgerSums !== null ? $ledgerSums->net_qty : '0', 3);
            $ledgerValue = FleetDecimal::scale($ledgerSums !== null ? $ledgerSums->net_value : '0', 4);
            $balQty = FleetDecimal::scale($balance->physical_qty, 3);
            $balValue = FleetDecimal::scale($balance->total_value, 4);

            $totalStockValue = bcadd($totalStockValue, $balValue, 4);

            if (bccomp($ledgerQty, $balQty, 3) !== 0 || bccomp($ledgerValue, $balValue, 4) !== 0) {
                $mismatches[] = [
                    'store_id' => $balance->store_id,
                    'store_name' => $balance->store->name ?? '',
                    'spare_part_id' => $balance->spare_part_id,
                    'part_code' => $balance->sparePart->part_code ?? '',
                    'balance_qty' => $balQty,
                    'ledger_qty' => $ledgerQty,
                    'balance_value' => $balValue,
                    'ledger_value' => $ledgerValue,
                ];
            }
        }

        return [
            'reconciled' => $mismatches === [],
            'mismatches' => $mismatches,
            'checked_balances' => $balances->count(),
            'total_stock_value' => number_format((float) $totalStockValue, 2, '.', ''),
        ];
    }

    /**
     * Server-paginated Stock Register query with opening/received/issued/returned/transferred/closing columns (§77).
     *
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, StoreStockBalance>
     */
    public function stockRegister(User $actor, Company $company, ?Branch $branch = null, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_INVENTORY_VIEW,
            'spare_parts_inventory',
        );

        $accessibleBranchIds = $this->fleetAccess->accessibleBranchIds($actor, $company);

        $query = StoreStockBalance::query()
            ->where('store_stock_balances.company_id', $company->id)
            ->join('spare_parts', 'spare_parts.id', '=', 'store_stock_balances.spare_part_id')
            ->join('fleet_stores', 'fleet_stores.id', '=', 'store_stock_balances.store_id')
            ->whereNull('spare_parts.deleted_at')
            ->whereNull('fleet_stores.deleted_at')
            ->select('store_stock_balances.*')
            ->with(['store:id,store_code,name,branch_id', 'sparePart:id,part_code,name,category_name,part_classification,unit_of_measurement,reorder_level,minimum_stock'])
            ->orderBy('spare_parts.name')
            ->orderBy('fleet_stores.name');

        if ($accessibleBranchIds !== null) {
            $query->where(function ($q) use ($accessibleBranchIds): void {
                $q->whereNull('fleet_stores.branch_id')
                    ->orWhereIn('fleet_stores.branch_id', $accessibleBranchIds);
            });
        }

        if (isset($filters['store_id']) && filled($filters['store_id'])) {
            $query->where('store_stock_balances.store_id', (string) $filters['store_id']);
        }

        if (isset($filters['category']) && filled($filters['category'])) {
            $query->where('spare_parts.category_name', (string) $filters['category']);
        }

        if (isset($filters['availability']) && $filters['availability'] === 'in_stock') {
            $query->where('store_stock_balances.physical_qty', '>', 0);
        } elseif (isset($filters['availability']) && $filters['availability'] === 'out_of_stock') {
            $query->where('store_stock_balances.physical_qty', '<=', 0);
        }

        if (isset($filters['low_stock']) && filter_var($filters['low_stock'], FILTER_VALIDATE_BOOLEAN)) {
            $query->whereColumn('store_stock_balances.physical_qty', '<=', 'spare_parts.reorder_level')
                ->where('spare_parts.reorder_level', '>', 0);
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $pattern = CaseInsensitiveLike::containsPattern($search);
            $query->where(function ($q) use ($pattern): void {
                $q->whereRaw('LOWER(spare_parts.part_code) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(spare_parts.name) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(COALESCE(spare_parts.manufacturer_part_number, \'\')) LIKE ?', [$pattern]);
            });
        }

        $paginator = $query->paginate($perPage)->withQueryString();

        // Attach period movement aggregates cleanly in a single batched query (zero N+1)
        $fromDate = isset($filters['from_date']) && filled($filters['from_date']) ? (string) $filters['from_date'] : null;
        $toDate = isset($filters['to_date']) && filled($filters['to_date']) ? (string) $filters['to_date'] : null;

        /** @var Collection<int, StoreStockBalance> $items */
        $items = $paginator->getCollection();
        if ($items->isNotEmpty()) {
            $storeIds = $items->pluck('store_id')->unique()->values()->all();
            $partIds = $items->pluck('spare_part_id')->unique()->values()->all();

            $movRows = StockMovement::query()
                ->where('company_id', $company->id)
                ->whereIn('store_id', $storeIds)
                ->whereIn('spare_part_id', $partIds)
                ->when($toDate !== null, fn ($q) => $q->whereDate('transaction_date', '<=', $toDate))
                ->get(['store_id', 'spare_part_id', 'transaction_type', 'transaction_date', 'qty_in', 'qty_out', 'total_value']);

            $grouped = $movRows->groupBy(fn (StockMovement $m): string => "{$m->store_id}:{$m->spare_part_id}");

            foreach ($items as $balance) {
                $key = "{$balance->store_id}:{$balance->spare_part_id}";
                $rows = $grouped->get($key, collect());

                $openingQty = '0.000';
                $receivedQty = '0.000';
                $issuedQty = '0.000';
                $returnedQty = '0.000';
                $transferredQty = '0.000';
                $closingQtyAsOfTo = '0.000';
                $closingValueAsOfTo = '0.0000';

                foreach ($rows as $m) {
                    $mDate = $m->transaction_date->toDateString();
                    $qIn = FleetDecimal::scale($m->qty_in, 3);
                    $qOut = FleetDecimal::scale($m->qty_out, 3);
                    $val = FleetDecimal::scale($m->total_value, 4);

                    $deltaQty = bcsub($qIn, $qOut, 3);
                    $deltaVal = bccomp($qIn, '0.000', 3) === 1
                        ? $val
                        : bcmul($val, '-1', 4);

                    $closingQtyAsOfTo = bcadd($closingQtyAsOfTo, $deltaQty, 3);
                    $closingValueAsOfTo = bcadd($closingValueAsOfTo, $deltaVal, 4);

                    if ($fromDate !== null && $mDate < $fromDate) {
                        $openingQty = bcadd($openingQty, $deltaQty, 3);

                        continue;
                    }

                    $type = $m->transaction_type;
                    if ($type === StockTransactionType::OpeningStock) {
                        $openingQty = bcadd($openingQty, $qIn, 3);
                    } elseif ($type === StockTransactionType::PurchaseReceipt) {
                        $receivedQty = bcadd($receivedQty, $qIn, 3);
                    } elseif (in_array($type, [StockTransactionType::JobCardIssue, StockTransactionType::DirectMaintenanceIssue, StockTransactionType::AssetInstallation], true)) {
                        $issuedQty = bcadd($issuedQty, $qOut, 3);
                    } elseif (in_array($type, [StockTransactionType::JobCardReturn, StockTransactionType::AssetRemoval, StockTransactionType::PurchaseReturn], true)) {
                        $returnedQty = bcadd($returnedQty, bcadd($qIn, $qOut, 3), 3);
                    } elseif (in_array($type, [StockTransactionType::StoreTransferIn, StockTransactionType::StoreTransferOut], true)) {
                        $transferredQty = bcadd($transferredQty, bcsub($qIn, $qOut, 3), 3);
                    }
                }

                $balance->setAttribute('period_summary', [
                    'opening_qty' => $openingQty,
                    'received_qty' => $receivedQty,
                    'issued_qty' => $issuedQty,
                    'returned_qty' => $returnedQty,
                    'transferred_net_qty' => $transferredQty,
                    'closing_qty' => $toDate !== null ? $closingQtyAsOfTo : FleetDecimal::scale($balance->physical_qty, 3),
                    'closing_value' => $toDate !== null ? $closingValueAsOfTo : FleetDecimal::scale($balance->total_value, 4),
                ]);
            }
        }

        return $paginator;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, StockMovement>
     */
    public function movementHistory(User $actor, Company $company, ?Branch $branch = null, array $filters = [], int $perPage = 30): LengthAwarePaginator
    {
        $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_INVENTORY_VIEW,
            'spare_parts_inventory',
        );

        return $this->movementHistoryQuery($actor, $company, $filters)
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * Authorized stock movement query (for paginated screens and chunked exports).
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<StockMovement>
     */
    public function movementHistoryQuery(User $actor, Company $company, array $filters = []): Builder
    {
        $accessibleBranchIds = $this->fleetAccess->accessibleBranchIds($actor, $company);

        return StockMovement::query()
            ->where('stock_movements.company_id', $company->id)
            ->join('fleet_stores', 'fleet_stores.id', '=', 'stock_movements.store_id')
            ->select('stock_movements.*')
            ->with(['store:id,store_code,name', 'sparePart:id,part_code,name,unit_of_measurement', 'createdBy:id,name'])
            ->when($accessibleBranchIds !== null, function ($q) use ($accessibleBranchIds): void {
                $q->where(function ($sub) use ($accessibleBranchIds): void {
                    $sub->whereNull('fleet_stores.branch_id')
                        ->orWhereIn('fleet_stores.branch_id', $accessibleBranchIds);
                });
            })
            ->when(isset($filters['store_id']) && filled($filters['store_id']), fn ($q) => $q->where('stock_movements.store_id', (string) $filters['store_id']))
            ->when(isset($filters['spare_part_id']) && filled($filters['spare_part_id']), fn ($q) => $q->where('stock_movements.spare_part_id', (string) $filters['spare_part_id']))
            ->when(isset($filters['transaction_type']) && filled($filters['transaction_type']), fn ($q) => $q->where('stock_movements.transaction_type', (string) $filters['transaction_type']))
            ->when(isset($filters['from_date']) && filled($filters['from_date']), fn ($q) => $q->whereDate('stock_movements.transaction_date', '>=', (string) $filters['from_date']))
            ->when(isset($filters['to_date']) && filled($filters['to_date']), fn ($q) => $q->whereDate('stock_movements.transaction_date', '<=', (string) $filters['to_date']))
            ->when(! empty($filters['consumption_only']), function ($q): void {
                $q->whereIn('stock_movements.transaction_type', [
                    StockTransactionType::JobCardIssue->value,
                    StockTransactionType::DirectMaintenanceIssue->value,
                    StockTransactionType::AssetInstallation->value,
                ]);
            })
            ->orderByDesc('stock_movements.transaction_date')
            ->orderByDesc('stock_movements.created_at');
    }

    public function getBalanceSnapshot(Company $company, FleetStore $store, SparePart $part): ?StoreStockBalance
    {
        return StoreStockBalance::query()
            ->where('company_id', $company->id)
            ->where('store_id', $store->id)
            ->where('spare_part_id', $part->id)
            ->first();
    }

    public function lockOrCreateBalance(Company $company, FleetStore $store, SparePart $part): StoreStockBalance
    {
        /** @var StoreStockBalance|null $locked */
        $locked = StoreStockBalance::query()
            ->where('store_id', $store->id)
            ->where('spare_part_id', $part->id)
            ->lockForUpdate()
            ->first();

        if ($locked !== null) {
            return $locked;
        }

        try {
            DB::transaction(static function () use ($company, $store, $part): void {
                StoreStockBalance::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'store_id' => $store->id,
                    'spare_part_id' => $part->id,
                    'physical_qty' => '0.000',
                    'reserved_qty' => '0.000',
                    'total_value' => '0.0000',
                    'weighted_avg_cost' => '0.000000',
                ]);
            });
        } catch (QueryException) {
            // Concurrent transaction won the initial insert; lock the winning row now.
        }

        /** @var StoreStockBalance $reloaded */
        $reloaded = StoreStockBalance::query()
            ->where('store_id', $store->id)
            ->where('spare_part_id', $part->id)
            ->lockForUpdate()
            ->firstOrFail();

        return $reloaded;
    }

    /**
     * @return numeric-string
     */
    public function normalizePositiveQty(SparePart $part, string $rawQuantity): string
    {
        $trimmed = trim($rawQuantity);
        if (! is_numeric($trimmed)) {
            throw ValidationException::withMessages(['quantity' => 'Quantity must be numeric.']);
        }

        $qty = FleetDecimal::scale($trimmed, 3);
        if (bccomp($qty, '0.000', 3) <= 0) {
            throw ValidationException::withMessages(['quantity' => 'Quantity must be greater than zero.']);
        }

        if (! $part->allows_fractional_qty || $part->part_classification->isSerialized()) {
            $integerPart = explode('.', $qty)[0];
            /** @var numeric-string $floorStr */
            $floorStr = "{$integerPart}.000";
            $fractional = bcsub($qty, $floorStr, 3);
            if (bccomp($fractional, '0.000', 3) !== 0) {
                throw ValidationException::withMessages([
                    'quantity' => "Whole integer quantities are required for [{$part->part_code}].",
                ]);
            }
        }

        return $qty;
    }

    /**
     * @return numeric-string
     */
    public function normalizeNonNegativeCost(string $rawCost): string
    {
        $trimmed = trim($rawCost);
        if (! is_numeric($trimmed)) {
            throw ValidationException::withMessages(['unit_cost' => 'Unit cost must be numeric.']);
        }

        $cost = FleetDecimal::scale($trimmed, 6);
        if (bccomp($cost, '0.000000', 6) === -1) {
            throw ValidationException::withMessages(['unit_cost' => 'Unit cost cannot be negative.']);
        }

        return $cost;
    }

    private function validateStoreAndPart(Company $company, FleetStore $store, SparePart $part): void
    {
        if ($store->company_id !== $company->id || ! $store->is_active) {
            throw ValidationException::withMessages(['store_id' => 'Selected store is inactive or does not belong to this company.']);
        }

        if ($part->company_id !== $company->id || ! $part->is_active) {
            throw ValidationException::withMessages(['spare_part_id' => 'Selected spare part is inactive or does not belong to this company.']);
        }
    }

    private function normalizeTransactionDate(Company $company, string $transactionDate): string
    {
        return $transactionDate !== ''
            ? CarbonImmutable::parse($transactionDate)->toDateString()
            : CompanyBusinessClock::today($company);
    }

    private function assertAuthoritativeDateUnderBalanceLock(
        Company $company,
        FleetStore $store,
        SparePart $part,
        string $day,
        StoreStockBalance $balance,
    ): void {
        try {
            $period = $this->accountingPeriods->periodForDate($company, $day);
            $this->accountingPeriods->assertOpenForPosting($period);
        } catch (AccountingDomainException $e) {
            throw ValidationException::withMessages(['transaction_date' => $e->getMessage()]);
        }

        if ($balance->last_transaction_date !== null) {
            $lastDay = CarbonImmutable::parse($balance->last_transaction_date)->toDateString();
            if ($day < $lastDay) {
                throw ValidationException::withMessages([
                    'transaction_date' => "Backdated stock movement ({$day}) cannot precede the last posted movement date ({$lastDay}) for [{$part->part_code}] in [{$store->name}].",
                ]);
            }
        }

        $laterMovementExists = StockMovement::query()
            ->where('company_id', $company->id)
            ->where('store_id', $store->id)
            ->where('spare_part_id', $part->id)
            ->whereDate('transaction_date', '>', $day)
            ->exists();

        if ($laterMovementExists) {
            throw ValidationException::withMessages([
                'transaction_date' => "Backdated stock movement ({$day}) cannot precede already-posted later movements for [{$part->part_code}] in [{$store->name}].",
            ]);
        }
    }

    private function assertReservationSourceBinding(StockReservation $reservation, string $sourceType, string $sourceId): void
    {
        $boundSourceTypes = [
            JobCard::class,
            'job_card',
            'maintenance',
            VehicleMaintenanceRecord::class,
        ];

        if (! in_array($sourceType, $boundSourceTypes, true)) {
            return;
        }

        if ($reservation->source_type !== $sourceType || $reservation->source_id !== $sourceId) {
            throw ValidationException::withMessages([
                'reservation_id' => 'Stock reservation does not belong to the same job card or maintenance source as this issue.',
            ]);
        }
    }
}
