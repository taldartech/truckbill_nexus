<?php

declare(strict_types=1);

namespace App\Domains\Company;

use App\Domains\Accounting\AccountingWorkspaceService;
use App\Domains\Consignment\Enums\LrWorkflowContext;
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
use Carbon\CarbonImmutable;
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

        $current = $this->periodFigures(
            $companyIds,
            $branchId,
            $contexts,
            $period,
            $maySeeFreight,
            $legacy,
            $companyWorkflows,
            $actor,
            $accountingCompany,
            $accountingBranch,
        );

        $previousPeriod = $period->previousEquivalent();
        $previousLegacy = $this->legacyOperatingTotals(
            $companyIds,
            $branchId,
            $contexts,
            $previousPeriod,
            $maySeeFreight,
            $companyWorkflows,
            $hireCompanyIds,
            $ownFleetCompanyIds,
            $legacy,
        );
        $previous = $this->periodFigures(
            $companyIds,
            $branchId,
            $contexts,
            $previousPeriod,
            $maySeeFreight,
            $previousLegacy,
            $companyWorkflows,
            $actor,
            $accountingCompany,
            $accountingBranch,
        );

        $fleet = $legacy['fleet'] ?? null;
        $chart = [];
        $chartGrain = $this->chartGrain($period);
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
                    'profit' => $point['profit'],
                    'margin' => $point['margin'],
                ];
            }
        }

        $receivables = $maySeeFreight && $canViewInvoices ? ($legacy['receivables'] ?? null) : null;
        $payables = $maySeeFreight ? ($legacy['payables'] ?? null) : null;
        $ageing = $receivables !== null
            ? $this->aggregation->receivableAgeing(
                $companyIds,
                $branchId,
                $contexts,
                $includeCustomBroker,
                $asOf,
                $companyWorkflows,
                $customBrokerByCompany,
            )
            : null;

        return [
            'as_of' => $asOf,
            'filters' => $filter->toArray(),
            'can_view_freight' => $maySeeFreight,
            'chart_grain' => $chartGrain,
            'summary' => [
                'revenue' => $current['revenue'],
                'expenses' => $current['expenses'],
                'profit' => $current['profit'],
                'profit_margin' => $current['profit_complete'] ? $this->percent($current['profit'], $current['revenue']) : null,
                'profit_basis' => $current['profit_basis'],
                'profit_complete' => $current['profit_complete'],
                'bilties' => $legacy['bilties'] ?? 0,
                'receivables' => $receivables,
                'payables' => $payables,
                'comparison' => [
                    'revenue' => $this->comparison($current['revenue'], $previous['revenue'], true),
                    'expenses' => $this->comparison($current['expenses'], $previous['expenses'], false),
                    'profit' => $this->comparison($current['profit'], $previous['profit'], true),
                    'bilties' => $this->comparison(
                        $legacy['bilties'] === null ? null : (string) $legacy['bilties'],
                        $previousLegacy['bilties'] === null ? null : (string) $previousLegacy['bilties'],
                        true,
                    ),
                ],
            ],
            'performance' => [
                'booked_freight' => $current['booked'],
                'direct_expenses' => $current['direct'],
                'operating_contribution' => $current['contribution'],
                'contribution_margin' => $this->percent($current['contribution'], $current['booked']),
                'bilties' => $legacy['bilties'] ?? 0,
            ],
            'financial' => [
                'receivables' => $receivables,
                'payables' => $payables,
                'ageing' => $ageing,
                'outstanding_href' => $this->outstandingReportHref($actor, $accountingCompany, $accountingBranch, $maySeeFreight, $ownerPanel),
                'accounting_revenue' => $current['accounting_revenue'],
                'net_profit' => $current['accounting_profit'],
                'profit_basis' => $current['profit_basis'],
                'as_of' => $asOf,
            ],
            'fleet' => $this->fleetPayload($fleet),
            'chart' => $chart,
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
     * @return array{own_vehicles: int, available_vehicles: int, vehicles_on_trip: int, maintenance_vehicles: int, unavailable_vehicles: int}|null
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

        $rows = $vehicles->get(['id', 'operational_status']);
        $own = $rows->count();
        if ($own === 0) {
            return [
                'own_vehicles' => 0,
                'available_vehicles' => 0,
                'vehicles_on_trip' => 0,
                'maintenance_vehicles' => 0,
                'unavailable_vehicles' => 0,
            ];
        }

        $ids = $rows->pluck('id')->map(fn ($id): string => (string) $id)->all();
        $onTripIds = DB::table('trips')
            ->whereIn('company_id', $companyIds)
            ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
            ->whereNull('deleted_at')
            ->whereIn('status', ['pending', 'in_progress'])
            ->whereIn('vehicle_id', $ids)
            ->distinct()
            ->pluck('vehicle_id')
            ->map(fn ($id): string => (string) $id)
            ->all();
        $onTripLookup = array_fill_keys($onTripIds, true);

        $maintenance = 0;
        $onTrip = 0;
        $available = 0;
        $unavailable = 0;
        foreach ($rows as $row) {
            $status = VehicleOperationalStatus::tryFrom((string) $row->operational_status);
            if ($status !== null && $status->blocksNewTripAllocation()) {
                $maintenance++;

                continue;
            }
            if (isset($onTripLookup[(string) $row->id])) {
                $onTrip++;

                continue;
            }
            if ($status === VehicleOperationalStatus::Available || $status === VehicleOperationalStatus::ReturnedToService) {
                $available++;

                continue;
            }
            $unavailable++;
        }

        return [
            'own_vehicles' => $own,
            'available_vehicles' => $available,
            'vehicles_on_trip' => $onTrip,
            'maintenance_vehicles' => $maintenance,
            'unavailable_vehicles' => $unavailable,
        ];
    }

    /**
     * @param  list<string>  $companyIds
     * @param  list<string>  $contexts
     * @param  array<string, mixed>  $legacy
     * @param  array<string, list<string>>|null  $companyWorkflows
     * @return array{
     *     booked: string|null,
     *     direct: string|null,
     *     contribution: string|null,
     *     revenue: string|null,
     *     expenses: string|null,
     *     profit: string|null,
     *     profit_basis: string,
     *     profit_complete: bool,
     *     accounting_revenue: string|null,
     *     accounting_profit: string|null
     * }
     */
    private function periodFigures(
        array $companyIds,
        ?string $branchId,
        array $contexts,
        DashboardPeriod $period,
        bool $maySeeFreight,
        array $legacy,
        ?array $companyWorkflows,
        ?User $actor,
        ?Company $accountingCompany,
        ?Branch $accountingBranch,
    ): array {
        $booked = $maySeeFreight ? ($legacy['booked_freight'] ?? null) : null;
        $hireCost = $maySeeFreight ? ($legacy['hire_cost'] ?? DecimalMoney::zero()) : null;
        $tripExpenses = $maySeeFreight ? ($legacy['trip_expenses'] ?? null) : null;
        $partloadCost = $maySeeFreight && in_array(LrWorkflowContext::Partload->value, $contexts, true)
            ? $this->aggregation->partloadOperatingCost($companyIds, $branchId, $period)
            : null;

        $directTotal = DecimalMoney::zero();
        $hasDirect = false;
        if ($hireCost !== null) {
            $directTotal = bcadd($directTotal, $hireCost, 2);
            $hasDirect = true;
        }
        if ($tripExpenses !== null) {
            $directTotal = bcadd($directTotal, $tripExpenses, 2);
            $hasDirect = true;
        }
        if ($partloadCost !== null) {
            $partloadCost = DecimalMoney::normalize($partloadCost);
            if (bccomp($partloadCost, '0', 2) === 1) {
                $directTotal = bcadd($directTotal, $partloadCost, 2);
                $hasDirect = true;
            }
        }

        $contribution = $maySeeFreight && $booked !== null && $hasDirect
            ? bcsub($booked, $directTotal, 2)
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
        $expenses = $useAccounting ? $accounting['expenses'] : ($maySeeFreight && $hasDirect ? $directTotal : null);
        $profitBasis = $useAccounting ? 'accounting' : 'operating';
        $profitComplete = $useAccounting
            || $revenue === null
            || bccomp(DecimalMoney::normalize($revenue), '0', 2) === 0
            || ($hasDirect && bccomp($directTotal, '0', 2) === 1);
        $profit = $useAccounting ? $accounting['profit'] : ($profitComplete ? $contribution : null);

        return [
            'booked' => $booked,
            'direct' => $maySeeFreight && $hasDirect ? $directTotal : null,
            'contribution' => $contribution,
            'revenue' => $revenue,
            'expenses' => $expenses,
            'profit' => $profit,
            'profit_basis' => $profitBasis,
            'profit_complete' => $profitComplete,
            'accounting_revenue' => $accounting['revenue'],
            'accounting_profit' => $accounting['profit'],
        ];
    }

    /**
     * @param  list<string>  $companyIds
     * @param  list<string>  $contexts
     * @param  array<string, list<string>>|null  $companyWorkflows
     * @param  list<string>  $hireCompanyIds
     * @param  list<string>  $ownFleetCompanyIds
     * @param  array<string, mixed>  $currentLegacy
     * @return array<string, mixed>
     */
    private function legacyOperatingTotals(
        array $companyIds,
        ?string $branchId,
        array $contexts,
        DashboardPeriod $period,
        bool $maySeeFreight,
        ?array $companyWorkflows,
        array $hireCompanyIds,
        array $ownFleetCompanyIds,
        array $currentLegacy,
    ): array {
        $bilties = $this->aggregation->biltyTotals($companyIds, $branchId, $contexts, $period, $companyWorkflows);
        $hires = $this->aggregation->hireTotals($hireCompanyIds, $branchId, $period);
        $tripExpenses = $ownFleetCompanyIds !== []
            ? $this->aggregation->tripExpenseTotal($ownFleetCompanyIds, $branchId, $period)
            : null;

        return [
            'bilties' => ($currentLegacy['bilties'] ?? null) === null ? null : $bilties['count'],
            'booked_freight' => $maySeeFreight ? $bilties['freight'] : null,
            'hire_cost' => ($currentLegacy['hire_cost'] ?? null) === null ? null : $hires['hire_cost'],
            'trip_expenses' => ($currentLegacy['trip_expenses'] ?? null) === null ? null : $tripExpenses,
            'gross_profit' => $maySeeFreight
                ? bcsub($bilties['freight'], bcadd($hires['hire_cost'], $tripExpenses ?? DecimalMoney::zero(), 2), 2)
                : null,
        ];
    }

    /**
     * @return array{previous: string|null, change_percent: string|null, direction: string|null, tone: string}
     */
    private function comparison(?string $current, ?string $previous, bool $increaseIsImprovement): array
    {
        if ($current === null || $previous === null) {
            return [
                'previous' => $previous,
                'change_percent' => null,
                'direction' => null,
                'tone' => 'neutral',
            ];
        }

        $left = DecimalMoney::normalize($current);
        $right = DecimalMoney::normalize($previous);
        $order = bccomp($left, $right, 2);
        $direction = $order === 0 ? 'flat' : ($order === 1 ? 'up' : 'down');
        $change = null;
        if (bccomp($right, '0', 2) !== 0) {
            $change = bcmul(bcdiv(bcsub($left, $right, 2), $right, 6), '100', 2);
        }

        $tone = 'neutral';
        if ($change !== null && $direction === 'up') {
            $tone = $increaseIsImprovement ? 'positive' : 'negative';
        } elseif ($change !== null && $direction === 'down') {
            $tone = $increaseIsImprovement ? 'negative' : 'positive';
        }

        return [
            'previous' => $previous,
            'change_percent' => $change,
            'direction' => $direction,
            'tone' => $tone,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $fleet
     * @return array<string, int|string>|null
     */
    private function fleetPayload(?array $fleet): ?array
    {
        if ($fleet === null || (int) ($fleet['own_vehicles'] ?? 0) === 0) {
            return null;
        }

        $total = (int) $fleet['own_vehicles'];
        $onTrip = (int) ($fleet['vehicles_on_trip'] ?? 0);
        $available = (int) ($fleet['available_vehicles'] ?? 0);
        $maintenance = (int) ($fleet['maintenance_vehicles'] ?? 0);
        $unavailable = (int) ($fleet['unavailable_vehicles'] ?? 0);

        return [
            'own_vehicles' => $total,
            'available_vehicles' => $available,
            'vehicles_on_trip' => $onTrip,
            'maintenance_vehicles' => $maintenance,
            'unavailable_vehicles' => $unavailable,
            'available_percent' => $this->share($available, $total),
            'on_trip_percent' => $this->share($onTrip, $total),
            'maintenance_percent' => $this->share($maintenance, $total),
            'unavailable_percent' => $this->share($unavailable, $total),
            'active_trip_ratio' => $this->share($onTrip, $total),
        ];
    }

    private function share(int $part, int $total): string
    {
        if ($total === 0) {
            return '0.00';
        }

        return bcmul(bcdiv((string) $part, (string) $total, 6), '100', 2);
    }

    private function chartGrain(DashboardPeriod $period): string
    {
        $from = CarbonImmutable::parse($period->from)->startOfDay();
        $to = CarbonImmutable::parse($period->to)->startOfDay();

        return ($from->diffInDays($to) + 1) <= 45 ? 'day' : 'month';
    }

    private function outstandingReportHref(
        ?User $actor,
        ?Company $company,
        ?Branch $branch,
        bool $maySeeFreight,
        bool $ownerPanel,
    ): ?string {
        if ($ownerPanel || $actor === null || $company === null || $branch === null || ! $maySeeFreight) {
            return null;
        }

        if (! $this->capabilities->allowsRead($company, CompanyCapabilities::ACCOUNTING)) {
            return null;
        }

        $allowed = (int) $actor->id === (int) $company->owner_user_id
            || $this->authorizer->allowsCustomer($actor, PermissionCodes::BRANCH_ACCOUNTING_REPORT_VIEW, $company, $branch);
        if (! $allowed) {
            return null;
        }

        return route('branch.accounting.reports.outstanding', absolute: false);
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
}
