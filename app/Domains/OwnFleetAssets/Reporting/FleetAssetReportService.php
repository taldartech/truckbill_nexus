<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Reporting;

use App\Domains\OwnFleetAssets\Enums\JobCardStatus;
use App\Domains\OwnFleetAssets\Inventory\InventoryPurchaseService;
use App\Domains\OwnFleetAssets\Inventory\StockAdjustmentService;
use App\Domains\OwnFleetAssets\Inventory\StockLedgerService;
use App\Domains\OwnFleetAssets\Inventory\StockTransferService;
use App\Domains\OwnFleetAssets\Support\FleetAssetAccess;
use App\Domains\OwnFleetAssets\Support\FleetDecimal;
use App\Domains\OwnFleetAssets\Workshop\JobCardService;
use App\Domains\Rbac\PermissionCodes;
use App\Models\Battery;
use App\Models\Branch;
use App\Models\Company;
use App\Models\InventoryPurchase;
use App\Models\InventoryPurchaseItem;
use App\Models\JobCard;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\StoreStockBalance;
use App\Models\TripExpense;
use App\Models\Tyre;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Models\VehicleMaintenanceRecord;
use App\Models\VehicleOdometerLog;
use App\Models\VehicleServiceSchedule;
use App\Support\Database\CaseInsensitiveLike;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Phase 10 fleet asset operational reports (§106–§112).
 */
final class FleetAssetReportService
{
    private const EXPORT_CHUNK_SIZE = 500;

    public function __construct(
        private readonly FleetAssetAccess $fleetAccess = new FleetAssetAccess,
        private readonly StockLedgerService $stockLedger = new StockLedgerService,
        private readonly StockTransferService $stockTransfers = new StockTransferService,
        private readonly StockAdjustmentService $stockAdjustments = new StockAdjustmentService,
        private readonly JobCardService $jobCards = new JobCardService,
        private readonly InventoryPurchaseService $purchases = new InventoryPurchaseService,
    ) {}

    /**
     * @return list<array{value: string, label: string}>
     */
    public function availableReports(): array
    {
        return [
            ['value' => 'documents', 'label' => 'Document Expiry'],
            ['value' => 'tyres', 'label' => 'Tyre Register & Cost'],
            ['value' => 'batteries', 'label' => 'Battery Register'],
            ['value' => 'maintenance', 'label' => 'Maintenance & Services'],
            ['value' => 'job_cards', 'label' => 'Workshop Job Cards'],
            ['value' => 'inventory', 'label' => 'Inventory Valuation & Low Stock'],
            ['value' => 'stock_movements', 'label' => 'Stock Movement Ledger'],
            ['value' => 'stock_transfers', 'label' => 'Stock Transfers'],
            ['value' => 'stock_adjustments', 'label' => 'Stock Adjustments'],
            ['value' => 'vehicle_costs', 'label' => 'Vehicle Operating Cost'],
            ['value' => 'purchase_register', 'label' => 'Asset Purchase Register'],
            ['value' => 'supplier_purchases', 'label' => 'Supplier-wise Purchases'],
            ['value' => 'item_purchases', 'label' => 'Item-wise Purchases'],
            ['value' => 'outstanding_purchases', 'label' => 'Outstanding Purchase Payments'],
            ['value' => 'tyre_purchases', 'label' => 'Tyre Purchase History'],
            ['value' => 'battery_purchases', 'label' => 'Battery Purchase History'],
            ['value' => 'gst_purchases', 'label' => 'GST Purchase Summary'],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{rows: mixed, columns: list<array{key: string, label: string}>, summary: array<string, mixed>}
     */
    public function build(User $actor, Company $company, Branch $branch, string $report, array $filters = [], int $perPage = 25): array
    {
        $resolved = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_REPORT_VIEW,
            $this->capabilityAddonForReport($report),
        );

        if ($report === 'vehicle_costs' && ! $this->fleetAccess->canViewFinancialFigures($actor, $company, $resolved)) {
            throw new AuthorizationException('Financial fleet reports require expense or report financial visibility.');
        }

        $accessibleBranchIds = $this->fleetAccess->accessibleBranchIds($actor, $company);
        $canViewFinancial = $this->fleetAccess->canViewFinancialFigures($actor, $company, $resolved);

        return match ($report) {
            'documents' => $this->documentExpiry($company, $resolved, $filters, $perPage, $accessibleBranchIds),
            'tyres' => $this->tyreRegister($company, $resolved, $filters, $perPage, $accessibleBranchIds, $canViewFinancial),
            'batteries' => $this->batteryRegister($company, $resolved, $filters, $perPage, $accessibleBranchIds, $canViewFinancial),
            'maintenance' => $this->maintenanceRegister($company, $resolved, $filters, $perPage, $accessibleBranchIds, $canViewFinancial),
            'job_cards' => $this->jobCardReport($actor, $company, $resolved, $filters, $perPage, $canViewFinancial),
            'inventory' => $this->inventoryReport($company, $resolved, $filters, $perPage, $accessibleBranchIds, $canViewFinancial),
            'stock_movements' => $this->stockMovementReport($actor, $company, $resolved, $filters, $perPage, $canViewFinancial),
            'stock_transfers' => $this->stockTransferReport($actor, $company, $resolved, $filters, $perPage, $canViewFinancial),
            'stock_adjustments' => $this->stockAdjustmentReport($actor, $company, $resolved, $filters, $perPage, $canViewFinancial),
            'vehicle_costs' => $this->vehicleCostAnalysis($company, $resolved, $filters, $perPage, $accessibleBranchIds),
            'purchase_register' => $this->purchaseRegisterReport($company, $filters, $perPage, $accessibleBranchIds, $canViewFinancial),
            'supplier_purchases' => $this->supplierPurchaseReport($company, $filters, $perPage, $accessibleBranchIds, $canViewFinancial),
            'item_purchases' => $this->itemPurchaseReport($company, $filters, $perPage, $accessibleBranchIds, $canViewFinancial),
            'outstanding_purchases' => $this->outstandingPurchaseReport($company, $filters, $perPage, $accessibleBranchIds, $canViewFinancial),
            'tyre_purchases' => $this->serializedPurchaseReport($company, $filters, $perPage, $accessibleBranchIds, $canViewFinancial, 'tyre'),
            'battery_purchases' => $this->serializedPurchaseReport($company, $filters, $perPage, $accessibleBranchIds, $canViewFinancial, 'battery'),
            'gst_purchases' => $this->gstPurchaseReport($company, $filters, $perPage, $accessibleBranchIds, $canViewFinancial),
            default => $this->documentExpiry($company, $resolved, $filters, $perPage, $accessibleBranchIds),
        };
    }

    /**
     * Full-dataset rows for export (no pagination).
     *
     * @param  array<string, mixed>  $filters
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, mixed>>, title: string}
     */
    public function exportRows(User $actor, Company $company, Branch $branch, string $report, array $filters = []): array
    {
        $resolved = $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_REPORT_EXPORT,
            $this->capabilityAddonForReport($report),
            requireMutation: false,
        );

        if ($report === 'vehicle_costs' && ! $this->fleetAccess->canViewFinancialFigures($actor, $company, $resolved)) {
            throw new AuthorizationException('Financial fleet reports require expense or report financial visibility.');
        }

        $accessibleBranchIds = $this->fleetAccess->accessibleBranchIds($actor, $company);
        $canViewFinancial = $this->fleetAccess->canViewFinancialFigures($actor, $company, $resolved);

        $built = match ($report) {
            'documents' => $this->exportDocumentExpiry($company, $filters, $accessibleBranchIds),
            'tyres' => $this->exportTyreRegister($company, $filters, $accessibleBranchIds, $canViewFinancial),
            'batteries' => $this->exportBatteryRegister($company, $filters, $accessibleBranchIds, $canViewFinancial),
            'maintenance' => $this->exportMaintenanceRegister($company, $filters, $accessibleBranchIds, $canViewFinancial),
            'job_cards' => $this->exportJobCardReport($actor, $company, $resolved, $filters, $canViewFinancial),
            'inventory' => $this->exportInventoryReport($company, $filters, $accessibleBranchIds, $canViewFinancial),
            'stock_movements' => $this->exportStockMovementReport($actor, $company, $resolved, $filters, $canViewFinancial),
            'stock_transfers' => $this->exportStockTransferReport($actor, $company, $filters, $canViewFinancial),
            'stock_adjustments' => $this->exportStockAdjustmentReport($actor, $company, $filters, $canViewFinancial),
            'vehicle_costs' => $this->exportVehicleCostAnalysis($company, $filters, $accessibleBranchIds),
            'purchase_register' => $this->exportBuiltReport($this->purchaseRegisterReport($company, $filters, 5000, $accessibleBranchIds, $canViewFinancial), 'Asset Purchase Register'),
            'supplier_purchases' => $this->exportBuiltReport($this->supplierPurchaseReport($company, $filters, 5000, $accessibleBranchIds, $canViewFinancial), 'Supplier-wise Purchases'),
            'item_purchases' => $this->exportBuiltReport($this->itemPurchaseReport($company, $filters, 5000, $accessibleBranchIds, $canViewFinancial), 'Item-wise Purchases'),
            'outstanding_purchases' => $this->exportBuiltReport($this->outstandingPurchaseReport($company, $filters, 5000, $accessibleBranchIds, $canViewFinancial), 'Outstanding Purchase Payments'),
            'tyre_purchases' => $this->exportBuiltReport($this->serializedPurchaseReport($company, $filters, 5000, $accessibleBranchIds, $canViewFinancial, 'tyre'), 'Tyre Purchase History'),
            'battery_purchases' => $this->exportBuiltReport($this->serializedPurchaseReport($company, $filters, 5000, $accessibleBranchIds, $canViewFinancial, 'battery'), 'Battery Purchase History'),
            'gst_purchases' => $this->exportBuiltReport($this->gstPurchaseReport($company, $filters, 5000, $accessibleBranchIds, $canViewFinancial), 'GST Purchase Summary'),
            default => $this->exportDocumentExpiry($company, $filters, $accessibleBranchIds),
        };

        return [
            'columns' => $built['columns'],
            'rows' => $built['rows'],
            'title' => collect($this->availableReports())->firstWhere('value', $report)['label'] ?? 'Fleet Report',
            'summary' => $built['summary'],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  list<string>|null  $accessibleBranchIds
     * @return array{rows: mixed, columns: list<array{key: string, label: string}>, summary: array<string, mixed>}
     */
    private function documentExpiry(Company $company, Branch $branch, array $filters, int $perPage, ?array $accessibleBranchIds = null): array
    {
        $today = CompanyBusinessClock::today($company);
        $query = $this->documentExpiryQuery($company, $filters, $accessibleBranchIds);
        $todayImmutable = CarbonImmutable::parse($today);
        $paginator = (clone $query)->orderBy('expiry_date')->paginate($perPage)->through(static function (VehicleDocument $doc) use ($todayImmutable): array {
            $vehicle = $doc->vehicle;
            $docType = $doc->documentType;

            return [
                'vehicle_number' => $vehicle !== null ? $vehicle->registration_number : '—',
                'document_type' => $docType !== null ? $docType->name : '—',
                'document_number' => $doc->document_number ?? '—',
                'issue_date' => $doc->issue_date !== null ? $doc->issue_date->toDateString() : null,
                'expiry_date' => $doc->expiry_date !== null ? $doc->expiry_date->toDateString() : null,
                'status' => $doc->derivedStatus($todayImmutable)->value,
                'amount' => FleetDecimal::scale($doc->document_amount ?? '0', 2),
            ];
        });

        return [
            'rows' => $paginator,
            'columns' => [
                ['key' => 'vehicle_number', 'label' => 'Vehicle'],
                ['key' => 'document_type', 'label' => 'Document Type'],
                ['key' => 'document_number', 'label' => 'Number'],
                ['key' => 'expiry_date', 'label' => 'Expiry'],
                ['key' => 'status', 'label' => 'Status'],
                ['key' => 'amount', 'label' => 'Amount'],
            ],
            'summary' => ['total' => $paginator->total(), 'as_of' => $today],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  list<string>|null  $accessibleBranchIds
     * @return array{rows: mixed, columns: list<array{key: string, label: string}>, summary: array<string, mixed>}
     */
    private function tyreRegister(Company $company, Branch $branch, array $filters, int $perPage, ?array $accessibleBranchIds = null, bool $canViewFinancial = true): array
    {
        $query = $this->tyreRegisterQuery($company, $filters, $accessibleBranchIds);

        $paginator = (clone $query)->orderBy('internal_number')->paginate($perPage)->through(function (Tyre $tyre) use ($canViewFinancial): array {
            return $this->mapTyreRow($tyre, $canViewFinancial);
        });

        return [
            'rows' => $paginator,
            'columns' => $this->tyreRegisterColumns(),
            'summary' => ['total' => $paginator->total()],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  list<string>|null  $accessibleBranchIds
     * @return array{rows: mixed, columns: list<array{key: string, label: string}>, summary: array<string, mixed>}
     */
    private function batteryRegister(Company $company, Branch $branch, array $filters, int $perPage, ?array $accessibleBranchIds = null, bool $canViewFinancial = true): array
    {
        $query = Battery::query()->where('company_id', $company->id)->whereNull('deleted_at');
        if ($accessibleBranchIds !== null) {
            $query->where(static function (Builder $q) use ($accessibleBranchIds): void {
                $q->whereNull('branch_id')->orWhereIn('branch_id', $accessibleBranchIds);
            });
        }
        if (filled($filters['status'] ?? null)) {
            $query->where('status', (string) $filters['status']);
        }
        if (filled($filters['search'] ?? null)) {
            $pattern = CaseInsensitiveLike::containsPattern(trim((string) $filters['search']));
            $query->where(function (Builder $q) use ($pattern): void {
                $q->whereRaw('LOWER(internal_number) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(serial_number) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(brand) LIKE ?', [$pattern]);
            });
        }

        $paginator = $query->orderBy('internal_number')->paginate($perPage)->through(static function (Battery $battery) use ($canViewFinancial): array {
            $cost = bcsub(
                bcadd(FleetDecimal::scale($battery->purchase_cost, 2), FleetDecimal::scale($battery->repair_cost_total, 2), 2),
                FleetDecimal::scale($battery->disposal_recovery, 2),
                2,
            );

            return [
                'internal_number' => $battery->internal_number,
                'serial_number' => $battery->serial_number,
                'brand' => $battery->brand,
                'model' => $battery->model ?? '—',
                'voltage' => (string) ($battery->voltage ?? '—'),
                'status' => $battery->status->value,
                'warranty_expiry' => $battery->warranty_expiry_date !== null ? $battery->warranty_expiry_date->toDateString() : null,
                'purchase_cost' => $canViewFinancial ? FleetDecimal::scale($battery->purchase_cost, 2) : null,
                'lifecycle_cost' => $canViewFinancial ? $cost : null,
            ];
        });

        return [
            'rows' => $paginator,
            'columns' => [
                ['key' => 'internal_number', 'label' => 'Battery No'],
                ['key' => 'brand', 'label' => 'Brand'],
                ['key' => 'status', 'label' => 'Status'],
                ['key' => 'warranty_expiry', 'label' => 'Warranty'],
                ['key' => 'lifecycle_cost', 'label' => 'Lifecycle Cost'],
            ],
            'summary' => ['total' => $paginator->total()],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  list<string>|null  $accessibleBranchIds
     * @return array{rows: mixed, columns: list<array{key: string, label: string}>, summary: array<string, mixed>}
     */
    private function maintenanceRegister(Company $company, Branch $branch, array $filters, int $perPage, ?array $accessibleBranchIds = null, bool $canViewFinancial = true): array
    {
        $view = (string) ($filters['view'] ?? 'register');
        if ($view === 'upcoming') {
            $today = CompanyBusinessClock::today($company);
            $query = VehicleServiceSchedule::query()
                ->with('vehicle')
                ->where('company_id', $company->id)
                ->whereNull('deleted_at')
                ->where('status', '!=', 'cancelled')
                ->where(function ($q) use ($today): void {
                    $q->whereDate('next_due_date', '<=', CarbonImmutable::parse($today)->addDays(30)->toDateString())
                        ->orWhereNotNull('next_due_odometer_km');
                });
            if ($accessibleBranchIds !== null) {
                $query->where(static function (Builder $q) use ($accessibleBranchIds): void {
                    $q->whereNull('branch_id')->orWhereIn('branch_id', $accessibleBranchIds);
                });
            }

            $paginator = $query->orderBy('next_due_date')->paginate($perPage)->through(static function (VehicleServiceSchedule $s): array {
                return [
                    'vehicle_number' => $s->vehicle->registration_number,
                    'title' => $s->schedule_title,
                    'next_due_date' => $s->next_due_date !== null ? $s->next_due_date->toDateString() : null,
                    'next_due_odometer' => $s->next_due_odometer_km !== null ? (string) $s->next_due_odometer_km : null,
                    'status' => $s->status->value,
                ];
            });

            return [
                'rows' => $paginator,
                'columns' => [
                    ['key' => 'vehicle_number', 'label' => 'Vehicle'],
                    ['key' => 'title', 'label' => 'Service'],
                    ['key' => 'next_due_date', 'label' => 'Due Date'],
                    ['key' => 'next_due_odometer', 'label' => 'Due Odo'],
                    ['key' => 'status', 'label' => 'Status'],
                ],
                'summary' => ['total' => $paginator->total(), 'view' => 'upcoming'],
            ];
        }

        $query = VehicleMaintenanceRecord::query()
            ->with('vehicle')
            ->where('company_id', $company->id)
            ->whereNull('deleted_at');
        if ($accessibleBranchIds !== null) {
            $query->where(static function (Builder $q) use ($accessibleBranchIds): void {
                $q->whereNull('branch_id')->orWhereIn('branch_id', $accessibleBranchIds);
            });
        }
        if (filled($filters['vehicle_id'] ?? null)) {
            $query->where('vehicle_id', (string) $filters['vehicle_id']);
        }

        $paginator = $query->orderByDesc('reported_date')->paginate($perPage)->through(static function (VehicleMaintenanceRecord $r) use ($canViewFinancial): array {
            return [
                'record_number' => $r->record_number,
                'vehicle_number' => $r->vehicle->registration_number,
                'workflow_mode' => $r->workflow_mode->value,
                'status' => $r->status->value,
                'maintenance_date' => ($r->maintenance_date ?? $r->reported_date)->toDateString(),
                'total_cost' => $canViewFinancial ? FleetDecimal::scale($r->total_cost ?? '0', 2) : null,
                'parts_cost' => $canViewFinancial ? FleetDecimal::scale($r->parts_cost_total ?? '0', 2) : null,
                'labour_cost' => $canViewFinancial ? FleetDecimal::scale($r->labour_charges ?? '0', 2) : null,
            ];
        });

        return [
            'rows' => $paginator,
            'columns' => [
                ['key' => 'record_number', 'label' => 'Record'],
                ['key' => 'vehicle_number', 'label' => 'Vehicle'],
                ['key' => 'workflow_mode', 'label' => 'Mode'],
                ['key' => 'status', 'label' => 'Status'],
                ['key' => 'total_cost', 'label' => 'Total Cost'],
            ],
            'summary' => ['total' => $paginator->total(), 'view' => 'register'],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  list<string>|null  $accessibleBranchIds
     * @return array{rows: mixed, columns: list<array{key: string, label: string}>, summary: array<string, mixed>}
     */
    private function inventoryReport(Company $company, Branch $branch, array $filters, int $perPage, ?array $accessibleBranchIds = null, bool $canViewFinancial = true): array
    {
        $view = (string) ($filters['view'] ?? 'valuation');
        $query = StoreStockBalance::query()
            ->with(['store', 'sparePart'])
            ->where('company_id', $company->id)
            ->where('physical_qty', '>', 0);

        if ($view === 'low_stock') {
            $query = StoreStockBalance::query()
                ->with(['store', 'sparePart'])
                ->where('store_stock_balances.company_id', $company->id)
                ->join('spare_parts', 'spare_parts.id', '=', 'store_stock_balances.spare_part_id')
                ->whereNull('spare_parts.deleted_at')
                ->where('spare_parts.reorder_level', '>', 0)
                ->whereColumn('store_stock_balances.physical_qty', '<=', 'spare_parts.reorder_level')
                ->select('store_stock_balances.*');
        }

        if ($accessibleBranchIds !== null) {
            $query->whereHas('store', static function (Builder $storeQuery) use ($accessibleBranchIds): void {
                $storeQuery->whereNull('branch_id')->orWhereIn('branch_id', $accessibleBranchIds);
            });
        }

        $paginator = $query->orderBy('spare_part_id')->paginate($perPage)->through(static function (StoreStockBalance $bal) use ($canViewFinancial): array {
            $part = $bal->sparePart;
            $store = $bal->store;

            return [
                'store' => $store !== null ? $store->name : '—',
                'part_code' => $part !== null ? $part->part_code : '—',
                'part_name' => $part !== null ? $part->name : '—',
                'quantity' => FleetDecimal::scale($bal->physical_qty, 3),
                'avg_cost' => $canViewFinancial ? FleetDecimal::scale($bal->weighted_avg_cost, 4) : null,
                'value' => $canViewFinancial ? FleetDecimal::scale($bal->total_value, 2) : null,
                'reorder_level' => $part !== null ? FleetDecimal::scale($part->reorder_level ?? '0', 3) : '0.000',
            ];
        });

        $totalValueQuery = StoreStockBalance::query()->where('company_id', $company->id);
        if ($accessibleBranchIds !== null) {
            $totalValueQuery->whereHas('store', static function (Builder $storeQuery) use ($accessibleBranchIds): void {
                $storeQuery->whereNull('branch_id')->orWhereIn('branch_id', $accessibleBranchIds);
            });
        }
        $totalValue = $canViewFinancial ? $totalValueQuery->sum('total_value') : null;

        return [
            'rows' => $paginator,
            'columns' => [
                ['key' => 'store', 'label' => 'Store'],
                ['key' => 'part_code', 'label' => 'Part Code'],
                ['key' => 'part_name', 'label' => 'Part'],
                ['key' => 'quantity', 'label' => 'Qty'],
                ['key' => 'avg_cost', 'label' => 'Avg Cost'],
                ['key' => 'value', 'label' => 'Value'],
            ],
            'summary' => [
                'total' => $paginator->total(),
                'closing_stock_value' => $canViewFinancial ? FleetDecimal::scale((string) ($totalValue ?? 0), 2) : null,
                'view' => $view,
                'financial_visible' => $canViewFinancial,
            ],
        ];
    }

    /**
     * Authoritative vehicle operating cost (P10-FIN-001).
     *
     * Actual operating expenses are summed once by stable source identity:
     * - TripExpense rows (diesel / FASTag / other trip expenses)
     * - Completed VehicleMaintenanceRecord where no Job Card owns the work
     * - Completed JobCard.actual_total_cost (workshop path)
     * - VehicleDocument paid amounts (renewals / fees)
     * - Asset disposal recoveries (credit, subtracted)
     *
     * Tyre/battery lifecycle purchase and analytical costs are exposed separately and
     * NEVER added into total_operating_cost (inventory purchase / lifecycle analytics).
     * VendorExpensePayment rows are settlements of already-recognized expenses — excluded.
     *
     * @param  array<string, mixed>  $filters
     * @param  list<string>|null  $accessibleBranchIds
     * @return array{rows: mixed, columns: list<array{key: string, label: string}>, summary: array<string, mixed>}
     */
    private function vehicleCostAnalysis(Company $company, Branch $branch, array $filters, int $perPage, ?array $accessibleBranchIds = null): array
    {
        $dateFrom = filled($filters['date_from'] ?? null)
            ? CarbonImmutable::parse((string) $filters['date_from'])->toDateString()
            : null;
        $dateTo = filled($filters['date_to'] ?? null)
            ? CarbonImmutable::parse((string) $filters['date_to'])->toDateString()
            : null;

        $vehicles = Vehicle::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->where('ownership', 'own')
            ->when($accessibleBranchIds !== null, static function (Builder $q) use ($accessibleBranchIds): void {
                $q->where(static function (Builder $inner) use ($accessibleBranchIds): void {
                    $inner->whereNull('branch_id')->orWhereIn('branch_id', $accessibleBranchIds);
                });
            })
            ->when(filled($filters['vehicle_id'] ?? null), static fn (Builder $q) => $q->whereKey((string) $filters['vehicle_id']))
            ->orderBy('registration_number')
            ->paginate($perPage);

        /** @var list<string> $vehicleIds */
        $vehicleIds = $vehicles->getCollection()->pluck('id')->all();
        if ($vehicleIds === []) {
            return [
                'rows' => $vehicles,
                'columns' => $this->vehicleCostColumns(),
                'summary' => [
                    'total' => 0,
                    'period_from' => $dateFrom,
                    'period_to' => $dateTo,
                    'note' => 'Operating cost uses TripExpense + completed maintenance/job cards + document fees − recoveries. Tyre/battery lifecycle is analytical only.',
                ],
            ];
        }

        $tripCosts = $this->aggregateTripExpenseCosts($company, $vehicleIds, $dateFrom, $dateTo);
        $maintCosts = $this->aggregateStandaloneMaintenanceCosts($company, $vehicleIds, $dateFrom, $dateTo);
        $jobCardCosts = $this->aggregateCompletedJobCardCosts($company, $vehicleIds, $dateFrom, $dateTo);
        $documentCosts = $this->aggregateDocumentCosts($company, $vehicleIds, $dateFrom, $dateTo);
        $tyreAnalytics = $this->aggregateTyreLifecycleAnalytics($company, $vehicleIds, $dateFrom, $dateTo);
        $batteryAnalytics = $this->aggregateBatteryLifecycleAnalytics($company, $vehicleIds, $dateFrom, $dateTo);
        $periodKmByVehicle = $this->periodKilometresByVehicle($company, $vehicleIds, $dateFrom, $dateTo);

        $fleetOperating = '0.00';
        $vehicles->setCollection($vehicles->getCollection()->map(function (Vehicle $v) use (
            $tripCosts,
            $maintCosts,
            $jobCardCosts,
            $documentCosts,
            $tyreAnalytics,
            $batteryAnalytics,
            $periodKmByVehicle,
            &$fleetOperating,
        ): array {
            $diesel = FleetDecimal::scale($tripCosts[$v->id]['diesel'] ?? '0', 2);
            $fastag = FleetDecimal::scale($tripCosts[$v->id]['fastag'] ?? '0', 2);
            $otherTrip = FleetDecimal::scale($tripCosts[$v->id]['other'] ?? '0', 2);
            $tripTotal = FleetDecimal::scale(bcadd(bcadd($diesel, $fastag, 2), $otherTrip, 2), 2);

            $maint = FleetDecimal::scale($maintCosts[$v->id]['total'] ?? '0', 2);
            $parts = FleetDecimal::scale($maintCosts[$v->id]['parts'] ?? '0', 2);
            $labour = FleetDecimal::scale($maintCosts[$v->id]['labour'] ?? '0', 2);
            $jobCard = FleetDecimal::scale($jobCardCosts[$v->id] ?? '0', 2);
            $documents = FleetDecimal::scale($documentCosts[$v->id] ?? '0', 2);

            $tyreLifecycle = FleetDecimal::scale($tyreAnalytics[$v->id]['lifecycle'] ?? '0', 2);
            $tyreRecovery = FleetDecimal::scale($tyreAnalytics[$v->id]['recovery'] ?? '0', 2);
            $batteryLifecycle = FleetDecimal::scale($batteryAnalytics[$v->id]['lifecycle'] ?? '0', 2);
            $batteryRecovery = FleetDecimal::scale($batteryAnalytics[$v->id]['recovery'] ?? '0', 2);
            $recovery = FleetDecimal::scale(bcadd($tyreRecovery, $batteryRecovery, 2), 2);

            // Authoritative operating total — each source once; recoveries credit the period.
            $gross = FleetDecimal::scale(
                bcadd(bcadd(bcadd(bcadd($tripTotal, $maint, 2), $jobCard, 2), $documents, 2), '0.00', 2),
                2,
            );
            $operating = FleetDecimal::scale(bcsub($gross, $recovery, 2), 2);
            $fleetOperating = FleetDecimal::scale(bcadd(FleetDecimal::scale($fleetOperating, 2), $operating, 2), 2);

            $periodKm = $periodKmByVehicle[$v->id] ?? null;
            $cpk = ($periodKm !== null && bccomp($periodKm, '0.0', 1) === 1)
                ? FleetDecimal::scale(bcdiv($operating, $periodKm, 6), 4)
                : null;

            return [
                'vehicle_id' => $v->id,
                'vehicle_number' => $v->registration_number,
                'period_km' => $periodKm,
                'current_odometer_km' => $v->current_odometer_km !== null
                    ? FleetDecimal::scale((string) $v->current_odometer_km, 1)
                    : null,
                'diesel_cost' => $diesel,
                'fastag_cost' => $fastag,
                'other_trip_expenses' => $otherTrip,
                'trip_expenses' => $tripTotal,
                'maintenance_cost' => $maint,
                'job_card_cost' => $jobCard,
                'parts_consumed' => $parts,
                'labour_cost' => $labour,
                'document_renewal_cost' => $documents,
                'asset_recovery' => $recovery,
                'tyre_lifecycle_cost' => $tyreLifecycle,
                'battery_lifecycle_cost' => $batteryLifecycle,
                'total_operating_cost' => $operating,
                'cost_per_km' => $cpk ?? 'N/A',
                'cost_per_km_available' => $cpk !== null,
            ];
        }));

        return [
            'rows' => $vehicles,
            'columns' => $this->vehicleCostColumns(),
            'summary' => [
                'total' => $vehicles->total(),
                'period_from' => $dateFrom,
                'period_to' => $dateTo,
                'fleet_operating_cost' => FleetDecimal::scale($fleetOperating, 2),
                'note' => 'Operating cost = TripExpense + standalone completed maintenance + completed Job Cards + document fees − disposal recoveries. Tyre/battery lifecycle costs are analytical metrics and are not included in operating totals. Vendor payments are not re-added.',
            ],
        ];
    }

    /**
     * @return list<array{key: string, label: string}>
     */
    private function vehicleCostColumns(): array
    {
        return [
            ['key' => 'vehicle_number', 'label' => 'Vehicle'],
            ['key' => 'diesel_cost', 'label' => 'Diesel'],
            ['key' => 'fastag_cost', 'label' => 'FASTag'],
            ['key' => 'other_trip_expenses', 'label' => 'Other Trip'],
            ['key' => 'maintenance_cost', 'label' => 'Maintenance'],
            ['key' => 'job_card_cost', 'label' => 'Job Cards'],
            ['key' => 'document_renewal_cost', 'label' => 'Documents'],
            ['key' => 'asset_recovery', 'label' => 'Recoveries'],
            ['key' => 'tyre_lifecycle_cost', 'label' => 'Tyre Lifecycle (Analytical)'],
            ['key' => 'battery_lifecycle_cost', 'label' => 'Battery Lifecycle (Analytical)'],
            ['key' => 'total_operating_cost', 'label' => 'Operating Cost'],
            ['key' => 'period_km', 'label' => 'Period KM'],
            ['key' => 'cost_per_km', 'label' => 'Cost/KM'],
        ];
    }

    /**
     * @param  list<string>  $vehicleIds
     * @return array<string, array{diesel: numeric-string, fastag: numeric-string, other: numeric-string}>
     */
    private function aggregateTripExpenseCosts(Company $company, array $vehicleIds, ?string $dateFrom, ?string $dateTo): array
    {
        $rows = TripExpense::query()
            ->with('category')
            ->whereNull('trip_expenses.deleted_at')
            ->join('trips', 'trips.id', '=', 'trip_expenses.trip_id')
            ->where('trips.company_id', $company->id)
            ->whereNull('trips.deleted_at')
            ->whereIn('trips.vehicle_id', $vehicleIds)
            ->when($dateFrom !== null, static fn (Builder $q) => $q->whereDate('trip_expenses.expense_date', '>=', $dateFrom))
            ->when($dateTo !== null, static fn (Builder $q) => $q->whereDate('trip_expenses.expense_date', '<=', $dateTo))
            ->select([
                'trip_expenses.id',
                'trip_expenses.amount',
                'trip_expenses.is_diesel',
                'trip_expenses.expense_category_id',
                'trips.vehicle_id as vehicle_id',
            ])
            ->get();

        /** @var array<string, array{diesel: numeric-string, fastag: numeric-string, other: numeric-string}> $out */
        $out = [];
        foreach ($vehicleIds as $id) {
            $out[$id] = ['diesel' => '0.00', 'fastag' => '0.00', 'other' => '0.00'];
        }

        /** @var Collection<int, TripExpense> $rows */
        foreach ($rows as $expense) {
            $vehicleId = (string) $expense->getAttribute('vehicle_id');
            if (! isset($out[$vehicleId])) {
                continue;
            }
            $amount = FleetDecimal::scale((string) $expense->amount, 2);
            if ((bool) $expense->is_diesel) {
                $out[$vehicleId]['diesel'] = bcadd($out[$vehicleId]['diesel'], $amount, 2);

                continue;
            }

            $categoryName = strtolower((string) (($expense->category !== null ? $expense->category->name : null) ?? ''));
            if ($categoryName !== '' && (str_contains($categoryName, 'fastag') || str_contains($categoryName, 'toll'))) {
                $out[$vehicleId]['fastag'] = bcadd($out[$vehicleId]['fastag'], $amount, 2);

                continue;
            }

            $out[$vehicleId]['other'] = bcadd($out[$vehicleId]['other'], $amount, 2);
        }

        return $out;
    }

    /**
     * Standalone completed maintenance (Job Card path is counted separately via JobCard).
     *
     * @param  list<string>  $vehicleIds
     * @return array<string, array{total: numeric-string, parts: numeric-string, labour: numeric-string}>
     */
    private function aggregateStandaloneMaintenanceCosts(Company $company, array $vehicleIds, ?string $dateFrom, ?string $dateTo): array
    {
        $query = VehicleMaintenanceRecord::query()
            ->where('company_id', $company->id)
            ->whereIn('vehicle_id', $vehicleIds)
            ->whereNull('deleted_at')
            ->where('status', 'completed')
            ->whereNull('job_card_id');

        if ($dateFrom !== null) {
            $query->whereDate('completed_date', '>=', $dateFrom);
        }
        if ($dateTo !== null) {
            $query->whereDate('completed_date', '<=', $dateTo);
        }

        $rows = $query
            ->selectRaw('vehicle_id, COALESCE(SUM(total_cost),0) as maint_total, COALESCE(SUM(parts_cost_total),0) as parts_total, COALESCE(SUM(labour_charges + external_service_charges),0) as labour_total')
            ->groupBy('vehicle_id')
            ->get()
            ->keyBy('vehicle_id');

        /** @var array<string, array{total: numeric-string, parts: numeric-string, labour: numeric-string}> $out */
        $out = [];
        foreach ($vehicleIds as $id) {
            $out[$id] = [
                'total' => FleetDecimal::scale($rows[$id]->maint_total ?? '0', 2),
                'parts' => FleetDecimal::scale($rows[$id]->parts_total ?? '0', 2),
                'labour' => FleetDecimal::scale($rows[$id]->labour_total ?? '0', 2),
            ];
        }

        return $out;
    }

    /**
     * @param  list<string>  $vehicleIds
     * @return array<string, numeric-string>
     */
    private function aggregateCompletedJobCardCosts(Company $company, array $vehicleIds, ?string $dateFrom, ?string $dateTo): array
    {
        $query = JobCard::query()
            ->where('company_id', $company->id)
            ->whereIn('vehicle_id', $vehicleIds)
            ->whereNull('deleted_at')
            ->where('status', JobCardStatus::Completed->value);

        if ($dateFrom !== null) {
            $query->whereDate('completed_date', '>=', $dateFrom);
        }
        if ($dateTo !== null) {
            $query->whereDate('completed_date', '<=', $dateTo);
        }

        $rows = $query
            ->selectRaw('vehicle_id, COALESCE(SUM(actual_total_cost),0) as jc_total')
            ->groupBy('vehicle_id')
            ->get()
            ->keyBy('vehicle_id');

        /** @var array<string, numeric-string> $out */
        $out = [];
        foreach ($vehicleIds as $id) {
            $out[$id] = FleetDecimal::scale($rows[$id]->jc_total ?? '0', 2);
        }

        return $out;
    }

    /**
     * @param  list<string>  $vehicleIds
     * @return array<string, numeric-string>
     */
    private function aggregateDocumentCosts(Company $company, array $vehicleIds, ?string $dateFrom, ?string $dateTo): array
    {
        $query = VehicleDocument::query()
            ->where('company_id', $company->id)
            ->whereIn('vehicle_id', $vehicleIds)
            ->whereNull('deleted_at');

        if ($dateFrom !== null) {
            $query->where(static function (Builder $q) use ($dateFrom): void {
                $q->whereDate('issue_date', '>=', $dateFrom)
                    ->orWhere(static function (Builder $inner) use ($dateFrom): void {
                        $inner->whereNull('issue_date')->whereDate('effective_date', '>=', $dateFrom);
                    })
                    ->orWhere(static function (Builder $inner) use ($dateFrom): void {
                        $inner->whereNull('issue_date')
                            ->whereNull('effective_date')
                            ->whereDate('created_at', '>=', $dateFrom);
                    });
            });
        }
        if ($dateTo !== null) {
            $query->where(static function (Builder $q) use ($dateTo): void {
                $q->whereDate('issue_date', '<=', $dateTo)
                    ->orWhere(static function (Builder $inner) use ($dateTo): void {
                        $inner->whereNull('issue_date')->whereDate('effective_date', '<=', $dateTo);
                    })
                    ->orWhere(static function (Builder $inner) use ($dateTo): void {
                        $inner->whereNull('issue_date')
                            ->whereNull('effective_date')
                            ->whereDate('created_at', '<=', $dateTo);
                    });
            });
        }

        $rows = $query
            ->selectRaw('vehicle_id, COALESCE(SUM(CASE WHEN paid_amount > 0 THEN paid_amount ELSE COALESCE(document_amount,0) END),0) as doc_total')
            ->groupBy('vehicle_id')
            ->get()
            ->keyBy('vehicle_id');

        /** @var array<string, numeric-string> $out */
        $out = [];
        foreach ($vehicleIds as $id) {
            $out[$id] = FleetDecimal::scale($rows[$id]->doc_total ?? '0', 2);
        }

        return $out;
    }

    /**
     * Analytical tyre lifecycle metrics (NOT included in operating cost).
     *
     * @param  list<string>  $vehicleIds
     * @return array<string, array{lifecycle: numeric-string, recovery: numeric-string}>
     */
    private function aggregateTyreLifecycleAnalytics(Company $company, array $vehicleIds, ?string $dateFrom, ?string $dateTo): array
    {
        // Lifecycle analytics for tyres that have been installed on the vehicle (fitment history),
        // plus recoveries realized in the reporting period.
        $lifecycleRows = Tyre::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->where(static function (Builder $q) use ($vehicleIds): void {
                $q->whereIn('current_vehicle_id', $vehicleIds)
                    ->orWhereIn('id', function ($sub) use ($vehicleIds): void {
                        $sub->select('tyre_id')
                            ->from('tyre_fitments')
                            ->whereIn('vehicle_id', $vehicleIds)
                            ->whereNull('deleted_at');
                    });
            })
            ->selectRaw('COALESCE(current_vehicle_id, id) as vehicle_hint, id, purchase_cost, retread_cost_total, repair_cost_total, disposal_recovery, current_vehicle_id, disposed_at')
            ->get();

        /** @var array<string, array{lifecycle: numeric-string, recovery: numeric-string}> $out */
        $out = [];
        foreach ($vehicleIds as $id) {
            $out[$id] = ['lifecycle' => '0.00', 'recovery' => '0.00'];
        }

        // Attribute lifecycle to current vehicle when installed; recoveries by disposed_at period + last known vehicle.
        $fitmentVehicle = [];
        if ($lifecycleRows->isNotEmpty()) {
            $fitmentVehicle = DB::table('tyre_fitments')
                ->whereIn('tyre_id', $lifecycleRows->pluck('id')->all())
                ->whereIn('vehicle_id', $vehicleIds)
                ->whereNull('deleted_at')
                ->orderByDesc('installed_at')
                ->get(['tyre_id', 'vehicle_id'])
                ->unique('tyre_id')
                ->pluck('vehicle_id', 'tyre_id')
                ->all();
        }

        foreach ($lifecycleRows as $tyre) {
            $vehicleId = $tyre->current_vehicle_id
                ?? ($fitmentVehicle[$tyre->id] ?? null);
            if ($vehicleId === null || ! isset($out[$vehicleId])) {
                continue;
            }

            $lifecycle = FleetDecimal::scale(
                bcsub(
                    bcadd(
                        bcadd(FleetDecimal::scale((string) $tyre->purchase_cost, 2), FleetDecimal::scale((string) $tyre->retread_cost_total, 2), 2),
                        FleetDecimal::scale((string) $tyre->repair_cost_total, 2),
                        2,
                    ),
                    FleetDecimal::scale((string) $tyre->disposal_recovery, 2),
                    2,
                ),
                2,
            );
            $out[$vehicleId]['lifecycle'] = bcadd($out[$vehicleId]['lifecycle'], $lifecycle, 2);

            $recovery = FleetDecimal::scale((string) $tyre->disposal_recovery, 2);
            if (bccomp($recovery, '0.00', 2) === 1) {
                $inPeriod = true;
                if ($dateFrom !== null || $dateTo !== null) {
                    $disposedAt = $tyre->disposed_at !== null
                        ? CarbonImmutable::parse((string) $tyre->disposed_at)->toDateString()
                        : null;
                    $inPeriod = $disposedAt !== null
                        && ($dateFrom === null || $disposedAt >= $dateFrom)
                        && ($dateTo === null || $disposedAt <= $dateTo);
                }
                if ($inPeriod) {
                    $out[$vehicleId]['recovery'] = bcadd($out[$vehicleId]['recovery'], $recovery, 2);
                }
            }
        }

        return $out;
    }

    /**
     * Analytical battery lifecycle metrics (NOT included in operating cost).
     *
     * @param  list<string>  $vehicleIds
     * @return array<string, array{lifecycle: numeric-string, recovery: numeric-string}>
     */
    private function aggregateBatteryLifecycleAnalytics(Company $company, array $vehicleIds, ?string $dateFrom, ?string $dateTo): array
    {
        $rows = Battery::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->where(static function (Builder $q) use ($vehicleIds): void {
                $q->whereIn('current_vehicle_id', $vehicleIds)
                    ->orWhereIn('id', function ($sub) use ($vehicleIds): void {
                        $sub->select('battery_id')
                            ->from('battery_fitments')
                            ->whereIn('vehicle_id', $vehicleIds)
                            ->whereNull('deleted_at');
                    });
            })
            ->get(['id', 'current_vehicle_id', 'purchase_cost', 'repair_cost_total', 'disposal_recovery', 'disposed_at']);

        /** @var array<string, array{lifecycle: numeric-string, recovery: numeric-string}> $out */
        $out = [];
        foreach ($vehicleIds as $id) {
            $out[$id] = ['lifecycle' => '0.00', 'recovery' => '0.00'];
        }

        $fitmentVehicle = [];
        if ($rows->isNotEmpty()) {
            $fitmentVehicle = DB::table('battery_fitments')
                ->whereIn('battery_id', $rows->pluck('id')->all())
                ->whereIn('vehicle_id', $vehicleIds)
                ->whereNull('deleted_at')
                ->orderByDesc('installed_at')
                ->get(['battery_id', 'vehicle_id'])
                ->unique('battery_id')
                ->pluck('vehicle_id', 'battery_id')
                ->all();
        }

        foreach ($rows as $battery) {
            $vehicleId = $battery->current_vehicle_id
                ?? ($fitmentVehicle[$battery->id] ?? null);
            if ($vehicleId === null || ! isset($out[$vehicleId])) {
                continue;
            }

            $lifecycle = FleetDecimal::scale(
                bcsub(
                    bcadd(FleetDecimal::scale((string) $battery->purchase_cost, 2), FleetDecimal::scale((string) $battery->repair_cost_total, 2), 2),
                    FleetDecimal::scale((string) $battery->disposal_recovery, 2),
                    2,
                ),
                2,
            );
            $out[$vehicleId]['lifecycle'] = bcadd($out[$vehicleId]['lifecycle'], $lifecycle, 2);

            $recovery = FleetDecimal::scale((string) $battery->disposal_recovery, 2);
            if (bccomp($recovery, '0.00', 2) === 1) {
                $inPeriod = true;
                if ($dateFrom !== null || $dateTo !== null) {
                    $disposedAt = $battery->disposed_at !== null
                        ? CarbonImmutable::parse((string) $battery->disposed_at)->toDateString()
                        : null;
                    $inPeriod = $disposedAt !== null
                        && ($dateFrom === null || $disposedAt >= $dateFrom)
                        && ($dateTo === null || $disposedAt <= $dateTo);
                }
                if ($inPeriod) {
                    $out[$vehicleId]['recovery'] = bcadd($out[$vehicleId]['recovery'], $recovery, 2);
                }
            }
        }

        return $out;
    }

    /**
     * Period kilometres from authoritative odometer history.
     * Returns null when inadequate historical mileage exists (never fabricates).
     *
     * @param  list<string>  $vehicleIds
     * @return array<string, numeric-string|null>
     */
    private function periodKilometresByVehicle(Company $company, array $vehicleIds, ?string $dateFrom, ?string $dateTo): array
    {
        /** @var array<string, numeric-string|null> $out */
        $out = [];
        foreach ($vehicleIds as $id) {
            $out[$id] = null;
        }

        if ($dateFrom === null && $dateTo === null) {
            // Without a reporting window, cost/km is unavailable — absolute odometer is not a period denominator.
            return $out;
        }

        $fromBound = $dateFrom ?? '1970-01-01';
        $toBound = $dateTo ?? CompanyBusinessClock::today($company);

        foreach ($vehicleIds as $vehicleId) {
            $startReading = VehicleOdometerLog::query()
                ->where('company_id', $company->id)
                ->where('vehicle_id', $vehicleId)
                ->whereDate('recorded_at', '<=', $fromBound)
                ->orderByDesc('recorded_at')
                ->orderByDesc('odometer_km')
                ->value('odometer_km');

            $endReading = VehicleOdometerLog::query()
                ->where('company_id', $company->id)
                ->where('vehicle_id', $vehicleId)
                ->whereDate('recorded_at', '<=', $toBound)
                ->orderByDesc('recorded_at')
                ->orderByDesc('odometer_km')
                ->value('odometer_km');

            if ($startReading === null || $endReading === null) {
                // Fall back: first and last readings strictly inside the window.
                $inside = VehicleOdometerLog::query()
                    ->where('company_id', $company->id)
                    ->where('vehicle_id', $vehicleId)
                    ->whereDate('recorded_at', '>=', $fromBound)
                    ->whereDate('recorded_at', '<=', $toBound)
                    ->orderBy('recorded_at')
                    ->orderBy('odometer_km')
                    ->get(['odometer_km']);

                if ($inside->count() < 2) {
                    continue;
                }

                $startReading = $inside->first()->odometer_km;
                $endReading = $inside->last()->odometer_km;
            }

            $start = FleetDecimal::scale((string) $startReading, 1);
            $end = FleetDecimal::scale((string) $endReading, 1);
            if (bccomp($end, $start, 1) === 1) {
                $out[$vehicleId] = FleetDecimal::scale(bcsub($end, $start, 1), 1);
            }
        }

        return $out;
    }

    private function capabilityAddonForReport(string $report): ?string
    {
        return match ($report) {
            'documents' => 'vehicle_documents',
            'tyres' => 'tyre_management',
            'batteries' => 'battery_management',
            'maintenance' => 'maintenance_management',
            'job_cards' => 'workshop_job_cards',
            'inventory', 'stock_movements', 'stock_transfers', 'stock_adjustments',
            'purchase_register', 'supplier_purchases', 'item_purchases', 'outstanding_purchases',
            'tyre_purchases', 'battery_purchases', 'gst_purchases' => 'spare_parts_inventory',
            'vehicle_costs' => null,
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  list<string>|null  $accessibleBranchIds
     * @return Builder<VehicleDocument>
     */
    private function documentExpiryQuery(Company $company, array $filters, ?array $accessibleBranchIds): Builder
    {
        $today = CompanyBusinessClock::today($company);
        $status = (string) ($filters['status'] ?? 'expiring');
        $query = VehicleDocument::query()
            ->with(['vehicle', 'documentType'])
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->where('is_current', true);

        if ($accessibleBranchIds !== null) {
            $query->where(static function (Builder $q) use ($accessibleBranchIds): void {
                $q->whereNull('branch_id')->orWhereIn('branch_id', $accessibleBranchIds);
            });
        }

        if ($status === 'expired') {
            $query->whereNotNull('expiry_date')->whereDate('expiry_date', '<', $today);
        } elseif ($status === 'valid') {
            $query->where(function ($q) use ($today): void {
                $q->whereNull('expiry_date')->orWhereDate('expiry_date', '>=', $today);
            });
        } else {
            $horizon = CarbonImmutable::parse($today)->addDays(30)->toDateString();
            $query->whereNotNull('expiry_date')
                ->whereDate('expiry_date', '>=', $today)
                ->whereDate('expiry_date', '<=', $horizon);
        }

        if (filled($filters['vehicle_id'] ?? null)) {
            $query->where('vehicle_id', (string) $filters['vehicle_id']);
        }
        if (filled($filters['search'] ?? null)) {
            $pattern = CaseInsensitiveLike::containsPattern(trim((string) $filters['search']));
            $query->where(function (Builder $q) use ($pattern): void {
                $q->whereRaw('LOWER(document_number) LIKE ?', [$pattern])
                    ->orWhereHas('vehicle', fn (Builder $vq) => $vq->whereRaw('LOWER(registration_number) LIKE ?', [$pattern]));
            });
        }

        return $query;
    }

    /**
     * @return array<string, mixed>
     */
    private function mapDocumentRow(VehicleDocument $doc, CarbonImmutable $todayImmutable): array
    {
        $vehicle = $doc->vehicle;
        $docType = $doc->documentType;

        return [
            'vehicle_number' => $vehicle !== null ? $vehicle->registration_number : '—',
            'document_type' => $docType !== null ? $docType->name : '—',
            'document_number' => $doc->document_number ?? '—',
            'issue_date' => $doc->issue_date !== null ? $doc->issue_date->toDateString() : null,
            'expiry_date' => $doc->expiry_date !== null ? $doc->expiry_date->toDateString() : null,
            'status' => $doc->derivedStatus($todayImmutable)->value,
            'amount' => FleetDecimal::scale($doc->document_amount ?? '0', 2),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  list<string>|null  $accessibleBranchIds
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, mixed>>, summary: array<string, mixed>}
     */
    private function exportDocumentExpiry(Company $company, array $filters, ?array $accessibleBranchIds): array
    {
        $today = CompanyBusinessClock::today($company);
        $todayImmutable = CarbonImmutable::parse($today);
        $query = $this->documentExpiryQuery($company, $filters, $accessibleBranchIds);
        $total = (clone $query)->count();
        $rows = $this->collectMappedRows(
            (clone $query)->orderBy('expiry_date'),
            fn (VehicleDocument $doc): array => $this->mapDocumentRow($doc, $todayImmutable),
        );

        return [
            'columns' => [
                ['key' => 'vehicle_number', 'label' => 'Vehicle'],
                ['key' => 'document_type', 'label' => 'Document Type'],
                ['key' => 'document_number', 'label' => 'Number'],
                ['key' => 'expiry_date', 'label' => 'Expiry'],
                ['key' => 'status', 'label' => 'Status'],
                ['key' => 'amount', 'label' => 'Amount'],
            ],
            'rows' => $rows,
            'summary' => ['total' => $total, 'as_of' => $today, 'exported_rows' => count($rows)],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  list<string>|null  $accessibleBranchIds
     * @return Builder<Tyre>
     */
    private function tyreRegisterQuery(Company $company, array $filters, ?array $accessibleBranchIds): Builder
    {
        $query = Tyre::query()->where('company_id', $company->id)->whereNull('deleted_at');
        if ($accessibleBranchIds !== null) {
            $query->where(static function (Builder $q) use ($accessibleBranchIds): void {
                $q->whereNull('branch_id')->orWhereIn('branch_id', $accessibleBranchIds);
            });
        }
        if (filled($filters['status'] ?? null)) {
            $query->where('status', (string) $filters['status']);
        }
        if (filled($filters['search'] ?? null)) {
            $pattern = CaseInsensitiveLike::containsPattern(trim((string) $filters['search']));
            $query->where(function (Builder $q) use ($pattern): void {
                $q->whereRaw('LOWER(internal_number) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(serial_number) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(brand) LIKE ?', [$pattern]);
            });
        }

        return $query;
    }

    /**
     * @return list<array{key: string, label: string}>
     */
    private function tyreRegisterColumns(): array
    {
        return [
            ['key' => 'internal_number', 'label' => 'Tyre No'],
            ['key' => 'brand', 'label' => 'Brand'],
            ['key' => 'size', 'label' => 'Size'],
            ['key' => 'status', 'label' => 'Status'],
            ['key' => 'cumulative_km', 'label' => 'KM'],
            ['key' => 'lifecycle_cost', 'label' => 'Lifecycle Cost'],
            ['key' => 'cost_per_km', 'label' => 'Cost/KM'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapTyreRow(Tyre $tyre, bool $canViewFinancial): array
    {
        $km = FleetDecimal::scale($tyre->cumulative_km, 1);
        $cost = bcsub(
            bcadd(bcadd(FleetDecimal::scale($tyre->purchase_cost, 2), FleetDecimal::scale($tyre->retread_cost_total, 2), 2), FleetDecimal::scale($tyre->repair_cost_total, 2), 2),
            FleetDecimal::scale($tyre->disposal_recovery, 2),
            2,
        );
        $cpk = bccomp($km, '0.0', 1) === 1 ? FleetDecimal::scale(bcdiv($cost, $km, 6), 4) : null;

        return [
            'internal_number' => $tyre->internal_number,
            'serial_number' => $tyre->serial_number,
            'brand' => $tyre->brand,
            'size' => $tyre->size,
            'status' => $tyre->status->value,
            'cumulative_km' => $km,
            'purchase_cost' => $canViewFinancial ? FleetDecimal::scale($tyre->purchase_cost, 2) : null,
            'lifecycle_cost' => $canViewFinancial ? $cost : null,
            'cost_per_km' => $canViewFinancial ? ($cpk ?? 'N/A') : null,
            'retread_count' => (string) $tyre->retread_count,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  list<string>|null  $accessibleBranchIds
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, mixed>>, summary: array<string, mixed>}
     */
    private function exportTyreRegister(Company $company, array $filters, ?array $accessibleBranchIds, bool $canViewFinancial): array
    {
        $query = $this->tyreRegisterQuery($company, $filters, $accessibleBranchIds);
        $total = (clone $query)->count();
        $rows = $this->collectMappedRowsChunked(
            $query,
            fn (Tyre $tyre): array => $this->mapTyreRow($tyre, $canViewFinancial),
        );
        usort($rows, static fn (array $a, array $b): int => strcmp((string) $a['internal_number'], (string) $b['internal_number']));

        return [
            'columns' => $this->tyreRegisterColumns(),
            'rows' => $rows,
            'summary' => ['total' => $total, 'exported_rows' => count($rows)],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  list<string>|null  $accessibleBranchIds
     * @return Builder<Battery>
     */
    private function batteryRegisterQuery(Company $company, array $filters, ?array $accessibleBranchIds): Builder
    {
        $query = Battery::query()->where('company_id', $company->id)->whereNull('deleted_at');
        if ($accessibleBranchIds !== null) {
            $query->where(static function (Builder $q) use ($accessibleBranchIds): void {
                $q->whereNull('branch_id')->orWhereIn('branch_id', $accessibleBranchIds);
            });
        }
        if (filled($filters['status'] ?? null)) {
            $query->where('status', (string) $filters['status']);
        }
        if (filled($filters['search'] ?? null)) {
            $pattern = CaseInsensitiveLike::containsPattern(trim((string) $filters['search']));
            $query->where(function (Builder $q) use ($pattern): void {
                $q->whereRaw('LOWER(internal_number) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(serial_number) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(brand) LIKE ?', [$pattern]);
            });
        }

        return $query;
    }

    /**
     * @return array<string, mixed>
     */
    private function mapBatteryRow(Battery $battery, bool $canViewFinancial): array
    {
        $cost = bcsub(
            bcadd(FleetDecimal::scale($battery->purchase_cost, 2), FleetDecimal::scale($battery->repair_cost_total, 2), 2),
            FleetDecimal::scale($battery->disposal_recovery, 2),
            2,
        );

        return [
            'internal_number' => $battery->internal_number,
            'serial_number' => $battery->serial_number,
            'brand' => $battery->brand,
            'model' => $battery->model ?? '—',
            'voltage' => (string) ($battery->voltage ?? '—'),
            'status' => $battery->status->value,
            'warranty_expiry' => $battery->warranty_expiry_date !== null ? $battery->warranty_expiry_date->toDateString() : null,
            'purchase_cost' => $canViewFinancial ? FleetDecimal::scale($battery->purchase_cost, 2) : null,
            'lifecycle_cost' => $canViewFinancial ? $cost : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  list<string>|null  $accessibleBranchIds
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, mixed>>, summary: array<string, mixed>}
     */
    private function exportBatteryRegister(Company $company, array $filters, ?array $accessibleBranchIds, bool $canViewFinancial): array
    {
        $query = $this->batteryRegisterQuery($company, $filters, $accessibleBranchIds);
        $total = (clone $query)->count();
        $rows = $this->collectMappedRowsChunked(
            (clone $query)->orderBy('internal_number'),
            fn (Battery $battery): array => $this->mapBatteryRow($battery, $canViewFinancial),
        );

        return [
            'columns' => [
                ['key' => 'internal_number', 'label' => 'Battery No'],
                ['key' => 'brand', 'label' => 'Brand'],
                ['key' => 'status', 'label' => 'Status'],
                ['key' => 'warranty_expiry', 'label' => 'Warranty'],
                ['key' => 'lifecycle_cost', 'label' => 'Lifecycle Cost'],
            ],
            'rows' => $rows,
            'summary' => ['total' => $total, 'exported_rows' => count($rows)],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  list<string>|null  $accessibleBranchIds
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, mixed>>, summary: array<string, mixed>}
     */
    private function exportMaintenanceRegister(Company $company, array $filters, ?array $accessibleBranchIds, bool $canViewFinancial): array
    {
        $view = (string) ($filters['view'] ?? 'register');
        if ($view === 'upcoming') {
            $today = CompanyBusinessClock::today($company);
            $query = VehicleServiceSchedule::query()
                ->with('vehicle')
                ->where('company_id', $company->id)
                ->whereNull('deleted_at')
                ->where('status', '!=', 'cancelled')
                ->where(function ($q) use ($today): void {
                    $q->whereDate('next_due_date', '<=', CarbonImmutable::parse($today)->addDays(30)->toDateString())
                        ->orWhereNotNull('next_due_odometer_km');
                });
            if ($accessibleBranchIds !== null) {
                $query->where(static function (Builder $q) use ($accessibleBranchIds): void {
                    $q->whereNull('branch_id')->orWhereIn('branch_id', $accessibleBranchIds);
                });
            }

            $total = (clone $query)->count();
            $rows = $this->collectMappedRowsChunked(
                (clone $query)->orderBy('next_due_date'),
                static function (VehicleServiceSchedule $s): array {
                    return [
                        'vehicle_number' => $s->vehicle->registration_number,
                        'title' => $s->schedule_title,
                        'next_due_date' => $s->next_due_date !== null ? $s->next_due_date->toDateString() : null,
                        'next_due_odometer' => $s->next_due_odometer_km !== null ? (string) $s->next_due_odometer_km : null,
                        'status' => $s->status->value,
                    ];
                },
            );

            return [
                'columns' => [
                    ['key' => 'vehicle_number', 'label' => 'Vehicle'],
                    ['key' => 'title', 'label' => 'Service'],
                    ['key' => 'next_due_date', 'label' => 'Due Date'],
                    ['key' => 'next_due_odometer', 'label' => 'Due Odo'],
                    ['key' => 'status', 'label' => 'Status'],
                ],
                'rows' => $rows,
                'summary' => ['total' => $total, 'view' => 'upcoming', 'exported_rows' => count($rows)],
            ];
        }

        $query = VehicleMaintenanceRecord::query()
            ->with('vehicle')
            ->where('company_id', $company->id)
            ->whereNull('deleted_at');
        if ($accessibleBranchIds !== null) {
            $query->where(static function (Builder $q) use ($accessibleBranchIds): void {
                $q->whereNull('branch_id')->orWhereIn('branch_id', $accessibleBranchIds);
            });
        }
        if (filled($filters['vehicle_id'] ?? null)) {
            $query->where('vehicle_id', (string) $filters['vehicle_id']);
        }

        $total = (clone $query)->count();
        $rows = $this->collectMappedRowsChunked(
            (clone $query)->orderByDesc('reported_date'),
            fn (VehicleMaintenanceRecord $r): array => [
                'record_number' => $r->record_number,
                'vehicle_number' => $r->vehicle->registration_number,
                'workflow_mode' => $r->workflow_mode->value,
                'status' => $r->status->value,
                'maintenance_date' => ($r->maintenance_date ?? $r->reported_date)->toDateString(),
                'total_cost' => $canViewFinancial ? FleetDecimal::scale($r->total_cost ?? '0', 2) : null,
                'parts_cost' => $canViewFinancial ? FleetDecimal::scale($r->parts_cost_total ?? '0', 2) : null,
                'labour_cost' => $canViewFinancial ? FleetDecimal::scale($r->labour_charges ?? '0', 2) : null,
            ],
        );

        return [
            'columns' => [
                ['key' => 'record_number', 'label' => 'Record'],
                ['key' => 'vehicle_number', 'label' => 'Vehicle'],
                ['key' => 'workflow_mode', 'label' => 'Mode'],
                ['key' => 'status', 'label' => 'Status'],
                ['key' => 'total_cost', 'label' => 'Total Cost'],
            ],
            'rows' => $rows,
            'summary' => ['total' => $total, 'view' => 'register', 'exported_rows' => count($rows)],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  list<string>|null  $accessibleBranchIds
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, mixed>>, summary: array<string, mixed>}
     */
    private function exportInventoryReport(Company $company, array $filters, ?array $accessibleBranchIds, bool $canViewFinancial): array
    {
        $view = (string) ($filters['view'] ?? 'valuation');
        $query = StoreStockBalance::query()
            ->with(['store', 'sparePart'])
            ->where('company_id', $company->id)
            ->where('physical_qty', '>', 0);

        if ($view === 'low_stock') {
            $query = StoreStockBalance::query()
                ->with(['store', 'sparePart'])
                ->where('store_stock_balances.company_id', $company->id)
                ->join('spare_parts', 'spare_parts.id', '=', 'store_stock_balances.spare_part_id')
                ->whereNull('spare_parts.deleted_at')
                ->where('spare_parts.reorder_level', '>', 0)
                ->whereColumn('store_stock_balances.physical_qty', '<=', 'spare_parts.reorder_level')
                ->select('store_stock_balances.*');
        }

        if ($accessibleBranchIds !== null) {
            $query->whereHas('store', static function (Builder $storeQuery) use ($accessibleBranchIds): void {
                $storeQuery->whereNull('branch_id')->orWhereIn('branch_id', $accessibleBranchIds);
            });
        }

        $total = (clone $query)->count();
        $rows = $this->collectMappedRows(
            (clone $query)->orderBy('spare_part_id'),
            static function (StoreStockBalance $bal) use ($canViewFinancial): array {
                $part = $bal->sparePart;
                $store = $bal->store;

                return [
                    'store' => $store !== null ? $store->name : '—',
                    'part_code' => $part !== null ? $part->part_code : '—',
                    'part_name' => $part !== null ? $part->name : '—',
                    'quantity' => FleetDecimal::scale($bal->physical_qty, 3),
                    'avg_cost' => $canViewFinancial ? FleetDecimal::scale($bal->weighted_avg_cost, 4) : null,
                    'value' => $canViewFinancial ? FleetDecimal::scale($bal->total_value, 2) : null,
                    'reorder_level' => $part !== null ? FleetDecimal::scale($part->reorder_level ?? '0', 3) : '0.000',
                ];
            },
        );

        $totalValueQuery = StoreStockBalance::query()->where('company_id', $company->id);
        if ($accessibleBranchIds !== null) {
            $totalValueQuery->whereHas('store', static function (Builder $storeQuery) use ($accessibleBranchIds): void {
                $storeQuery->whereNull('branch_id')->orWhereIn('branch_id', $accessibleBranchIds);
            });
        }
        $totalValue = $canViewFinancial ? $totalValueQuery->sum('total_value') : null;

        return [
            'columns' => [
                ['key' => 'store', 'label' => 'Store'],
                ['key' => 'part_code', 'label' => 'Part Code'],
                ['key' => 'part_name', 'label' => 'Part'],
                ['key' => 'quantity', 'label' => 'Qty'],
                ['key' => 'avg_cost', 'label' => 'Avg Cost'],
                ['key' => 'value', 'label' => 'Value'],
            ],
            'rows' => $rows,
            'summary' => [
                'total' => $total,
                'closing_stock_value' => $canViewFinancial ? FleetDecimal::scale((string) ($totalValue ?? 0), 2) : null,
                'view' => $view,
                'financial_visible' => $canViewFinancial,
                'exported_rows' => count($rows),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  list<string>|null  $accessibleBranchIds
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, mixed>>, summary: array<string, mixed>}
     */
    private function exportVehicleCostAnalysis(Company $company, array $filters, ?array $accessibleBranchIds): array
    {
        $dateFrom = filled($filters['date_from'] ?? null)
            ? CarbonImmutable::parse((string) $filters['date_from'])->toDateString()
            : null;
        $dateTo = filled($filters['date_to'] ?? null)
            ? CarbonImmutable::parse((string) $filters['date_to'])->toDateString()
            : null;

        $baseQuery = Vehicle::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->where('ownership', 'own')
            ->when($accessibleBranchIds !== null, static function (Builder $q) use ($accessibleBranchIds): void {
                $q->where(static function (Builder $inner) use ($accessibleBranchIds): void {
                    $inner->whereNull('branch_id')->orWhereIn('branch_id', $accessibleBranchIds);
                });
            })
            ->when(filled($filters['vehicle_id'] ?? null), static fn (Builder $q) => $q->whereKey((string) $filters['vehicle_id']))
            ->orderBy('registration_number');

        $total = (clone $baseQuery)->count();
        $rows = [];
        $fleetOperating = '0.00';
        $vehicleBuffer = [];

        foreach ($baseQuery->cursor() as $vehicle) {
            $vehicleBuffer[] = $vehicle;
            if (count($vehicleBuffer) < 25) {
                continue;
            }
            $rows = array_merge($rows, $this->mapVehicleCostRows($company, $vehicleBuffer, $dateFrom, $dateTo, $fleetOperating));
            $vehicleBuffer = [];
        }

        if ($vehicleBuffer !== []) {
            $rows = array_merge($rows, $this->mapVehicleCostRows($company, $vehicleBuffer, $dateFrom, $dateTo, $fleetOperating));
        }

        return [
            'columns' => $this->vehicleCostColumns(),
            'rows' => $rows,
            'summary' => [
                'total' => $total,
                'period_from' => $dateFrom,
                'period_to' => $dateTo,
                'fleet_operating_cost' => FleetDecimal::scale($fleetOperating, 2),
                'exported_rows' => count($rows),
            ],
        ];
    }

    /**
     * @param  list<Vehicle>  $vehicles
     * @return list<array<string, mixed>>
     */
    private function mapVehicleCostRows(Company $company, array $vehicles, ?string $dateFrom, ?string $dateTo, string &$fleetOperating): array
    {
        $vehicleIds = array_map(static fn (Vehicle $v): string => $v->id, $vehicles);
        $tripCosts = $this->aggregateTripExpenseCosts($company, $vehicleIds, $dateFrom, $dateTo);
        $maintCosts = $this->aggregateStandaloneMaintenanceCosts($company, $vehicleIds, $dateFrom, $dateTo);
        $jobCardCosts = $this->aggregateCompletedJobCardCosts($company, $vehicleIds, $dateFrom, $dateTo);
        $documentCosts = $this->aggregateDocumentCosts($company, $vehicleIds, $dateFrom, $dateTo);
        $tyreAnalytics = $this->aggregateTyreLifecycleAnalytics($company, $vehicleIds, $dateFrom, $dateTo);
        $batteryAnalytics = $this->aggregateBatteryLifecycleAnalytics($company, $vehicleIds, $dateFrom, $dateTo);
        $periodKmByVehicle = $this->periodKilometresByVehicle($company, $vehicleIds, $dateFrom, $dateTo);

        $rows = [];
        foreach ($vehicles as $v) {
            $diesel = FleetDecimal::scale($tripCosts[$v->id]['diesel'] ?? '0', 2);
            $fastag = FleetDecimal::scale($tripCosts[$v->id]['fastag'] ?? '0', 2);
            $otherTrip = FleetDecimal::scale($tripCosts[$v->id]['other'] ?? '0', 2);
            $tripTotal = FleetDecimal::scale(bcadd(bcadd($diesel, $fastag, 2), $otherTrip, 2), 2);

            $maint = FleetDecimal::scale($maintCosts[$v->id]['total'] ?? '0', 2);
            $parts = FleetDecimal::scale($maintCosts[$v->id]['parts'] ?? '0', 2);
            $labour = FleetDecimal::scale($maintCosts[$v->id]['labour'] ?? '0', 2);
            $jobCard = FleetDecimal::scale($jobCardCosts[$v->id] ?? '0', 2);
            $documents = FleetDecimal::scale($documentCosts[$v->id] ?? '0', 2);

            $tyreLifecycle = FleetDecimal::scale($tyreAnalytics[$v->id]['lifecycle'] ?? '0', 2);
            $tyreRecovery = FleetDecimal::scale($tyreAnalytics[$v->id]['recovery'] ?? '0', 2);
            $batteryLifecycle = FleetDecimal::scale($batteryAnalytics[$v->id]['lifecycle'] ?? '0', 2);
            $batteryRecovery = FleetDecimal::scale($batteryAnalytics[$v->id]['recovery'] ?? '0', 2);
            $recovery = FleetDecimal::scale(bcadd($tyreRecovery, $batteryRecovery, 2), 2);

            $gross = FleetDecimal::scale(
                bcadd(bcadd(bcadd(bcadd($tripTotal, $maint, 2), $jobCard, 2), $documents, 2), '0.00', 2),
                2,
            );
            $operating = FleetDecimal::scale(bcsub($gross, $recovery, 2), 2);
            $fleetOperating = FleetDecimal::scale(bcadd(FleetDecimal::scale($fleetOperating, 2), $operating, 2), 2);

            $periodKm = $periodKmByVehicle[$v->id] ?? null;
            $cpk = ($periodKm !== null && bccomp($periodKm, '0.0', 1) === 1)
                ? FleetDecimal::scale(bcdiv($operating, $periodKm, 6), 4)
                : null;

            $rows[] = [
                'vehicle_id' => $v->id,
                'vehicle_number' => $v->registration_number,
                'period_km' => $periodKm,
                'current_odometer_km' => $v->current_odometer_km !== null
                    ? FleetDecimal::scale((string) $v->current_odometer_km, 1)
                    : null,
                'diesel_cost' => $diesel,
                'fastag_cost' => $fastag,
                'other_trip_expenses' => $otherTrip,
                'trip_expenses' => $tripTotal,
                'maintenance_cost' => $maint,
                'job_card_cost' => $jobCard,
                'parts_consumed' => $parts,
                'labour_cost' => $labour,
                'document_renewal_cost' => $documents,
                'asset_recovery' => $recovery,
                'tyre_lifecycle_cost' => $tyreLifecycle,
                'battery_lifecycle_cost' => $batteryLifecycle,
                'total_operating_cost' => $operating,
                'cost_per_km' => $cpk ?? 'N/A',
                'cost_per_km_available' => $cpk !== null,
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{rows: mixed, columns: list<array{key: string, label: string}>, summary: array<string, mixed>}
     */
    private function jobCardReport(User $actor, Company $company, Branch $branch, array $filters, int $perPage, bool $canViewFinancial): array
    {
        $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_MAINTENANCE_VIEW,
            'workshop_job_cards',
            requireMutation: false,
        );

        $paginator = $this->jobCards->jobCardsQuery($actor, $company, $branch, $filters)
            ->paginate($perPage)
            ->through(fn (JobCard $jc): array => $this->mapJobCardRow($jc, $canViewFinancial));

        return [
            'rows' => $paginator,
            'columns' => $this->jobCardColumns(),
            'summary' => ['total' => $paginator->total()],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, mixed>>, summary: array<string, mixed>}
     */
    private function exportJobCardReport(User $actor, Company $company, Branch $branch, array $filters, bool $canViewFinancial): array
    {
        $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_MAINTENANCE_VIEW,
            'workshop_job_cards',
            requireMutation: false,
        );

        $query = $this->jobCards->jobCardsQuery($actor, $company, $branch, $filters);
        $total = (clone $query)->count();
        $rows = $this->collectMappedRowsChunked(
            $query,
            fn (JobCard $jc): array => $this->mapJobCardRow($jc, $canViewFinancial),
        );

        return [
            'columns' => $this->jobCardColumns(),
            'rows' => $rows,
            'summary' => ['total' => $total, 'exported_rows' => count($rows)],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapJobCardRow(JobCard $jc, bool $canViewFinancial): array
    {
        return [
            'job_card_number' => $jc->job_card_number,
            'vehicle_number' => $jc->vehicle !== null ? $jc->vehicle->registration_number : '—',
            'workshop' => $jc->workshop !== null ? $jc->workshop->name : '—',
            'status' => $jc->status->value,
            'start_date' => $jc->start_date->toDateString(),
            'completed_date' => $jc->completed_date?->toDateString(),
            'actual_total_cost' => $canViewFinancial ? FleetDecimal::scale($jc->actual_total_cost ?? '0', 2) : null,
        ];
    }

    /**
     * @return list<array{key: string, label: string}>
     */
    private function jobCardColumns(): array
    {
        return [
            ['key' => 'job_card_number', 'label' => 'Job Card'],
            ['key' => 'vehicle_number', 'label' => 'Vehicle'],
            ['key' => 'workshop', 'label' => 'Workshop'],
            ['key' => 'status', 'label' => 'Status'],
            ['key' => 'actual_total_cost', 'label' => 'Actual Cost'],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{rows: mixed, columns: list<array{key: string, label: string}>, summary: array<string, mixed>}
     */
    private function stockMovementReport(User $actor, Company $company, Branch $branch, array $filters, int $perPage, bool $canViewFinancial): array
    {
        $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_INVENTORY_VIEW,
            'spare_parts_inventory',
            requireMutation: false,
        );

        $movementFilters = $this->stockMovementFilters($filters);
        $paginator = $this->stockLedger->movementHistoryQuery($actor, $company, $movementFilters)
            ->paginate($perPage)
            ->through(fn (StockMovement $movement): array => $this->mapStockMovementRow($movement, $canViewFinancial));

        return [
            'rows' => $paginator,
            'columns' => $this->stockMovementColumns(),
            'summary' => ['total' => $paginator->total()],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, mixed>>, summary: array<string, mixed>}
     */
    private function exportStockMovementReport(User $actor, Company $company, Branch $branch, array $filters, bool $canViewFinancial): array
    {
        $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_INVENTORY_VIEW,
            'spare_parts_inventory',
            requireMutation: false,
        );

        $movementFilters = $this->stockMovementFilters($filters);
        $query = $this->stockLedger->movementHistoryQuery($actor, $company, $movementFilters);
        $total = (clone $query)->count('stock_movements.id');
        $rows = $this->collectMappedRows(
            $query,
            fn (StockMovement $movement): array => $this->mapStockMovementRow($movement, $canViewFinancial),
        );

        return [
            'columns' => $this->stockMovementColumns(),
            'rows' => $rows,
            'summary' => ['total' => $total, 'exported_rows' => count($rows)],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function stockMovementFilters(array $filters): array
    {
        $movementFilters = array_filter([
            'store_id' => $filters['store_id'] ?? null,
            'spare_part_id' => $filters['spare_part_id'] ?? null,
            'transaction_type' => $filters['transaction_type'] ?? null,
            'from_date' => $filters['from_date'] ?? null,
            'to_date' => $filters['to_date'] ?? null,
        ], static fn (mixed $value): bool => filled($value));

        if (($filters['view'] ?? '') === 'consumption') {
            $movementFilters['consumption_only'] = true;
        }

        return $movementFilters;
    }

    /**
     * @return array<string, mixed>
     */
    private function mapStockMovementRow(StockMovement $movement, bool $canViewFinancial): array
    {
        $part = $movement->sparePart;
        $store = $movement->store;

        return [
            'transaction_date' => $movement->transaction_date->toDateString(),
            'transaction_type' => $movement->transaction_type->value,
            'store' => $store !== null ? $store->name : '—',
            'part_code' => $part !== null ? $part->part_code : '—',
            'qty_in' => FleetDecimal::scale($movement->qty_in, 3),
            'qty_out' => FleetDecimal::scale($movement->qty_out, 3),
            'unit_cost' => $canViewFinancial ? FleetDecimal::scale($movement->unit_cost, 6) : null,
            'total_value' => $canViewFinancial ? FleetDecimal::scale($movement->total_value, 4) : null,
            'source_document_number' => $movement->source_document_number ?? '—',
        ];
    }

    /**
     * @return list<array{key: string, label: string}>
     */
    private function stockMovementColumns(): array
    {
        return [
            ['key' => 'transaction_date', 'label' => 'Date'],
            ['key' => 'transaction_type', 'label' => 'Type'],
            ['key' => 'store', 'label' => 'Store'],
            ['key' => 'part_code', 'label' => 'Part'],
            ['key' => 'qty_in', 'label' => 'Qty In'],
            ['key' => 'qty_out', 'label' => 'Qty Out'],
            ['key' => 'total_value', 'label' => 'Value'],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{rows: mixed, columns: list<array{key: string, label: string}>, summary: array<string, mixed>}
     */
    private function stockTransferReport(User $actor, Company $company, Branch $branch, array $filters, int $perPage, bool $canViewFinancial): array
    {
        $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_INVENTORY_VIEW,
            'spare_parts_inventory',
            requireMutation: false,
        );

        $paginator = $this->stockTransfers->transfersQuery($actor, $company, $filters)
            ->paginate($perPage)
            ->through(fn (StockTransfer $transfer): array => $this->mapStockTransferRow($transfer, $canViewFinancial));

        return [
            'rows' => $paginator,
            'columns' => $this->stockTransferColumns(),
            'summary' => ['total' => $paginator->total()],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, mixed>>, summary: array<string, mixed>}
     */
    private function exportStockTransferReport(User $actor, Company $company, array $filters, bool $canViewFinancial): array
    {
        $query = $this->stockTransfers->transfersQuery($actor, $company, $filters);
        $total = (clone $query)->count();
        $rows = $this->collectMappedRowsChunked(
            $query,
            fn (StockTransfer $transfer): array => $this->mapStockTransferRow($transfer, $canViewFinancial),
        );

        return [
            'columns' => $this->stockTransferColumns(),
            'rows' => $rows,
            'summary' => ['total' => $total, 'exported_rows' => count($rows)],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapStockTransferRow(StockTransfer $transfer, bool $canViewFinancial): array
    {
        $lineCount = $transfer->relationLoaded('items') ? $transfer->items->count() : 0;

        return [
            'transfer_number' => $transfer->transfer_number,
            'transfer_date' => $transfer->transfer_date->toDateString(),
            'source_store' => $transfer->sourceStore !== null ? $transfer->sourceStore->name : '—',
            'destination_store' => $transfer->destinationStore !== null ? $transfer->destinationStore->name : '—',
            'status' => $transfer->status->value,
            'line_count' => (string) $lineCount,
            'value_hint' => $canViewFinancial ? 'see ledger' : null,
        ];
    }

    /**
     * @return list<array{key: string, label: string}>
     */
    private function stockTransferColumns(): array
    {
        return [
            ['key' => 'transfer_number', 'label' => 'Transfer'],
            ['key' => 'transfer_date', 'label' => 'Date'],
            ['key' => 'source_store', 'label' => 'From'],
            ['key' => 'destination_store', 'label' => 'To'],
            ['key' => 'status', 'label' => 'Status'],
            ['key' => 'line_count', 'label' => 'Lines'],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{rows: mixed, columns: list<array{key: string, label: string}>, summary: array<string, mixed>}
     */
    private function stockAdjustmentReport(User $actor, Company $company, Branch $branch, array $filters, int $perPage, bool $canViewFinancial): array
    {
        $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_INVENTORY_VIEW,
            'spare_parts_inventory',
            requireMutation: false,
        );

        $paginator = $this->stockAdjustments->adjustmentsQuery($actor, $company, $filters)
            ->paginate($perPage)
            ->through(fn (StockAdjustment $adjustment): array => $this->mapStockAdjustmentRow($adjustment, $canViewFinancial));

        return [
            'rows' => $paginator,
            'columns' => $this->stockAdjustmentColumns(),
            'summary' => ['total' => $paginator->total()],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, mixed>>, summary: array<string, mixed>}
     */
    private function exportStockAdjustmentReport(User $actor, Company $company, array $filters, bool $canViewFinancial): array
    {
        $query = $this->stockAdjustments->adjustmentsQuery($actor, $company, $filters);
        $total = (clone $query)->count();
        $rows = $this->collectMappedRowsChunked(
            $query,
            fn (StockAdjustment $adjustment): array => $this->mapStockAdjustmentRow($adjustment, $canViewFinancial),
        );

        return [
            'columns' => $this->stockAdjustmentColumns(),
            'rows' => $rows,
            'summary' => ['total' => $total, 'exported_rows' => count($rows)],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapStockAdjustmentRow(StockAdjustment $adjustment, bool $canViewFinancial): array
    {
        $lineCount = $adjustment->relationLoaded('items') ? $adjustment->items->count() : 0;

        return [
            'adjustment_number' => $adjustment->adjustment_number,
            'count_date' => $adjustment->count_date->toDateString(),
            'store' => $adjustment->store !== null ? $adjustment->store->name : '—',
            'status' => $adjustment->status,
            'reason' => $adjustment->reason,
            'line_count' => (string) $lineCount,
            'financial_visible' => $canViewFinancial,
        ];
    }

    /**
     * @return list<array{key: string, label: string}>
     */
    private function stockAdjustmentColumns(): array
    {
        return [
            ['key' => 'adjustment_number', 'label' => 'Adjustment'],
            ['key' => 'count_date', 'label' => 'Count Date'],
            ['key' => 'store', 'label' => 'Store'],
            ['key' => 'status', 'label' => 'Status'],
            ['key' => 'reason', 'label' => 'Reason'],
        ];
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @param  callable(TModel): array<string, mixed>  $mapper
     * @return list<array<string, mixed>>
     */
    private function collectMappedRows(Builder $query, callable $mapper): array
    {
        $rows = [];
        foreach ($query->cursor() as $model) {
            $rows[] = $mapper($model);
        }

        return $rows;
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @param  callable(TModel): array<string, mixed>  $mapper
     * @return list<array<string, mixed>>
     */
    private function collectMappedRowsChunked(Builder $query, callable $mapper): array
    {
        $rows = [];
        (clone $query)->reorder()->chunkById(self::EXPORT_CHUNK_SIZE, function (Collection $chunk) use (&$rows, $mapper): void {
            foreach ($chunk as $model) {
                $rows[] = $mapper($model);
            }
        });

        return $rows;
    }

    /**
     * @param  array{rows: mixed, columns: list<array{key: string, label: string}>, summary: array<string, mixed>}  $built
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, mixed>>, title: string, summary: array<string, mixed>}
     */
    private function exportBuiltReport(array $built, string $title): array
    {
        $rows = $built['rows'];
        if ($rows instanceof LengthAwarePaginator) {
            $rows = $rows->items();
        }

        return [
            'columns' => $built['columns'],
            'rows' => array_values(is_array($rows) ? $rows : []),
            'title' => $title,
            'summary' => $built['summary'],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  list<string>|null  $accessibleBranchIds
     * @return array{rows: mixed, columns: list<array{key: string, label: string}>, summary: array<string, mixed>}
     */
    private function purchaseRegisterReport(Company $company, array $filters, int $perPage, ?array $accessibleBranchIds, bool $canViewFinancial): array
    {
        $query = $this->purchaseReportQuery($company, $filters, $accessibleBranchIds)
            ->with(['store', 'supplier', 'items']);

        $paginator = $query->orderByDesc('receipt_date')->orderByDesc('created_at')->paginate($perPage)->through(
            function (InventoryPurchase $purchase) use ($canViewFinancial): array {
                $outstanding = $this->purchases->remainingPayableForPurchase($purchase);

                return [
                    'purchase_number' => $purchase->purchase_number,
                    'receipt_date' => $purchase->receipt_date->toDateString(),
                    'supplier_name' => $purchase->supplier->name,
                    'supplier_invoice_number' => $purchase->supplier_invoice_number ?? '—',
                    'store' => $purchase->store->name,
                    'asset_category' => $purchase->items->map(fn (InventoryPurchaseItem $item): string => (string) ($item->classification_snapshot ?: 'spare'))->unique()->implode(', '),
                    'taxable_amount' => $canViewFinancial ? $purchase->taxableAmount() : null,
                    'gst_amount' => $canViewFinancial ? FleetDecimal::scale((string) $purchase->gst_amount, 2) : null,
                    'total_amount' => $canViewFinancial ? FleetDecimal::scale((string) $purchase->total_amount, 2) : null,
                    'paid_amount' => $canViewFinancial ? FleetDecimal::scale((string) $purchase->paid_amount, 2) : null,
                    'outstanding_amount' => $canViewFinancial ? $outstanding : null,
                    'payment_status' => $purchase->payment_status->label(),
                    'status' => $purchase->status,
                ];
            },
        );

        return [
            'rows' => $paginator,
            'columns' => [
                ['key' => 'purchase_number', 'label' => 'Purchase'],
                ['key' => 'receipt_date', 'label' => 'Date'],
                ['key' => 'supplier_name', 'label' => 'Supplier'],
                ['key' => 'supplier_invoice_number', 'label' => 'Invoice'],
                ['key' => 'store', 'label' => 'Store'],
                ['key' => 'asset_category', 'label' => 'Category'],
                ['key' => 'taxable_amount', 'label' => 'Taxable'],
                ['key' => 'gst_amount', 'label' => 'GST'],
                ['key' => 'total_amount', 'label' => 'Total'],
                ['key' => 'paid_amount', 'label' => 'Paid'],
                ['key' => 'outstanding_amount', 'label' => 'Outstanding'],
                ['key' => 'payment_status', 'label' => 'Payment'],
                ['key' => 'status', 'label' => 'Status'],
            ],
            'summary' => [
                'total' => $paginator->total(),
                'financial_visible' => $canViewFinancial,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  list<string>|null  $accessibleBranchIds
     * @return array{rows: mixed, columns: list<array{key: string, label: string}>, summary: array<string, mixed>}
     */
    private function supplierPurchaseReport(Company $company, array $filters, int $perPage, ?array $accessibleBranchIds, bool $canViewFinancial): array
    {
        $query = $this->purchaseReportQuery($company, $filters, $accessibleBranchIds)
            ->join('parties', 'parties.id', '=', 'inventory_purchases.supplier_party_id')
            ->selectRaw('inventory_purchases.supplier_party_id, parties.name as supplier_name, COUNT(*) as purchase_count, COALESCE(SUM(inventory_purchases.total_amount),0) as total_amount, COALESCE(SUM(inventory_purchases.gst_amount),0) as gst_amount, COALESCE(SUM(inventory_purchases.paid_amount),0) as paid_amount')
            ->groupBy('inventory_purchases.supplier_party_id', 'parties.name')
            ->orderBy('parties.name');

        $paginator = $query->paginate($perPage);
        $paginator->setCollection($paginator->getCollection()->map(static function (InventoryPurchase $row) use ($canViewFinancial): array {
            $total = FleetDecimal::scale((string) $row->getAttribute('total_amount'), 2);
            $paid = FleetDecimal::scale((string) $row->getAttribute('paid_amount'), 2);

            return [
                'supplier_name' => (string) $row->getAttribute('supplier_name'),
                'purchase_count' => (int) $row->getAttribute('purchase_count'),
                'gst_amount' => $canViewFinancial ? FleetDecimal::scale((string) $row->getAttribute('gst_amount'), 2) : null,
                'total_amount' => $canViewFinancial ? $total : null,
                'paid_amount' => $canViewFinancial ? $paid : null,
                'outstanding_amount' => $canViewFinancial ? bcsub($total, $paid, 2) : null,
            ];
        }));

        return [
            'rows' => $paginator,
            'columns' => [
                ['key' => 'supplier_name', 'label' => 'Supplier'],
                ['key' => 'purchase_count', 'label' => 'Purchases'],
                ['key' => 'gst_amount', 'label' => 'GST'],
                ['key' => 'total_amount', 'label' => 'Total'],
                ['key' => 'paid_amount', 'label' => 'Paid'],
                ['key' => 'outstanding_amount', 'label' => 'Outstanding'],
            ],
            'summary' => ['total' => $paginator->total(), 'financial_visible' => $canViewFinancial],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  list<string>|null  $accessibleBranchIds
     * @return array{rows: mixed, columns: list<array{key: string, label: string}>, summary: array<string, mixed>}
     */
    private function itemPurchaseReport(Company $company, array $filters, int $perPage, ?array $accessibleBranchIds, bool $canViewFinancial): array
    {
        $query = InventoryPurchaseItem::query()
            ->join('inventory_purchases', 'inventory_purchases.id', '=', 'inventory_purchase_items.inventory_purchase_id')
            ->join('spare_parts', 'spare_parts.id', '=', 'inventory_purchase_items.spare_part_id')
            ->where('inventory_purchases.company_id', $company->id)
            ->where('inventory_purchases.status', 'received')
            ->whereNull('inventory_purchases.deleted_at')
            ->selectRaw('inventory_purchase_items.spare_part_id, spare_parts.part_code, COALESCE(inventory_purchase_items.item_name_snapshot, spare_parts.name) as item_name, COALESCE(inventory_purchase_items.classification_snapshot, spare_parts.part_classification) as asset_category, COALESCE(SUM(inventory_purchase_items.quantity),0) as quantity, COALESCE(SUM(inventory_purchase_items.taxable_amount),0) as taxable_amount, COALESCE(SUM(inventory_purchase_items.gst_amount),0) as gst_amount, COALESCE(SUM(inventory_purchase_items.line_total),0) as total_amount')
            ->groupBy('inventory_purchase_items.spare_part_id', 'spare_parts.part_code', 'inventory_purchase_items.item_name_snapshot', 'spare_parts.name', 'inventory_purchase_items.classification_snapshot', 'spare_parts.part_classification')
            ->orderBy('spare_parts.part_code');

        $this->applyPurchaseReportFilters($query, $filters, $accessibleBranchIds);

        $paginator = $query->paginate($perPage);
        $paginator->setCollection($paginator->getCollection()->map(static function (InventoryPurchaseItem $row) use ($canViewFinancial): array {
            return [
                'part_code' => (string) $row->getAttribute('part_code'),
                'item_name' => (string) $row->getAttribute('item_name'),
                'asset_category' => (string) $row->getAttribute('asset_category'),
                'quantity' => FleetDecimal::scale((string) $row->getAttribute('quantity'), 3),
                'taxable_amount' => $canViewFinancial ? FleetDecimal::scale((string) $row->getAttribute('taxable_amount'), 2) : null,
                'gst_amount' => $canViewFinancial ? FleetDecimal::scale((string) $row->getAttribute('gst_amount'), 2) : null,
                'total_amount' => $canViewFinancial ? FleetDecimal::scale((string) $row->getAttribute('total_amount'), 2) : null,
            ];
        }));

        return [
            'rows' => $paginator,
            'columns' => [
                ['key' => 'part_code', 'label' => 'Item'],
                ['key' => 'item_name', 'label' => 'Name'],
                ['key' => 'asset_category', 'label' => 'Category'],
                ['key' => 'quantity', 'label' => 'Qty'],
                ['key' => 'taxable_amount', 'label' => 'Taxable'],
                ['key' => 'gst_amount', 'label' => 'GST'],
                ['key' => 'total_amount', 'label' => 'Total'],
            ],
            'summary' => ['total' => $paginator->total(), 'financial_visible' => $canViewFinancial],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  list<string>|null  $accessibleBranchIds
     * @return array{rows: mixed, columns: list<array{key: string, label: string}>, summary: array<string, mixed>}
     */
    private function outstandingPurchaseReport(Company $company, array $filters, int $perPage, ?array $accessibleBranchIds, bool $canViewFinancial): array
    {
        $query = $this->purchaseReportQuery($company, $filters, $accessibleBranchIds)
            ->where('status', 'received')
            ->whereRaw(
                'inventory_purchases.total_amount - inventory_purchases.paid_amount - COALESCE((
                    select sum(inventory_purchase_returns.total_amount)
                    from inventory_purchase_returns
                    where inventory_purchase_returns.inventory_purchase_id = inventory_purchases.id
                      and inventory_purchase_returns.settlement_type = ?
                      and inventory_purchase_returns.deleted_at is null
                ), 0) > 0',
                ['vendor_credit'],
            )
            ->with(['supplier', 'store', 'items']);

        $paginator = $query->orderByDesc('receipt_date')->paginate($perPage)->through(
            function (InventoryPurchase $purchase) use ($canViewFinancial): array {
                $outstanding = $this->purchases->remainingPayableForPurchase($purchase);

                return [
                    'purchase_number' => $purchase->purchase_number,
                    'receipt_date' => $purchase->receipt_date->toDateString(),
                    'supplier_name' => $purchase->supplier->name,
                    'total_amount' => $canViewFinancial ? FleetDecimal::scale((string) $purchase->total_amount, 2) : null,
                    'paid_amount' => $canViewFinancial ? FleetDecimal::scale((string) $purchase->paid_amount, 2) : null,
                    'outstanding_amount' => $canViewFinancial ? $outstanding : null,
                    'payment_status' => $purchase->payment_status->label(),
                ];
            },
        );

        $paginator->setCollection($paginator->getCollection()->filter()->values());

        return [
            'rows' => $paginator,
            'columns' => [
                ['key' => 'purchase_number', 'label' => 'Purchase'],
                ['key' => 'receipt_date', 'label' => 'Date'],
                ['key' => 'supplier_name', 'label' => 'Supplier'],
                ['key' => 'total_amount', 'label' => 'Total'],
                ['key' => 'paid_amount', 'label' => 'Paid'],
                ['key' => 'outstanding_amount', 'label' => 'Outstanding'],
                ['key' => 'payment_status', 'label' => 'Payment'],
            ],
            'summary' => ['total' => $paginator->total(), 'financial_visible' => $canViewFinancial],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  list<string>|null  $accessibleBranchIds
     * @return array{rows: mixed, columns: list<array{key: string, label: string}>, summary: array<string, mixed>}
     */
    private function serializedPurchaseReport(Company $company, array $filters, int $perPage, ?array $accessibleBranchIds, bool $canViewFinancial, string $kind): array
    {
        $query = $kind === 'battery'
            ? Battery::query()->with(['purchase.supplier', 'store'])
            : Tyre::query()->with(['purchase.supplier', 'store']);

        $query->where('company_id', $company->id)
            ->whereNotNull('inventory_purchase_id')
            ->whereNull('deleted_at');

        if ($accessibleBranchIds !== null) {
            $query->where(static function (Builder $q) use ($accessibleBranchIds): void {
                $q->whereNull('branch_id')->orWhereIn('branch_id', $accessibleBranchIds);
            });
        }
        if (filled($filters['search'] ?? null)) {
            $pattern = CaseInsensitiveLike::containsPattern(trim((string) $filters['search']));
            $query->where(function (Builder $q) use ($pattern): void {
                $q->whereRaw('LOWER(serial_number) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(internal_number) LIKE ?', [$pattern]);
            });
        }
        if (filled($filters['from_date'] ?? null)) {
            $query->whereDate('purchase_date', '>=', (string) $filters['from_date']);
        }
        if (filled($filters['to_date'] ?? null)) {
            $query->whereDate('purchase_date', '<=', (string) $filters['to_date']);
        }

        $paginator = $query->orderByDesc('purchase_date')->paginate($perPage)->through(
            static function (Tyre|Battery $asset) use ($canViewFinancial): array {
                $purchase = $asset->purchase;
                $store = $asset->store;

                return [
                    'internal_number' => $asset->internal_number,
                    'serial_number' => $asset->serial_number,
                    'purchase_number' => $purchase !== null ? $purchase->purchase_number : '—',
                    'purchase_date' => $asset->purchase_date?->toDateString(),
                    'supplier_name' => $purchase?->supplier !== null ? $purchase->supplier->name : '—',
                    'store' => $store !== null ? $store->name : '—',
                    'status' => $asset->status->value,
                    'purchase_cost' => $canViewFinancial ? FleetDecimal::scale((string) $asset->purchase_cost, 2) : null,
                ];
            },
        );

        return [
            'rows' => $paginator,
            'columns' => [
                ['key' => 'internal_number', 'label' => 'Asset'],
                ['key' => 'serial_number', 'label' => 'Serial'],
                ['key' => 'purchase_number', 'label' => 'Purchase'],
                ['key' => 'purchase_date', 'label' => 'Date'],
                ['key' => 'supplier_name', 'label' => 'Supplier'],
                ['key' => 'store', 'label' => 'Store'],
                ['key' => 'status', 'label' => 'Status'],
                ['key' => 'purchase_cost', 'label' => 'Cost'],
            ],
            'summary' => ['total' => $paginator->total(), 'financial_visible' => $canViewFinancial],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  list<string>|null  $accessibleBranchIds
     * @return array{rows: mixed, columns: list<array{key: string, label: string}>, summary: array<string, mixed>}
     */
    private function gstPurchaseReport(Company $company, array $filters, int $perPage, ?array $accessibleBranchIds, bool $canViewFinancial): array
    {
        $query = $this->purchaseReportQuery($company, $filters, $accessibleBranchIds)->with(['supplier', 'items']);

        $paginator = $query->orderByDesc('receipt_date')->paginate($perPage)->through(
            static function (InventoryPurchase $purchase) use ($canViewFinancial): array {
                return [
                    'purchase_number' => $purchase->purchase_number,
                    'receipt_date' => $purchase->receipt_date->toDateString(),
                    'supplier_name' => $purchase->supplier->name,
                    'supplier_gstin' => $purchase->supplier_gstin ?? '—',
                    'gst_type' => $purchase->gst_type->label(),
                    'itc_eligible' => $purchase->itc_eligible ? 'Eligible' : 'Ineligible',
                    'taxable_amount' => $canViewFinancial ? $purchase->taxableAmount() : null,
                    'cgst_amount' => $canViewFinancial ? FleetDecimal::scale((string) $purchase->cgst_amount, 2) : null,
                    'sgst_amount' => $canViewFinancial ? FleetDecimal::scale((string) $purchase->sgst_amount, 2) : null,
                    'igst_amount' => $canViewFinancial ? FleetDecimal::scale((string) $purchase->igst_amount, 2) : null,
                    'gst_amount' => $canViewFinancial ? FleetDecimal::scale((string) $purchase->gst_amount, 2) : null,
                    'total_amount' => $canViewFinancial ? FleetDecimal::scale((string) $purchase->total_amount, 2) : null,
                ];
            },
        );

        return [
            'rows' => $paginator,
            'columns' => [
                ['key' => 'purchase_number', 'label' => 'Purchase'],
                ['key' => 'receipt_date', 'label' => 'Date'],
                ['key' => 'supplier_name', 'label' => 'Supplier'],
                ['key' => 'supplier_gstin', 'label' => 'GSTIN'],
                ['key' => 'gst_type', 'label' => 'GST Type'],
                ['key' => 'itc_eligible', 'label' => 'ITC'],
                ['key' => 'taxable_amount', 'label' => 'Taxable'],
                ['key' => 'cgst_amount', 'label' => 'CGST'],
                ['key' => 'sgst_amount', 'label' => 'SGST'],
                ['key' => 'igst_amount', 'label' => 'IGST'],
                ['key' => 'gst_amount', 'label' => 'GST'],
                ['key' => 'total_amount', 'label' => 'Total'],
            ],
            'summary' => ['total' => $paginator->total(), 'financial_visible' => $canViewFinancial],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  list<string>|null  $accessibleBranchIds
     * @return Builder<InventoryPurchase>
     */
    private function purchaseReportQuery(Company $company, array $filters, ?array $accessibleBranchIds): Builder
    {
        $query = InventoryPurchase::query()
            ->where('inventory_purchases.company_id', $company->id)
            ->whereNull('inventory_purchases.deleted_at');

        $this->applyPurchaseReportFilters($query, $filters, $accessibleBranchIds);

        return $query;
    }

    /**
     * @param  Builder<InventoryPurchase>|Builder<InventoryPurchaseItem>  $query
     * @param  array<string, mixed>  $filters
     * @param  list<string>|null  $accessibleBranchIds
     */
    private function applyPurchaseReportFilters(Builder $query, array $filters, ?array $accessibleBranchIds): void
    {
        if ($accessibleBranchIds !== null) {
            $query->where(function (Builder $q) use ($accessibleBranchIds): void {
                $q->whereNull('inventory_purchases.branch_id')->orWhereIn('inventory_purchases.branch_id', $accessibleBranchIds);
            });
        }
        if (filled($filters['search'] ?? null)) {
            $pattern = CaseInsensitiveLike::containsPattern(trim((string) $filters['search']));
            $query->where(function (Builder $q) use ($pattern): void {
                $q->whereRaw('LOWER(inventory_purchases.purchase_number) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(inventory_purchases.supplier_invoice_number) LIKE ?', [$pattern]);
            });
        }
        if (filled($filters['from_date'] ?? null)) {
            $query->where('inventory_purchases.receipt_date', '>=', (string) $filters['from_date']);
        }
        if (filled($filters['to_date'] ?? null)) {
            $query->where('inventory_purchases.receipt_date', '<=', (string) $filters['to_date']);
        }
        if (filled($filters['status'] ?? null)) {
            $query->where('inventory_purchases.status', (string) $filters['status']);
        }
    }
}
