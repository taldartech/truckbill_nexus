<?php

declare(strict_types=1);

namespace App\Domains\Company;

use App\Domains\Accounting\AccountingWorkspaceService;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\OwnFleet\Enums\TripStatus;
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
use Illuminate\Support\Facades\DB;

/**
 * Compact Owner and Branch dashboard insights. No transaction registers.
 */
final class DashboardInsightsService
{
    public function __construct(
        private readonly DashboardAggregation $aggregation = new DashboardAggregation,
        private readonly AccountingWorkspaceService $accounting = new AccountingWorkspaceService,
        private readonly CompanyCapabilityResolver $capabilities = new CompanyCapabilityResolver,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly DashboardAlertService $alerts = new DashboardAlertService,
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
        bool $ownerPanel = false,
    ): array {
        $period = $filter->period;
        $asOf = $accountingCompany !== null
            ? CompanyBusinessClock::today($accountingCompany)
            : CompanyBusinessClock::today(null);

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

        $accounting = $this->accountingProfit(
            $companyIds,
            $branchId,
            $period,
            $maySeeFreight,
            $actor,
            $accountingCompany,
            $accountingBranch,
        );

        $useAccounting = $accounting['revenue'] !== null && $accounting['profit'] !== null && $accounting['expenses'] !== null;
        $revenue = $useAccounting ? $accounting['revenue'] : $booked;
        $expenses = $useAccounting ? $accounting['expenses'] : ($maySeeFreight && $hasDirect ? $direct : null);
        $profit = $useAccounting ? $accounting['profit'] : $contribution;
        $profitBasis = $useAccounting ? 'accounting' : 'operating';

        $fleet = $legacy['fleet'] ?? null;
        $modules = $this->moduleSummaries(
            $companyIds,
            $branchId,
            $contexts,
            $period,
            $canViewInvoices,
            $companyWorkflows,
            $fleet,
            $hireCompanyIds,
        );

        $chart = [];
        if ($maySeeFreight) {
            foreach ($this->aggregation->monthlyProfitability(
                $companyIds,
                $branchId,
                $contexts,
                $period,
                $companyWorkflows,
                $hireCompanyIds,
                $ownFleetCompanyIds !== [] ? $ownFleetCompanyIds : (in_array(LrWorkflowContext::OwnFleet->value, $contexts, true) ? $companyIds : []),
            ) as $point) {
                $chart[] = [
                    'month' => $point['month'],
                    'revenue' => $point['revenue'],
                    'expenses' => $point['expenses'],
                ];
            }
        }

        return [
            'as_of' => $asOf,
            'filters' => $filter->toArray(),
            'can_view_freight' => $maySeeFreight,
            'summary' => [
                'revenue' => $revenue,
                'expenses' => $expenses,
                'profit' => $profit,
                'profit_margin' => $this->percent($profit, $revenue),
                'profit_basis' => $profitBasis,
                'bilties' => $legacy['bilties'] ?? 0,
                'receivables' => $maySeeFreight && $canViewInvoices ? ($legacy['receivables'] ?? null) : null,
                'payables' => $maySeeFreight ? ($legacy['payables'] ?? null) : null,
            ],
            'performance' => [
                'booked_freight' => $booked,
                'direct_expenses' => $maySeeFreight && $hasDirect ? $direct : null,
                'operating_contribution' => $contribution,
                'contribution_margin' => $this->percent($contribution, $booked),
                'bilties' => $legacy['bilties'] ?? 0,
            ],
            'financial' => [
                'receivables' => $maySeeFreight && $canViewInvoices ? ($legacy['receivables'] ?? null) : null,
                'payables' => $maySeeFreight ? ($legacy['payables'] ?? null) : null,
                'accounting_revenue' => $accounting['revenue'],
                'net_profit' => $accounting['profit'],
                'profit_basis' => $profitBasis,
                'as_of' => $asOf,
            ],
            'fleet' => $fleet === null || (int) ($fleet['own_vehicles'] ?? 0) === 0 ? null : [
                'own_vehicles' => (int) ($fleet['own_vehicles'] ?? 0),
                'available_vehicles' => (int) ($fleet['available_vehicles'] ?? 0),
                'vehicles_on_trip' => (int) ($fleet['vehicles_on_trip'] ?? 0),
                'maintenance_vehicles' => (int) ($fleet['maintenance_vehicles'] ?? 0),
            ],
            'chart' => $chart,
            'modules' => $modules,
            'alerts' => $this->alerts->forScope(
                $companyIds,
                $branchId,
                $contexts,
                $accountingCompany,
                $accountingBranch,
                $actor,
                $canViewInvoices,
                $maySeeFreight,
                $ownerPanel,
                $includeCustomBroker,
                $companyWorkflows,
                $customBrokerByCompany,
            ),
        ];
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
     * @param  list<string>  $companyIds
     * @return array{revenue: string|null, expenses: string|null, profit: string|null}
     */
    private function accountingProfit(
        array $companyIds,
        ?string $branchId,
        DashboardPeriod $period,
        bool $maySeeFreight,
        ?User $actor,
        ?Company $company,
        ?Branch $branch,
    ): array {
        $empty = ['revenue' => null, 'expenses' => null, 'profit' => null];

        if (! $maySeeFreight || $companyIds === [] || ! $this->mayViewAccounting($actor, $company, $branch)) {
            return $empty;
        }

        $revenue = DecimalMoney::zero();
        $expenses = DecimalMoney::zero();
        $profit = DecimalMoney::zero();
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
            $expenses = bcadd($expenses, DecimalMoney::normalize($pnl['total_expenses']), 2);
            $profit = bcadd($profit, DecimalMoney::normalize($pnl['net_profit']), 2);
        }

        if (! $sawAccounting) {
            return $empty;
        }

        return [
            'revenue' => $revenue,
            'expenses' => $expenses,
            'profit' => $profit,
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

    /**
     * @param  list<string>  $companyIds
     * @param  list<string>  $contexts
     * @param  array<string, list<string>>|null  $companyWorkflows
     * @param  array<string, mixed>|null  $fleet
     * @param  list<string>  $hireCompanyIds
     * @return array{broker: array<string, mixed>|null, ownfleet: array<string, mixed>|null, partload: array<string, mixed>|null}
     */
    private function moduleSummaries(
        array $companyIds,
        ?string $branchId,
        array $contexts,
        DashboardPeriod $period,
        bool $canViewInvoices,
        ?array $companyWorkflows,
        ?array $fleet,
        array $hireCompanyIds,
    ): array {
        $byContext = $this->aggregation->biltyTotalsByContext($companyIds, $branchId, $contexts, $period, $companyWorkflows);
        $broker = null;
        if (in_array(LrWorkflowContext::Broker->value, $contexts, true)) {
            $hireIds = $hireCompanyIds !== [] ? $hireCompanyIds : $companyIds;
            $broker = [
                'bilties' => $byContext[LrWorkflowContext::Broker->value]['count'] ?? 0,
                'pending_lorry_hires' => $hireCompanyIds !== [] || $hireIds !== []
                    ? $this->aggregation->pendingHireCount($hireIds, $branchId)
                    : 0,
                'pending_pod' => $this->aggregation->pendingPodCount($companyIds, $branchId),
                'pending_invoices' => $canViewInvoices
                    ? $this->aggregation->invoiceTotals($companyIds, $branchId, [LrWorkflowContext::Broker->value], true, $period)['pending_count']
                    : null,
            ];
        }

        $ownfleet = null;
        if (in_array(LrWorkflowContext::OwnFleet->value, $contexts, true)) {
            $running = DB::table('trips')
                ->whereIn('company_id', $companyIds)
                ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
                ->whereNull('deleted_at')
                ->whereIn('status', [TripStatus::Pending->value, TripStatus::InProgress->value])
                ->count();
            $completed = $this->aggregation->tripPerformance($companyIds, $branchId, $period)['completed'];
            $ownfleet = [
                'trips' => $running + $completed,
                'running_trips' => $running,
                'completed_trips' => $completed,
                'available_vehicles' => (int) ($fleet['available_vehicles'] ?? 0),
            ];
        }

        $partload = null;
        if (in_array(LrWorkflowContext::Partload->value, $contexts, true)) {
            $volume = $this->aggregation->partloadVolume($companyIds, $branchId, $period);
            $pending = $this->aggregation->partloadPending($companyIds, $branchId);
            $partload = [
                'bilties' => $byContext[LrWorkflowContext::Partload->value]['count'] ?? 0,
                'in_transit' => $volume['in_transit'],
                'pending_loading' => $pending['pending_loading'],
                'pending_deliveries' => $pending['pending_deliveries'],
            ];
        }

        return [
            'broker' => $broker,
            'ownfleet' => $ownfleet,
            'partload' => $partload,
        ];
    }
}
