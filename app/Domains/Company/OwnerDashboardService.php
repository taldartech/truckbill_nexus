<?php

declare(strict_types=1);

namespace App\Domains\Company;

use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Support\Workspace\SafeInternalRedirect;

/**
 * Read-only Owner Dashboard consolidation across companies the actor owns.
 */
final class OwnerDashboardService
{
    public function __construct(
        private readonly DashboardAggregation $aggregation = new DashboardAggregation,
        private readonly ?CompanyCapabilityResolver $capabilities = null,
        private readonly DashboardInsightsService $insights = new DashboardInsightsService,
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
        $canViewInvoices = false;

        foreach ($owned as $company) {
            if ($capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_INVOICES)
                || $capabilities->allowsRead($company, CompanyCapabilities::BROKER_INVOICES)
                || $capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_INVOICES)) {
                $canViewInvoices = true;
            }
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
        $invoices = $canViewInvoices
            ? $this->aggregation->invoiceTotals(
                $companyIds,
                $branchId,
                $workflowContexts,
                $includeCustomBroker,
                $period,
                $companyWorkflows,
                $customBrokerByCompany,
            )
            : null;
        $hires = $this->aggregation->hireTotals($hireCompanyIds, $branchId, $period);
        $tripExpenses = $this->aggregation->tripExpenseTotal($ownFleetCompanyIds, $branchId, $period);

        $scopeCompany = $owned->count() === 1 ? $owned->first() : null;
        $enriched = $this->insights->enrich(
            $companyIds,
            $branchId,
            $workflowContexts,
            $filter,
            true,
            $canViewInvoices,
            $includeCustomBroker,
            [
                'bilties' => $bilties['count'],
                'booked_freight' => $bilties['freight'],
                'hire_cost' => $hires['hire_cost'],
                'trip_expenses' => $tripExpenses,
                'gross_profit' => bcsub($bilties['freight'], bcadd($hires['hire_cost'], $tripExpenses, 2), 2),
                'invoiced' => $invoices['invoiced'] ?? null,
                'receivables' => $invoices['outstanding'] ?? null,
                'payables' => $hires['outstanding'],
                'fleet' => $this->insights->fleetSnapshot($ownFleetCompanyIds, $branchId),
            ],
            $companyWorkflows,
            $customBrokerByCompany,
            $scopeCompany,
            $branchId !== null ? Branch::query()->whereKey($branchId)->first() : null,
            $user,
            $hireCompanyIds,
            $ownFleetCompanyIds,
            true,
        );

        return [
            ...$enriched,
            'products' => array_values(array_filter([
                $entitledProducts['broker'] ?? null,
                $entitledProducts['ownfleet'] ?? null,
                $entitledProducts['partload'] ?? null,
            ])),
            'branch_access' => $this->branchAccess($user),
        ];
    }

    /**
     * @return list<array{company_id: string, company_name: string, branches: list<array{id: string, name: string, enter_url: string, redirect: string}>}>
     */
    public function branchAccess(User $user): array
    {
        $companies = Company::query()
            ->where('owner_user_id', $user->id)
            ->whereNull('deleted_at')
            ->whereNull('deactivated_at')
            ->orderBy('name')
            ->get(['id', 'name']);

        $branches = Branch::query()
            ->whereIn('company_id', $companies->pluck('id'))
            ->whereNull('deleted_at')
            ->whereNull('deactivated_at')
            ->orderBy('name')
            ->get(['id', 'company_id', 'name']);

        $grouped = [];
        foreach ($companies as $company) {
            $rows = [];
            foreach ($branches as $branch) {
                if ((string) $branch->company_id !== (string) $company->id) {
                    continue;
                }
                $rows[] = [
                    'id' => (string) $branch->id,
                    'name' => $branch->name,
                    'enter_url' => route('workspace.context.branch', [
                        'company' => $company,
                        'branch' => $branch,
                    ]),
                    'redirect' => SafeInternalRedirect::route('dashboard'),
                ];
            }
            if ($rows === []) {
                continue;
            }
            $grouped[] = [
                'company_id' => (string) $company->id,
                'company_name' => $company->name,
                'branches' => $rows,
            ];
        }

        return $grouped;
    }
}
