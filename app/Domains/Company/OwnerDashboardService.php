<?php

declare(strict_types=1);

namespace App\Domains\Company;

use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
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
    public function forOwner(User $user, DashboardPeriod $period): array
    {
        $owned = Company::query()
            ->where('owner_user_id', $user->id)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get();

        $companyIds = array_values($owned->pluck('id')->map(fn ($id): string => (string) $id)->all());
        $capabilities = $this->capabilities ?? app(CompanyCapabilityResolver::class);

        $companyWorkflows = [];
        $customBrokerByCompany = [];
        $hireCompanyIds = [];
        $ownFleetCompanyIds = [];
        $unionContexts = [];

        foreach ($owned as $company) {
            $id = (string) $company->id;
            $contexts = [];
            if ($capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_LR)) {
                $contexts[] = LrWorkflowContext::OwnFleet->value;
                $ownFleetCompanyIds[] = $id;
            }
            $hasBroker = $capabilities->allowsRead($company, CompanyCapabilities::BROKER_LR);
            if ($hasBroker) {
                $contexts[] = LrWorkflowContext::Broker->value;
            }
            if ($capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_LR)) {
                $contexts[] = LrWorkflowContext::Partload->value;
            }
            $companyWorkflows[$id] = $contexts;
            $customBrokerByCompany[$id] = $hasBroker;
            if ($capabilities->allowsRead($company, CompanyCapabilities::BROKER_LORRY_HIRE)) {
                $hireCompanyIds[] = $id;
            }
            foreach ($contexts as $context) {
                $unionContexts[$context] = $context;
            }
        }

        $workflowContexts = array_values($unionContexts);
        $bilties = $this->aggregation->biltyTotals(
            $companyIds,
            null,
            $workflowContexts,
            $period,
            $companyWorkflows,
        );
        $invoices = $this->aggregation->invoiceTotals(
            $companyIds,
            null,
            $workflowContexts,
            false,
            $period,
            $companyWorkflows,
            $customBrokerByCompany,
        );
        $collected = $this->aggregation->collectedTotal(
            $companyIds,
            null,
            $workflowContexts,
            false,
            $period,
            $companyWorkflows,
            $customBrokerByCompany,
        );
        $hires = $this->aggregation->hireTotals($hireCompanyIds, null, $period);
        $tripExpenses = $this->aggregation->tripExpenseTotal($ownFleetCompanyIds, null, $period);
        $freightExpenses = bcadd($hires['hire_cost'], $tripExpenses, 2);

        $activeUsers = $companyIds === []
            ? 0
            : (int) CompanyMembership::query()
                ->whereIn('company_id', $companyIds)
                ->whereNull('deleted_at')
                ->whereNull('deactivated_at')
                ->distinct()
                ->count('user_id');

        $today = now()->toDateString();
        $horizon = now()->addDays(30)->toDateString();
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
            false,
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

        return [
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
            'trend' => $this->aggregation->monthlyTrend(
                $companyIds,
                null,
                $workflowContexts,
                false,
                $period,
                $companyWorkflows,
                $customBrokerByCompany,
            ),
        ];
    }
}
