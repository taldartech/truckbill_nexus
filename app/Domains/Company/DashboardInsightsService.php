<?php

declare(strict_types=1);

namespace App\Domains\Company;

use App\Domains\Accounting\AccountingWorkspaceService;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\OwnFleetAssets\Enums\BatteryStatus;
use App\Domains\OwnFleetAssets\Enums\MaintenanceStatus;
use App\Domains\OwnFleetAssets\Enums\ServiceScheduleStatus;
use App\Domains\OwnFleetAssets\Enums\TyreStatus;
use App\Domains\OwnFleetAssets\Enums\VehicleOperationalStatus;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Support\Money\DecimalMoney;
use App\Support\Time\CompanyBusinessClock;
use App\Support\Weight\OperationalWeight;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Aggregated Owner and Branch dashboard insights. No transaction registers.
 */
final class DashboardInsightsService
{
    public function __construct(
        private readonly DashboardAggregation $aggregation = new DashboardAggregation,
        private readonly AccountingWorkspaceService $accounting = new AccountingWorkspaceService,
        private readonly CompanyCapabilityResolver $capabilities = new CompanyCapabilityResolver,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
    ) {}

    /**
     * @param  list<string>  $companyIds
     * @param  list<string>  $contexts
     * @param  array<string, list<string>>|null  $companyWorkflows
     * @param  array<string, bool>|null  $customBrokerByCompany
     * @param  array<string, mixed>  $legacy
     * @param  list<string>  $hireCompanyIds
     * @param  list<string>  $ownFleetCompanyIds
     * @return array<string, mixed>
     */
    public function enrich(
        array $companyIds,
        ?string $branchId,
        array $contexts,
        DashboardFilter $filter,
        bool $maySeeFreight,
        bool $canViewInvoices,
        bool $includeCustomBroker,
        array $legacy,
        ?array $companyWorkflows = null,
        ?array $customBrokerByCompany = null,
        ?Company $accountingCompany = null,
        ?Branch $accountingBranch = null,
        ?User $actor = null,
        array $hireCompanyIds = [],
        array $ownFleetCompanyIds = [],
    ): array {
        $period = $filter->period;
        $asOf = $accountingCompany !== null
            ? CompanyBusinessClock::today($accountingCompany)
            : CompanyBusinessClock::today(null);

        $goods = $this->aggregation->goodsTotals($companyIds, $branchId, $contexts, $period, $companyWorkflows);
        $booked = $maySeeFreight ? ($legacy['booked_freight'] ?? null) : null;
        $hireCost = $maySeeFreight ? ($legacy['hire_cost'] ?? DecimalMoney::zero()) : null;
        $tripExpenses = $maySeeFreight ? ($legacy['trip_expenses'] ?? null) : null;
        $partloadCost = $maySeeFreight && in_array(LrWorkflowContext::Partload->value, $contexts, true)
            ? $this->aggregation->partloadOperatingCost($companyIds, $branchId, $period)
            : null;

        $direct = DecimalMoney::zero();
        $hasDirect = false;
        if ($hireCost !== null) {
            $direct = bcadd($direct, $hireCost, 2);
            $hasDirect = true;
        }
        if ($tripExpenses !== null) {
            $direct = bcadd($direct, $tripExpenses, 2);
            $hasDirect = true;
        }
        if ($partloadCost !== null) {
            $partloadCost = DecimalMoney::normalize($partloadCost);
            if (bccomp($partloadCost, '0', 2) === 1) {
                $direct = bcadd($direct, $partloadCost, 2);
                $hasDirect = true;
            }
        }

        $contribution = $maySeeFreight && $booked !== null && $hasDirect
            ? bcsub($booked, $direct, 2)
            : ($maySeeFreight ? ($legacy['gross_profit'] ?? null) : null);

        $general = null;
        if ($maySeeFreight && $this->mayViewGeneralExpenses($actor, $accountingCompany, $accountingBranch)) {
            $general = $this->aggregation->generalExpenseTotal($companyIds, $branchId, $period);
        }

        $accounting = $this->accountingSummary(
            $companyIds,
            $branchId,
            $period,
            $asOf,
            $maySeeFreight,
            $actor,
            $accountingCompany,
            $accountingBranch,
        );

        $trips = in_array(LrWorkflowContext::OwnFleet->value, $contexts, true)
            ? $this->aggregation->tripPerformance($companyIds, $branchId, $period)
            : ['completed' => 0, 'distance_km' => '0.0', 'diesel_litres' => '0.000'];

        $fleet = $legacy['fleet'] ?? null;
        $trend = $legacy['trend'] ?? [];
        $profitTrend = [];
        foreach ($trend as $point) {
            $profitTrend[] = [
                'month' => $point['month'],
                'revenue' => $maySeeFreight ? ($point['invoiced'] ?? null) : null,
                'bilties' => $point['bilties'],
            ];
        }

        return [
            'as_of' => $asOf,
            'filters' => $filter->toArray(),
            'performance' => [
                'booked_freight' => $booked,
                'direct_expenses' => $maySeeFreight && $hasDirect ? $direct : null,
                'operating_contribution' => $contribution,
                'contribution_margin' => $this->percent($contribution, $booked),
                'bilties' => $legacy['bilties'] ?? 0,
                'goods_transported_mt' => OperationalWeight::kgToMt($goods['weight_kg']),
                'goods_transported_kg' => $goods['weight_kg'],
                'packages' => $goods['packages'],
            ],
            'financial' => [
                'booked_freight' => $booked,
                'invoiced_amount' => $maySeeFreight ? ($legacy['invoiced'] ?? null) : null,
                'payments_received' => $maySeeFreight ? ($legacy['collected'] ?? null) : null,
                'receivables' => $maySeeFreight ? ($legacy['receivables'] ?? null) : null,
                'payables' => $maySeeFreight ? ($legacy['payables'] ?? null) : null,
                'transporter_outstanding' => $maySeeFreight ? ($legacy['payables'] ?? null) : null,
                'vendor_outstanding' => $accounting['vendor_outstanding'],
                'general_expenses' => $general,
                'cash_balance' => $accounting['cash'],
                'bank_balance' => $accounting['bank'],
                'accounting_revenue' => $accounting['revenue'],
                'gross_profit' => $accounting['gross_profit'] ?? $contribution,
                'net_profit' => $accounting['net_profit'],
                'profit_margin' => $this->percent(
                    $accounting['net_profit'] ?? $contribution,
                    $accounting['revenue'] ?? $booked,
                ),
                'as_of' => $asOf,
                'profit_basis' => $accounting['net_profit'] !== null ? 'accounting' : 'operating',
            ],
            'fleet' => $fleet === null ? null : [
                ...$fleet,
                'completed_trips' => $trips['completed'],
                'distance_km' => $trips['distance_km'],
                'fuel_litres' => $trips['diesel_litres'],
                'active_trip_ratio' => $this->percent(
                    (string) ($fleet['vehicles_on_trip'] ?? 0),
                    (string) ($fleet['own_vehicles'] ?? 0),
                ),
            ],
            'charts' => [
                'revenue_expense_profit' => $maySeeFreight && $booked !== null ? [
                    ['name' => 'Revenue', 'amount' => $booked],
                    ['name' => 'Expenses', 'amount' => $hasDirect ? $direct : '0.00'],
                    ['name' => 'Profit', 'amount' => $contribution ?? '0.00'],
                ] : [],
                'revenue_trend' => $maySeeFreight ? $this->moneySeries($trend, 'invoiced') : [],
                'revenue_by_product' => $maySeeFreight ? ($legacy['revenue_by_product'] ?? []) : [],
                'expense_breakdown' => $maySeeFreight ? $this->expenseBreakdown($hireCost, $tripExpenses, $partloadCost, $general) : [],
                'fleet_status' => $fleet === null ? [] : [
                    ['name' => 'On trip', 'value' => (int) ($fleet['vehicles_on_trip'] ?? 0)],
                    ['name' => 'Available', 'value' => (int) ($fleet['available_vehicles'] ?? 0)],
                    ['name' => 'Maintenance', 'value' => (int) ($fleet['maintenance_vehicles'] ?? 0)],
                ],
                'monthly_trips' => $this->aggregation->monthlyTripPerformance($companyIds, $branchId, $period),
                'customer_revenue' => $maySeeFreight && $canViewInvoices
                    ? $this->aggregation->customerRevenue(
                        $companyIds,
                        $branchId,
                        $contexts,
                        $includeCustomBroker,
                        $period,
                        $companyWorkflows,
                        $customBrokerByCompany,
                    )
                    : [],
                'profitability_trend' => $maySeeFreight
                    ? $this->aggregation->monthlyProfitability(
                        $companyIds,
                        $branchId,
                        $contexts,
                        $period,
                        $companyWorkflows,
                        $hireCompanyIds,
                        $ownFleetCompanyIds !== [] ? $ownFleetCompanyIds : (in_array(LrWorkflowContext::OwnFleet->value, $contexts, true) ? $companyIds : []),
                    )
                    : [],
                'vehicle_profitability' => $maySeeFreight && in_array(LrWorkflowContext::OwnFleet->value, $contexts, true)
                    ? $this->aggregation->vehicleProfitability(
                        $ownFleetCompanyIds !== [] ? $ownFleetCompanyIds : $companyIds,
                        $branchId,
                        $period,
                    )
                    : [],
                'branch_performance' => $maySeeFreight && $branchId === null
                    ? $this->aggregation->branchPerformance($companyIds, $contexts, $period, $companyWorkflows)
                    : [],
                'receivables_ageing' => $accounting['ageing'],
            ],
            'asset_alerts' => $this->assetAlerts($companyIds, $branchId, $accountingCompany, $accountingBranch, $actor, $period, $trips, $maySeeFreight),
            'modules' => $this->moduleSummaries(
                $companyIds,
                $branchId,
                $contexts,
                $period,
                $maySeeFreight,
                $canViewInvoices,
                $legacy,
                $companyWorkflows,
                $trips,
                $fleet,
                $partloadCost,
                $hireCompanyIds,
            ),
            'trend_points' => $profitTrend,
        ];
    }

    public function ratio(?string $numerator, ?string $denominator, int $scale = 2): ?string
    {
        if ($numerator === null || $denominator === null) {
            return null;
        }

        $left = DecimalMoney::normalize($numerator);
        $right = DecimalMoney::normalize($denominator, 3);
        if (bccomp($right, '0', 3) === 0) {
            return null;
        }

        return bcdiv($left, $right, $scale);
    }

    public function percent(?string $numerator, ?string $denominator): ?string
    {
        if ($numerator === null || $denominator === null) {
            return null;
        }

        $left = DecimalMoney::normalize($numerator);
        $right = DecimalMoney::normalize($denominator);
        if (bccomp($right, '0', 2) === 0) {
            return null;
        }

        return bcmul(bcdiv($left, $right, 6), '100', 2);
    }

    /**
     * @return array{own_vehicles: int, available_vehicles: int, vehicles_on_trip: int, maintenance_vehicles: int}|null
     */
    /**
     * @param  list<string>  $companyIds
     * @return array{own_vehicles: int, available_vehicles: int, vehicles_on_trip: int, maintenance_vehicles: int}|null
     */
    public function fleetSnapshot(array $companyIds, ?string $branchId): ?array
    {
        if ($companyIds === []) {
            return null;
        }

        $vehicles = DB::table('vehicles')
            ->whereIn('company_id', $companyIds)
            ->where('ownership', 'own')
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->when($branchId !== null, function ($query) use ($branchId): void {
                $query->where(function ($scope) use ($branchId): void {
                    $scope->whereNull('branch_id')->orWhere('branch_id', $branchId);
                });
            });

        $own = (clone $vehicles)->count();
        if ($own === 0) {
            return [
                'own_vehicles' => 0,
                'available_vehicles' => 0,
                'vehicles_on_trip' => 0,
                'maintenance_vehicles' => 0,
            ];
        }

        $onTrip = DB::table('trips')
            ->whereIn('company_id', $companyIds)
            ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
            ->whereNull('deleted_at')
            ->whereIn('status', ['pending', 'in_progress'])
            ->whereNotNull('vehicle_id')
            ->distinct()
            ->count('vehicle_id');

        $maintenance = (clone $vehicles)
            ->whereIn('operational_status', [
                VehicleOperationalStatus::UnderMaintenance->value,
                VehicleOperationalStatus::UnderBreakdown->value,
                VehicleOperationalStatus::AwaitingParts->value,
            ])
            ->count();

        return [
            'own_vehicles' => $own,
            'available_vehicles' => max(0, $own - $onTrip),
            'vehicles_on_trip' => $onTrip,
            'maintenance_vehicles' => $maintenance,
        ];
    }

    /**
     * @param  list<array{month: string, invoiced: string|null}>  $trend
     * @return list<array{month: string, amount: string|null}>
     */
    private function moneySeries(array $trend, string $key): array
    {
        $rows = [];
        foreach ($trend as $point) {
            $rows[] = [
                'month' => $point['month'],
                'amount' => $point[$key] ?? null,
            ];
        }

        return $rows;
    }

    /**
     * @return list<array{name: string, amount: string}>
     */
    private function expenseBreakdown(?string $hire, ?string $trip, ?string $partload, ?string $general): array
    {
        $rows = [];
        foreach ([
            'Lorry hire' => $hire,
            'Trip expenses' => $trip,
            'Partload operations' => $partload,
            'General expenses' => $general,
        ] as $name => $amount) {
            if ($amount === null) {
                continue;
            }

            $normalized = DecimalMoney::normalize($amount);
            if (bccomp($normalized, '0', 2) === 1) {
                $rows[] = ['name' => $name, 'amount' => $normalized];
            }
        }

        return $rows;
    }

    /**
     * @param  list<string>  $companyIds
     * @return array{cash: string|null, bank: string|null, revenue: string|null, gross_profit: string|null, net_profit: string|null, vendor_outstanding: string|null, ageing: list<array{name: string, amount: string}>}
     */
    private function accountingSummary(
        array $companyIds,
        ?string $branchId,
        DashboardPeriod $period,
        string $asOf,
        bool $maySeeFreight,
        ?User $actor,
        ?Company $company,
        ?Branch $branch,
    ): array {
        $empty = [
            'cash' => null,
            'bank' => null,
            'revenue' => null,
            'gross_profit' => null,
            'net_profit' => null,
            'vendor_outstanding' => null,
            'ageing' => [],
        ];

        if (! $maySeeFreight || $companyIds === [] || ! $this->mayViewAccounting($actor, $company, $branch)) {
            return $empty;
        }

        $cash = DecimalMoney::zero();
        $bank = DecimalMoney::zero();
        $revenue = DecimalMoney::zero();
        $gross = DecimalMoney::zero();
        $net = DecimalMoney::zero();
        $vendor = DecimalMoney::zero();
        $ageing = [
            '0-30' => DecimalMoney::zero(),
            '31-60' => DecimalMoney::zero(),
            '61-90' => DecimalMoney::zero(),
            '90+' => DecimalMoney::zero(),
        ];
        $sawAccounting = false;

        $companies = Company::query()->whereIn('id', $companyIds)->whereNull('deleted_at')->get();
        foreach ($companies as $owned) {
            if (! $this->capabilities->allowsRead($owned, CompanyCapabilities::ACCOUNTING)) {
                continue;
            }
            $sawAccounting = true;
            $scopeBranch = $branchId !== null ? ($branch ?? Branch::query()->whereKey($branchId)->first()) : null;
            $pnl = $this->accounting->profitAndLoss($owned, $period->from, $period->to, $scopeBranch);
            $revenue = bcadd($revenue, DecimalMoney::normalize($pnl['total_income']), 2);
            $gross = bcadd($gross, DecimalMoney::normalize($pnl['gross_profit']), 2);
            $net = bcadd($net, DecimalMoney::normalize($pnl['net_profit']), 2);

            foreach ($this->accounting->dashboardMetrics($owned, $scopeBranch) as $metric) {
                if ($metric['key'] === 'cash') {
                    $cash = bcadd($cash, $metric['amount'], 2);
                }
                if ($metric['key'] === 'bank') {
                    $bank = bcadd($bank, $metric['amount'], 2);
                }
            }

            $controls = $this->accounting->outstandingControlAccounts($owned, $asOf, $scopeBranch);
            foreach ($controls as $control) {
                if ($control['ledger_name'] === 'Vendor Payables') {
                    $vendor = bcadd($vendor, DecimalMoney::normalize($control['net']), 2);
                }
            }

            $aging = $this->accounting->debtorsAging($owned, $asOf, $scopeBranch);
            $ageing['0-30'] = bcadd($ageing['0-30'], $aging['totals']['total_0_30'], 2);
            $ageing['31-60'] = bcadd($ageing['31-60'], $aging['totals']['total_31_60'], 2);
            $ageing['61-90'] = bcadd($ageing['61-90'], $aging['totals']['total_61_90'], 2);
            $ageing['90+'] = bcadd($ageing['90+'], $aging['totals']['total_90_plus'], 2);
        }

        if (! $sawAccounting) {
            return $empty;
        }

        $ageingRows = [];
        foreach ($ageing as $name => $amount) {
            $ageingRows[] = ['name' => $name, 'amount' => $amount];
        }

        return [
            'cash' => $cash,
            'bank' => $bank,
            'revenue' => $revenue,
            'gross_profit' => $gross,
            'net_profit' => $net,
            'vendor_outstanding' => $vendor,
            'ageing' => $ageingRows,
        ];
    }

    private function mayViewAccounting(?User $actor, ?Company $company, ?Branch $branch): bool
    {
        if ($actor === null) {
            return false;
        }

        if ($company === null) {
            return true;
        }

        if ((int) $actor->id === (int) $company->owner_user_id) {
            return true;
        }

        if ($branch === null) {
            return false;
        }

        return $this->authorizer->allowsCustomer($actor, PermissionCodes::BRANCH_ACCOUNTING_VIEW_FINANCIAL, $company, $branch)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::PLATFORM_VIEW_FREIGHT, $company, $branch);
    }

    private function mayViewGeneralExpenses(?User $actor, ?Company $company, ?Branch $branch): bool
    {
        if ($actor === null) {
            return false;
        }
        if ($company !== null && (int) $actor->id === (int) $company->owner_user_id) {
            return true;
        }
        if ($company === null || $branch === null) {
            return $company === null;
        }

        return $this->authorizer->allowsCustomer($actor, PermissionCodes::GENERAL_EXPENSE_VIEW, $company, $branch);
    }

    /**
     * @param  list<string>  $companyIds
     * @param  array{completed: int, distance_km: numeric-string, diesel_litres: numeric-string}  $trips
     * @return list<array{key: string, label: string, count: int|string, href: string|null}>
     */
    private function assetAlerts(
        array $companyIds,
        ?string $branchId,
        ?Company $company,
        ?Branch $branch,
        ?User $actor,
        DashboardPeriod $period,
        array $trips,
        bool $maySeeFreight,
    ): array {
        if ($companyIds === []) {
            return [];
        }

        $companies = Company::query()->whereIn('id', $companyIds)->whereNull('deleted_at')->get();
        if ($companies->isEmpty()) {
            return [];
        }

        $clockCompany = $company ?? $companies->first();
        $today = CompanyBusinessClock::today($clockCompany);
        $horizon = CompanyBusinessClock::now($clockCompany)->addDays(30)->toDateString();
        $alerts = [];
        $href = fn (string $route): ?string => $branch ? route($route, absolute: false) : null;

        $documentCompanies = $this->capableCompanyIds($companies, CompanyCapabilities::OWNFLEET_VEHICLE_DOCUMENTS, $actor, $branch, PermissionCodes::FLEET_DOCUMENT_VIEW);
        if ($documentCompanies !== []) {
            $docs = $this->scopeBranch(
                DB::table('vehicle_documents')
                    ->whereIn('company_id', $documentCompanies)
                    ->whereNull('deleted_at')
                    ->where('is_current', true)
                    ->whereNotNull('expiry_date'),
                $branchId,
            );
            $alerts[] = [
                'key' => 'documents_upcoming',
                'label' => 'Upcoming document expiries',
                'count' => (clone $docs)->whereDate('expiry_date', '>=', $today)->whereDate('expiry_date', '<=', $horizon)->count(),
                'href' => $href('branch.fleet.documents.index'),
            ];
            $alerts[] = [
                'key' => 'documents_expired',
                'label' => 'Expired documents',
                'count' => (clone $docs)->whereDate('expiry_date', '<', $today)->count(),
                'href' => $href('branch.fleet.documents.index'),
            ];
        }

        $maintenanceCompanies = $this->capableCompanyIds($companies, CompanyCapabilities::OWNFLEET_MAINTENANCE, $actor, $branch, PermissionCodes::FLEET_MAINTENANCE_VIEW);
        if ($maintenanceCompanies !== []) {
            $schedules = $this->scopeBranch(
                DB::table('vehicle_service_schedules')
                    ->whereIn('company_id', $maintenanceCompanies)
                    ->whereNull('deleted_at')
                    ->where('status', '!=', ServiceScheduleStatus::Cancelled->value),
                $branchId,
            );
            $alerts[] = [
                'key' => 'maintenance_upcoming',
                'label' => 'Upcoming maintenance',
                'count' => (clone $schedules)->whereIn('status', [
                    ServiceScheduleStatus::Upcoming->value,
                    ServiceScheduleStatus::Due->value,
                ])->count(),
                'href' => $href('branch.fleet.maintenance.index'),
            ];
            $alerts[] = [
                'key' => 'maintenance_overdue',
                'label' => 'Overdue maintenance',
                'count' => (clone $schedules)->where('status', ServiceScheduleStatus::Overdue->value)->count(),
                'href' => $href('branch.fleet.maintenance.index'),
            ];

            if ($maySeeFreight) {
                $maintenanceCost = $this->scopeBranch(
                    DB::table('vehicle_maintenance_records')
                        ->whereIn('company_id', $maintenanceCompanies)
                        ->whereNull('deleted_at')
                        ->where('status', MaintenanceStatus::Completed->value)
                        ->whereDate('maintenance_date', '>=', $period->from)
                        ->whereDate('maintenance_date', '<=', $period->to),
                    $branchId,
                )
                    ->selectRaw('COALESCE(SUM(total_cost), 0) as total')
                    ->value('total');
                $alerts[] = [
                    'key' => 'maintenance_expenses',
                    'label' => 'Maintenance expenses',
                    'count' => DecimalMoney::normalize($maintenanceCost ?? 0),
                    'href' => $href('branch.fleet.maintenance.index'),
                ];
            }
        }

        $tyreCompanies = $this->capableCompanyIds($companies, CompanyCapabilities::OWNFLEET_TYRES, $actor, $branch, PermissionCodes::FLEET_TYRE_VIEW);
        if ($tyreCompanies !== []) {
            $alerts[] = [
                'key' => 'tyre_replacement',
                'label' => 'Tyre replacement attention',
                'count' => $this->scopeBranch(
                    DB::table('tyres')
                        ->whereIn('company_id', $tyreCompanies)
                        ->whereNull('deleted_at')
                        ->whereNotIn('status', [TyreStatus::Scrapped->value, TyreStatus::Disposed->value])
                        ->whereNotNull('warranty_expiry_date')
                        ->whereDate('warranty_expiry_date', '<=', $horizon),
                    $branchId,
                )->count(),
                'href' => $href('branch.fleet.tyres.index'),
            ];
        }

        $batteryCompanies = $this->capableCompanyIds($companies, CompanyCapabilities::OWNFLEET_BATTERIES, $actor, $branch, PermissionCodes::FLEET_BATTERY_VIEW);
        if ($batteryCompanies !== []) {
            $alerts[] = [
                'key' => 'battery_replacement',
                'label' => 'Battery replacement attention',
                'count' => $this->scopeBranch(
                    DB::table('batteries')
                        ->whereIn('company_id', $batteryCompanies)
                        ->whereNull('deleted_at')
                        ->whereNotIn('status', [BatteryStatus::Disposed->value, BatteryStatus::Scrapped->value])
                        ->whereNotNull('warranty_expiry_date')
                        ->whereDate('warranty_expiry_date', '<=', $horizon),
                    $branchId,
                )->count(),
                'href' => $href('branch.fleet.batteries.index'),
            ];
        }

        $inventoryCompanies = $this->capableCompanyIds($companies, CompanyCapabilities::OWNFLEET_INVENTORY, $actor, $branch, PermissionCodes::FLEET_INVENTORY_VIEW);
        if ($inventoryCompanies !== []) {
            $alerts[] = [
                'key' => 'low_stock',
                'label' => 'Low inventory stock',
                'count' => DB::table('store_stock_balances')
                    ->join('spare_parts', 'spare_parts.id', '=', 'store_stock_balances.spare_part_id')
                    ->join('fleet_stores', 'fleet_stores.id', '=', 'store_stock_balances.store_id')
                    ->whereIn('store_stock_balances.company_id', $inventoryCompanies)
                    ->whereNull('spare_parts.deleted_at')
                    ->whereNull('fleet_stores.deleted_at')
                    ->when($branchId !== null, function ($query) use ($branchId): void {
                        $query->where(function ($inner) use ($branchId): void {
                            $inner->whereNull('fleet_stores.branch_id')->orWhere('fleet_stores.branch_id', $branchId);
                        });
                    })
                    ->where('spare_parts.reorder_level', '>', 0)
                    ->whereColumn('store_stock_balances.physical_qty', '<=', 'spare_parts.reorder_level')
                    ->count(),
                'href' => $href('branch.fleet.stores.index'),
            ];
        }

        if ($trips['diesel_litres'] !== '0.000') {
            $alerts[] = [
                'key' => 'fuel_consumption',
                'label' => 'Fuel consumption (L)',
                'count' => $trips['diesel_litres'],
                'href' => null,
            ];
        }

        return $alerts;
    }

    private function scopeBranch(Builder $query, ?string $branchId): Builder
    {
        if ($branchId === null) {
            return $query;
        }

        return $query->where(function (Builder $inner) use ($branchId): void {
            $inner->whereNull('branch_id')->orWhere('branch_id', $branchId);
        });
    }

    /**
     * @param  Collection<int, Company>  $companies
     * @return list<string>
     */
    private function capableCompanyIds($companies, string $capability, ?User $actor, ?Branch $branch, string $permission): array
    {
        $ids = [];
        foreach ($companies as $owned) {
            if (! $this->capabilities->allowsRead($owned, $capability)) {
                continue;
            }
            if (! $this->allows($actor, $owned, $branch, $permission)) {
                continue;
            }
            $ids[] = (string) $owned->id;
        }

        return $ids;
    }

    /**
     * @param  list<string>  $companyIds
     * @param  list<string>  $contexts
     * @param  array<string, mixed>  $legacy
     * @param  array<string, list<string>>|null  $companyWorkflows
     * @param  array{completed: int, distance_km: numeric-string, diesel_litres: numeric-string}  $trips
     * @param  array<string, mixed>|null  $fleet
     * @param  list<string>  $hireCompanyIds
     * @return array{broker: array<string, mixed>|null, ownfleet: array<string, mixed>|null, partload: array<string, mixed>|null}
     */
    private function moduleSummaries(
        array $companyIds,
        ?string $branchId,
        array $contexts,
        DashboardPeriod $period,
        bool $maySeeFreight,
        bool $canViewInvoices,
        array $legacy,
        ?array $companyWorkflows,
        array $trips,
        ?array $fleet,
        ?string $partloadCost,
        array $hireCompanyIds,
    ): array {
        $byContext = $this->aggregation->biltyTotalsByContext($companyIds, $branchId, $contexts, $period, $companyWorkflows);
        $broker = null;
        if (in_array(LrWorkflowContext::Broker->value, $contexts, true)) {
            $hireIds = $hireCompanyIds !== [] ? $hireCompanyIds : $companyIds;
            $hires = $maySeeFreight ? $this->aggregation->hireTotals($hireIds, $branchId, $period) : null;
            $freight = $byContext[LrWorkflowContext::Broker->value]['freight'] ?? DecimalMoney::zero();
            $profit = $hires === null ? null : bcsub($hires['hired_freight'], $hires['hire_cost'], 2);
            $broker = [
                'bilties' => $byContext[LrWorkflowContext::Broker->value]['count'] ?? 0,
                'lorry_hires' => $this->aggregation->hireCount($hireIds, $branchId, $period),
                'booked_freight' => $maySeeFreight ? $freight : null,
                'lorry_hire_expenses' => $hires['hire_cost'] ?? null,
                'gross_profitability' => $profit,
                'profit_margin' => $this->percent($profit, $hires['hired_freight'] ?? null),
                'pending_lorry_hires' => $this->aggregation->pendingHireCount($companyIds, $branchId),
                'pending_pod' => $this->aggregation->pendingPodCount($companyIds, $branchId),
                'pending_invoices' => $canViewInvoices
                    ? $this->aggregation->invoiceTotals($companyIds, $branchId, [LrWorkflowContext::Broker->value], true, $period)['pending_count']
                    : null,
                'transporter_outstanding' => $maySeeFreight ? $hires['outstanding'] : null,
            ];
        }

        $ownfleet = null;
        if (in_array(LrWorkflowContext::OwnFleet->value, $contexts, true)) {
            $ownGoods = $this->aggregation->goodsTotals($companyIds, $branchId, [LrWorkflowContext::OwnFleet->value], $period, $companyWorkflows);
            $freight = $byContext[LrWorkflowContext::OwnFleet->value]['freight'] ?? DecimalMoney::zero();
            $expenses = $maySeeFreight ? ($legacy['trip_expenses'] ?? null) : null;
            $profit = $maySeeFreight && $expenses !== null ? bcsub($freight, $expenses, 2) : null;
            $used = $this->aggregation->vehiclesUsedInPeriod($companyIds, $branchId, $period);
            $ownfleet = [
                'owned_vehicles' => (int) ($fleet['own_vehicles'] ?? 0),
                'available_vehicles' => (int) ($fleet['available_vehicles'] ?? 0),
                'vehicles_on_trip' => (int) ($fleet['vehicles_on_trip'] ?? 0),
                'maintenance_vehicles' => (int) ($fleet['maintenance_vehicles'] ?? 0),
                'completed_trips' => $trips['completed'],
                'distance_km' => $trips['distance_km'],
                'goods_transported_mt' => OperationalWeight::kgToMt($ownGoods['weight_kg']),
                'freight_revenue' => $maySeeFreight ? $freight : null,
                'trip_expenses' => $expenses,
                'trip_profitability' => $profit,
                'revenue_per_km' => $maySeeFreight ? $this->ratio($freight, $trips['distance_km']) : null,
                'cost_per_km' => $maySeeFreight ? $this->ratio($expenses, $trips['distance_km']) : null,
                'fuel_efficiency' => $this->ratio($trips['distance_km'], $trips['diesel_litres']),
                'fleet_utilization' => $this->percent((string) $used, (string) ($fleet['own_vehicles'] ?? 0)),
            ];
        }

        $partload = null;
        if (in_array(LrWorkflowContext::Partload->value, $contexts, true)) {
            $partGoods = $this->aggregation->goodsTotals($companyIds, $branchId, [LrWorkflowContext::Partload->value], $period, $companyWorkflows);
            $volume = $this->aggregation->partloadVolume($companyIds, $branchId, $period);
            $pending = $this->aggregation->partloadPending($companyIds, $branchId);
            $freight = $byContext[LrWorkflowContext::Partload->value]['freight'] ?? DecimalMoney::zero();
            $normalizedCost = $partloadCost === null ? null : DecimalMoney::normalize($partloadCost);
            $hasCost = $normalizedCost !== null && bccomp($normalizedCost, '0', 2) === 1;
            $partload = [
                'bilties' => $byContext[LrWorkflowContext::Partload->value]['count'] ?? 0,
                'packages' => $partGoods['packages'],
                'weight_kg' => $partGoods['weight_kg'],
                'freight' => $maySeeFreight ? $freight : null,
                'outgoing_challans' => $volume['outgoing_challans'],
                'pending_loading' => $pending['pending_loading'],
                'in_transit' => $volume['in_transit'],
                'pending_forwarding' => $pending['pending_forwarding'],
                'pending_deliveries' => $pending['pending_deliveries'],
                'completed_deliveries' => $volume['completed_deliveries'],
                'freight_collections' => $maySeeFreight && $canViewInvoices
                    ? $this->aggregation->collectedTotal($companyIds, $branchId, [LrWorkflowContext::Partload->value], false, $period)
                    : null,
                'operating_expenses' => $maySeeFreight ? $normalizedCost : null,
                'profitability' => $maySeeFreight && $hasCost
                    ? bcsub(DecimalMoney::normalize($freight), $normalizedCost, 2)
                    : null,
            ];
        }

        return [
            'broker' => $broker,
            'ownfleet' => $ownfleet,
            'partload' => $partload,
        ];
    }

    private function allows(?User $actor, Company $company, ?Branch $branch, string $permission): bool
    {
        if ($actor === null) {
            return false;
        }
        if ((int) $actor->id === (int) $company->owner_user_id) {
            return true;
        }
        if ($branch === null) {
            return false;
        }

        return $this->authorizer->allowsCustomer($actor, $permission, $company, $branch);
    }
}
