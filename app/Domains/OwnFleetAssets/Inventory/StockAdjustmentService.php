<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Inventory;

use App\Domains\Master\Support\MasterAccess;
use App\Domains\Numbering\Enums\DocumentNumberType;
use App\Domains\OwnFleetAssets\Accounting\FleetAssetAccountingPoster;
use App\Domains\OwnFleetAssets\Enums\StockTransactionType;
use App\Domains\OwnFleetAssets\Support\FleetAssetAccess;
use App\Domains\OwnFleetAssets\Support\FleetDecimal;
use App\Domains\OwnFleetAssets\Support\FleetDocumentNumberGenerator;
use App\Domains\Rbac\PermissionCodes;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FleetStore;
use App\Models\SparePart;
use App\Models\StockAdjustment;
use App\Models\StockAdjustmentItem;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Time\CompanyBusinessClock;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class StockAdjustmentService
{
    public function __construct(
        private readonly FleetAssetAccess $fleetAccess = new FleetAssetAccess,
        private readonly MasterAccess $masterAccess = new MasterAccess,
        private readonly StockLedgerService $ledger = new StockLedgerService,
        private readonly FleetDocumentNumberGenerator $numbers = new FleetDocumentNumberGenerator,
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly FleetAssetAccountingPoster $accounting = new FleetAssetAccountingPoster,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, StockAdjustment>
     */
    public function listAdjustments(User $actor, Company $company, ?Branch $branch = null, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_INVENTORY_VIEW,
            'spare_parts_inventory',
        );

        return $this->adjustmentsQuery($actor, $company, $filters)
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<StockAdjustment>
     */
    public function adjustmentsQuery(User $actor, Company $company, array $filters = []): Builder
    {
        $accessibleBranchIds = $this->fleetAccess->accessibleBranchIds($actor, $company);

        return StockAdjustment::query()
            ->where('company_id', $company->id)
            ->with(['store:id,store_code,name,branch_id', 'items.sparePart:id,part_code,name,unit_of_measurement'])
            ->when($accessibleBranchIds !== null, function ($q) use ($accessibleBranchIds): void {
                $q->where(function ($outer) use ($accessibleBranchIds): void {
                    $outer->whereNull('branch_id')->orWhereIn('branch_id', $accessibleBranchIds)
                        ->orWhereHas('store', function ($store) use ($accessibleBranchIds): void {
                            $store->whereNull('branch_id')->orWhereIn('branch_id', $accessibleBranchIds);
                        });
                });
            })
            ->when(isset($filters['store_id']) && filled($filters['store_id']), fn ($q) => $q->where('store_id', (string) $filters['store_id']))
            ->when(isset($filters['status']) && filled($filters['status']), fn ($q) => $q->where('status', (string) $filters['status']))
            ->orderByDesc('count_date')
            ->orderByDesc('created_at');
    }

    /**
     * Post a physical stock verification adjustment without directly overwriting balances (§81).
     *
     * @param  array<string, mixed>  $payload
     */
    public function postCountAdjustment(User $actor, Company $company, ?Branch $branch, array $payload): StockAdjustment
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_INVENTORY_ADJUST,
            'spare_parts_inventory',
            requireMutation: true,
        );

        /** @var FleetStore|null $store */
        $store = FleetStore::query()->where('company_id', $company->id)->find((string) ($payload['store_id'] ?? ''));
        if ($store === null) {
            throw ValidationException::withMessages(['store_id' => 'Valid store is required.']);
        }
        $this->fleetAccess->assertStoreAccessible($actor, $company, $resolvedBranch, $store);

        $reason = trim((string) ($payload['reason'] ?? ''));
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Adjustment reason is required.']);
        }

        $rawLines = $payload['items'] ?? [];
        if (! is_array($rawLines) || $rawLines === []) {
            throw ValidationException::withMessages(['items' => 'At least one item count is required.']);
        }

        $countDate = filled($payload['count_date'] ?? null)
            ? (string) $payload['count_date']
            : CompanyBusinessClock::today($company);

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $resolvedBranch, $store, $countDate, $reason, $rawLines, $payload): StockAdjustment {
            return $this->auditedTransaction->run(function () use ($actor, $company, $resolvedBranch, $store, $countDate, $reason, $rawLines, $payload): StockAdjustment {
                $adjNumber = $this->numbers->next(
                    $company->id,
                    DocumentNumberType::StockAdjustment,
                    documentDate: $countDate,
                );
                $adjustment = StockAdjustment::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'branch_id' => $resolvedBranch->id,
                    'store_id' => $store->id,
                    'adjustment_number' => $adjNumber,
                    'count_date' => $countDate,
                    'status' => 'posted',
                    'reason' => $reason,
                    'remarks' => filled($payload['remarks'] ?? null) ? trim((string) $payload['remarks']) : null,
                    'created_by_user_id' => (int) $actor->id,
                ]);

                foreach ($rawLines as $line) {
                    if (! is_array($line)) {
                        continue;
                    }

                    /** @var SparePart|null $part */
                    $part = SparePart::query()->where('company_id', $company->id)->find((string) ($line['spare_part_id'] ?? ''));
                    if ($part === null) {
                        throw ValidationException::withMessages(['items' => 'Invalid spare part in adjustment lines.']);
                    }

                    $balance = $this->ledger->lockOrCreateBalance($company, $store, $part);
                    $systemQty = FleetDecimal::scale($balance->physical_qty, 3);

                    $rawPhysical = $line['physical_qty'] ?? '';
                    if (! is_numeric($rawPhysical) || (float) $rawPhysical < 0) {
                        throw ValidationException::withMessages(['items' => 'Physical quantity must be zero or greater.']);
                    }
                    $physicalQty = FleetDecimal::scale($rawPhysical, 3);

                    if (! $part->allows_fractional_qty || $part->part_classification->isSerialized()) {
                        $integerPart = explode('.', $physicalQty)[0];
                        /** @var numeric-string $floorStr */
                        $floorStr = "{$integerPart}.000";
                        if (bccomp(bcsub($physicalQty, $floorStr, 3), '0.000', 3) !== 0) {
                            throw ValidationException::withMessages(['items' => "Whole integer quantity required for [{$part->part_code}]."]);
                        }
                    }

                    $varianceQty = bcsub($physicalQty, $systemQty, 3);
                    $cmp = bccomp($varianceQty, '0.000', 3);

                    if ($cmp === 0) {
                        StockAdjustmentItem::query()->create([
                            'id' => (string) Str::uuid(),
                            'stock_adjustment_id' => $adjustment->id,
                            'spare_part_id' => $part->id,
                            'system_qty' => $systemQty,
                            'physical_qty' => $physicalQty,
                            'variance_qty' => '0.000',
                            'unit_cost_snapshot' => (string) $balance->weighted_avg_cost,
                            'variance_value' => '0.0000',
                        ]);

                        continue;
                    }

                    if ($cmp === 1) {
                        $unitCost = filled($line['unit_cost'] ?? null)
                            ? $this->ledger->normalizeNonNegativeCost((string) $line['unit_cost'])
                            : FleetDecimal::scale($balance->weighted_avg_cost, 6);

                        $movement = $this->ledger->postInbound(
                            actor: $actor,
                            company: $company,
                            branch: $resolvedBranch,
                            store: $store,
                            part: $part,
                            transactionType: StockTransactionType::StockAdjustmentIncrease,
                            quantity: $varianceQty,
                            unitCost: $unitCost,
                            transactionDate: $countDate,
                            sourceType: 'stock_adjustment',
                            sourceId: $adjustment->id,
                            sourceDocumentNumber: $adjNumber,
                            remarks: "Stock count increase ({$reason})",
                        );
                        $this->accounting->postStockAdjustmentIncrease($movement, $actor);

                        $varValue = (string) $movement->total_value;
                        $unitSnap = (string) $movement->unit_cost;
                    } else {
                        $decreaseQty = ltrim($varianceQty, '-');
                        $movement = $this->ledger->postOutbound(
                            actor: $actor,
                            company: $company,
                            branch: $resolvedBranch,
                            store: $store,
                            part: $part,
                            transactionType: StockTransactionType::StockAdjustmentDecrease,
                            quantity: $decreaseQty,
                            transactionDate: $countDate,
                            sourceType: 'stock_adjustment',
                            sourceId: $adjustment->id,
                            sourceDocumentNumber: $adjNumber,
                            remarks: "Stock count decrease ({$reason})",
                        );
                        $this->accounting->postStockConsumption($movement, $actor);

                        $varValue = '-'.(string) $movement->total_value;
                        $unitSnap = (string) $movement->unit_cost;
                    }

                    StockAdjustmentItem::query()->create([
                        'id' => (string) Str::uuid(),
                        'stock_adjustment_id' => $adjustment->id,
                        'spare_part_id' => $part->id,
                        'system_qty' => $systemQty,
                        'physical_qty' => $physicalQty,
                        'variance_qty' => $varianceQty,
                        'unit_cost_snapshot' => $unitSnap,
                        'variance_value' => $varValue,
                    ]);
                }

                $this->audit->write(
                    action: AuditAction::Created,
                    subjectType: StockAdjustment::class,
                    subjectId: $adjustment->id,
                    remark: "Posted physical stock adjustment {$adjNumber}: {$reason}",
                    before: null,
                    after: $adjustment->toArray(),
                );

                return $adjustment->fresh(['store', 'items.sparePart']) ?? $adjustment;
            });
        });
    }

    /**
     * Reverse a previously posted stock adjustment cleanly (§142).
     */
    public function reverse(User $actor, Company $company, ?Branch $branch, StockAdjustment $adjustment, string $remark): StockAdjustment
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_INVENTORY_ADJUST,
            'spare_parts_inventory',
            requireMutation: true,
        );

        if ($adjustment->company_id !== $company->id) {
            throw ValidationException::withMessages(['adjustment' => 'Stock adjustment does not belong to this company.']);
        }

        if (trim($remark) === '') {
            throw ValidationException::withMessages(['remark' => 'Mandatory remarks are required to reverse an adjustment.']);
        }

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $resolvedBranch, $adjustment, $remark): StockAdjustment {
            return DB::transaction(function () use ($actor, $company, $resolvedBranch, $adjustment, $remark): StockAdjustment {
                /** @var StockAdjustment $locked */
                $locked = StockAdjustment::query()->with(['store', 'items.sparePart'])->lockForUpdate()->findOrFail($adjustment->id);
                if ($locked->status === 'reversed') {
                    throw ValidationException::withMessages(['adjustment' => 'This stock adjustment has already been reversed.']);
                }

                /** @var FleetStore $store */
                $store = FleetStore::query()->findOrFail($locked->store_id);
                $this->fleetAccess->assertStoreAccessible($actor, $company, $resolvedBranch, $store);

                $today = CompanyBusinessClock::today($company);

                $origMovements = StockMovement::query()
                    ->where('company_id', $company->id)
                    ->where('source_type', 'stock_adjustment')
                    ->where('source_id', $locked->id)
                    ->get();

                foreach ($origMovements as $orig) {
                    /** @var SparePart $part */
                    $part = SparePart::query()->findOrFail($orig->spare_part_id);
                    $qtyIn = FleetDecimal::scale($orig->qty_in, 3);
                    $qtyOut = FleetDecimal::scale($orig->qty_out, 3);

                    if (bccomp($qtyIn, '0.000', 3) === 1) {
                        $this->ledger->postOutbound(
                            actor: $actor,
                            company: $company,
                            branch: $resolvedBranch,
                            store: $store,
                            part: $part,
                            transactionType: StockTransactionType::Reversal,
                            quantity: $qtyIn,
                            transactionDate: $today,
                            sourceType: 'stock_adjustment_reversal',
                            sourceId: $locked->id,
                            sourceDocumentNumber: $locked->adjustment_number,
                            remarks: "Reversal of {$locked->adjustment_number}: {$remark}",
                            explicitUnitCost: (string) $orig->unit_cost,
                            reversedMovementId: $orig->id,
                        );
                    } elseif (bccomp($qtyOut, '0.000', 3) === 1) {
                        $this->ledger->postInbound(
                            actor: $actor,
                            company: $company,
                            branch: $resolvedBranch,
                            store: $store,
                            part: $part,
                            transactionType: StockTransactionType::Reversal,
                            quantity: $qtyOut,
                            unitCost: (string) $orig->unit_cost,
                            transactionDate: $today,
                            sourceType: 'stock_adjustment_reversal',
                            sourceId: $locked->id,
                            sourceDocumentNumber: $locked->adjustment_number,
                            remarks: "Reversal of {$locked->adjustment_number}: {$remark}",
                            reversedMovementId: $orig->id,
                        );
                    }
                }

                $old = $locked->toArray();
                $locked->status = 'reversed';
                $locked->remarks = trim($remark);
                $locked->save();

                $this->audit->write(
                    action: AuditAction::Updated,
                    subjectType: StockAdjustment::class,
                    subjectId: $locked->id,
                    remark: $remark,
                    before: $old,
                    after: $locked->toArray(),
                );

                return $locked->fresh(['store', 'items.sparePart']) ?? $locked;
            });
        });
    }
}
