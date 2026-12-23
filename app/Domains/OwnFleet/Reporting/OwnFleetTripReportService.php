<?php

declare(strict_types=1);

namespace App\Domains\OwnFleet\Reporting;

use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\Trip;
use App\Models\TripExpense;
use App\Models\TripRouteLeg;
use App\Models\TyreFitment;
use App\Models\TyreRepair;
use App\Models\TyreRetread;
use App\Models\Vehicle;
use App\Models\VehicleDriverAssignment;
use App\Support\Money\DecimalMoney;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class OwnFleetTripReportService
{
    /**
     * @return list<array{value: string, label: string, requires_freight: bool}>
     */
    public function availableReports(bool $maySeeFreight): array
    {
        $all = [
            ['value' => 'trip_profitability', 'label' => 'Bilty Profitability', 'requires_freight' => true],
            ['value' => 'truck_wise_trips', 'label' => 'Truck-wise Bilties', 'requires_freight' => false],
            ['value' => 'driver_wise_trips', 'label' => 'Driver-wise Bilties', 'requires_freight' => false],
            ['value' => 'trip_expense_summary', 'label' => 'Bilty Expense Summary', 'requires_freight' => false],
            ['value' => 'route_profitability', 'label' => 'Route Profitability', 'requires_freight' => true],
            ['value' => 'fuel_performance', 'label' => 'Fuel Performance', 'requires_freight' => false],
            ['value' => 'vehicle_utilization', 'label' => 'Vehicle Utilization & Idle', 'requires_freight' => false],
            ['value' => 'fleet_monthly', 'label' => 'Fleet Monthly', 'requires_freight' => false],
        ];

        if ($maySeeFreight) {
            return $all;
        }

        return array_values(array_filter(
            $all,
            static fn (array $item): bool => ! $item['requires_freight'],
        ));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{
     *     report: string,
     *     columns: list<array<string, mixed>>,
     *     rows: list<array<string, mixed>>,
     *     pagination: array{current_page: int, last_page: int, per_page: int, total: int},
     *     summary: array<string, mixed>,
     *     period: string
     * }
     */
    public function build(
        Company $company,
        Branch $branch,
        string $report,
        array $filters,
        bool $maySeeFreight,
        int $perPage = 25,
        int $page = 1,
    ): array {
        [$fromDate, $toDate, $fromBound, $toBound] = $this->resolveDateRange($company, $filters);
        $period = "{$fromDate} to {$toDate}";

        $result = match ($report) {
            'truck_wise_trips' => $this->truckWiseTrips($company, $branch, $filters, $fromBound, $toBound, $maySeeFreight),
            'driver_wise_trips' => $this->driverWiseTrips($company, $branch, $filters, $fromBound, $toBound, $maySeeFreight),
            'trip_expense_summary' => $this->tripExpenseSummary($company, $branch, $filters, $fromDate, $toDate, $maySeeFreight),
            'route_profitability' => $this->routeProfitability($company, $branch, $filters, $fromBound, $toBound, $maySeeFreight),
            'fuel_performance' => $this->fuelPerformance($company, $branch, $filters, $fromBound, $toBound, $maySeeFreight),
            'vehicle_utilization' => $this->vehicleUtilization($company, $branch, $filters, $fromBound, $toBound, $maySeeFreight),
            'fleet_monthly' => $this->fleetMonthly($company, $branch, $filters, $maySeeFreight),
            default => $this->tripProfitability($company, $branch, $filters, $fromBound, $toBound, $maySeeFreight),
        };

        $allRows = $result['rows'];
        $total = count($allRows);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $currentPage = min(max(1, $page), $lastPage);
        $pagedRows = array_slice($allRows, ($currentPage - 1) * $perPage, $perPage);

        return [
            'report' => $report,
            'columns' => $result['columns'],
            'rows' => $pagedRows,
            'pagination' => [
                'current_page' => $currentPage,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $total,
            ],
            'summary' => $result['summary'],
            'period' => $result['period'] ?? $period,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{
     *     title: string,
     *     company: string,
     *     period: string,
     *     columns: list<array{key: string, label: string, numeric: bool}>,
     *     rows: list<array<string, string>>,
     *     totals: list<array{label: string, values: array<string, string>}>
     * }
     */
    public function exportPayload(
        Company $company,
        Branch $branch,
        string $report,
        array $filters,
        bool $maySeeFreight,
    ): array {
        $built = $this->build($company, $branch, $report, $filters, $maySeeFreight, perPage: 100000, page: 1);

        $columns = array_map(static fn (array $col): array => [
            'key' => $col['key'],
            'label' => $col['tooltip'] ?? $col['label'],
            'numeric' => (bool) $col['numeric'],
        ], $built['columns']);

        $rows = array_map(static function (array $row) use ($columns): array {
            $mapped = [];
            foreach ($columns as $col) {
                $mapped[$col['key']] = array_key_exists($col['key'], $row) && $row[$col['key']] !== null
                    ? (string) $row[$col['key']]
                    : '';
            }

            return $mapped;
        }, $built['rows']);

        $titleMap = [
            'trip_profitability' => 'OwnFleet Bilty Profitability',
            'truck_wise_trips' => 'OwnFleet Truck-wise Bilties',
            'driver_wise_trips' => 'OwnFleet Driver-wise Bilties',
            'trip_expense_summary' => 'OwnFleet Bilty Expense Summary',
            'route_profitability' => 'OwnFleet Route Profitability',
            'fuel_performance' => 'OwnFleet Fuel Performance',
            'vehicle_utilization' => 'OwnFleet Vehicle Utilization & Idle',
            'fleet_monthly' => 'OwnFleet Fleet Monthly Report',
        ];

        return [
            'title' => $titleMap[$report] ?? 'OwnFleet Report',
            'company' => $company->name,
            'period' => $built['period'],
            'columns' => $columns,
            'rows' => $rows,
            'totals' => $built['summary']['totals'] ?? [],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{0: string, 1: string, 2: CarbonImmutable, 3: CarbonImmutable}
     */
    public function resolveDateRange(Company $company, array $filters): array
    {
        $tz = CompanyBusinessClock::timezone($company);
        $today = CarbonImmutable::now($tz);

        $toDate = ! empty($filters['to_date'])
            ? CarbonImmutable::createFromFormat('Y-m-d', (string) $filters['to_date'], $tz)
            : $today;
        $fromDate = ! empty($filters['from_date'])
            ? CarbonImmutable::createFromFormat('Y-m-d', (string) $filters['from_date'], $tz)
            : $toDate->subDays(6);

        if ($fromDate->greaterThan($toDate)) {
            [$fromDate, $toDate] = [$toDate, $fromDate];
        }

        return [
            $fromDate->toDateString(),
            $toDate->toDateString(),
            $fromDate->startOfDay(),
            $toDate->endOfDay(),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, Trip>
     */
    private function filteredTrips(
        Company $company,
        Branch $branch,
        array $filters,
        CarbonImmutable $fromBound,
        CarbonImmutable $toBound,
    ): Collection {
        $query = Trip::query()
            ->with([
                'vehicle:id,registration_number,default_mileage_km_per_liter',
                'substituteDriver:id,name',
                'primaryDriver:id,name',
                'driver:id,name',
                'lorryReceipt:id,lr_number,consignor_party_id,from_station_id,to_station_id,freight_total,additional_charges_total,status',
                'lorryReceipt.consignor:id,name',
                'lorryReceipt.fromStation:id,name',
                'lorryReceipt.toStation:id,name',
            ])
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->where('status', '!=', TripStatus::Cancelled->value)
            ->whereNotNull('start_at')
            ->whereBetween('start_at', [$fromBound->utc(), $toBound->utc()]);

        if (! empty($filters['vehicle_id'])) {
            $query->where('vehicle_id', (string) $filters['vehicle_id']);
        }
        if (! empty($filters['driver_id'])) {
            $driverId = (string) $filters['driver_id'];
            $query->where(function ($q) use ($driverId): void {
                $q->where('primary_driver_party_id', $driverId)
                    ->orWhere('substitute_driver_party_id', $driverId)
                    ->orWhere('driver_party_id', $driverId);
            });
        }
        if (! empty($filters['status']) && $filters['status'] !== 'all') {
            $query->where('status', (string) $filters['status']);
        }
        if (! empty($filters['search'])) {
            $search = mb_strtolower(trim((string) $filters['search']));
            $query->where(function ($q) use ($search): void {
                $q->whereHas('vehicle', fn ($v) => $v->whereRaw('LOWER(registration_number) LIKE ?', ["%{$search}%"]))
                    ->orWhereHas('lorryReceipt', fn ($lr) => $lr->whereRaw('LOWER(lr_number) LIKE ?', ["%{$search}%"]));
            });
        }

        return $query->orderByDesc('start_at')->get();
    }

    /**
     * @param  Collection<int, Trip>  $trips
     * @return list<string>
     */
    private function tripIds(Collection $trips): array
    {
        return array_values($trips
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    /**
     * @param  list<string>  $tripIds
     * @return array<string, numeric-string>
     */
    private function freightByTrip(Company $company, array $tripIds): array
    {
        if ($tripIds === []) {
            return [];
        }

        $trips = Trip::query()
            ->where('company_id', $company->id)
            ->whereIn('id', $tripIds)
            ->get(['id', 'lorry_receipt_id']);

        $lrs = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->where('status', '!=', LrStatus::Cancelled->value)
            ->where(function ($q) use ($tripIds, $trips): void {
                $q->whereIn('trip_id', $tripIds);
                $primaryLrIds = $trips->pluck('lorry_receipt_id')->filter()->unique()->all();
                if ($primaryLrIds !== []) {
                    $q->orWhereIn('id', $primaryLrIds);
                }
            })
            ->get(['id', 'trip_id', 'freight_total', 'additional_charges_total']);

        $byId = $lrs->keyBy('id');
        $result = [];

        foreach ($trips as $trip) {
            $seen = [];
            $sum = DecimalMoney::zero(2);

            if ($trip->lorry_receipt_id && $byId->has($trip->lorry_receipt_id)) {
                $lr = $byId->get($trip->lorry_receipt_id);
                $seen[$lr->id] = true;
                $sum = bcadd(
                    $sum,
                    bcadd(
                        DecimalMoney::normalize($lr->freight_total, 2),
                        DecimalMoney::normalize($lr->additional_charges_total, 2),
                        2,
                    ),
                    2,
                );
            }

            foreach ($lrs as $lr) {
                if ($lr->trip_id === $trip->id && ! isset($seen[$lr->id])) {
                    $seen[$lr->id] = true;
                    $sum = bcadd(
                        $sum,
                        bcadd(
                            DecimalMoney::normalize($lr->freight_total, 2),
                            DecimalMoney::normalize($lr->additional_charges_total, 2),
                            2,
                        ),
                        2,
                    );
                }
            }

            $result[$trip->id] = $sum;
        }

        return $result;
    }

    /**
     * @param  list<string>  $tripIds
     * @return array<string, array{total: numeric-string, diesel_amount: numeric-string, diesel_litres: numeric-string}>
     */
    private function expensesByTrip(Company $company, array $tripIds): array
    {
        if ($tripIds === []) {
            return [];
        }

        $rows = TripExpense::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->whereIn('trip_id', $tripIds)
            ->select([
                'trip_id',
                DB::raw('COALESCE(SUM(amount), 0) as total_amount'),
                DB::raw('COALESCE(SUM(CASE WHEN is_diesel = true THEN amount ELSE 0 END), 0) as diesel_amount'),
                DB::raw('COALESCE(SUM(CASE WHEN is_diesel = true THEN diesel_litres ELSE 0 END), 0) as diesel_litres'),
            ])
            ->groupBy('trip_id')
            ->toBase()
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row->trip_id] = [
                'total' => DecimalMoney::normalize($row->total_amount, 2),
                'diesel_amount' => DecimalMoney::normalize($row->diesel_amount, 2),
                'diesel_litres' => DecimalMoney::normalize($row->diesel_litres, 3),
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, summary: array<string, mixed>}
     */
    private function tripProfitability(
        Company $company,
        Branch $branch,
        array $filters,
        CarbonImmutable $fromBound,
        CarbonImmutable $toBound,
        bool $maySeeFreight,
    ): array {
        $trips = $this->filteredTrips($company, $branch, $filters, $fromBound, $toBound);
        $tripIds = $this->tripIds($trips);
        $freightMap = $this->freightByTrip($company, $tripIds);
        $expenseMap = $this->expensesByTrip($company, $tripIds);

        $totalFreight = '0.00';
        $totalExpenses = '0.00';
        $totalKm = 0.0;
        $rows = [];

        foreach ($trips as $idx => $trip) {
            $freight = DecimalMoney::normalize($freightMap[$trip->id] ?? '0.00', 2);
            $expense = DecimalMoney::normalize($expenseMap[$trip->id]['total'] ?? '0.00', 2);
            $profit = bcsub($freight, $expense, 2);
            $km = (float) ($trip->trip_distance ?? $trip->expected_distance ?? 0);

            $totalFreight = bcadd($totalFreight, $freight, 2);
            $totalExpenses = bcadd($totalExpenses, $expense, 2);
            $totalKm += $km;

            $rows[] = [
                's_no' => $idx + 1,
                'trip_number' => $trip->lorryReceipt?->lr_number ?: substr($trip->id, 0, 8),
                'truck_no' => $trip->vehicle?->registration_number ?: '—',
                'driver' => $trip->substituteDriver?->name ?: $trip->driver?->name ?: $trip->primaryDriver?->name ?: '—',
                'customer' => $trip->lorryReceipt?->consignor?->name ?: '—',
                'start_date' => $trip->start_at?->toDateString() ?: '—',
                'freight' => $maySeeFreight ? $freight : null,
                'expenses' => $maySeeFreight ? $expense : null,
                'profit' => $maySeeFreight ? $profit : null,
                'total_km' => number_format($km, 1, '.', ''),
            ];
        }

        $totalProfit = bcsub($totalFreight, $totalExpenses, 2);

        return [
            'columns' => [
                ['key' => 's_no', 'label' => '#', 'tooltip' => 'Serial Number', 'numeric' => true],
                ['key' => 'trip_number', 'label' => 'Bilty', 'tooltip' => 'Bilty', 'numeric' => false, 'truncate' => true],
                ['key' => 'truck_no', 'label' => 'Truck No.', 'tooltip' => 'Truck Number', 'numeric' => false],
                ['key' => 'driver', 'label' => 'Driver', 'tooltip' => 'Driver', 'numeric' => false, 'truncate' => true],
                ['key' => 'customer', 'label' => 'Customer', 'tooltip' => 'Customer', 'numeric' => false, 'truncate' => true],
                ['key' => 'start_date', 'label' => 'Date', 'tooltip' => 'Date', 'numeric' => false],
                ['key' => 'freight', 'label' => 'Freight', 'tooltip' => 'Total Freight Amount', 'numeric' => true],
                ['key' => 'expenses', 'label' => 'Expenses', 'tooltip' => 'Total Expense Amount', 'numeric' => true],
                ['key' => 'profit', 'label' => 'Profit', 'tooltip' => 'Net Bilty Profit', 'numeric' => true],
                ['key' => 'total_km', 'label' => 'Total KM', 'tooltip' => 'Total Distance (KM)', 'numeric' => true],
            ],
            'rows' => $rows,
            'summary' => [
                'cards' => [
                    ['label' => 'Bilties', 'value' => (string) count($rows), 'numeric' => false],
                    ['label' => 'Freight', 'value' => $maySeeFreight ? $totalFreight : null, 'numeric' => true],
                    ['label' => 'Expenses', 'value' => $maySeeFreight ? $totalExpenses : null, 'numeric' => true],
                    ['label' => 'Profit', 'value' => $maySeeFreight ? $totalProfit : null, 'numeric' => true],
                    ['label' => 'Total KM', 'value' => number_format($totalKm, 1, '.', ''), 'numeric' => false],
                ],
                'totals' => $maySeeFreight ? [[
                    'label' => 'Total',
                    'values' => [
                        'freight' => $totalFreight,
                        'expenses' => $totalExpenses,
                        'profit' => $totalProfit,
                        'total_km' => number_format($totalKm, 1, '.', ''),
                    ],
                ]] : [],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, summary: array<string, mixed>}
     */
    private function truckWiseTrips(
        Company $company,
        Branch $branch,
        array $filters,
        CarbonImmutable $fromBound,
        CarbonImmutable $toBound,
        bool $maySeeFreight,
    ): array {
        $trips = $this->filteredTrips($company, $branch, $filters, $fromBound, $toBound);
        $tripIds = $this->tripIds($trips);
        $freightMap = $this->freightByTrip($company, $tripIds);
        $expenseMap = $this->expensesByTrip($company, $tripIds);

        $grouped = $trips->groupBy(fn (Trip $t): string => (string) ($t->vehicle_id ?? 'unassigned'));
        $rows = [];
        $serial = 0;
        $totalFreight = '0.00';
        $totalExpenses = '0.00';
        $totalKm = 0.0;

        foreach ($grouped as $groupTrips) {
            $serial++;
            $first = $groupTrips->first();
            $freight = '0.00';
            $expense = '0.00';
            $km = 0.0;

            foreach ($groupTrips as $t) {
                $freight = bcadd($freight, DecimalMoney::normalize($freightMap[$t->id] ?? '0.00', 2), 2);
                $expense = bcadd($expense, DecimalMoney::normalize($expenseMap[$t->id]['total'] ?? '0.00', 2), 2);
                $km += (float) ($t->trip_distance ?? $t->expected_distance ?? 0);
            }

            $totalFreight = bcadd($totalFreight, $freight, 2);
            $totalExpenses = bcadd($totalExpenses, $expense, 2);
            $totalKm += $km;

            $rows[] = [
                's_no' => $serial,
                'truck_no' => $first?->vehicle?->registration_number ?: 'Unassigned',
                'trip_count' => $groupTrips->count(),
                'total_km' => number_format($km, 1, '.', ''),
                'freight' => $maySeeFreight ? $freight : null,
                'expenses' => $maySeeFreight ? $expense : null,
                'profit' => $maySeeFreight ? bcsub($freight, $expense, 2) : null,
            ];
        }

        $totalProfit = bcsub($totalFreight, $totalExpenses, 2);

        return [
            'columns' => [
                ['key' => 's_no', 'label' => '#', 'tooltip' => 'Serial Number', 'numeric' => true],
                ['key' => 'truck_no', 'label' => 'Truck No.', 'tooltip' => 'Truck Number', 'numeric' => false],
                ['key' => 'trip_count', 'label' => 'Bilties', 'tooltip' => 'Bilty Count', 'numeric' => true],
                ['key' => 'total_km', 'label' => 'Total KM', 'tooltip' => 'Total Distance (KM)', 'numeric' => true],
                ['key' => 'freight', 'label' => 'Freight', 'tooltip' => 'Total Freight', 'numeric' => true],
                ['key' => 'expenses', 'label' => 'Expenses', 'tooltip' => 'Total Expenses', 'numeric' => true],
                ['key' => 'profit', 'label' => 'Profit', 'tooltip' => 'Net Profit', 'numeric' => true],
            ],
            'rows' => $rows,
            'summary' => [
                'cards' => [
                    ['label' => 'Trucks', 'value' => (string) count($rows), 'numeric' => false],
                    ['label' => 'Bilties', 'value' => (string) $trips->count(), 'numeric' => false],
                    ['label' => 'Freight', 'value' => $maySeeFreight ? $totalFreight : null, 'numeric' => true],
                    ['label' => 'Expenses', 'value' => $maySeeFreight ? $totalExpenses : null, 'numeric' => true],
                    ['label' => 'Profit', 'value' => $maySeeFreight ? $totalProfit : null, 'numeric' => true],
                ],
                'totals' => $maySeeFreight ? [[
                    'label' => 'Total',
                    'values' => [
                        'total_km' => number_format($totalKm, 1, '.', ''),
                        'freight' => $totalFreight,
                        'expenses' => $totalExpenses,
                        'profit' => $totalProfit,
                    ],
                ]] : [],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, summary: array<string, mixed>}
     */
    private function driverWiseTrips(
        Company $company,
        Branch $branch,
        array $filters,
        CarbonImmutable $fromBound,
        CarbonImmutable $toBound,
        bool $maySeeFreight,
    ): array {
        $trips = $this->filteredTrips($company, $branch, $filters, $fromBound, $toBound);
        $tripIds = $this->tripIds($trips);
        $freightMap = $this->freightByTrip($company, $tripIds);
        $expenseMap = $this->expensesByTrip($company, $tripIds);

        $grouped = $trips->groupBy(fn (Trip $t): string => (string) ($t->substitute_driver_party_id ?? $t->driver_party_id ?? $t->primary_driver_party_id ?? 'unassigned'));
        $rows = [];
        $serial = 0;
        $totalFreight = '0.00';
        $totalExpenses = '0.00';
        $totalKm = 0.0;

        foreach ($grouped as $groupTrips) {
            $serial++;
            $first = $groupTrips->first();
            $freight = '0.00';
            $expense = '0.00';
            $km = 0.0;

            foreach ($groupTrips as $t) {
                $freight = bcadd($freight, DecimalMoney::normalize($freightMap[$t->id] ?? '0.00', 2), 2);
                $expense = bcadd($expense, DecimalMoney::normalize($expenseMap[$t->id]['total'] ?? '0.00', 2), 2);
                $km += (float) ($t->trip_distance ?? $t->expected_distance ?? 0);
            }

            $totalFreight = bcadd($totalFreight, $freight, 2);
            $totalExpenses = bcadd($totalExpenses, $expense, 2);
            $totalKm += $km;

            $rows[] = [
                's_no' => $serial,
                'driver' => $first?->substituteDriver?->name ?: $first?->driver?->name ?: $first?->primaryDriver?->name ?: 'Unassigned',
                'trip_count' => $groupTrips->count(),
                'total_km' => number_format($km, 1, '.', ''),
                'freight' => $maySeeFreight ? $freight : null,
                'expenses' => $maySeeFreight ? $expense : null,
                'profit' => $maySeeFreight ? bcsub($freight, $expense, 2) : null,
            ];
        }

        $totalProfit = bcsub($totalFreight, $totalExpenses, 2);

        return [
            'columns' => [
                ['key' => 's_no', 'label' => '#', 'tooltip' => 'Serial Number', 'numeric' => true],
                ['key' => 'driver', 'label' => 'Driver', 'tooltip' => 'Driver Name', 'numeric' => false, 'truncate' => true],
                ['key' => 'trip_count', 'label' => 'Bilties', 'tooltip' => 'Bilty Count', 'numeric' => true],
                ['key' => 'total_km', 'label' => 'Total KM', 'tooltip' => 'Total Distance (KM)', 'numeric' => true],
                ['key' => 'freight', 'label' => 'Freight', 'tooltip' => 'Total Freight', 'numeric' => true],
                ['key' => 'expenses', 'label' => 'Expenses', 'tooltip' => 'Total Expenses', 'numeric' => true],
                ['key' => 'profit', 'label' => 'Profit', 'tooltip' => 'Net Profit', 'numeric' => true],
            ],
            'rows' => $rows,
            'summary' => [
                'cards' => [
                    ['label' => 'Drivers', 'value' => (string) count($rows), 'numeric' => false],
                    ['label' => 'Bilties', 'value' => (string) $trips->count(), 'numeric' => false],
                    ['label' => 'Freight', 'value' => $maySeeFreight ? $totalFreight : null, 'numeric' => true],
                    ['label' => 'Expenses', 'value' => $maySeeFreight ? $totalExpenses : null, 'numeric' => true],
                    ['label' => 'Profit', 'value' => $maySeeFreight ? $totalProfit : null, 'numeric' => true],
                ],
                'totals' => $maySeeFreight ? [[
                    'label' => 'Total',
                    'values' => [
                        'total_km' => number_format($totalKm, 1, '.', ''),
                        'freight' => $totalFreight,
                        'expenses' => $totalExpenses,
                        'profit' => $totalProfit,
                    ],
                ]] : [],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, summary: array<string, mixed>}
     */
    private function tripExpenseSummary(
        Company $company,
        Branch $branch,
        array $filters,
        string $fromDate,
        string $toDate,
        bool $maySeeFreight,
    ): array {
        $query = TripExpense::query()
            ->with([
                'category:id,name',
                'trip:id,company_id,branch_id,vehicle_id,substitute_driver_party_id,primary_driver_party_id,driver_party_id,lorry_receipt_id,status',
                'trip.vehicle:id,registration_number',
                'trip.substituteDriver:id,name',
                'trip.primaryDriver:id,name',
                'trip.driver:id,name',
                'trip.lorryReceipt:id,lr_number',
            ])
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->whereBetween('expense_date', [$fromDate, $toDate])
            ->whereHas('trip', function ($q) use ($company, $branch, $filters): void {
                $q->where('company_id', $company->id)
                    ->where('branch_id', $branch->id)
                    ->whereNull('deleted_at')
                    ->where('status', '!=', TripStatus::Cancelled->value);

                if (! empty($filters['vehicle_id'])) {
                    $q->where('vehicle_id', (string) $filters['vehicle_id']);
                }
                if (! empty($filters['driver_id'])) {
                    $driverId = (string) $filters['driver_id'];
                    $q->where(function ($sub) use ($driverId): void {
                        $sub->where('primary_driver_party_id', $driverId)
                            ->orWhere('substitute_driver_party_id', $driverId)
                            ->orWhere('driver_party_id', $driverId);
                    });
                }
            });

        if (! empty($filters['expense_category_id'])) {
            $query->where('expense_category_id', (string) $filters['expense_category_id']);
        }

        $expenses = $query->orderByDesc('expense_date')->get();
        $totalAmount = '0.00';
        $totalDieselLitres = 0.0;
        $totalDieselAmount = '0.00';
        $rows = [];

        foreach ($expenses as $idx => $exp) {
            $amt = DecimalMoney::normalize($exp->amount, 2);
            $totalAmount = bcadd($totalAmount, $amt, 2);
            if ($exp->is_diesel) {
                $totalDieselLitres += (float) ($exp->diesel_litres ?? 0);
                $totalDieselAmount = bcadd($totalDieselAmount, $amt, 2);
            }

            $rows[] = [
                's_no' => $idx + 1,
                'expense_date' => $exp->expense_date->toDateString(),
                'trip_number' => $exp->trip?->lorryReceipt?->lr_number ?: substr((string) $exp->trip_id, 0, 8),
                'truck_no' => $exp->trip?->vehicle?->registration_number ?: '—',
                'driver' => $exp->trip?->substituteDriver?->name ?: $exp->trip?->driver?->name ?: $exp->trip?->primaryDriver?->name ?: '—',
                'category' => $exp->category?->name ?: '—',
                'diesel_litres' => $exp->is_diesel && $exp->diesel_litres !== null ? number_format((float) $exp->diesel_litres, 3, '.', '') : '—',
                'fuel_rate' => $maySeeFreight && $exp->is_diesel && $exp->diesel_rate_per_litre !== null ? number_format((float) $exp->diesel_rate_per_litre, 2, '.', '') : '—',
                'odometer' => $exp->is_diesel && $exp->diesel_odometer !== null ? number_format((float) $exp->diesel_odometer, 1, '.', '') : '—',
                'amount' => $maySeeFreight ? $amt : null,
                'remarks' => $exp->remarks ?? '—',
            ];
        }

        return [
            'columns' => [
                ['key' => 's_no', 'label' => '#', 'tooltip' => 'Serial Number', 'numeric' => true],
                ['key' => 'expense_date', 'label' => 'Date', 'tooltip' => 'Expense Date', 'numeric' => false],
                ['key' => 'trip_number', 'label' => 'Bilty', 'tooltip' => 'Bilty', 'numeric' => false, 'truncate' => true],
                ['key' => 'truck_no', 'label' => 'Truck No.', 'tooltip' => 'Truck Number', 'numeric' => false],
                ['key' => 'driver', 'label' => 'Driver', 'tooltip' => 'Driver Name', 'numeric' => false, 'truncate' => true],
                ['key' => 'category', 'label' => 'Category', 'tooltip' => 'Expense Category', 'numeric' => false],
                ['key' => 'diesel_litres', 'label' => 'Diesel (L)', 'tooltip' => 'Diesel Litres', 'numeric' => true],
                ['key' => 'fuel_rate', 'label' => 'Rate/L', 'tooltip' => 'Diesel Rate Per Litre', 'numeric' => true],
                ['key' => 'odometer', 'label' => 'Odometer', 'tooltip' => 'Fuel Odometer (KM)', 'numeric' => true],
                ['key' => 'amount', 'label' => 'Amount', 'tooltip' => 'Expense Amount', 'numeric' => true],
                ['key' => 'remarks', 'label' => 'Remarks', 'tooltip' => 'Expense Remarks', 'numeric' => false, 'truncate' => true],
            ],
            'rows' => $rows,
            'summary' => [
                'cards' => [
                    ['label' => 'Entries', 'value' => (string) count($rows), 'numeric' => false],
                    ['label' => 'Expenses', 'value' => $maySeeFreight ? $totalAmount : null, 'numeric' => true],
                    ['label' => 'Diesel (L)', 'value' => number_format($totalDieselLitres, 2, '.', '').' L', 'numeric' => false],
                    ['label' => 'Diesel Cost', 'value' => $maySeeFreight ? $totalDieselAmount : null, 'numeric' => true],
                ],
                'totals' => $maySeeFreight ? [[
                    'label' => 'Total',
                    'values' => [
                        'diesel_litres' => number_format($totalDieselLitres, 3, '.', ''),
                        'amount' => $totalAmount,
                    ],
                ]] : [],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, summary: array<string, mixed>}
     */
    private function routeProfitability(
        Company $company,
        Branch $branch,
        array $filters,
        CarbonImmutable $fromBound,
        CarbonImmutable $toBound,
        bool $maySeeFreight,
    ): array {
        $trips = $this->filteredTrips($company, $branch, $filters, $fromBound, $toBound);
        $tripIds = $this->tripIds($trips);
        $freightMap = $this->freightByTrip($company, $tripIds);
        $expenseMap = $this->expensesByTrip($company, $tripIds);

        $legsByTrip = TripRouteLeg::query()
            ->with(['fromStation:id,name', 'toStation:id,name'])
            ->where('company_id', $company->id)
            ->whereIn('trip_id', $tripIds)
            ->get()
            ->groupBy('trip_id');

        $routeBuckets = [];

        foreach ($trips as $trip) {
            $tripExpense = (float) ($expenseMap[$trip->id]['total'] ?? 0);
            $legs = $legsByTrip->get($trip->id, collect());

            if ($legs->isEmpty()) {
                $from = $trip->lorryReceipt?->fromStation?->name ?: '—';
                $to = $trip->lorryReceipt?->toStation?->name ?: '—';
                $route = "{$from} → {$to}";
                $km = (float) ($trip->trip_distance ?? $trip->expected_distance ?? 0);
                $freight = (float) ($freightMap[$trip->id] ?? 0);

                $routeBuckets[$route] ??= ['trips' => [], 'km' => 0.0, 'freight' => 0.0, 'expense' => 0.0];
                $routeBuckets[$route]['trips'][$trip->id] = true;
                $routeBuckets[$route]['km'] += $km;
                $routeBuckets[$route]['freight'] += $freight;
                $routeBuckets[$route]['expense'] += $tripExpense;

                continue;
            }

            $totalLegKm = (float) $legs->sum(fn (TripRouteLeg $l): float => (float) ($l->distance_km ?? 0));
            $legCount = max(1, $legs->count());

            foreach ($legs as $leg) {
                $from = $leg->fromStation->name ?? '—';
                $to = $leg->toStation->name ?? '—';
                $route = "{$from} → {$to}";
                $km = (float) ($leg->distance_km ?? 0);
                $share = $totalLegKm > 0 ? ($km / $totalLegKm) : (1.0 / $legCount);

                $routeBuckets[$route] ??= ['trips' => [], 'km' => 0.0, 'freight' => 0.0, 'expense' => 0.0];
                $routeBuckets[$route]['trips'][$trip->id] = true;
                $routeBuckets[$route]['km'] += $km;
                $routeBuckets[$route]['freight'] += (float) ($leg->freight_amount ?? 0);
                $routeBuckets[$route]['expense'] += $tripExpense * $share;
            }
        }

        $rows = [];
        $serial = 0;
        $totalFreight = '0.00';
        $totalExpenses = '0.00';
        $totalKm = 0.0;

        foreach ($routeBuckets as $route => $b) {
            $serial++;
            $f = DecimalMoney::normalize($b['freight'], 2);
            $e = DecimalMoney::normalize($b['expense'], 2);
            $totalFreight = bcadd($totalFreight, $f, 2);
            $totalExpenses = bcadd($totalExpenses, $e, 2);
            $totalKm += $b['km'];

            $rows[] = [
                's_no' => $serial,
                'route' => $route,
                'trip_count' => count($b['trips']),
                'total_km' => number_format($b['km'], 1, '.', ''),
                'freight' => $maySeeFreight ? $f : null,
                'expenses' => $maySeeFreight ? $e : null,
                'profit' => $maySeeFreight ? bcsub($f, $e, 2) : null,
            ];
        }

        $totalProfit = bcsub($totalFreight, $totalExpenses, 2);

        return [
            'columns' => [
                ['key' => 's_no', 'label' => '#', 'tooltip' => 'Serial Number', 'numeric' => true],
                ['key' => 'route', 'label' => 'Route', 'tooltip' => 'Origin → Destination', 'numeric' => false, 'truncate' => true],
                ['key' => 'trip_count', 'label' => 'Bilties', 'tooltip' => 'Bilty Count', 'numeric' => true],
                ['key' => 'total_km', 'label' => 'Total KM', 'tooltip' => 'Total Distance (KM)', 'numeric' => true],
                ['key' => 'freight', 'label' => 'Freight', 'tooltip' => 'Total Freight', 'numeric' => true],
                ['key' => 'expenses', 'label' => 'Expenses', 'tooltip' => 'Allocated Expenses', 'numeric' => true],
                ['key' => 'profit', 'label' => 'Profit', 'tooltip' => 'Net Profit', 'numeric' => true],
            ],
            'rows' => $rows,
            'summary' => [
                'cards' => [
                    ['label' => 'Routes', 'value' => (string) count($rows), 'numeric' => false],
                    ['label' => 'Bilties', 'value' => (string) $trips->count(), 'numeric' => false],
                    ['label' => 'Freight', 'value' => $maySeeFreight ? $totalFreight : null, 'numeric' => true],
                    ['label' => 'Expenses', 'value' => $maySeeFreight ? $totalExpenses : null, 'numeric' => true],
                    ['label' => 'Profit', 'value' => $maySeeFreight ? $totalProfit : null, 'numeric' => true],
                ],
                'totals' => $maySeeFreight ? [[
                    'label' => 'Total',
                    'values' => [
                        'total_km' => number_format($totalKm, 1, '.', ''),
                        'freight' => $totalFreight,
                        'expenses' => $totalExpenses,
                        'profit' => $totalProfit,
                    ],
                ]] : [],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, summary: array<string, mixed>}
     */
    private function fuelPerformance(
        Company $company,
        Branch $branch,
        array $filters,
        CarbonImmutable $fromBound,
        CarbonImmutable $toBound,
        bool $maySeeFreight,
    ): array {
        $dimension = (string) ($filters['dimension'] ?? 'vehicle');
        $trips = $this->filteredTrips($company, $branch, $filters, $fromBound, $toBound);
        $tripIds = $this->tripIds($trips);
        $expenseMap = $this->expensesByTrip($company, $tripIds);

        $grouped = $trips->groupBy(function (Trip $t) use ($dimension): string {
            return match ($dimension) {
                'trip' => $t->id,
                'driver' => (string) ($t->substitute_driver_party_id ?? $t->driver_party_id ?? $t->primary_driver_party_id ?? 'unassigned'),
                'route' => ($t->lorryReceipt?->fromStation?->name ?: '—').' → '.($t->lorryReceipt?->toStation?->name ?: '—'),
                default => (string) ($t->vehicle_id ?? 'unassigned'),
            };
        });

        $rows = [];
        $serial = 0;
        $totalKm = 0.0;
        $totalActLitres = 0.0;
        $totalExpLitres = 0.0;
        $totalFuelCost = 0.0;

        foreach ($grouped as $key => $groupTrips) {
            $serial++;
            $first = $groupTrips->first();
            $label = match ($dimension) {
                'trip' => $first?->lorryReceipt?->lr_number ?: substr((string) $key, 0, 8),
                'driver' => $first?->substituteDriver?->name ?: $first?->driver?->name ?: $first?->primaryDriver?->name ?: 'Unassigned',
                'route' => (string) $key,
                default => $first?->vehicle?->registration_number ?: 'Unassigned',
            };

            $km = 0.0;
            $actLitres = 0.0;
            $expLitres = 0.0;
            $fuelCost = 0.0;

            foreach ($groupTrips as $t) {
                $tKm = (float) ($t->trip_distance ?? $t->expected_distance ?? 0);
                $km += $tKm;
                $actLitres += (float) ($expenseMap[$t->id]['diesel_litres'] ?? 0);
                $fuelCost += (float) ($expenseMap[$t->id]['diesel_amount'] ?? 0);

                $plannedL = $t->planned_diesel_liters !== null ? (float) $t->planned_diesel_liters : null;
                if ($plannedL === null) {
                    $targetMileage = (float) ($t->planned_mileage_km_per_liter ?? ($t->vehicle !== null ? $t->vehicle->default_mileage_km_per_liter : null) ?? 0);
                    $plannedL = $targetMileage > 0 ? ($tKm / $targetMileage) : 0.0;
                }
                $expLitres += $plannedL;
            }

            $totalKm += $km;
            $totalActLitres += $actLitres;
            $totalExpLitres += $expLitres;
            $totalFuelCost += $fuelCost;

            $variance = $actLitres - $expLitres;
            $variancePct = $expLitres > 0 ? ($variance / $expLitres) * 100 : 0.0;
            $actMileage = $actLitres > 0 ? ($km / $actLitres) : 0.0;
            $expMileage = $expLitres > 0 ? ($km / $expLitres) : 0.0;
            $status = $variance > 0.5 ? 'Over' : ($variance < -0.5 ? 'Saved' : 'On Target');

            $rows[] = [
                's_no' => $serial,
                'entity' => $label,
                'total_km' => number_format($km, 1, '.', ''),
                'exp_diesel' => number_format($expLitres, 2, '.', ''),
                'act_diesel' => number_format($actLitres, 2, '.', ''),
                'var_pct' => number_format($variancePct, 1, '.', ''),
                'exp_mileage' => number_format($expMileage, 2, '.', ''),
                'avg_mileage' => number_format($actMileage, 2, '.', ''),
                'fuel_cost' => $maySeeFreight ? number_format($fuelCost, 2, '.', '') : null,
                'status' => $status,
            ];
        }

        $dimLabel = match ($dimension) {
            'trip' => 'LR',
            'driver' => 'Driver',
            'route' => 'Route',
            default => 'Truck No.',
        };

        $fleetAvgMileage = $totalActLitres > 0 ? ($totalKm / $totalActLitres) : 0.0;
        $fuelCostPerKm = $totalKm > 0 ? ($totalFuelCost / $totalKm) : 0.0;
        $totalVariancePct = $totalExpLitres > 0 ? (($totalActLitres - $totalExpLitres) / $totalExpLitres) * 100 : 0.0;

        return [
            'columns' => [
                ['key' => 's_no', 'label' => '#', 'tooltip' => 'Serial Number', 'numeric' => true],
                ['key' => 'entity', 'label' => $dimLabel, 'tooltip' => $dimLabel, 'numeric' => false, 'truncate' => true],
                ['key' => 'total_km', 'label' => 'Total KM', 'tooltip' => 'Total Distance (KM)', 'numeric' => true],
                ['key' => 'exp_diesel', 'label' => 'Exp. Diesel', 'tooltip' => 'Expected Diesel (L)', 'numeric' => true],
                ['key' => 'act_diesel', 'label' => 'Act. Diesel', 'tooltip' => 'Actual Diesel (L)', 'numeric' => true],
                ['key' => 'var_pct', 'label' => 'Var. %', 'tooltip' => 'Fuel Variance Percentage', 'numeric' => true],
                ['key' => 'exp_mileage', 'label' => 'Exp. Mileage', 'tooltip' => 'Expected Mileage (KM/L)', 'numeric' => true],
                ['key' => 'avg_mileage', 'label' => 'Mileage', 'tooltip' => 'Mileage (KM/L)', 'numeric' => true],
                ['key' => 'fuel_cost', 'label' => 'Fuel Cost', 'tooltip' => 'Total Fuel Cost', 'numeric' => true],
                ['key' => 'status', 'label' => 'Status', 'tooltip' => 'Efficiency Status', 'numeric' => false],
            ],
            'rows' => $rows,
            'summary' => [
                'cards' => [
                    ['label' => 'Total Distance', 'value' => number_format($totalKm, 1, '.', '').' km', 'numeric' => false],
                    ['label' => 'Fuel Consumed', 'value' => number_format($totalActLitres, 2, '.', '').' L', 'numeric' => false],
                    ['label' => 'Total Fuel Cost', 'value' => $maySeeFreight ? number_format($totalFuelCost, 2, '.', '') : null, 'numeric' => true],
                    ['label' => 'Fleet Avg Mileage', 'value' => number_format($fleetAvgMileage, 2, '.', '').' KM/L', 'numeric' => false],
                    ['label' => 'Fuel Cost / KM', 'value' => $maySeeFreight ? number_format($fuelCostPerKm, 2, '.', '') : null, 'numeric' => true],
                    ['label' => 'Fuel Variance', 'value' => number_format($totalVariancePct, 1, '.', '').'%', 'numeric' => false],
                ],
                'totals' => $maySeeFreight ? [[
                    'label' => 'Total',
                    'values' => [
                        'total_km' => number_format($totalKm, 1, '.', ''),
                        'exp_diesel' => number_format($totalExpLitres, 2, '.', ''),
                        'act_diesel' => number_format($totalActLitres, 2, '.', ''),
                        'fuel_cost' => number_format($totalFuelCost, 2, '.', ''),
                    ],
                ]] : [],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, summary: array<string, mixed>}
     */
    private function vehicleUtilization(
        Company $company,
        Branch $branch,
        array $filters,
        CarbonImmutable $fromBound,
        CarbonImmutable $toBound,
        bool $maySeeFreight,
    ): array {
        $vehicles = Vehicle::query()
            ->where('company_id', $company->id)
            ->where('ownership', VehicleOwnership::Own->value)
            ->whereNull('deleted_at')
            ->where(function ($q) use ($branch): void {
                $q->whereNull('branch_id')->orWhere('branch_id', $branch->id);
            })
            ->when(! empty($filters['vehicle_id']), fn ($q) => $q->whereKey((string) $filters['vehicle_id']))
            ->orderBy('registration_number')
            ->get();

        $trips = $this->filteredTrips($company, $branch, $filters, $fromBound, $toBound);
        $tripIds = $this->tripIds($trips);
        $freightMap = $this->freightByTrip($company, $tripIds);
        $expenseMap = $this->expensesByTrip($company, $tripIds);
        $tripsByVehicle = $trips->groupBy('vehicle_id');
        $periodDays = max(1, (int) $fromBound->diffInDays($toBound) + 1);

        $rows = [];
        $serial = 0;
        $onTripCount = 0;
        $availableCount = 0;
        $idle7PlusCount = 0;
        $totalRunningDays = 0;
        $totalAvailableDays = $vehicles->count() * $periodDays;
        $totalRevenue = '0.00';
        $totalExpenses = '0.00';
        $totalKm = 0.0;

        $vehicleIds = $vehicles->pluck('id')->all();
        // Live InProgress status across the entire company so trucks on trips started before
        // `fromDate` (or shared trucks running in another branch) always reconcile with cards.
        $liveOnTripIds = $vehicleIds === []
            ? collect()
            : Trip::query()
                ->where('company_id', $company->id)
                ->whereNull('deleted_at')
                ->where('status', TripStatus::InProgress->value)
                ->whereIn('vehicle_id', $vehicleIds)
                ->pluck('vehicle_id')
                ->flip();

        foreach ($vehicles as $v) {
            $serial++;
            $vTrips = $tripsByVehicle->get($v->id, collect());
            $runningDays = $vTrips->pluck('start_at')->filter()->map(fn ($d) => $d->toDateString())->unique()->count();
            $idleDays = max(0, $periodDays - $runningDays);
            $utilPct = round(($runningDays / $periodDays) * 100, 1);

            $freight = '0.00';
            $expense = '0.00';
            $km = 0.0;
            foreach ($vTrips as $t) {
                $freight = bcadd($freight, DecimalMoney::normalize($freightMap[$t->id] ?? '0.00', 2), 2);
                $expense = bcadd($expense, DecimalMoney::normalize($expenseMap[$t->id]['total'] ?? '0.00', 2), 2);
                $km += (float) ($t->trip_distance ?? $t->expected_distance ?? 0);
            }

            $status = ! $v->is_active ? 'Inactive' : ($liveOnTripIds->has($v->id) ? 'In Transit' : ($idleDays > 3 ? 'Idle' : 'Available'));

            if ($status === 'In Transit') {
                $onTripCount++;
            } elseif ($status === 'Available') {
                $availableCount++;
            }
            if ($v->is_active && $idleDays >= 7) {
                $idle7PlusCount++;
            }

            $totalRunningDays += $runningDays;
            $totalRevenue = bcadd($totalRevenue, $freight, 2);
            $totalExpenses = bcadd($totalExpenses, $expense, 2);
            $totalKm += $km;

            $rows[] = [
                's_no' => $serial,
                'truck_no' => $v->registration_number,
                'status' => $status,
                'trip_count' => $vTrips->count(),
                'running_days' => $runningDays,
                'idle_days' => $idleDays,
                'util_pct' => number_format($utilPct, 1, '.', ''),
                'total_km' => number_format($km, 1, '.', ''),
                'freight' => $maySeeFreight ? $freight : null,
                'profit' => $maySeeFreight ? bcsub($freight, $expense, 2) : null,
            ];
        }

        $overallUtil = $totalAvailableDays > 0 ? round(($totalRunningDays / $totalAvailableDays) * 100, 1) : 0.0;
        $netProfit = bcsub($totalRevenue, $totalExpenses, 2);

        return [
            'columns' => [
                ['key' => 's_no', 'label' => '#', 'tooltip' => 'Serial Number', 'numeric' => true],
                ['key' => 'truck_no', 'label' => 'Truck No.', 'tooltip' => 'Truck Number', 'numeric' => false],
                ['key' => 'status', 'label' => 'Status', 'tooltip' => 'Operational Status', 'numeric' => false],
                ['key' => 'trip_count', 'label' => 'Bilties', 'tooltip' => 'Bilties Count', 'numeric' => true],
                ['key' => 'running_days', 'label' => 'Run Days', 'tooltip' => 'Running Days', 'numeric' => true],
                ['key' => 'idle_days', 'label' => 'Idle Days', 'tooltip' => 'Idle Days', 'numeric' => true],
                ['key' => 'util_pct', 'label' => 'Util. %', 'tooltip' => 'Utilization Rate (%)', 'numeric' => true],
                ['key' => 'total_km', 'label' => 'Total KM', 'tooltip' => 'Total Distance (KM)', 'numeric' => true],
                ['key' => 'freight', 'label' => 'Freight', 'tooltip' => 'Total Revenue', 'numeric' => true],
                ['key' => 'profit', 'label' => 'Profit', 'tooltip' => 'Net Profit', 'numeric' => true],
            ],
            'rows' => $rows,
            'summary' => [
                'cards' => [
                    ['label' => 'Total Fleet', 'value' => (string) count($rows), 'numeric' => false],
                    ['label' => 'In Transit', 'value' => (string) $onTripCount, 'numeric' => false],
                    ['label' => 'Available', 'value' => (string) $availableCount, 'numeric' => false],
                    ['label' => 'Idle (7+ Days)', 'value' => (string) $idle7PlusCount, 'numeric' => false],
                    ['label' => 'Fleet Utilization', 'value' => number_format($overallUtil, 1, '.', '').'%', 'numeric' => false],
                    ['label' => 'Revenue', 'value' => $maySeeFreight ? $totalRevenue : null, 'numeric' => true],
                    ['label' => 'Bilty Expenses', 'value' => $maySeeFreight ? $totalExpenses : null, 'numeric' => true],
                    ['label' => 'Net Profit', 'value' => $maySeeFreight ? $netProfit : null, 'numeric' => true],
                ],
                'totals' => $maySeeFreight ? [[
                    'label' => 'Total',
                    'values' => [
                        'total_km' => number_format($totalKm, 1, '.', ''),
                        'freight' => $totalRevenue,
                        'profit' => $netProfit,
                    ],
                ]] : [],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, summary: array<string, mixed>, period: string}
     */
    private function fleetMonthly(
        Company $company,
        Branch $branch,
        array $filters,
        bool $maySeeFreight,
    ): array {
        $tz = CompanyBusinessClock::timezone($company);
        $month = ! empty($filters['month']) ? (string) $filters['month'] : CarbonImmutable::now($tz)->format('Y-m');
        $monthStart = CarbonImmutable::createFromFormat('Y-m', $month, $tz)->startOfMonth();
        $monthEnd = $monthStart->endOfMonth();

        $trips = $this->filteredTrips($company, $branch, $filters, $monthStart, $monthEnd);
        $tripIds = $this->tripIds($trips);
        $freightMap = $this->freightByTrip($company, $tripIds);
        $expenseMap = $this->expensesByTrip($company, $tripIds);
        $tripsByVehicle = $trips->groupBy('vehicle_id');

        $rtoTotal = (float) TripExpense::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->whereBetween('expense_date', [$monthStart->toDateString(), $monthEnd->toDateString()])
            ->whereHas('category', fn ($q) => $q->whereRaw('LOWER(name) LIKE ?', ['%rto%']))
            ->whereHas('trip', fn ($q) => $q->where('company_id', $company->id)->where('branch_id', $branch->id)->whereNull('deleted_at')->where('status', '!=', TripStatus::Cancelled->value))
            ->sum('amount');

        $vehicles = Vehicle::query()
            ->where('company_id', $company->id)
            ->where('ownership', VehicleOwnership::Own->value)
            ->whereNull('deleted_at')
            ->where(function ($q) use ($branch): void {
                $q->whereNull('branch_id')->orWhere('branch_id', $branch->id);
            })
            ->orderBy('registration_number')
            ->get();

        $vehicleIds = $vehicles->pluck('id')->all();
        $driversByVehicle = VehicleDriverAssignment::query()
            ->with('driver:id,name')
            ->where('company_id', $company->id)
            ->whereIn('vehicle_id', $vehicleIds)
            ->whereNull('deleted_at')
            ->where('is_primary', true)
            ->orderByDesc('assigned_from')
            ->get()
            ->unique('vehicle_id')
            ->keyBy('vehicle_id');

        $tyresUsedByVehicle = TyreFitment::query()
            ->where('company_id', $company->id)
            ->whereIn('vehicle_id', $vehicleIds)
            ->whereBetween('installed_at', [$monthStart->toDateString(), $monthEnd->toDateString()])
            ->select(['vehicle_id', DB::raw('COUNT(*) as tyres_used')])
            ->groupBy('vehicle_id')
            ->pluck('tyres_used', 'vehicle_id');

        $tyreRepairByVehicle = TyreRepair::query()
            ->join('tyres', 'tyres.id', '=', 'tyre_repairs.tyre_id')
            ->where('tyre_repairs.company_id', $company->id)
            ->whereIn('tyres.current_vehicle_id', $vehicleIds)
            ->whereBetween('tyre_repairs.repair_date', [$monthStart->toDateString(), $monthEnd->toDateString()])
            ->select(['tyres.current_vehicle_id as vehicle_id', DB::raw('COALESCE(SUM(tyre_repairs.cost), 0) as total_cost')])
            ->groupBy('tyres.current_vehicle_id')
            ->pluck('total_cost', 'vehicle_id');

        $tyreRetreadByVehicle = TyreRetread::query()
            ->join('tyres', 'tyres.id', '=', 'tyre_retreads.tyre_id')
            ->where('tyre_retreads.company_id', $company->id)
            ->whereIn('tyres.current_vehicle_id', $vehicleIds)
            ->whereBetween('tyre_retreads.dispatch_date', [$monthStart->toDateString(), $monthEnd->toDateString()])
            ->select(['tyres.current_vehicle_id as vehicle_id', DB::raw('COALESCE(SUM(tyre_retreads.retread_cost), 0) as total_cost')])
            ->groupBy('tyres.current_vehicle_id')
            ->pluck('total_cost', 'vehicle_id');

        $rows = [];
        $serial = 0;
        $totalBill = '0.00';
        $totalSaving = '0.00';
        $tyreBill = '0.00';

        foreach ($vehicles as $v) {
            $serial++;
            $vTrips = $tripsByVehicle->get($v->id, collect());
            $freight = '0.00';
            $expense = '0.00';
            $diesel = 0.0;
            $km = 0.0;

            foreach ($vTrips as $t) {
                $freight = bcadd($freight, DecimalMoney::normalize($freightMap[$t->id] ?? '0.00', 2), 2);
                $expense = bcadd($expense, DecimalMoney::normalize($expenseMap[$t->id]['total'] ?? '0.00', 2), 2);
                $diesel += (float) ($expenseMap[$t->id]['diesel_litres'] ?? 0);
                $km += (float) ($t->trip_distance ?? $t->expected_distance ?? 0);
            }

            $tyresUsed = (int) ($tyresUsedByVehicle->get($v->id) ?? 0);
            $tyreExp = bcadd(
                DecimalMoney::normalize($tyreRepairByVehicle->get($v->id) ?? 0, 2),
                DecimalMoney::normalize($tyreRetreadByVehicle->get($v->id) ?? 0, 2),
                2,
            );
            $saving = bcsub($freight, $expense, 2);
            $avg = $diesel > 0 ? round($km / $diesel, 2) : 0.0;

            $totalBill = bcadd($totalBill, $freight, 2);
            $totalSaving = bcadd($totalSaving, $saving, 2);
            $tyreBill = bcadd($tyreBill, $tyreExp, 2);

            $rows[] = [
                's_no' => $serial,
                'truck_no' => $v->registration_number,
                'driver' => $driversByVehicle->get($v->id)?->driver?->name ?: '—',
                'trip_count' => $vTrips->count(),
                'total_km' => number_format($km, 1, '.', ''),
                'diesel_litres' => number_format($diesel, 2, '.', ''),
                'avg_mileage' => number_format($avg, 2, '.', ''),
                'freight' => $maySeeFreight ? $freight : null,
                'expenses' => $maySeeFreight ? $expense : null,
                'tyres_used' => $tyresUsed,
                'tyre_expense' => $maySeeFreight ? $tyreExp : null,
                'saving' => $maySeeFreight ? $saving : null,
            ];
        }

        $netSaving = bcsub($totalSaving, $tyreBill, 2);

        return [
            'period' => $month,
            'columns' => [
                ['key' => 's_no', 'label' => '#', 'tooltip' => 'Serial Number', 'numeric' => true],
                ['key' => 'truck_no', 'label' => 'Truck No.', 'tooltip' => 'Truck Number', 'numeric' => false],
                ['key' => 'driver', 'label' => 'Driver', 'tooltip' => 'Primary Driver', 'numeric' => false, 'truncate' => true],
                ['key' => 'trip_count', 'label' => 'Bilties', 'tooltip' => 'Bilty Count', 'numeric' => true],
                ['key' => 'total_km', 'label' => 'Total KM', 'tooltip' => 'Total Distance (KM)', 'numeric' => true],
                ['key' => 'diesel_litres', 'label' => 'Diesel (L)', 'tooltip' => 'Diesel Litres', 'numeric' => true],
                ['key' => 'avg_mileage', 'label' => 'Mileage', 'tooltip' => 'Mileage (KM/L)', 'numeric' => true],
                ['key' => 'freight', 'label' => 'Freight', 'tooltip' => 'Total Freight', 'numeric' => true],
                ['key' => 'expenses', 'label' => 'Expenses', 'tooltip' => 'Total Expenses', 'numeric' => true],
                ['key' => 'tyres_used', 'label' => 'Tyres', 'tooltip' => 'Tyres Used', 'numeric' => true],
                ['key' => 'tyre_expense', 'label' => 'Tyre Exp.', 'tooltip' => 'Tyre Expense', 'numeric' => true],
                ['key' => 'saving', 'label' => 'Saving', 'tooltip' => 'Net Saving', 'numeric' => true],
            ],
            'rows' => $rows,
            'summary' => [
                'cards' => [
                    ['label' => 'Total Bill', 'value' => $maySeeFreight ? $totalBill : null, 'numeric' => true],
                    ['label' => 'RTO Expenses', 'value' => $maySeeFreight ? number_format($rtoTotal, 2, '.', '') : null, 'numeric' => true],
                    ['label' => 'Total Saving', 'value' => $maySeeFreight ? $totalSaving : null, 'numeric' => true],
                    ['label' => 'Tyre Bill', 'value' => $maySeeFreight ? $tyreBill : null, 'numeric' => true],
                    ['label' => 'Net Saving', 'value' => $maySeeFreight ? $netSaving : null, 'numeric' => true],
                ],
                'totals' => [],
            ],
        ];
    }
}
