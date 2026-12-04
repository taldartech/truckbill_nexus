<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branch\OwnFleetAssets;

use App\Domains\Company\CompanyAccessService;
use App\Domains\OwnFleetAssets\Inventory\FleetStoreService;
use App\Domains\OwnFleetAssets\Inventory\SparePartService;
use App\Domains\OwnFleetAssets\Inventory\StockAdjustmentService;
use App\Domains\OwnFleetAssets\Support\FleetDecimal;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FleetStore;
use App\Models\SparePart;
use App\Models\StockAdjustment;
use App\Models\StockAdjustmentItem;
use App\Models\StoreStockBalance;
use App\Models\User;
use App\Support\Time\CompanyBusinessClock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class StockAdjustmentController extends Controller
{
    use AuthorizesBranchPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer,
        private readonly StockAdjustmentService $adjustments,
        private readonly FleetStoreService $stores,
        private readonly SparePartService $spareParts,
    ) {}

    public function index(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanView($actor, $company, $branch);

        $filters = [
            'store_id' => $request->string('store_id')->toString(),
            'status' => $request->string('status')->toString(),
        ];

        $page = $this->adjustments->listAdjustments(
            $actor,
            $company,
            $branch,
            $filters,
            perPage: min(100, max(10, (int) $request->input('per_page', 25))),
        );

        $canAdjust = $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_INVENTORY_ADJUST, $company, $branch);
        $canViewAmounts = $this->authorizer->allowsCustomer($actor, PermissionCodes::PLATFORM_VIEW_FREIGHT, $company, $branch)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_EXPENSE_VIEW, $company, $branch);

        $stores = $this->stores->listAccessible($actor, $company, $branch, ['active_only' => true]);
        $parts = $this->spareParts->search($actor, $company, $branch, ['is_active' => true], perPage: 150);

        $balances = StoreStockBalance::query()
            ->where('company_id', $company->id)
            ->get(['store_id', 'spare_part_id', 'physical_qty', 'weighted_avg_cost'])
            ->map(static fn (StoreStockBalance $b): array => [
                'store_id' => $b->store_id,
                'spare_part_id' => $b->spare_part_id,
                'system_qty' => FleetDecimal::scale($b->physical_qty, 3),
                'avg_cost' => $canViewAmounts ? number_format((float) $b->weighted_avg_cost, 2, '.', '') : null,
            ])
            ->values()
            ->all();

        return Inertia::render('branch/fleet/inventory/stock-adjustments/index', [
            'company' => $this->companyPayload($company),
            'branch' => $this->branchPayload($branch),
            'today' => CompanyBusinessClock::today($company),
            'permissions' => [
                'can_adjust' => $canAdjust,
                'can_view_amounts' => $canViewAmounts,
            ],
            'filters' => $filters,
            'adjustments' => [
                'data' => collect($page->items())->map(fn (StockAdjustment $adj): array => [
                    'id' => $adj->id,
                    'adjustment_number' => $adj->adjustment_number,
                    'count_date' => $adj->count_date->toDateString(),
                    'status' => $adj->status,
                    'store_name' => $adj->store->name,
                    'reason' => $adj->reason,
                    'remarks' => $adj->remarks,
                    'items' => $adj->items->map(static fn (StockAdjustmentItem $item): array => [
                        'id' => $item->id,
                        'part_code' => $item->sparePart->part_code,
                        'part_name' => $item->sparePart->name,
                        'uom' => $item->sparePart->unit_of_measurement,
                        'system_qty' => FleetDecimal::scale($item->system_qty, 3),
                        'physical_qty' => FleetDecimal::scale($item->physical_qty, 3),
                        'variance_qty' => FleetDecimal::scale($item->variance_qty, 3),
                        'unit_cost' => $canViewAmounts ? number_format((float) $item->unit_cost_snapshot, 2, '.', '') : null,
                        'variance_value' => $canViewAmounts ? number_format((float) $item->variance_value, 2, '.', '') : null,
                    ])->values()->all(),
                    'links' => [
                        'reverse' => route('branch.fleet.stock-adjustments.reverse', ['adjustment' => $adj], absolute: false),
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
            'storeRoute' => route('branch.fleet.stock-adjustments.store', absolute: false),
        ]);
    }

    public function store(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_INVENTORY_ADJUST, $company, $branch)) {
            abort(403);
        }

        $validated = $request->validate([
            'store_id' => ['required', 'uuid'],
            'count_date' => ['required', 'date'],
            'reason' => ['required', 'string', 'max:180'],
            'remarks' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.spare_part_id' => ['required', 'uuid'],
            'items.*.physical_qty' => ['required', 'numeric', 'min:0'],
            'items.*.unit_cost' => ['nullable', 'numeric', 'min:0'],
        ]);

        $this->adjustments->postCountAdjustment($actor, $company, $branch, $validated);

        return back()->with('success', 'Physical stock adjustment posted.');
    }

    public function reverse(Request $request, StockAdjustment $adjustment, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_INVENTORY_ADJUST, $company, $branch)) {
            abort(403);
        }

        if ($adjustment->company_id !== $company->id) {
            abort(404);
        }

        $validated = $request->validate([
            'remark' => ['required', 'string', 'max:500'],
        ]);

        $this->adjustments->reverse($actor, $company, $branch, $adjustment, (string) $validated['remark']);

        return back()->with('success', 'Stock adjustment reversed.');
    }

    private function assertCanView(User $actor, Company $company, Branch $branch): void
    {
        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_INVENTORY_VIEW, $company, $branch)
            && ! $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_INVENTORY_ADJUST, $company, $branch)) {
            abort(403);
        }
    }
}
