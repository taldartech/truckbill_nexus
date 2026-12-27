<?php

declare(strict_types=1);

namespace App\Domains\Company;

use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\CompanySubscription;
use App\Models\Trip;
use App\Models\User;
use App\Support\Money\DecimalMoney;
use App\Support\Workspace\SafeInternalRedirect;

/**
 * Read-only Owner Dashboard consolidation across companies the actor owns.
 */
final class OwnerDashboardService
{
    public function __construct(
        private readonly DashboardAggregation $aggregation = new DashboardAggregation,
        private readonly ?CompanyCapabilityResolver $capabilities = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function forOwner(User $user, DashboardPeriod $period, ?DashboardFilter $filter = null): array
    {
        $filter ??= new DashboardFilter($period, DashboardFilter::PRODUCT_ALL, null, null);
        $filter->assertOwnerScope($user);
        $period = $filter->period;

        $owned = Company::query()
            ->where('owner_user_id', $user->id)
            ->whereNull('deleted_at')
            ->when($filter->companyId !== null, fn ($query) => $query->whereKey($filter->companyId))
            ->orderBy('name')
            ->get();

        $companyIds = array_values($owned->pluck('id')->map(fn ($id): string => (string) $id)->all());
        $capabilities = $this->capabilities ?? app(CompanyCapabilityResolver::class);

        $companyWorkflows = [];
        $customBrokerByCompany = [];
        $hireCompanyIds = [];
        $ownFleetCompanyIds = [];
        $unionContexts = [];
        $entitledProducts = [];

        foreach ($owned as $company) {
            $id = (string) $company->id;
            $contexts = [];
            if ($capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_LR)) {
                $contexts[] = LrWorkflowContext::OwnFleet->value;
                $ownFleetCompanyIds[] = $id;
                $entitledProducts['ownfleet'] = 'ownfleet';
            }
            $hasBroker = $capabilities->allowsRead($company, CompanyCapabilities::BROKER_LR);
            if ($hasBroker) {
                $contexts[] = LrWorkflowContext::Broker->value;
                $entitledProducts['broker'] = 'broker';
            }
            if ($capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_LR)) {
                $contexts[] = LrWorkflowContext::Partload->value;
                $entitledProducts['partload'] = 'partload';
            }
            $filtered = $filter->workflowContexts($contexts);
            $companyWorkflows[$id] = $filtered;
            $customBrokerByCompany[$id] = $hasBroker && in_array(LrWorkflowContext::Broker->value, $filtered, true);
            if ($capabilities->allowsRead($company, CompanyCapabilities::BROKER_LORRY_HIRE)
                && in_array(LrWorkflowContext::Broker->value, $filtered, true)) {
                $hireCompanyIds[] = $id;
            }
            if (! in_array($id, $ownFleetCompanyIds, true) || ! in_array(LrWorkflowContext::OwnFleet->value, $filtered, true)) {
                $ownFleetCompanyIds = array_values(array_filter(
                    $ownFleetCompanyIds,
                    fn (string $ownFleetId): bool => $ownFleetId !== $id,
                ));
            }
            foreach ($filtered as $context) {
                $unionContexts[$context] = $context;
            }
        }

        $workflowContexts = array_values($unionContexts);
        $branchId = $filter->branchId;
        $bilties = $this->aggregation->biltyTotals(
            $companyIds,
            $branchId,
            $workflowContexts,
            $period,
            $companyWorkflows,
        );
        $includeCustomBroker = in_array(true, $customBrokerByCompany, true);
        $byContext = $this->aggregation->biltyTotalsByContext(
            $companyIds,
            $branchId,
            $workflowContexts,
            $period,
            $companyWorkflows,
        );
        $invoices = $this->aggregation->invoiceTotals(
            $companyIds,
            $branchId,
            $workflowContexts,
            $includeCustomBroker,
            $period,
            $companyWorkflows,
            $customBrokerByCompany,
        );
        $collected = $this->aggregation->collectedTotal(
            $companyIds,
            $branchId,
            $workflowContexts,
            $includeCustomBroker,
            $period,
            $companyWorkflows,
            $customBrokerByCompany,
        );
        $hires = $this->aggregation->hireTotals($hireCompanyIds, $branchId, $period);
        $tripExpenses = $this->aggregation->tripExpenseTotal($ownFleetCompanyIds, $branchId, $period);
        $freightExpenses = bcadd($hires['hire_cost'], $tripExpenses, 2);

        $activeUsers = $companyIds === []
            ? 0
            : (int) CompanyMembership::query()
                ->whereIn('company_id', $companyIds)
                ->whereNull('deleted_at')
                ->whereNull('deactivated_at')
                ->distinct()
                ->count('user_id');

        $today = now('Asia/Kolkata')->toDateString();
        $horizon = now('Asia/Kolkata')->addDays(30)->toDateString();
        $upcomingRenewals = $companyIds === []
            ? 0
            : CompanySubscription::query()
                ->whereIn('company_id', $companyIds)
                ->whereNull('deleted_at')
                ->where('status', 'active')
                ->whereNotNull('paid_through_date')
                ->whereDate('paid_through_date', '>=', $today)
                ->whereDate('paid_through_date', '<=', $horizon)
                ->count();

        $activeTrips = $ownFleetCompanyIds === []
            ? 0
            : Trip::query()
                ->whereIn('company_id', $ownFleetCompanyIds)
                ->whereIn('status', [TripStatus::Pending->value, TripStatus::InProgress->value])
                ->count();

        $pendingDeliveries = $this->aggregation->pendingDeliveryCount(
            $companyIds,
            $workflowContexts,
            $companyWorkflows,
        );

        $byCompanyBilties = $this->aggregation->biltyTotalsByCompany(
            $companyIds,
            $workflowContexts,
            $period,
            $companyWorkflows,
        );
        $byCompanyInvoices = $this->aggregation->invoiceTotalsByCompany(
            $companyIds,
            $workflowContexts,
            $includeCustomBroker,
            $period,
            $companyWorkflows,
            $customBrokerByCompany,
        );

        $companyRows = [];
        foreach ($owned as $company) {
            $id = (string) $company->id;
            $companyRows[] = [
                'id' => $id,
                'name' => $company->name,
                'bilties' => $byCompanyBilties[$id]['count'] ?? 0,
                'booked_freight' => $byCompanyBilties[$id]['freight'] ?? DecimalMoney::zero(),
                'invoiced_revenue' => $byCompanyInvoices[$id]['invoiced'] ?? DecimalMoney::zero(),
                'outstanding_receivables' => $byCompanyInvoices[$id]['outstanding'] ?? DecimalMoney::zero(),
                'pending_invoices' => $byCompanyInvoices[$id]['pending_count'] ?? 0,
                'branches_href' => SafeInternalRedirect::route('owner.branches.all', ['company' => $id]),
            ];
        }

        $trend = $this->aggregation->monthlyTrend(
            $companyIds,
            $branchId,
            $workflowContexts,
            $includeCustomBroker,
            $period,
            $companyWorkflows,
            $customBrokerByCompany,
        );

        $payload = [
            'period' => $period->toArray(),
            'overview' => [
                'active_users' => $activeUsers,
                'upcoming_renewals' => $upcomingRenewals,
            ],
            'performance' => [
                'bilties' => $bilties['count'],
                'booked_freight' => $bilties['freight'],
                'invoiced_revenue' => $invoices['invoiced'],
                'collected' => $collected,
                'freight_expenses' => $freightExpenses,
                'gross_profit' => bcsub($bilties['freight'], $freightExpenses, 2),
                'outstanding_receivables' => $invoices['outstanding'],
                'outstanding_payables' => $hires['outstanding'],
                'pending_invoices' => $invoices['pending_count'],
                'active_trips' => $activeTrips,
                'pending_deliveries' => $pendingDeliveries,
            ],
            'companies' => $companyRows,
            'trend' => $trend,
        ];

        $insights = app(DashboardInsightsService::class);
        $scopeCompany = $owned->count() === 1 ? $owned->first() : null;
        $enriched = $insights->enrich(
            $companyIds,
            $branchId,
            $workflowContexts,
            $filter,
            true,
            true,
            $includeCustomBroker,
            [
                'bilties' => $bilties['count'],
                'booked_freight' => $bilties['freight'],
                'hire_cost' => $hires['hire_cost'],
                'trip_expenses' => $tripExpenses,
                'gross_profit' => bcsub($bilties['freight'], $freightExpenses, 2),
                'invoiced' => $invoices['invoiced'],
                'collected' => $collected,
                'receivables' => $invoices['outstanding'],
                'payables' => $hires['outstanding'],
                'trend' => $trend,
                'fleet' => $insights->fleetSnapshot($ownFleetCompanyIds, $branchId),
                'revenue_by_product' => $this->revenueByProduct($byContext),
            ],
            $companyWorkflows,
            $customBrokerByCompany,
            $scopeCompany,
            $branchId !== null ? Branch::query()->whereKey($branchId)->first() : null,
            $user,
            $hireCompanyIds,
            $ownFleetCompanyIds,
        );

        return [
            ...$payload,
            ...$enriched,
            'performance' => [
                ...$payload['performance'],
                ...$enriched['performance'],
            ],
            'products' => array_values(array_filter([
                $entitledProducts['broker'] ?? null,
                $entitledProducts['ownfleet'] ?? null,
                $entitledProducts['partload'] ?? null,
            ])),
        ];
    }

    /**
     * @param  array<string, array{count: int, freight: numeric-string}>  $byContext
     * @return list<array{name: string, amount: numeric-string}>
     */
    private function revenueByProduct(array $byContext): array
    {
        $labels = [
            LrWorkflowContext::Broker->value => 'Broker',
            LrWorkflowContext::OwnFleet->value => 'OwnFleet',
            LrWorkflowContext::Partload->value => 'Partload',
        ];
        $rows = [];
        foreach ($labels as $context => $label) {
            if (! isset($byContext[$context])) {
                continue;
            }
            $rows[] = [
                'name' => $label,
                'amount' => $byContext[$context]['freight'],
            ];
        }

        return $rows;
    }
}
