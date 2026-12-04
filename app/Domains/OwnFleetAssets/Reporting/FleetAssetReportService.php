<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Reporting;

use App\Domains\OwnFleetAssets\Support\FleetAssetAccess;
use App\Domains\OwnFleetAssets\Support\FleetDecimal;
use App\Domains\Rbac\PermissionCodes;
use App\Models\Battery;
use App\Models\Branch;
use App\Models\Company;
use App\Models\StoreStockBalance;
use App\Models\TripExpense;
use App\Models\Tyre;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Models\VehicleMaintenanceRecord;
use App\Models\VehicleServiceSchedule;
use App\Support\Database\CaseInsensitiveLike;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Phase 10 fleet asset operational reports (§106–§112).
 */
final class FleetAssetReportService
{
    public function __construct(
        private readonly FleetAssetAccess $fleetAccess = new FleetAssetAccess,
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
            ['value' => 'inventory', 'label' => 'Inventory Valuation & Low Stock'],
            ['value' => 'vehicle_costs', 'label' => 'Vehicle Operating Cost'],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{rows: mixed, columns: list<array{key: string, label: string}>, summary: array<string, mixed>}
     */
    public function build(User $actor, Company $company, Branch $branch, string $report, array $filters = [], int $perPage = 25): array
    {
        $this->fleetAccess->assertCapabilityAndPermission(
            $actor,
            $company,
            $branch,
            PermissionCodes::FLEET_REPORT_VIEW,
            match ($report) {
                'documents' => 'vehicle_documents',
                'tyres' => 'tyre_management',
                'batteries' => 'battery_management',
                'maintenance' => 'maintenance_management',
                'inventory' => 'spare_parts_inventory',
                default => null,
            },
        );

        return match ($report) {
            'documents' => $this->documentExpiry($company, $branch, $filters, $perPage),
            'tyres' => $this->tyreRegister($company, $branch, $filters, $perPage),
            'batteries' => $this->batteryRegister($company, $branch, $filters, $perPage),
            'maintenance' => $this->maintenanceRegister($company, $branch, $filters, $perPage),
            'inventory' => $this->inventoryReport($company, $branch, $filters, $perPage),
            'vehicle_costs' => $this->vehicleCostAnalysis($company, $branch, $filters, $perPage),
            default => $this->documentExpiry($company, $branch, $filters, $perPage),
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
        $built = $this->build($actor, $company, $branch, $report, $filters, perPage: 10000);
        $paginator = $built['rows'];
        $items = is_object($paginator) && method_exists($paginator, 'items')
            ? array_values($paginator->items())
            : [];

        return [
            'columns' => $built['columns'],
            'rows' => $items,
            'title' => collect($this->availableReports())->firstWhere('value', $report)['label'] ?? 'Fleet Report',
            'summary' => $built['summary'],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{rows: mixed, columns: list<array{key: string, label: string}>, summary: array<string, mixed>}
     */
    private function documentExpiry(Company $company, Branch $branch, array $filters, int $perPage): array
    {
        $today = CompanyBusinessClock::today($company);
        $status = (string) ($filters['status'] ?? 'expiring');
        $query = VehicleDocument::query()
            ->with(['vehicle', 'documentType'])
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->where('is_current', true);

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

        $todayImmutable = CarbonImmutable::parse($today);
        $paginator = $query->orderBy('expiry_date')->paginate($perPage)->through(static function (VehicleDocument $doc) use ($todayImmutable): array {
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
     * @return array{rows: mixed, columns: list<array{key: string, label: string}>, summary: array<string, mixed>}
     */
    private function tyreRegister(Company $company, Branch $branch, array $filters, int $perPage): array
    {
        $query = Tyre::query()->where('company_id', $company->id)->whereNull('deleted_at');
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

        $paginator = $query->orderBy('internal_number')->paginate($perPage)->through(static function (Tyre $tyre): array {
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
                'purchase_cost' => FleetDecimal::scale($tyre->purchase_cost, 2),
                'lifecycle_cost' => $cost,
                'cost_per_km' => $cpk ?? 'N/A',
                'retread_count' => (string) $tyre->retread_count,
            ];
        });

        return [
            'rows' => $paginator,
            'columns' => [
                ['key' => 'internal_number', 'label' => 'Tyre No'],
                ['key' => 'brand', 'label' => 'Brand'],
                ['key' => 'size', 'label' => 'Size'],
                ['key' => 'status', 'label' => 'Status'],
                ['key' => 'cumulative_km', 'label' => 'KM'],
                ['key' => 'lifecycle_cost', 'label' => 'Lifecycle Cost'],
                ['key' => 'cost_per_km', 'label' => 'Cost/KM'],
            ],
            'summary' => ['total' => $paginator->total()],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{rows: mixed, columns: list<array{key: string, label: string}>, summary: array<string, mixed>}
     */
    private function batteryRegister(Company $company, Branch $branch, array $filters, int $perPage): array
    {
        $query = Battery::query()->where('company_id', $company->id)->whereNull('deleted_at');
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

        $paginator = $query->orderBy('internal_number')->paginate($perPage)->through(static function (Battery $battery): array {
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
                'purchase_cost' => FleetDecimal::scale($battery->purchase_cost, 2),
                'lifecycle_cost' => $cost,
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
     * @return array{rows: mixed, columns: list<array{key: string, label: string}>, summary: array<string, mixed>}
     */
    private function maintenanceRegister(Company $company, Branch $branch, array $filters, int $perPage): array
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
        if (filled($filters['vehicle_id'] ?? null)) {
            $query->where('vehicle_id', (string) $filters['vehicle_id']);
        }

        $paginator = $query->orderByDesc('reported_date')->paginate($perPage)->through(static function (VehicleMaintenanceRecord $r): array {
            return [
                'record_number' => $r->record_number,
                'vehicle_number' => $r->vehicle->registration_number,
                'workflow_mode' => $r->workflow_mode->value,
                'status' => $r->status->value,
                'maintenance_date' => ($r->maintenance_date ?? $r->reported_date)->toDateString(),
                'total_cost' => FleetDecimal::scale($r->total_cost ?? '0', 2),
                'parts_cost' => FleetDecimal::scale($r->parts_cost_total ?? '0', 2),
                'labour_cost' => FleetDecimal::scale($r->labour_charges ?? '0', 2),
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
     * @return array{rows: mixed, columns: list<array{key: string, label: string}>, summary: array<string, mixed>}
     */
    private function inventoryReport(Company $company, Branch $branch, array $filters, int $perPage): array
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

        $paginator = $query->orderBy('spare_part_id')->paginate($perPage)->through(static function (StoreStockBalance $bal): array {
            $part = $bal->sparePart;
            $store = $bal->store;

            return [
                'store' => $store !== null ? $store->name : '—',
                'part_code' => $part !== null ? $part->part_code : '—',
                'part_name' => $part !== null ? $part->name : '—',
                'quantity' => FleetDecimal::scale($bal->physical_qty, 3),
                'avg_cost' => FleetDecimal::scale($bal->weighted_avg_cost, 4),
                'value' => FleetDecimal::scale($bal->total_value, 2),
                'reorder_level' => $part !== null ? FleetDecimal::scale($part->reorder_level ?? '0', 3) : '0.000',
            ];
        });

        $totalValue = StoreStockBalance::query()
            ->where('company_id', $company->id)
            ->sum('total_value');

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
                'closing_stock_value' => FleetDecimal::scale($totalValue, 2),
                'view' => $view,
            ],
        ];
    }

    /**
     * Vehicle operating cost combines trip expenses + maintenance totals without double-counting
     * inventory purchase costs (consumption already in maintenance parts_cost).
     *
     * @param  array<string, mixed>  $filters
     * @return array{rows: mixed, columns: list<array{key: string, label: string}>, summary: array<string, mixed>}
     */
    private function vehicleCostAnalysis(Company $company, Branch $branch, array $filters, int $perPage): array
    {
        $vehicles = Vehicle::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->where('ownership', 'own')
            ->orderBy('registration_number')
            ->paginate($perPage);

        $vehicleIds = $vehicles->getCollection()->pluck('id')->all();

        $maintByVehicle = VehicleMaintenanceRecord::query()
            ->where('company_id', $company->id)
            ->whereIn('vehicle_id', $vehicleIds)
            ->whereNull('deleted_at')
            ->where('status', 'completed')
            ->selectRaw('vehicle_id, COALESCE(SUM(total_cost),0) as maint_total, COALESCE(SUM(parts_cost_total),0) as parts_total')
            ->groupBy('vehicle_id')
            ->get()
            ->keyBy('vehicle_id');

        $tripByVehicle = TripExpense::query()
            ->whereNull('trip_expenses.deleted_at')
            ->join('trips', 'trips.id', '=', 'trip_expenses.trip_id')
            ->where('trips.company_id', $company->id)
            ->whereNull('trips.deleted_at')
            ->whereIn('trips.vehicle_id', $vehicleIds)
            ->selectRaw('trips.vehicle_id as vehicle_id, COALESCE(SUM(trip_expenses.amount),0) as trip_total')
            ->groupBy('trips.vehicle_id')
            ->get()
            ->keyBy('vehicle_id');

        $tyreByVehicle = Tyre::query()
            ->where('company_id', $company->id)
            ->whereIn('current_vehicle_id', $vehicleIds)
            ->whereNull('deleted_at')
            ->selectRaw('current_vehicle_id as vehicle_id, COALESCE(SUM(purchase_cost + retread_cost_total + repair_cost_total - disposal_recovery),0) as tyre_cost')
            ->groupBy('current_vehicle_id')
            ->get()
            ->keyBy('vehicle_id');

        $vehicles->setCollection($vehicles->getCollection()->map(static function (Vehicle $v) use ($maintByVehicle, $tripByVehicle, $tyreByVehicle): array {
            $maint = FleetDecimal::scale($maintByVehicle[$v->id]->maint_total ?? '0', 2);
            $parts = FleetDecimal::scale($maintByVehicle[$v->id]->parts_total ?? '0', 2);
            $trip = FleetDecimal::scale($tripByVehicle[$v->id]->trip_total ?? '0', 2);
            $tyre = FleetDecimal::scale($tyreByVehicle[$v->id]->tyre_cost ?? '0', 2);
            $total = FleetDecimal::scale(bcadd(bcadd($maint, $trip, 2), $tyre, 2), 2);
            $km = FleetDecimal::scale($v->current_odometer_km ?? '0', 1);
            $cpk = bccomp($km, '0.0', 1) === 1 ? FleetDecimal::scale(bcdiv($total, $km, 6), 4) : 'N/A';

            return [
                'vehicle_number' => $v->registration_number,
                'odometer_km' => $km,
                'trip_expenses' => $trip,
                'maintenance_cost' => $maint,
                'parts_consumed' => $parts,
                'tyre_lifecycle_cost' => $tyre,
                'total_operating_cost' => $total,
                'cost_per_km' => $cpk,
            ];
        }));

        return [
            'rows' => $vehicles,
            'columns' => [
                ['key' => 'vehicle_number', 'label' => 'Vehicle'],
                ['key' => 'trip_expenses', 'label' => 'Trip Expenses'],
                ['key' => 'maintenance_cost', 'label' => 'Maintenance'],
                ['key' => 'tyre_lifecycle_cost', 'label' => 'Tyre Lifecycle'],
                ['key' => 'total_operating_cost', 'label' => 'Total Cost'],
                ['key' => 'cost_per_km', 'label' => 'Cost/KM'],
            ],
            'summary' => ['total' => $vehicles->total(), 'note' => 'Maintenance totals include consumed parts; purchase inventory is not double-counted.'],
        ];
    }
}
