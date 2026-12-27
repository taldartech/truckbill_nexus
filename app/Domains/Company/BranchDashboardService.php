<?php

declare(strict_types=1);

namespace App\Domains\Company;

use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Support\Presentation\FreightAmountPresentation;

/**
 * Session-scoped Branch Dashboard payload. Operational actions stay on module screens.
 */
final class BranchDashboardService
{
    public function __construct(
        private readonly DashboardAggregation $aggregation = new DashboardAggregation,
        private readonly ?CompanyCapabilityResolver $capabilities = null,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly FreightAmountPresentation $freightPresentation = new FreightAmountPresentation,
        private readonly DashboardInsightsService $insights = new DashboardInsightsService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function forBranch(Company $company, Branch $branch, User $actor, DashboardPeriod $period, ?DashboardFilter $filter = null): array
    {
        $filter ??= new DashboardFilter($period, DashboardFilter::PRODUCT_ALL, null, null);
        $period = $filter->period;
        $capabilities = $this->capabilities ?? app(CompanyCapabilityResolver::class);
        $entitledContexts = $this->entitledWorkflowContexts($company, $actor, $branch, $capabilities);
        $contexts = $filter->workflowContexts($entitledContexts);
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);
        $canViewInvoices = $this->canViewAnyInvoice($company, $actor, $branch, $capabilities);
        $canViewHires = $capabilities->allowsRead($company, CompanyCapabilities::BROKER_LORRY_HIRE)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_LORRY_HIRE_VIEW, $company, $branch);
        $canViewBilties = $contexts !== []
            || (int) $actor->id === (int) $company->owner_user_id
            || $this->authorizer->allowsCustomer($actor, PermissionCodes::LR_VIEW, $company, $branch);

        $byContext = $this->aggregation->biltyTotalsByContext([$company->id], $branch->id, $contexts, $period);
        $bilties = $this->sumBiltyTotals($byContext);
        $includeCustomBroker = in_array(LrWorkflowContext::Broker->value, $contexts, true);
        $invoices = $canViewInvoices
            ? $this->aggregation->invoiceTotals([$company->id], $branch->id, $contexts, $includeCustomBroker, $period)
            : null;
        $hire = $canViewHires && $maySeeFreight
            ? $this->aggregation->hireTotals([$company->id], $branch->id, $period)
            : null;
        $tripExpenses = in_array(LrWorkflowContext::OwnFleet->value, $contexts, true) && $maySeeFreight
            ? $this->aggregation->tripExpenseTotal([$company->id], $branch->id, $period)
            : null;

        $bookedFreight = $maySeeFreight ? $bilties['freight'] : null;
        $insights = $this->insights->enrich(
            [$company->id],
            $branch->id,
            $contexts,
            $filter,
            $maySeeFreight,
            $canViewInvoices,
            $includeCustomBroker,
            [
                'bilties' => $canViewBilties ? $bilties['count'] : null,
                'booked_freight' => $bookedFreight,
                'hire_cost' => $hire['hire_cost'] ?? null,
                'trip_expenses' => $tripExpenses,
                'gross_profit' => $maySeeFreight && $bookedFreight !== null
                    ? bcsub($bookedFreight, $hire['hire_cost'] ?? '0.00', 2)
                    : null,
                'invoiced' => $invoices['invoiced'] ?? null,
                'receivables' => $invoices['outstanding'] ?? null,
                'payables' => $hire['outstanding'] ?? null,
                'fleet' => in_array(LrWorkflowContext::OwnFleet->value, $contexts, true)
                    ? $this->insights->fleetSnapshot([$company->id], $branch->id)
                    : null,
            ],
            null,
            null,
            $company,
            $branch,
            $actor,
            $canViewHires ? [$company->id] : [],
            in_array(LrWorkflowContext::OwnFleet->value, $contexts, true) ? [$company->id] : [],
        );

        $insights['can_view_bilties'] = $canViewBilties;
        $insights['period'] = $period->toArray();
        $insights['products'] = array_values(array_filter([
            in_array(LrWorkflowContext::Broker->value, $entitledContexts, true) ? 'broker' : null,
            in_array(LrWorkflowContext::OwnFleet->value, $entitledContexts, true) ? 'ownfleet' : null,
            in_array(LrWorkflowContext::Partload->value, $entitledContexts, true) ? 'partload' : null,
        ]));
        if (! $canViewBilties) {
            $insights['summary']['bilties'] = null;
            $insights['performance']['bilties'] = null;
        }

        return $insights;
    }

    /**
     * @param  array<string, array{count: int, freight: numeric-string}>  $byContext
     * @return array{count: int, freight: numeric-string}
     */
    private function sumBiltyTotals(array $byContext): array
    {
        $count = 0;
        $freight = '0.00';
        foreach ($byContext as $row) {
            $count += $row['count'];
            $freight = bcadd($freight, $row['freight'], 2);
        }

        return ['count' => $count, 'freight' => $freight];
    }

    /**
     * @return list<string>
     */
    private function entitledWorkflowContexts(
        Company $company,
        User $actor,
        Branch $branch,
        CompanyCapabilityResolver $capabilities,
    ): array {
        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::LR_VIEW, $company, $branch)
            && (int) $actor->id !== (int) $company->owner_user_id) {
            return [];
        }

        $contexts = [];
        if ($capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_LR)) {
            $contexts[] = LrWorkflowContext::OwnFleet->value;
        }
        if ($capabilities->allowsRead($company, CompanyCapabilities::BROKER_LR)) {
            $contexts[] = LrWorkflowContext::Broker->value;
        }
        if ($capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_LR)) {
            $contexts[] = LrWorkflowContext::Partload->value;
        }

        return $contexts;
    }

    private function canViewAnyInvoice(
        Company $company,
        User $actor,
        Branch $branch,
        CompanyCapabilityResolver $capabilities,
    ): bool {
        $entitled = $capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_INVOICES)
            || $capabilities->allowsRead($company, CompanyCapabilities::BROKER_INVOICES)
            || $capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_INVOICES);
        if (! $entitled) {
            return false;
        }

        if ((int) $actor->id === (int) $company->owner_user_id) {
            return true;
        }

        $ownFleet = $capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_INVOICES)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::INVOICE_VIEW, $company, $branch);
        $broker = $capabilities->allowsRead($company, CompanyCapabilities::BROKER_INVOICES)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_INVOICE_VIEW, $company, $branch);
        $partload = $capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_INVOICES)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::INVOICE_VIEW, $company, $branch);

        return $ownFleet || $broker || $partload;
    }
}
