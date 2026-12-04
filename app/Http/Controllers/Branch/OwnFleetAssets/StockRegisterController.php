<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branch\OwnFleetAssets;

use App\Domains\Accounting\Reporting\AccountingReportExporter;
use App\Domains\Company\CompanyAccessService;
use App\Domains\OwnFleetAssets\Enums\StockTransactionType;
use App\Domains\OwnFleetAssets\Inventory\FleetStoreService;
use App\Domains\OwnFleetAssets\Inventory\SparePartService;
use App\Domains\OwnFleetAssets\Inventory\StockLedgerService;
use App\Domains\OwnFleetAssets\Support\FleetDecimal;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FleetStore;
use App\Models\SparePart;
use App\Models\StockMovement;
use App\Models\StoreStockBalance;
use App\Models\User;
use App\Support\Time\CompanyBusinessClock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class StockRegisterController extends Controller
{
    use AuthorizesBranchPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer,
        private readonly StockLedgerService $ledger,
        private readonly FleetStoreService $stores,
        private readonly SparePartService $spareParts,
        private readonly AccountingReportExporter $exporter,
    ) {}

    public function index(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanView($actor, $company, $branch);

        $filters = [
            'search' => $request->string('search')->toString(),
            'store_id' => $request->string('store_id')->toString(),
            'category' => $request->string('category')->toString(),
            'availability' => $request->string('availability')->toString(),
            'low_stock' => $request->boolean('low_stock'),
            'from_date' => $request->string('from_date')->toString(),
            'to_date' => $request->string('to_date')->toString(),
        ];

        $page = $this->ledger->stockRegister(
            $actor,
            $company,
            $branch,
            $filters,
            perPage: min(100, max(10, (int) $request->input('per_page', 25))),
        );

        $movementsPage = $this->ledger->movementHistory(
            $actor,
            $company,
            $branch,
            [
                'store_id' => $filters['store_id'],
                'from_date' => $filters['from_date'],
                'to_date' => $filters['to_date'],
            ],
            perPage: 20,
        );

        $canViewAmounts = $this->canViewAmounts($actor, $company, $branch);
        $canAdjust = $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_INVENTORY_ADJUST, $company, $branch);
        $canExport = $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_REPORT_EXPORT, $company, $branch);

        $reconciliation = $this->ledger->reconcileStockLedger(
            $company,
            $filters['store_id'] !== '' ? $filters['store_id'] : null,
        );

        $accessibleStores = $this->stores->listAccessible($actor, $company, $branch, ['active_only' => true]);
        $partOptions = $this->spareParts->search($actor, $company, $branch, ['is_active' => true], perPage: 150);

        $categories = SparePart::query()
            ->where('company_id', $company->id)
            ->whereNotNull('category_name')
            ->distinct()
            ->orderBy('category_name')
            ->pluck('category_name')
            ->filter(static fn (mixed $v): bool => is_string($v) && $v !== '')
            ->values()
            ->all();

        $lowStockCount = StoreStockBalance::query()
            ->where('store_stock_balances.company_id', $company->id)
            ->join('spare_parts', 'spare_parts.id', '=', 'store_stock_balances.spare_part_id')
            ->whereNull('spare_parts.deleted_at')
            ->where('spare_parts.reorder_level', '>', 0)
            ->whereColumn('store_stock_balances.physical_qty', '<=', 'spare_parts.reorder_level')
            ->count();

        return Inertia::render('branch/fleet/inventory/stock-register/index', [
            'company' => $this->companyPayload($company),
            'branch' => $this->branchPayload($branch),
            'today' => CompanyBusinessClock::today($company),
            'permissions' => [
                'can_adjust' => $canAdjust,
                'can_export' => $canExport,
                'can_view_amounts' => $canViewAmounts,
            ],
            'filters' => $filters,
            'summary' => [
                'checked_balances' => $reconciliation['checked_balances'],
                'reconciled' => $reconciliation['reconciled'],
                'total_stock_value' => $canViewAmounts ? $reconciliation['total_stock_value'] : null,
                'low_stock_count' => $lowStockCount,
            ],
            'rows' => [
                'data' => collect($page->items())->map(function (StoreStockBalance $bal) use ($canViewAmounts): array {
                    /** @var array<string, string>|null $summary */
                    $summary = $bal->getAttribute('period_summary');
                    $part = $bal->sparePart;
                    $store = $bal->store;
                    $physical = FleetDecimal::scale($bal->physical_qty, 3);
                    $reserved = FleetDecimal::scale($bal->reserved_qty, 3);
                    $reorder = FleetDecimal::scale($part->reorder_level, 3);
                    $isLow = bccomp($reorder, '0.000', 3) === 1 && bccomp($physical, $reorder, 3) <= 0;

                    return [
                        'id' => $bal->id,
                        'store_id' => $bal->store_id,
                        'store_name' => "{$store->store_code} · {$store->name}",
                        'spare_part_id' => $bal->spare_part_id,
                        'part_code' => $part->part_code,
                        'part_name' => $part->name,
                        'category_name' => $part->category_name,
                        'unit_of_measurement' => $part->unit_of_measurement,
                        'opening_qty' => $summary['opening_qty'] ?? '0.000',
                        'received_qty' => $summary['received_qty'] ?? '0.000',
                        'issued_qty' => $summary['issued_qty'] ?? '0.000',
                        'returned_qty' => $summary['returned_qty'] ?? '0.000',
                        'transferred_net_qty' => $summary['transferred_net_qty'] ?? '0.000',
                        'physical_qty' => $physical,
                        'reserved_qty' => $reserved,
                        'available_qty' => $bal->availableQty(),
                        'closing_qty' => $summary['closing_qty'] ?? $physical,
                        'weighted_avg_cost' => $canViewAmounts ? number_format((float) $bal->weighted_avg_cost, 2, '.', '') : null,
                        'closing_value' => $canViewAmounts ? number_format((float) ($summary['closing_value'] ?? $bal->total_value), 2, '.', '') : null,
                        'reorder_level' => $reorder,
                        'is_low_stock' => $isLow,
                    ];
                })->values()->all(),
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'total' => $page->total(),
                    'per_page' => $page->perPage(),
                ],
            ],
            'movements' => collect($movementsPage->items())->map(fn (StockMovement $m): array => [
                'id' => $m->id,
                'transaction_date' => $m->transaction_date->toDateString(),
                'transaction_type' => $m->transaction_type->value,
                'transaction_type_label' => $m->transaction_type->label(),
                'store_name' => $m->store !== null ? $m->store->name : '',
                'part_code' => $m->sparePart !== null ? $m->sparePart->part_code : '',
                'part_name' => $m->sparePart !== null ? $m->sparePart->name : '',
                'qty_in' => FleetDecimal::scale($m->qty_in, 3),
                'qty_out' => FleetDecimal::scale($m->qty_out, 3),
                'unit_cost' => $canViewAmounts ? number_format((float) $m->unit_cost, 2, '.', '') : null,
                'total_value' => $canViewAmounts ? number_format((float) $m->total_value, 2, '.', '') : null,
                'running_qty' => FleetDecimal::scale($m->running_qty, 3),
                'running_avg_cost' => $canViewAmounts ? number_format((float) $m->running_avg_cost, 2, '.', '') : null,
                'source_document_number' => $m->source_document_number,
                'remarks' => $m->remarks,
            ])->values()->all(),
            'stores' => $accessibleStores->map(static fn (FleetStore $s): array => [
                'id' => $s->id,
                'store_code' => $s->store_code,
                'name' => $s->name,
            ])->values()->all(),
            'parts' => collect($partOptions->items())->map(static fn (SparePart $p): array => [
                'id' => $p->id,
                'part_code' => $p->part_code,
                'name' => $p->name,
                'unit_of_measurement' => $p->unit_of_measurement,
                'allows_fractional_qty' => (bool) $p->allows_fractional_qty,
            ])->values()->all(),
            'categories' => $categories,
            'transactionTypes' => array_map(
                static fn (StockTransactionType $t): array => ['value' => $t->value, 'label' => $t->label()],
                StockTransactionType::cases(),
            ),
            'routes' => [
                'openingStock' => route('branch.fleet.stock-register.opening-stock', absolute: false),
                'reconcile' => route('branch.fleet.stock-register.reconcile', absolute: false),
                'exportExcel' => route('branch.fleet.stock-register.export', ['format' => 'excel', ...$filters], absolute: false),
                'exportCsv' => route('branch.fleet.stock-register.export', ['format' => 'csv', ...$filters], absolute: false),
                'exportPdf' => route('branch.fleet.stock-register.export', ['format' => 'pdf', ...$filters], absolute: false),
            ],
        ]);
    }

    public function storeOpeningStock(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_INVENTORY_ADJUST, $company, $branch)) {
            abort(403);
        }

        $validated = $request->validate([
            'store_id' => ['required', 'uuid'],
            'spare_part_id' => ['required', 'uuid'],
            'quantity' => ['required', 'numeric', 'gt:0'],
            'unit_cost' => ['required', 'numeric', 'min:0'],
            'effective_date' => ['required', 'date'],
            'supporting_reference' => ['nullable', 'string', 'max:64'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        /** @var FleetStore $store */
        $store = FleetStore::query()->where('company_id', $company->id)->findOrFail($validated['store_id']);
        /** @var SparePart $part */
        $part = SparePart::query()->where('company_id', $company->id)->findOrFail($validated['spare_part_id']);

        $this->ledger->recordOpeningStock(
            actor: $actor,
            company: $company,
            branch: $branch,
            store: $store,
            part: $part,
            quantity: (string) $validated['quantity'],
            unitCost: (string) $validated['unit_cost'],
            effectiveDate: (string) $validated['effective_date'],
            supportingReference: filled($validated['supporting_reference'] ?? null) ? (string) $validated['supporting_reference'] : null,
            remarks: filled($validated['remarks'] ?? null) ? (string) $validated['remarks'] : null,
        );

        return back()->with('success', 'Opening stock recorded.');
    }

    public function reconcile(Request $request, Company $company, Branch $branch): JsonResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanView($actor, $company, $branch);

        $storeId = $request->string('store_id')->toString();
        $result = $this->ledger->reconcileStockLedger($company, $storeId !== '' ? $storeId : null);

        if (! $this->canViewAmounts($actor, $company, $branch)) {
            $result['total_stock_value'] = null;
        }

        return response()->json($result);
    }

    public function export(Request $request, Company $company, Branch $branch): StreamedResponse|HttpResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanView($actor, $company, $branch);

        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_REPORT_EXPORT, $company, $branch)) {
            abort(403, 'Missing permission to export fleet reports.');
        }

        $format = $request->string('format', 'csv')->toString();
        $filters = [
            'search' => $request->string('search')->toString(),
            'store_id' => $request->string('store_id')->toString(),
            'category' => $request->string('category')->toString(),
            'availability' => $request->string('availability')->toString(),
            'low_stock' => $request->boolean('low_stock'),
            'from_date' => $request->string('from_date')->toString(),
            'to_date' => $request->string('to_date')->toString(),
        ];

        $all = $this->ledger->stockRegister($actor, $company, $branch, $filters, perPage: 5000);
        $canViewAmounts = $this->canViewAmounts($actor, $company, $branch);

        $columns = [
            ['key' => 'store', 'label' => 'Store', 'numeric' => false],
            ['key' => 'part_code', 'label' => 'Part Code', 'numeric' => false],
            ['key' => 'part_name', 'label' => 'Part Name', 'numeric' => false],
            ['key' => 'uom', 'label' => 'UOM', 'numeric' => false],
            ['key' => 'opening_qty', 'label' => 'Opening', 'numeric' => true],
            ['key' => 'received_qty', 'label' => 'Received', 'numeric' => true],
            ['key' => 'issued_qty', 'label' => 'Issued', 'numeric' => true],
            ['key' => 'returned_qty', 'label' => 'Returned', 'numeric' => true],
            ['key' => 'transferred_qty', 'label' => 'Transferred Net', 'numeric' => true],
            ['key' => 'closing_qty', 'label' => 'Closing Qty', 'numeric' => true],
            ['key' => 'reserved_qty', 'label' => 'Reserved', 'numeric' => true],
        ];
        if ($canViewAmounts) {
            $columns[] = ['key' => 'avg_cost', 'label' => 'Weighted Avg Cost', 'numeric' => true];
            $columns[] = ['key' => 'closing_value', 'label' => 'Closing Stock Value', 'numeric' => true];
        }

        $rows = [];
        $totalValue = '0.00';

        /** @var StoreStockBalance $bal */
        foreach ($all->items() as $bal) {
            /** @var array<string, string>|null $summary */
            $summary = $bal->getAttribute('period_summary');
            $closingVal = number_format((float) ($summary['closing_value'] ?? $bal->total_value), 2, '.', '');
            $totalValue = bcadd($totalValue, $closingVal, 2);

            $row = [
                'store' => $bal->store->name,
                'part_code' => $bal->sparePart->part_code,
                'part_name' => $bal->sparePart->name,
                'uom' => $bal->sparePart->unit_of_measurement,
                'opening_qty' => $summary['opening_qty'] ?? '0.000',
                'received_qty' => $summary['received_qty'] ?? '0.000',
                'issued_qty' => $summary['issued_qty'] ?? '0.000',
                'returned_qty' => $summary['returned_qty'] ?? '0.000',
                'transferred_qty' => $summary['transferred_net_qty'] ?? '0.000',
                'closing_qty' => $summary['closing_qty'] ?? FleetDecimal::scale($bal->physical_qty, 3),
                'reserved_qty' => FleetDecimal::scale($bal->reserved_qty, 3),
            ];
            if ($canViewAmounts) {
                $row['avg_cost'] = number_format((float) $bal->weighted_avg_cost, 2, '.', '');
                $row['closing_value'] = $closingVal;
            }
            $rows[] = $row;
        }

        $totals = $canViewAmounts
            ? [['label' => 'Total Stock Value', 'values' => ['closing_value' => $totalValue]]]
            : [];

        return $this->exporter->download([
            'title' => 'Stock Register',
            'company' => $company->name,
            'period' => 'As of '.($filters['to_date'] !== '' ? $filters['to_date'] : CompanyBusinessClock::today($company)),
            'columns' => $columns,
            'rows' => $rows,
            'totals' => $totals,
        ], $format, 'fleet_stock_register');
    }

    private function canViewAmounts(User $actor, Company $company, Branch $branch): bool
    {
        return $this->authorizer->allowsCustomer($actor, PermissionCodes::PLATFORM_VIEW_FREIGHT, $company, $branch)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_EXPENSE_VIEW, $company, $branch);
    }

    private function assertCanView(User $actor, Company $company, Branch $branch): void
    {
        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_INVENTORY_VIEW, $company, $branch)) {
            abort(403);
        }
    }
}
