<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Inventory;

use App\Domains\Master\Support\MasterAccess;
use App\Domains\Numbering\Enums\DocumentNumberType;
use App\Domains\OwnFleetAssets\Enums\StockTransactionType;
use App\Domains\OwnFleetAssets\Enums\StockTransferStatus;
use App\Domains\OwnFleetAssets\Support\FleetAssetAccess;
use App\Domains\OwnFleetAssets\Support\FleetDocumentNumberGenerator;
use App\Domains\Rbac\PermissionCodes;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FleetStore;
use App\Models\SparePart;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class StockTransferService
{
    public function __construct(
        private readonly FleetAssetAccess $fleetAccess = new FleetAssetAccess,
        private readonly MasterAccess $masterAccess = new MasterAccess,
        private readonly StockLedgerService $ledger = new StockLedgerService,
        private readonly FleetDocumentNumberGenerator $numbers = new FleetDocumentNumberGenerator,
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, StockTransfer>
     */
    public function listTransfers(User $actor, Company $company, ?Branch $branch = null, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_INVENTORY_VIEW,
            'spare_parts_inventory',
        );

        return $this->transfersQuery($actor, $company, $filters)
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<StockTransfer>
     */
    public function transfersQuery(User $actor, Company $company, array $filters = []): Builder
    {
        $accessible = $this->fleetAccess->accessibleBranchIds($actor, $company);

        return StockTransfer::query()
            ->where('company_id', $company->id)
            ->with([
                'sourceStore:id,store_code,name,branch_id',
                'destinationStore:id,store_code,name,branch_id',
                'items.sparePart:id,part_code,name,unit_of_measurement',
            ])
            ->when($accessible !== null, function ($q) use ($accessible): void {
                $q->where(function ($outer) use ($accessible): void {
                    $outer->whereHas('sourceStore', function ($store) use ($accessible): void {
                        $store->whereNull('branch_id')->orWhereIn('branch_id', $accessible);
                    })->orWhereHas('destinationStore', function ($store) use ($accessible): void {
                        $store->whereNull('branch_id')->orWhereIn('branch_id', $accessible);
                    });
                });
            })
            ->when(isset($filters['status']) && filled($filters['status']), fn ($q) => $q->where('status', (string) $filters['status']))
            ->when(isset($filters['store_id']) && filled($filters['store_id']), function ($q) use ($filters): void {
                $sid = (string) $filters['store_id'];
                $q->where(fn ($sub) => $sub->where('source_store_id', $sid)->orWhere('destination_store_id', $sid));
            })
            ->orderByDesc('transfer_date')
            ->orderByDesc('created_at');
    }

    /**
     * Dispatch stock from source store into in-transit state (§80).
     *
     * @param  array<string, mixed>  $payload
     */
    public function dispatch(User $actor, Company $company, ?Branch $branch, array $payload): StockTransfer
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_INVENTORY_TRANSFER,
            'spare_parts_inventory',
            requireMutation: true,
        );

        /** @var FleetStore|null $sourceStore */
        $sourceStore = FleetStore::query()->where('company_id', $company->id)->find((string) ($payload['source_store_id'] ?? ''));
        /** @var FleetStore|null $destStore */
        $destStore = FleetStore::query()->where('company_id', $company->id)->find((string) ($payload['destination_store_id'] ?? ''));

        if ($sourceStore === null || $destStore === null) {
            throw ValidationException::withMessages(['destination_store_id' => 'Valid source and destination stores are required.']);
        }

        if ($sourceStore->id === $destStore->id) {
            throw ValidationException::withMessages(['destination_store_id' => 'Source and destination stores must be different.']);
        }

        $this->fleetAccess->assertStorePermission(
            $actor,
            $company,
            $resolvedBranch,
            $sourceStore,
            PermissionCodes::FLEET_INVENTORY_TRANSFER,
        );
        $this->fleetAccess->assertStorePermission(
            $actor,
            $company,
            $resolvedBranch,
            $destStore,
            PermissionCodes::FLEET_INVENTORY_TRANSFER,
        );

        $lines = $payload['items'] ?? [];
        if (! is_array($lines) || $lines === []) {
            throw ValidationException::withMessages(['items' => 'At least one item is required for stock transfer.']);
        }

        $transferDate = filled($payload['transfer_date'] ?? null)
            ? (string) $payload['transfer_date']
            : CompanyBusinessClock::today($company);

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $resolvedBranch, $sourceStore, $destStore, $transferDate, $lines, $payload): StockTransfer {
            return $this->auditedTransaction->run(function () use ($actor, $company, $resolvedBranch, $sourceStore, $destStore, $transferDate, $lines, $payload): StockTransfer {
                $transferNumber = $this->numbers->next(
                    $company->id,
                    DocumentNumberType::StockTransfer,
                    documentDate: $transferDate,
                );
                $transfer = StockTransfer::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'transfer_number' => $transferNumber,
                    'source_store_id' => $sourceStore->id,
                    'destination_store_id' => $destStore->id,
                    'transfer_date' => $transferDate,
                    'status' => StockTransferStatus::Dispatched->value,
                    'dispatched_at' => now(),
                    'dispatched_by_user_id' => (int) $actor->id,
                    'dispatch_remarks' => isset($payload['dispatch_remarks']) && filled($payload['dispatch_remarks'])
                        ? trim((string) $payload['dispatch_remarks'])
                        : null,
                ]);

                foreach ($lines as $line) {
                    /** @var SparePart|null $part */
                    $part = SparePart::query()->where('company_id', $company->id)->find($line['spare_part_id'] ?? '');
                    if ($part === null) {
                        throw ValidationException::withMessages(['items' => 'Invalid spare part in transfer lines.']);
                    }

                    $movement = $this->ledger->postOutbound(
                        actor: $actor,
                        company: $company,
                        branch: $resolvedBranch,
                        store: $sourceStore,
                        part: $part,
                        transactionType: StockTransactionType::StoreTransferOut,
                        quantity: (string) ($line['quantity'] ?? '0'),
                        transactionDate: $transferDate,
                        sourceType: 'stock_transfer',
                        sourceId: $transfer->id,
                        sourceDocumentNumber: $transferNumber,
                        remarks: "Transferred out to [{$destStore->store_code}] {$destStore->name}",
                    );

                    StockTransferItem::query()->create([
                        'id' => (string) Str::uuid(),
                        'stock_transfer_id' => $transfer->id,
                        'spare_part_id' => $part->id,
                        'quantity' => $movement->qty_out,
                        'received_quantity' => '0.000',
                        'unit_cost_snapshot' => $movement->unit_cost,
                        'total_value_snapshot' => $movement->total_value,
                    ]);
                }

                $this->audit->write(
                    action: AuditAction::Created,
                    subjectType: StockTransfer::class,
                    subjectId: $transfer->id,
                    remark: "Dispatched stock transfer {$transferNumber}",
                    before: null,
                    after: $transfer->toArray(),
                );

                return $transfer->fresh(['sourceStore', 'destinationStore', 'items.sparePart']) ?? $transfer;
            });
        });
    }

    /**
     * Atomically receive an in-transit transfer into destination store preserving valuation & preventing duplicate receipt (§80, §95).
     */
    public function receive(User $actor, Company $company, ?Branch $branch, StockTransfer $transfer, ?string $receiptDate = null, ?string $remarks = null): StockTransfer
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_INVENTORY_TRANSFER,
            'spare_parts_inventory',
            requireMutation: true,
        );

        if ($transfer->company_id !== $company->id) {
            throw ValidationException::withMessages(['transfer' => 'Stock transfer does not belong to this company.']);
        }

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $resolvedBranch, $transfer, $receiptDate, $remarks): StockTransfer {
            return DB::transaction(function () use ($actor, $company, $resolvedBranch, $transfer, $receiptDate, $remarks): StockTransfer {
                /** @var StockTransfer $locked */
                $locked = StockTransfer::query()->with(['sourceStore', 'destinationStore', 'items.sparePart'])->lockForUpdate()->findOrFail($transfer->id);

                if ($locked->status !== StockTransferStatus::Dispatched) {
                    throw ValidationException::withMessages([
                        'transfer' => "Transfer [{$locked->transfer_number}] is already [{$locked->status->label()}] and cannot be received again.",
                    ]);
                }

                /** @var FleetStore $destStore */
                $destStore = FleetStore::query()->findOrFail($locked->destination_store_id);
                $this->fleetAccess->assertStorePermission(
                    $actor,
                    $company,
                    $resolvedBranch,
                    $destStore,
                    PermissionCodes::FLEET_INVENTORY_TRANSFER,
                );

                $day = $receiptDate !== null && $receiptDate !== ''
                    ? CarbonImmutable::parse($receiptDate)->toDateString()
                    : CompanyBusinessClock::today($company);

                $dispatchDay = CarbonImmutable::parse($locked->transfer_date)->toDateString();
                if ($day < $dispatchDay) {
                    throw ValidationException::withMessages([
                        'receipt_date' => "Transfer receipt date ({$day}) cannot precede dispatch date ({$dispatchDay}).",
                    ]);
                }

                foreach ($locked->items as $item) {
                    /** @var SparePart $part */
                    $part = SparePart::query()->findOrFail($item->spare_part_id);
                    $this->ledger->postInbound(
                        actor: $actor,
                        company: $company,
                        branch: $resolvedBranch,
                        store: $destStore,
                        part: $part,
                        transactionType: StockTransactionType::StoreTransferIn,
                        quantity: (string) $item->quantity,
                        unitCost: (string) $item->unit_cost_snapshot,
                        transactionDate: $day,
                        sourceType: 'stock_transfer',
                        sourceId: $locked->id,
                        sourceDocumentNumber: $locked->transfer_number,
                        remarks: "Received transfer from [{$locked->sourceStore->store_code}] {$locked->sourceStore->name}",
                        explicitLineTotal: (string) $item->total_value_snapshot,
                    );

                    $item->received_quantity = $item->quantity;
                    $item->save();
                }

                $old = $locked->toArray();
                $locked->status = StockTransferStatus::Received;
                $locked->received_at = now();
                $locked->received_by_user_id = (int) $actor->id;
                $locked->receipt_remarks = $remarks !== null && trim($remarks) !== '' ? trim($remarks) : null;
                $locked->save();

                $this->audit->write(
                    action: AuditAction::Updated,
                    subjectType: StockTransfer::class,
                    subjectId: $locked->id,
                    remark: $remarks ?? "Received stock transfer {$locked->transfer_number}",
                    before: $old,
                    after: $locked->toArray(),
                );

                return $locked->fresh(['sourceStore', 'destinationStore', 'items.sparePart']) ?? $locked;
            });
        });
    }

    /**
     * Cancel an unreceived in-transit transfer and return stock back to source store at original cost snapshot (§80, §142).
     */
    public function cancelDispatch(User $actor, Company $company, ?Branch $branch, StockTransfer $transfer, string $remark): StockTransfer
    {
        $resolvedBranch = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_INVENTORY_TRANSFER,
            'spare_parts_inventory',
            requireMutation: true,
        );

        if ($transfer->company_id !== $company->id) {
            throw ValidationException::withMessages(['transfer' => 'Stock transfer does not belong to this company.']);
        }

        if (trim($remark) === '') {
            throw ValidationException::withMessages(['remark' => 'Mandatory remarks are required to cancel a transfer.']);
        }

        return $this->masterAccess->withTenant($actor, $company, $resolvedBranch, function () use ($actor, $company, $resolvedBranch, $transfer, $remark): StockTransfer {
            return DB::transaction(function () use ($actor, $company, $resolvedBranch, $transfer, $remark): StockTransfer {
                /** @var StockTransfer $locked */
                $locked = StockTransfer::query()->with(['sourceStore', 'items.sparePart'])->lockForUpdate()->findOrFail($transfer->id);
                if ($locked->status !== StockTransferStatus::Dispatched) {
                    throw ValidationException::withMessages([
                        'transfer' => "Only in-transit transfers can be cancelled; current status is [{$locked->status->label()}].",
                    ]);
                }

                /** @var FleetStore $sourceStore */
                $sourceStore = FleetStore::query()->findOrFail($locked->source_store_id);
                $this->fleetAccess->assertStorePermission(
                    $actor,
                    $company,
                    $resolvedBranch,
                    $sourceStore,
                    PermissionCodes::FLEET_INVENTORY_TRANSFER,
                );
                $day = CompanyBusinessClock::today($company);

                foreach ($locked->items as $item) {
                    /** @var SparePart $part */
                    $part = SparePart::query()->findOrFail($item->spare_part_id);
                    $this->ledger->postInbound(
                        actor: $actor,
                        company: $company,
                        branch: $resolvedBranch,
                        store: $sourceStore,
                        part: $part,
                        transactionType: StockTransactionType::Reversal,
                        quantity: (string) $item->quantity,
                        unitCost: (string) $item->unit_cost_snapshot,
                        transactionDate: $day,
                        sourceType: 'stock_transfer_cancel',
                        sourceId: $locked->id,
                        sourceDocumentNumber: $locked->transfer_number,
                        remarks: "Cancelled in-transit transfer {$locked->transfer_number}: {$remark}",
                    );
                }

                $old = $locked->toArray();
                $locked->status = StockTransferStatus::Cancelled;
                $locked->receipt_remarks = trim($remark);
                $locked->save();

                $this->audit->write(
                    action: AuditAction::Updated,
                    subjectType: StockTransfer::class,
                    subjectId: $locked->id,
                    remark: $remark,
                    before: $old,
                    after: $locked->toArray(),
                );

                return $locked->fresh(['sourceStore', 'destinationStore', 'items.sparePart']) ?? $locked;
            });
        });
    }
}
