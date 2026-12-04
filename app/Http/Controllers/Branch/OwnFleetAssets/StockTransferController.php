<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branch\OwnFleetAssets;

use App\Domains\Company\CompanyAccessService;
use App\Domains\OwnFleetAssets\Enums\StockTransferStatus;
use App\Domains\OwnFleetAssets\Inventory\FleetStoreService;
use App\Domains\OwnFleetAssets\Inventory\SparePartService;
use App\Domains\OwnFleetAssets\Inventory\StockTransferService;
use App\Domains\OwnFleetAssets\Support\FleetDecimal;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FleetStore;
use App\Models\SparePart;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\StoreStockBalance;
use App\Models\User;
use App\Support\Time\CompanyBusinessClock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class StockTransferController extends Controller
{
    use AuthorizesBranchPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer,
        private readonly StockTransferService $transfers,
        private readonly FleetStoreService $stores,
        private readonly SparePartService $spareParts,
    ) {}

    public function index(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanView($actor, $company, $branch);

        $filters = [
            'status' => $request->string('status')->toString(),
            'store_id' => $request->string('store_id')->toString(),
        ];

        $page = $this->transfers->listTransfers(
            $actor,
            $company,
            $branch,
            $filters,
            perPage: min(100, max(10, (int) $request->input('per_page', 25))),
        );

        $canTransfer = $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_INVENTORY_TRANSFER, $company, $branch);
        $canViewAmounts = $this->authorizer->allowsCustomer($actor, PermissionCodes::PLATFORM_VIEW_FREIGHT, $company, $branch)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_EXPENSE_VIEW, $company, $branch);

        $stores = $this->stores->listAccessible($actor, $company, $branch, ['active_only' => true]);
        $parts = $this->spareParts->search($actor, $company, $branch, ['is_active' => true], perPage: 150);

        $balances = StoreStockBalance::query()
            ->where('company_id', $company->id)
            ->where('physical_qty', '>', 0)
            ->get(['store_id', 'spare_part_id', 'physical_qty', 'reserved_qty', 'weighted_avg_cost'])
            ->map(fn (StoreStockBalance $b): array => [
                'store_id' => $b->store_id,
                'spare_part_id' => $b->spare_part_id,
                'available_qty' => $b->availableQty(),
                'avg_cost' => $canViewAmounts ? number_format((float) $b->weighted_avg_cost, 2, '.', '') : null,
            ])
            ->values()
            ->all();

        return Inertia::render('branch/fleet/inventory/stock-transfers/index', [
            'company' => $this->companyPayload($company),
            'branch' => $this->branchPayload($branch),
            'today' => CompanyBusinessClock::today($company),
            'permissions' => [
                'can_transfer' => $canTransfer,
                'can_view_amounts' => $canViewAmounts,
            ],
            'filters' => $filters,
            'transfers' => [
                'data' => collect($page->items())->map(fn (StockTransfer $t): array => [
                    'id' => $t->id,
                    'transfer_number' => $t->transfer_number,
                    'transfer_date' => $t->transfer_date->toDateString(),
                    'status' => $t->status->value,
                    'status_label' => $t->status->label(),
                    'source_store_name' => $t->sourceStore->name,
                    'destination_store_name' => $t->destinationStore->name,
                    'dispatched_at' => $t->dispatched_at?->toIso8601String(),
                    'received_at' => $t->received_at?->toIso8601String(),
                    'dispatch_remarks' => $t->dispatch_remarks,
                    'receipt_remarks' => $t->receipt_remarks,
                    'items' => $t->items->map(static fn (StockTransferItem $item): array => [
                        'id' => $item->id,
                        'part_code' => $item->sparePart->part_code,
                        'part_name' => $item->sparePart->name,
                        'uom' => $item->sparePart->unit_of_measurement,
                        'quantity' => FleetDecimal::scale($item->quantity, 3),
                        'received_quantity' => FleetDecimal::scale($item->received_quantity, 3),
                        'unit_cost' => $canViewAmounts ? number_format((float) $item->unit_cost_snapshot, 2, '.', '') : null,
                        'total_value' => $canViewAmounts ? number_format((float) $item->total_value_snapshot, 2, '.', '') : null,
                    ])->values()->all(),
                    'links' => [
                        'receive' => route('branch.fleet.stock-transfers.receive', ['transfer' => $t], absolute: false),
                        'cancel' => route('branch.fleet.stock-transfers.cancel', ['transfer' => $t], absolute: false),
                    ],
                ])->values()->all(),
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'total' => $page->total(),
                    'per_page' => $page->perPage(),
                ],
            ],
            'stores' => $stores->map(static fn (FleetStore $s): array => [
                'id' => $s->id,
                'store_code' => $s->store_code,
                'name' => $s->name,
            ])->values()->all(),
            'parts' => collect($parts->items())->map(static fn (SparePart $p): array => [
                'id' => $p->id,
                'part_code' => $p->part_code,
                'name' => $p->name,
                'unit_of_measurement' => $p->unit_of_measurement,
            ])->values()->all(),
            'balances' => $balances,
            'statusOptions' => array_map(
                static fn (StockTransferStatus $s): array => ['value' => $s->value, 'label' => $s->label()],
                StockTransferStatus::cases(),
            ),
            'storeRoute' => route('branch.fleet.stock-transfers.store', absolute: false),
        ]);
    }

    public function store(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_INVENTORY_TRANSFER, $company, $branch)) {
            abort(403);
        }

        $validated = $request->validate([
            'source_store_id' => ['required', 'uuid'],
            'destination_store_id' => ['required', 'uuid', 'different:source_store_id'],
            'transfer_date' => ['required', 'date'],
            'dispatch_remarks' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.spare_part_id' => ['required', 'uuid'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
        ]);

        $this->transfers->dispatch($actor, $company, $branch, $validated);

        return back()->with('success', 'Stock transfer dispatched.');
    }

    public function receive(Request $request, StockTransfer $transfer, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_INVENTORY_TRANSFER, $company, $branch)) {
            abort(403);
        }

        if ($transfer->company_id !== $company->id) {
            abort(404);
        }

        $validated = $request->validate([
            'receipt_date' => ['nullable', 'date'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        $this->transfers->receive(
            $actor,
            $company,
            $branch,
            $transfer,
            $validated['receipt_date'] ?? null,
            $validated['remarks'] ?? null,
        );

        return back()->with('success', 'Stock transfer received into destination store.');
    }

    public function cancel(Request $request, StockTransfer $transfer, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_INVENTORY_TRANSFER, $company, $branch)) {
            abort(403);
        }

        if ($transfer->company_id !== $company->id) {
            abort(404);
        }

        $validated = $request->validate([
            'remark' => ['required', 'string', 'max:500'],
        ]);

        $this->transfers->cancelDispatch($actor, $company, $branch, $transfer, (string) $validated['remark']);

        return back()->with('success', 'Stock transfer cancelled and stock restored to source store.');
    }

    private function assertCanView(User $actor, Company $company, Branch $branch): void
    {
        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_INVENTORY_VIEW, $company, $branch)
            && ! $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_INVENTORY_TRANSFER, $company, $branch)) {
            abort(403);
        }
    }
}
