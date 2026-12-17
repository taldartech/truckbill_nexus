<?php

declare(strict_types=1);

namespace App\Domains\Company;

use App\Domains\Accounting\AccountingWorkspaceService;
use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\Enums\LorryHireStatus;
use App\Domains\Broker\Invoice\Enums\BrokerInvoicePaymentStatus;
use App\Domains\Broker\LorryHire\LorryHireCalculationService;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\OwnFleet\Reporting\OwnFleetTripReportService;
use App\Domains\OwnFleetAssets\Enums\DocumentCompliancePolicy;
use App\Domains\OwnFleetAssets\Enums\ServiceScheduleStatus;
use App\Domains\OwnFleetAssets\Enums\TyreStatus;
use App\Domains\OwnFleetAssets\Enums\VehicleDocumentStatus;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Entitlement\SubscriptionEntitlementGate;
use App\Models\Branch;
use App\Models\BrokerInvoice;
use App\Models\Company;
use App\Models\LorryHire;
use App\Models\LorryReceipt;
use App\Models\LrEwayBill;
use App\Models\PartloadChallan;
use App\Models\Trip;
use App\Models\TripExpense;
use App\Models\Tyre;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Models\VehicleServiceSchedule;
use App\Support\Presentation\FreightAmountPresentation;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;

/**
 * Centralized, capability-driven, subscription-aware, and permission-based Branch Dashboard builder.
 *
 * Delegates operational snapshots to model services and keeps incompatible model financials separate.
 */
final class BranchDashboardService
{
    public function __construct(
        private readonly ?CompanyCapabilityResolver $capabilities = null,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly FreightAmountPresentation $freightPresentation = new FreightAmountPresentation,
        private readonly LorryHireCalculationService $brokerCalculations = new LorryHireCalculationService,
        private readonly ?SubscriptionEntitlementGate $entitlementGate = null,
        private readonly ?AccountingWorkspaceService $accounting = null,
        private readonly ?OwnFleetTripReportService $ownFleetReports = null,
    ) {}

    private function ownFleetReports(): OwnFleetTripReportService
    {
        return $this->ownFleetReports ?? app(OwnFleetTripReportService::class);
    }

    private function capabilities(): CompanyCapabilityResolver
    {
        return $this->capabilities ?? app(CompanyCapabilityResolver::class);
    }

    private function gate(): SubscriptionEntitlementGate
    {
        return $this->entitlementGate ?? app(SubscriptionEntitlementGate::class);
    }

    private function accounting(): AccountingWorkspaceService
    {
        return $this->accounting ?? app(AccountingWorkspaceService::class);
    }

    /**
     * Resolve the period filter (default: 'this_month') in the company's business timezone.
     *
     * @return array{key: string, label: string, from: string, to: string}
     */
    public function resolvePeriod(Company $company, ?string $period, ?string $fromDate = null, ?string $toDate = null): array
    {
        $now = CompanyBusinessClock::now($company);
        $today = $now->toDateString();

        return match ($period) {
            'today' => [
                'key' => 'today',
                'label' => 'Today',
                'from' => $today,
                'to' => $today,
            ],
            '7d' => [
                'key' => '7d',
                'label' => 'Last 7 Days',
                'from' => $now->subDays(6)->toDateString(),
                'to' => $today,
            ],
            'last_month' => [
                'key' => 'last_month',
                'label' => 'Last Month',
                'from' => $now->subMonthNoOverflow()->startOfMonth()->toDateString(),
                'to' => $now->subMonthNoOverflow()->endOfMonth()->toDateString(),
            ],
            'custom' => $this->resolveCustomPeriod($fromDate, $toDate, $now),
            default => [
                'key' => 'this_month',
                'label' => 'This Month',
                'from' => $now->startOfMonth()->toDateString(),
                'to' => $today,
            ],
        };
    }

    /**
     * @return array{key: string, label: string, from: string, to: string}
     */
    private function resolveCustomPeriod(?string $fromDate, ?string $toDate, CarbonImmutable $now): array
    {
        $today = $now->toDateString();
        try {
            $from = filled($fromDate) ? CarbonImmutable::parse((string) $fromDate)->toDateString() : $now->startOfMonth()->toDateString();
            $to = filled($toDate) ? CarbonImmutable::parse((string) $toDate)->toDateString() : $today;
            if ($from > $to) {
                [$from, $to] = [$to, $from];
            }

            return [
                'key' => 'custom',
                'label' => "{$from} to {$to}",
                'from' => $from,
                'to' => $to,
            ];
        } catch (\Throwable) {
            return [
                'key' => 'this_month',
                'label' => 'This Month',
                'from' => $now->startOfMonth()->toDateString(),
                'to' => $today,
            ];
        }
    }

    /**
     * Build the primary (non-deferred) Branch Dashboard payload: KPIs, Action Center, and Compliance Alerts.
     *
     * @param  array{key: string, label: string, from: string, to: string}  $period
     * @param  array<string, mixed>|null  $ownFleetOverview
     * @param  array<string, mixed>|null  $brokerOverview
     * @param  array<string, mixed>|null  $partloadOverview
     * @return array<string, mixed>
     */
    public function buildPrimary(
        Company $company,
        Branch $branch,
        User $actor,
        array $period,
        ?array $ownFleetOverview,
        ?array $brokerOverview,
        ?array $partloadOverview,
    ): array {
        $capabilities = $this->capabilities();
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);
        $decision = $this->gate()->evaluate($company);

        $hasOwnFleet = $ownFleetOverview !== null && ($ownFleetOverview['can_view_trips'] ?? false);
        $hasBroker = $brokerOverview !== null && (($brokerOverview['can_view_hires'] ?? false) || $this->authorizer->allowsCustomer($actor, PermissionCodes::LR_VIEW, $company, $branch));
        $hasPartload = $partloadOverview !== null;
        $hasAccounting = $capabilities->allowsRead($company, CompanyCapabilities::ACCOUNTING)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::BRANCH_ACCOUNTING_VIEW, $company, $branch)
            && $maySeeFreight;

        $ownFleetFinancials = ($hasOwnFleet && $maySeeFreight)
            ? $this->ownFleetPeriodFinancials($company, $branch, $period['from'], $period['to'])
            : null;

        $brokerFinancials = ($hasBroker && $maySeeFreight)
            ? $this->brokerPeriodFinancials($company, $branch, $period['from'], $period['to'])
            : null;

        $receivables = $maySeeFreight
            ? $this->customerReceivables($company, $branch, $actor)
            : null;

        $actionCenter = $this->buildActionCenter(
            $company,
            $branch,
            $actor,
            $brokerOverview,
            $partloadOverview,
            $receivables,
            $decision,
        );

        $complianceAlerts = $this->buildComplianceAlerts($company, $branch, $actor);

        return [
            'period' => $period,
            'permissions' => [
                'may_see_freight' => $maySeeFreight,
                'can_mutate' => (bool) $decision['branch_mutations_allowed'],
                'subscription_status' => $decision['status']->value,
                'has_ownfleet' => $hasOwnFleet,
                'has_broker' => $hasBroker,
                'has_partload' => $hasPartload,
                'has_accounting' => $hasAccounting,
            ],
            'financials' => [
                'ownfleet' => $ownFleetFinancials,
                'broker' => $brokerFinancials,
                'receivables' => $receivables,
            ],
            'actionCenter' => $actionCenter,
            'complianceAlerts' => $complianceAlerts,
        ];
    }

    /**
     * Build deferred secondary analytics (6-month trends, status mixes, fleet/tyre stats, accounting GL).
     *
     * @return array<string, mixed>
     */
    public function buildAnalytics(Company $company, Branch $branch, User $actor): array
    {
        $capabilities = $this->capabilities();
        $maySeeFreight = $this->freightPresentation->viewerMaySeeFreight($actor, $company, $branch);

        $canOwnFleet = $capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_LR)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::TRIP_VIEW, $company, $branch);
        $canBroker = $capabilities->allowsRead($company, CompanyCapabilities::BROKER_LR)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::LR_VIEW, $company, $branch);
        $canPartload = $capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_LR)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::LR_VIEW, $company, $branch);
        $canTyres = $capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_TYRES)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_TYRE_VIEW, $company, $branch);
        $canAccounting = $capabilities->allowsRead($company, CompanyCapabilities::ACCOUNTING)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::BRANCH_ACCOUNTING_VIEW, $company, $branch)
            && $maySeeFreight;

        $now = CompanyBusinessClock::now($company);
        $trendStart = $now->subMonthsNoOverflow(5)->startOfMonth()->toDateString();
        $trendEnd = $now->toDateString();
        $monthBuckets = $this->monthBuckets($now);

        return [
            'ownfleet' => $canOwnFleet
                ? $this->ownFleetAnalytics($company, $branch, $monthBuckets, $trendStart, $trendEnd, $maySeeFreight)
                : null,
            'broker' => $canBroker
                ? $this->brokerAnalytics($company, $branch, $monthBuckets, $trendStart, $trendEnd, $maySeeFreight)
                : null,
            'partload' => $canPartload
                ? $this->partloadAnalytics($company, $branch, $monthBuckets, $trendStart, $trendEnd)
                : null,
            'receivables' => $maySeeFreight
                ? $this->receivableAnalytics($company, $branch, $actor, $monthBuckets, $trendStart, $trendEnd)
                : null,
            'fleet_utilization' => $canOwnFleet
                ? $this->fleetUtilizationAnalytics($company, $branch, $now->startOfMonth()->toDateString(), $now->toDateString(), $maySeeFreight)
                : null,
            'tyres' => $canTyres ? $this->tyreSummary($company, $branch) : null,
            'accounting' => $canAccounting ? $this->accounting()->dashboardMetrics($company, $branch) : null,
        ];
    }

    /**
     * OwnFleet period financials matching OwnFleetTripReportService::tripProfitability().
     *
     * @return array{
     *     trip_count: int,
     *     freight: string,
     *     expenses: string,
     *     profit: string,
     *     diesel_litres: string,
     *     total_distance_km: string,
     *     avg_mileage: string
     * }
     */
    private function ownFleetPeriodFinancials(Company $company, Branch $branch, string $fromDate, string $toDate): array
    {
        $fromBound = CarbonImmutable::parse($fromDate)->startOfDay();
        $toBound = CarbonImmutable::parse($toDate)->endOfDay();

        $tripAgg = Trip::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->where('status', '!=', TripStatus::Cancelled->value)
            ->whereBetween('start_at', [$fromBound, $toBound])
            ->selectRaw('COUNT(*) as trip_count, COALESCE(SUM(COALESCE(trip_distance, expected_distance, 0)), 0) as total_km')
            ->first();

        $tripCount = (int) ($tripAgg->trip_count ?? 0);
        if ($tripCount === 0) {
            return [
                'trip_count' => 0,
                'freight' => '0.00',
                'expenses' => '0.00',
                'profit' => '0.00',
                'diesel_litres' => '0.00',
                'total_distance_km' => '0.0',
                'avg_mileage' => '0.00',
            ];
        }

        // Deduplicated freight across LRs linked via trips.lorry_receipt_id OR lorry_receipts.trip_id
        $matchingTripsSub = Trip::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->where('status', '!=', TripStatus::Cancelled->value)
            ->whereBetween('start_at', [$fromBound, $toBound])
            ->select('id');

        $matchingPrimaryLrsSub = Trip::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->where('status', '!=', TripStatus::Cancelled->value)
            ->whereBetween('start_at', [$fromBound, $toBound])
            ->whereNotNull('lorry_receipt_id')
            ->select('lorry_receipt_id');

        $freightRow = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->where('status', '!=', LrStatus::Cancelled->value)
            ->where(function ($query) use ($matchingTripsSub, $matchingPrimaryLrsSub): void {
                $query->whereIn('trip_id', $matchingTripsSub)
                    ->orWhereIn('id', $matchingPrimaryLrsSub);
            })
            ->selectRaw('COALESCE(SUM(freight_total + COALESCE(additional_charges_total, 0)), 0) as total_freight')
            ->first();

        $expenseRow = TripExpense::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->whereIn('trip_id', $matchingTripsSub)
            ->selectRaw('COALESCE(SUM(amount), 0) as total_expenses, COALESCE(SUM(CASE WHEN is_diesel = true THEN COALESCE(diesel_litres, 0) ELSE 0 END), 0) as diesel_litres')
            ->first();

        $freight = number_format((float) ($freightRow->total_freight ?? 0), 2, '.', '');
        $expenses = number_format((float) ($expenseRow->total_expenses ?? 0), 2, '.', '');
        $profit = bcsub($freight, $expenses, 2);
        $dieselLitresFloat = (float) ($expenseRow->diesel_litres ?? 0);
        $totalKmFloat = (float) ($tripAgg->total_km ?? 0);
        $avgMileage = $dieselLitresFloat > 0 ? number_format($totalKmFloat / $dieselLitresFloat, 2, '.', '') : '0.00';

        return [
            'trip_count' => $tripCount,
            'freight' => $freight,
            'expenses' => $expenses,
            'profit' => $profit,
            'diesel_litres' => number_format($dieselLitresFloat, 2, '.', ''),
            'total_distance_km' => number_format($totalKmFloat, 1, '.', ''),
            'avg_mileage' => $avgMileage,
        ];
    }

    /**
     * Broker period financials matching BrokerOperationalReportService::dispatchReport().
     *
     * Profit = Customer Freight − Lorry Hire Gross Payable Before TDS (only for LRs with active LorryHire).
     *
     * @return array{
     *     lr_count: int,
     *     hired_lr_count: int,
     *     customer_freight: string,
     *     lorry_hire_cost: string,
     *     profit: string,
     *     transporter_outstanding: string
     * }
     */
    private function brokerPeriodFinancials(Company $company, Branch $branch, string $fromDate, string $toDate): array
    {
        $lrRow = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('workflow_context', LrWorkflowContext::Broker->value)
            ->where('status', '!=', LrStatus::Cancelled->value)
            ->whereNull('deleted_at')
            ->whereDate('lr_date', '>=', $fromDate)
            ->whereDate('lr_date', '<=', $toDate)
            ->selectRaw('COUNT(*) as lr_count, COALESCE(SUM(freight_total), 0) as total_freight')
            ->first();

        // Hired LRs in period: load only the minimal hires with adjustments/customAmounts to compute exact grossPayableBeforeTds
        $hiresInPeriod = LorryHire::query()
            ->join('lorry_receipts', 'lorry_receipts.id', '=', 'lorry_hires.lorry_receipt_id')
            ->where('lorry_hires.company_id', $company->id)
            ->where('lorry_hires.branch_id', $branch->id)
            ->where('lorry_hires.status', '!=', LorryHireStatus::Cancelled->value)
            ->whereNull('lorry_hires.deleted_at')
            ->where('lorry_receipts.company_id', $company->id)
            ->where('lorry_receipts.branch_id', $branch->id)
            ->where('lorry_receipts.workflow_context', LrWorkflowContext::Broker->value)
            ->where('lorry_receipts.status', '!=', LrStatus::Cancelled->value)
            ->whereNull('lorry_receipts.deleted_at')
            ->whereDate('lorry_receipts.lr_date', '>=', $fromDate)
            ->whereDate('lorry_receipts.lr_date', '<=', $toDate)
            ->select([
                'lorry_hires.id',
                'lorry_hires.freight_total',
                'lorry_hires.tds_amount',
                'lorry_receipts.freight_total as lr_freight_total',
            ])
            ->with(['adjustments', 'customAmounts'])
            ->get();

        $hiredCustomerFreight = '0.00';
        $totalLorryHireCost = '0.00';

        foreach ($hiresInPeriod as $hire) {
            $freightTotal = number_format((float) $hire->freight_total, 2, '.', '');
            $tdsAmount = number_format((float) $hire->tds_amount, 2, '.', '');
            $customTotal = $this->brokerCalculations->customAmountsTotal($hire->customAmounts);
            $netPayable = $this->brokerCalculations->netPayable($freightTotal, $tdsAmount, $customTotal, $hire->adjustments);
            $grossBeforeTds = bcadd($netPayable, $tdsAmount, 2);

            $hiredCustomerFreight = bcadd($hiredCustomerFreight, number_format((float) $hire->getAttribute('lr_freight_total'), 2, '.', ''), 2);
            $totalLorryHireCost = bcadd($totalLorryHireCost, $grossBeforeTds, 2);
        }

        // Live Transporter Outstanding (open hires, independent of period filter)
        $openHires = LorryHire::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('status', '!=', LorryHireStatus::Cancelled->value)
            ->whereNull('deleted_at')
            ->select(['id', 'freight_total', 'tds_amount'])
            ->with(['adjustments', 'customAmounts', 'vouchers', 'bookBalanceEntries'])
            ->get();

        $transporterOutstanding = '0.00';
        foreach ($openHires as $openHire) {
            $summary = $this->brokerCalculations->summarize($openHire);
            if (bccomp($summary['outstanding_amount'], '0.00', 2) > 0) {
                $transporterOutstanding = bcadd($transporterOutstanding, $summary['outstanding_amount'], 2);
            }
        }

        return [
            'lr_count' => (int) ($lrRow->lr_count ?? 0),
            'hired_lr_count' => $hiresInPeriod->count(),
            'customer_freight' => number_format((float) ($lrRow->total_freight ?? 0), 2, '.', ''),
            'lorry_hire_cost' => $totalLorryHireCost,
            'profit' => bcsub($hiredCustomerFreight, $totalLorryHireCost, 2),
            'transporter_outstanding' => $transporterOutstanding,
        ];
    }

    /**
     * Live Customer Outstanding across entitled invoice sources (independent of period filter).
     *
     * @return array{total_outstanding: string, open_count: int, overdue_count: int, overdue_amount: string}|null
     */
    private function customerReceivables(Company $company, Branch $branch, User $actor): ?array
    {
        $capabilities = $this->capabilities();
        $canOwnFleet = $capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_INVOICES)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::INVOICE_VIEW, $company, $branch);
        $canBroker = $capabilities->allowsRead($company, CompanyCapabilities::BROKER_INVOICES)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_INVOICE_VIEW, $company, $branch);
        $canPartload = $capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_INVOICES)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::INVOICE_VIEW, $company, $branch);

        if (! $canOwnFleet && ! $canBroker && ! $canPartload) {
            return null;
        }

        $contexts = [];
        if ($canOwnFleet) {
            $contexts[] = LrWorkflowContext::OwnFleet->value;
        }
        if ($canBroker) {
            $contexts[] = LrWorkflowContext::Broker->value;
        }
        if ($canPartload) {
            $contexts[] = LrWorkflowContext::Partload->value;
        }

        $today = CompanyBusinessClock::now($company)->toDateString();

        $agg = BrokerInvoice::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->where('status', '!=', BrokerInvoiceStatus::Cancelled->value)
            ->where('payment_status', '!=', BrokerInvoicePaymentStatus::Paid->value)
            ->where('balance_due', '>', 0)
            ->where(function ($query) use ($company, $contexts, $canBroker): void {
                if ($contexts !== []) {
                    $lrIdsSub = LorryReceipt::query()
                        ->where('company_id', $company->id)
                        ->whereIn('workflow_context', $contexts)
                        ->select('id');

                    $query->whereIn('lorry_receipt_id', $lrIdsSub)
                        ->orWhereHas('lines.lorryReceipt', fn ($lr) => $lr->whereIn('workflow_context', $contexts));
                }
                if ($canBroker) {
                    $query->orWhereNotNull('custom_invoice_type');
                }
            })
            ->selectRaw(
                'COUNT(*) as open_count, COALESCE(SUM(balance_due), 0) as total_outstanding, '
                .'COALESCE(SUM(CASE WHEN due_date IS NOT NULL AND due_date < ? THEN 1 ELSE 0 END), 0) as overdue_count, '
                .'COALESCE(SUM(CASE WHEN due_date IS NOT NULL AND due_date < ? THEN balance_due ELSE 0 END), 0) as overdue_amount',
                [$today, $today],
            )
            ->first();

        return [
            'total_outstanding' => number_format((float) ($agg->total_outstanding ?? 0), 2, '.', ''),
            'open_count' => (int) ($agg->open_count ?? 0),
            'overdue_count' => (int) ($agg->overdue_count ?? 0),
            'overdue_amount' => number_format((float) ($agg->overdue_amount ?? 0), 2, '.', ''),
        ];
    }

    /**
     * Centralized Action Center — immediate pending operational/billing items without overlapping Compliance Alerts.
     *
     * @param  array<string, mixed>|null  $brokerOverview
     * @param  array<string, mixed>|null  $partloadOverview
     * @param  array<string, mixed>|null  $receivables
     * @param  array<string, mixed>  $decision
     * @return list<array{key: string, title: string, detail: string, count: int|null, severity: string, href: string}>
     */
    private function buildActionCenter(
        Company $company,
        Branch $branch,
        User $actor,
        ?array $brokerOverview,
        ?array $partloadOverview,
        ?array $receivables,
        array $decision,
    ): array {
        $items = [];

        if ($brokerOverview !== null && ($brokerOverview['can_view_hires'] ?? false)) {
            $awaiting = (int) ($brokerOverview['metrics']['bilty_awaiting_hire'] ?? 0);
            if ($awaiting > 0 && filled($brokerOverview['links']['awaiting_hire'] ?? null)) {
                $items[] = [
                    'key' => 'broker_awaiting_hire',
                    'title' => 'Market Bilties Awaiting Lorry Hire',
                    'detail' => "{$awaiting} pending market LR(s) need transporter allocation.",
                    'count' => $awaiting,
                    'severity' => 'warning',
                    'href' => (string) $brokerOverview['links']['awaiting_hire'],
                ];
            }
        }

        if ($partloadOverview !== null) {
            $pendingLoading = (int) ($partloadOverview['metrics']['bilties_pending_loading'] ?? 0);
            if ($pendingLoading > 0 && filled($partloadOverview['links']['pending_loading'] ?? null)) {
                $items[] = [
                    'key' => 'partload_pending_loading',
                    'title' => 'Partload Bilties Pending Loading',
                    'detail' => "{$pendingLoading} bilty(s) awaiting challan consolidation.",
                    'count' => $pendingLoading,
                    'severity' => 'info',
                    'href' => (string) $partloadOverview['links']['pending_loading'],
                ];
            }

            $pendingDelivery = (int) ($partloadOverview['metrics']['pending_deliveries'] ?? 0);
            if ($pendingDelivery > 0 && filled($partloadOverview['links']['pending_delivery'] ?? null)) {
                $items[] = [
                    'key' => 'partload_pending_delivery',
                    'title' => 'Partload Pending Deliveries',
                    'detail' => "{$pendingDelivery} inward line(s) awaiting delivery receipt.",
                    'count' => $pendingDelivery,
                    'severity' => 'warning',
                    'href' => (string) $partloadOverview['links']['pending_delivery'],
                ];
            }
        }

        if ($receivables !== null && $receivables['overdue_count'] > 0) {
            $items[] = [
                'key' => 'overdue_invoices',
                'title' => 'Overdue Customer Invoices',
                'detail' => "{$receivables['overdue_count']} invoice(s) past due date (₹{$receivables['overdue_amount']}).",
                'count' => $receivables['overdue_count'],
                'severity' => 'critical',
                'href' => route('branch.invoices.index', ['payment_status' => 'unpaid'], absolute: false),
            ];
        }

        if (! ($decision['branch_mutations_allowed'] ?? true)) {
            $statusLabel = str_replace('_', ' ', (string) $decision['status']->value);
            $items[] = [
                'key' => 'subscription_readonly',
                'title' => 'Read-Only Subscription State',
                'detail' => "Company subscription is in {$statusLabel} mode; new entries are paused.",
                'count' => null,
                'severity' => 'critical',
                'href' => route('owner.companies.subscription', ['company' => $company], absolute: false),
            ];
        }

        return $items;
    }

    /**
     * Centralized Compliance & Alerts — Vehicle Docs, Service Schedules, and Broker E-Way Bills.
     *
     * @return array{
     *     summary: array{total: int, critical: int, warning: int},
     *     items: list<array{category: string, title: string, detail: string, severity: string, href: string}>
     * }
     */
    private function buildComplianceAlerts(Company $company, Branch $branch, User $actor): array
    {
        $capabilities = $this->capabilities();
        $today = CompanyBusinessClock::now($company)->startOfDay();
        $items = [];

        // 1. Vehicle Documents (OwnFleet)
        if (
            $capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_VEHICLE_DOCUMENTS)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_DOCUMENT_VIEW, $company, $branch)
        ) {
            $docs = VehicleDocument::query()
                ->with(['vehicle:id,registration_number', 'documentType:id,name,is_active,is_expiry_applicable,compliance_policy'])
                ->where('company_id', $company->id)
                ->where('is_current', true)
                ->whereNull('deleted_at')
                ->whereNotNull('expiry_date')
                ->whereDate('expiry_date', '<=', $today->addDays(30)->toDateString())
                ->whereHas('vehicle', function ($q) use ($branch): void {
                    $q->whereNull('deleted_at')
                        ->where('is_active', true)
                        ->where(fn ($sub) => $sub->whereNull('branch_id')->orWhere('branch_id', $branch->id));
                })
                ->orderBy('expiry_date')
                ->limit(10)
                ->get();

            foreach ($docs as $doc) {
                $type = $doc->documentType;
                if ($type === null || ! $type->is_active || ! $type->is_expiry_applicable || $type->compliance_policy === DocumentCompliancePolicy::Ignore) {
                    continue;
                }
                $status = $doc->derivedStatus($today);
                if ($status !== VehicleDocumentStatus::Expired && $status !== VehicleDocumentStatus::ExpiringSoon) {
                    continue;
                }
                $reg = $doc->vehicle->registration_number ?? 'Vehicle';
                $exp = $doc->expiry_date?->format('d M Y') ?? '—';
                $items[] = [
                    'category' => 'Vehicle Document',
                    'title' => "{$reg} — {$type->name}",
                    'detail' => $status === VehicleDocumentStatus::Expired ? "Expired on {$exp}" : "Expiring on {$exp}",
                    'severity' => $status === VehicleDocumentStatus::Expired ? 'critical' : 'warning',
                    'href' => route('branch.fleet.documents.index', absolute: false),
                ];
            }
        }

        // 2. Overdue Service Schedules (OwnFleet)
        if (
            $capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_MAINTENANCE)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_MAINTENANCE_VIEW, $company, $branch)
        ) {
            $dueSchedules = VehicleServiceSchedule::query()
                ->with('vehicle:id,registration_number')
                ->where('company_id', $company->id)
                ->whereNull('deleted_at')
                ->whereIn('status', [ServiceScheduleStatus::Overdue->value, ServiceScheduleStatus::Due->value])
                ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $branch->id))
                ->orderBy('next_due_date')
                ->limit(10)
                ->get();

            foreach ($dueSchedules as $schedule) {
                $reg = $schedule->vehicle->registration_number ?? 'Vehicle';
                $dueDate = $schedule->next_due_date?->format('d M Y');
                $items[] = [
                    'category' => 'Service Due',
                    'title' => "{$reg} — {$schedule->schedule_title}",
                    'detail' => $dueDate !== null ? "Due {$dueDate}" : 'Odometer threshold reached',
                    'severity' => $schedule->status === ServiceScheduleStatus::Overdue ? 'critical' : 'warning',
                    'href' => route('branch.fleet.service-schedules.index', absolute: false),
                ];
            }
        }

        // 3. Broker E-Way Bill Expiry Alerts
        if (
            $capabilities->allowsRead($company, CompanyCapabilities::BROKER_LR)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_LORRY_HIRE_VIEW, $company, $branch)
        ) {
            $ewbWindowEnd = $today->addDays(2)->toDateString();
            $ewbs = LrEwayBill::query()
                ->join('lorry_receipts', 'lorry_receipts.id', '=', 'lr_eway_bills.lorry_receipt_id')
                ->leftJoin('lorry_hires', function ($join): void {
                    $join->on('lorry_hires.lorry_receipt_id', '=', 'lorry_receipts.id')
                        ->whereNull('lorry_hires.deleted_at');
                })
                ->where('lr_eway_bills.company_id', $company->id)
                ->whereNull('lr_eway_bills.deleted_at')
                ->whereDate('lr_eway_bills.valid_until', '<=', $ewbWindowEnd)
                ->where('lorry_receipts.company_id', $company->id)
                ->where('lorry_receipts.branch_id', $branch->id)
                ->where('lorry_receipts.workflow_context', LrWorkflowContext::Broker->value)
                ->whereIn('lorry_receipts.status', [LrStatus::Pending->value, LrStatus::InProgress->value])
                ->whereNull('lorry_receipts.deleted_at')
                ->select([
                    'lr_eway_bills.ewb_number',
                    'lr_eway_bills.valid_until',
                    'lorry_receipts.lr_number',
                    'lorry_hires.id as hire_id',
                ])
                ->orderBy('lr_eway_bills.valid_until')
                ->limit(10)
                ->get();

            foreach ($ewbs as $ewb) {
                $validUntil = CarbonImmutable::parse((string) $ewb->valid_until)->startOfDay();
                $isExpired = $validUntil->lt($today);
                $lrNumber = (string) ($ewb->getAttribute('lr_number') ?? '');
                $hireId = $ewb->getAttribute('hire_id');
                $items[] = [
                    'category' => 'E-Way Bill',
                    'title' => "LR {$lrNumber} — EWB {$ewb->ewb_number}",
                    'detail' => $isExpired
                        ? 'Expired on '.$validUntil->format('d M Y')
                        : 'Expiring on '.$validUntil->format('d M Y'),
                    'severity' => $isExpired ? 'critical' : 'warning',
                    'href' => $hireId !== null
                        ? route('branch.broker.lorry-hires.show', ['lorryHire' => $hireId], absolute: false)
                        : route('branch.lorry-receipts.index', ['ownership' => 'market'], absolute: false),
                ];
            }
        }

        usort($items, static fn (array $a, array $b): int => ($a['severity'] === 'critical' ? 0 : 1) <=> ($b['severity'] === 'critical' ? 0 : 1));
        $critical = count(array_filter($items, static fn (array $i): bool => $i['severity'] === 'critical'));
        $warning = count($items) - $critical;

        return [
            'summary' => [
                'total' => count($items),
                'critical' => $critical,
                'warning' => $warning,
            ],
            'items' => array_slice($items, 0, 12),
        ];
    }

    /**
     * @param  list<array{ym: string, label: string}>  $monthBuckets
     * @return array<string, mixed>
     */
    private function ownFleetAnalytics(
        Company $company,
        Branch $branch,
        array $monthBuckets,
        string $trendStart,
        string $trendEnd,
        bool $maySeeFreight,
    ): array {
        $fromBound = CarbonImmutable::parse($trendStart)->startOfDay();
        $toBound = CarbonImmutable::parse($trendEnd)->endOfDay();

        $statusRow = Trip::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN status = '".TripStatus::Pending->value."' THEN 1 ELSE 0 END), 0) as pending_cnt, "
                ."COALESCE(SUM(CASE WHEN status = '".TripStatus::InProgress->value."' THEN 1 ELSE 0 END), 0) as in_progress_cnt, "
                ."COALESCE(SUM(CASE WHEN status = '".TripStatus::Completed->value."' THEN 1 ELSE 0 END), 0) as completed_cnt, "
                ."COALESCE(SUM(CASE WHEN status = '".TripStatus::Cancelled->value."' THEN 1 ELSE 0 END), 0) as cancelled_cnt"
            )
            ->first();

        $tripTrendRows = Trip::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->where('status', '!=', TripStatus::Cancelled->value)
            ->whereBetween('start_at', [$fromBound, $toBound])
            ->selectRaw('EXTRACT(YEAR FROM start_at) as yr, EXTRACT(MONTH FROM start_at) as mo, COUNT(*) as trips')
            ->groupByRaw('EXTRACT(YEAR FROM start_at), EXTRACT(MONTH FROM start_at)')
            ->get();

        $tripsByYm = [];
        foreach ($tripTrendRows as $row) {
            $ym = sprintf('%04d-%02d', (int) $row->getAttribute('yr'), (int) $row->getAttribute('mo'));
            $tripsByYm[$ym] = (int) $row->getAttribute('trips');
        }

        $expenseByYm = [];
        $freightByYm = [];
        if ($maySeeFreight) {
            $expRows = TripExpense::query()
                ->join('trips', 'trips.id', '=', 'trip_expenses.trip_id')
                ->where('trip_expenses.company_id', $company->id)
                ->whereNull('trip_expenses.deleted_at')
                ->where('trips.company_id', $company->id)
                ->where('trips.branch_id', $branch->id)
                ->whereNull('trips.deleted_at')
                ->where('trips.status', '!=', TripStatus::Cancelled->value)
                ->whereBetween('trips.start_at', [$fromBound, $toBound])
                ->selectRaw('EXTRACT(YEAR FROM trips.start_at) as yr, EXTRACT(MONTH FROM trips.start_at) as mo, COALESCE(SUM(trip_expenses.amount), 0) as total_exp')
                ->groupByRaw('EXTRACT(YEAR FROM trips.start_at), EXTRACT(MONTH FROM trips.start_at)')
                ->get();

            foreach ($expRows as $row) {
                $ym = sprintf('%04d-%02d', (int) $row->getAttribute('yr'), (int) $row->getAttribute('mo'));
                $expenseByYm[$ym] = round((float) $row->getAttribute('total_exp'), 2);
            }

            $lrRows = LorryReceipt::query()
                ->join('trips', function ($join): void {
                    $join->on('trips.lorry_receipt_id', '=', 'lorry_receipts.id')
                        ->orOn('lorry_receipts.trip_id', '=', 'trips.id');
                })
                ->where('lorry_receipts.company_id', $company->id)
                ->whereNull('lorry_receipts.deleted_at')
                ->where('lorry_receipts.status', '!=', LrStatus::Cancelled->value)
                ->where('trips.company_id', $company->id)
                ->where('trips.branch_id', $branch->id)
                ->whereNull('trips.deleted_at')
                ->where('trips.status', '!=', TripStatus::Cancelled->value)
                ->whereBetween('trips.start_at', [$fromBound, $toBound])
                ->selectRaw('EXTRACT(YEAR FROM trips.start_at) as yr, EXTRACT(MONTH FROM trips.start_at) as mo, lorry_receipts.id as lr_id, (lorry_receipts.freight_total + COALESCE(lorry_receipts.additional_charges_total, 0)) as lr_amt')
                ->distinct()
                ->get();

            foreach ($lrRows as $row) {
                $ym = sprintf('%04d-%02d', (int) $row->getAttribute('yr'), (int) $row->getAttribute('mo'));
                $freightByYm[$ym] = ($freightByYm[$ym] ?? 0.0) + (float) $row->getAttribute('lr_amt');
            }
        }

        $trend = array_map(static function (array $bucket) use ($tripsByYm, $freightByYm, $expenseByYm, $maySeeFreight): array {
            $ym = $bucket['ym'];
            $freight = round($freightByYm[$ym] ?? 0.0, 2);
            $expenses = round($expenseByYm[$ym] ?? 0.0, 2);

            return [
                'month' => $bucket['label'],
                'trips' => $tripsByYm[$ym] ?? 0,
                'freight' => $maySeeFreight ? $freight : null,
                'expenses' => $maySeeFreight ? $expenses : null,
                'profit' => $maySeeFreight ? round($freight - $expenses, 2) : null,
            ];
        }, $monthBuckets);

        return [
            'status_mix' => [
                ['name' => 'Pending', 'value' => (int) ($statusRow->pending_cnt ?? 0)],
                ['name' => 'In Progress', 'value' => (int) ($statusRow->in_progress_cnt ?? 0)],
                ['name' => 'Completed', 'value' => (int) ($statusRow->completed_cnt ?? 0)],
                ['name' => 'Cancelled', 'value' => (int) ($statusRow->cancelled_cnt ?? 0)],
            ],
            'trend' => $trend,
        ];
    }

    /**
     * @param  list<array{ym: string, label: string}>  $monthBuckets
     * @return array<string, mixed>
     */
    private function brokerAnalytics(
        Company $company,
        Branch $branch,
        array $monthBuckets,
        string $trendStart,
        string $trendEnd,
        bool $maySeeFreight,
    ): array {
        $statusRow = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('workflow_context', LrWorkflowContext::Broker->value)
            ->whereNull('deleted_at')
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN status = '".LrStatus::Pending->value."' THEN 1 ELSE 0 END), 0) as pending_cnt, "
                ."COALESCE(SUM(CASE WHEN status = '".LrStatus::InProgress->value."' THEN 1 ELSE 0 END), 0) as in_progress_cnt, "
                ."COALESCE(SUM(CASE WHEN status = '".LrStatus::Delivered->value."' THEN 1 ELSE 0 END), 0) as delivered_cnt, "
                ."COALESCE(SUM(CASE WHEN status = '".LrStatus::Cancelled->value."' THEN 1 ELSE 0 END), 0) as cancelled_cnt"
            )
            ->first();

        $trendRows = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('workflow_context', LrWorkflowContext::Broker->value)
            ->where('status', '!=', LrStatus::Cancelled->value)
            ->whereNull('deleted_at')
            ->whereDate('lr_date', '>=', $trendStart)
            ->whereDate('lr_date', '<=', $trendEnd)
            ->selectRaw('EXTRACT(YEAR FROM lr_date) as yr, EXTRACT(MONTH FROM lr_date) as mo, COUNT(*) as lrs, COALESCE(SUM(freight_total), 0) as freight')
            ->groupByRaw('EXTRACT(YEAR FROM lr_date), EXTRACT(MONTH FROM lr_date)')
            ->get();

        $byYm = [];
        foreach ($trendRows as $row) {
            $ym = sprintf('%04d-%02d', (int) $row->getAttribute('yr'), (int) $row->getAttribute('mo'));
            $byYm[$ym] = [
                'lrs' => (int) $row->getAttribute('lrs'),
                'freight' => round((float) $row->getAttribute('freight'), 2),
            ];
        }

        $hireByYm = [];
        $hiredFreightByYm = [];
        if ($maySeeFreight) {
            $hires = LorryHire::query()
                ->join('lorry_receipts', 'lorry_receipts.id', '=', 'lorry_hires.lorry_receipt_id')
                ->where('lorry_hires.company_id', $company->id)
                ->where('lorry_hires.branch_id', $branch->id)
                ->where('lorry_hires.status', '!=', LorryHireStatus::Cancelled->value)
                ->whereNull('lorry_hires.deleted_at')
                ->where('lorry_receipts.company_id', $company->id)
                ->where('lorry_receipts.branch_id', $branch->id)
                ->where('lorry_receipts.workflow_context', LrWorkflowContext::Broker->value)
                ->where('lorry_receipts.status', '!=', LrStatus::Cancelled->value)
                ->whereNull('lorry_receipts.deleted_at')
                ->whereDate('lorry_receipts.lr_date', '>=', $trendStart)
                ->whereDate('lorry_receipts.lr_date', '<=', $trendEnd)
                ->select([
                    'lorry_hires.id',
                    'lorry_hires.freight_total',
                    'lorry_hires.tds_amount',
                    'lorry_receipts.lr_date',
                    'lorry_receipts.freight_total as lr_freight_total',
                ])
                ->with(['adjustments', 'customAmounts'])
                ->get();

            foreach ($hires as $hire) {
                $lrDate = CarbonImmutable::parse((string) $hire->getAttribute('lr_date'));
                $ym = $lrDate->format('Y-m');
                $freightTotal = number_format((float) $hire->freight_total, 2, '.', '');
                $tdsAmount = number_format((float) $hire->tds_amount, 2, '.', '');
                $customTotal = $this->brokerCalculations->customAmountsTotal($hire->customAmounts);
                $netPayable = $this->brokerCalculations->netPayable($freightTotal, $tdsAmount, $customTotal, $hire->adjustments);
                $grossBeforeTds = (float) bcadd($netPayable, $tdsAmount, 2);

                $hireByYm[$ym] = ($hireByYm[$ym] ?? 0.0) + $grossBeforeTds;
                $hiredFreightByYm[$ym] = ($hiredFreightByYm[$ym] ?? 0.0) + (float) $hire->getAttribute('lr_freight_total');
            }
        }

        $trend = array_map(static function (array $b) use ($byYm, $hireByYm, $hiredFreightByYm, $maySeeFreight): array {
            $ym = $b['ym'];
            $freight = $byYm[$ym]['freight'] ?? 0.0;
            $hireCost = round($hireByYm[$ym] ?? 0.0, 2);
            $profit = round(($hiredFreightByYm[$ym] ?? 0.0) - $hireCost, 2);

            return [
                'month' => $b['label'],
                'lrs' => $byYm[$ym]['lrs'] ?? 0,
                'freight' => $maySeeFreight ? $freight : null,
                'hire_cost' => $maySeeFreight ? $hireCost : null,
                'profit' => $maySeeFreight ? $profit : null,
            ];
        }, $monthBuckets);

        return [
            'status_mix' => [
                ['name' => 'Pending', 'value' => (int) ($statusRow->pending_cnt ?? 0)],
                ['name' => 'In Progress', 'value' => (int) ($statusRow->in_progress_cnt ?? 0)],
                ['name' => 'Delivered', 'value' => (int) ($statusRow->delivered_cnt ?? 0)],
                ['name' => 'Cancelled', 'value' => (int) ($statusRow->cancelled_cnt ?? 0)],
            ],
            'trend' => $trend,
        ];
    }

    /**
     * @param  list<array{ym: string, label: string}>  $monthBuckets
     * @return array<string, mixed>
     */
    private function partloadAnalytics(
        Company $company,
        Branch $branch,
        array $monthBuckets,
        string $trendStart,
        string $trendEnd,
    ): array {
        $lrRows = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('workflow_context', LrWorkflowContext::Partload->value)
            ->where('status', '!=', LrStatus::Cancelled->value)
            ->whereNull('deleted_at')
            ->whereDate('lr_date', '>=', $trendStart)
            ->whereDate('lr_date', '<=', $trendEnd)
            ->selectRaw('EXTRACT(YEAR FROM lr_date) as yr, EXTRACT(MONTH FROM lr_date) as mo, COUNT(*) as bilties')
            ->groupByRaw('EXTRACT(YEAR FROM lr_date), EXTRACT(MONTH FROM lr_date)')
            ->get();

        $challanRows = PartloadChallan::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('status', '!=', 'cancelled')
            ->whereNull('deleted_at')
            ->whereDate('challan_date', '>=', $trendStart)
            ->whereDate('challan_date', '<=', $trendEnd)
            ->selectRaw('EXTRACT(YEAR FROM challan_date) as yr, EXTRACT(MONTH FROM challan_date) as mo, COUNT(*) as challans')
            ->groupByRaw('EXTRACT(YEAR FROM challan_date), EXTRACT(MONTH FROM challan_date)')
            ->get();

        $biltiesByYm = [];
        foreach ($lrRows as $row) {
            $biltiesByYm[sprintf('%04d-%02d', (int) $row->getAttribute('yr'), (int) $row->getAttribute('mo'))] = (int) $row->getAttribute('bilties');
        }
        $challansByYm = [];
        foreach ($challanRows as $row) {
            $challansByYm[sprintf('%04d-%02d', (int) $row->getAttribute('yr'), (int) $row->getAttribute('mo'))] = (int) $row->getAttribute('challans');
        }

        $trend = array_map(static fn (array $b): array => [
            'month' => $b['label'],
            'bilties' => $biltiesByYm[$b['ym']] ?? 0,
            'challans' => $challansByYm[$b['ym']] ?? 0,
        ], $monthBuckets);

        $paymentMixRows = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('workflow_context', LrWorkflowContext::Partload->value)
            ->where('status', '!=', LrStatus::Cancelled->value)
            ->whereNull('deleted_at')
            ->selectRaw('freight_payment_term, COUNT(*) as cnt')
            ->groupBy('freight_payment_term')
            ->get();

        $paymentMix = [];
        foreach ($paymentMixRows as $row) {
            $ptRaw = $row->getAttribute('freight_payment_term');
            $pt = $ptRaw instanceof \BackedEnum ? (string) $ptRaw->value : (string) ($ptRaw ?? 'Other');
            $paymentMix[] = ['name' => $pt, 'value' => (int) $row->getAttribute('cnt')];
        }

        return [
            'trend' => $trend,
            'payment_mix' => $paymentMix,
        ];
    }

    /**
     * @return array{in_stock: int, mounted: int, retread_repair: int, scrapped: int}
     */
    private function tyreSummary(Company $company, Branch $branch): array
    {
        $row = Tyre::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $branch->id))
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as in_stock, '
                .'COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as mounted, '
                .'COALESCE(SUM(CASE WHEN status IN (?, ?) THEN 1 ELSE 0 END), 0) as retread_repair, '
                .'COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as scrapped',
                [
                    TyreStatus::InStock->value,
                    TyreStatus::Installed->value,
                    TyreStatus::Retreading->value,
                    TyreStatus::UnderRepair->value,
                    TyreStatus::Scrapped->value,
                ],
            )
            ->first();

        return [
            'in_stock' => (int) ($row->in_stock ?? 0),
            'mounted' => (int) ($row->mounted ?? 0),
            'retread_repair' => (int) ($row->retread_repair ?? 0),
            'scrapped' => (int) ($row->scrapped ?? 0),
        ];
    }

    /**
     * @return list<array{ym: string, label: string}>
     */
    private function monthBuckets(CarbonImmutable $now): array
    {
        $buckets = [];
        for ($i = 5; $i >= 0; $i--) {
            $m = $now->subMonthsNoOverflow($i);
            $buckets[] = [
                'ym' => $m->format('Y-m'),
                'label' => $m->format('M y'),
            ];
        }

        return $buckets;
    }

    /**
     * 5-bucket Receivable Ageing (Not Due, 1-30, 31-60, 61-90, 90+ days), Top 5 Overdue Customers,
     * Upcoming Collections (7 days), and 6-month Invoice vs Collection trend.
     *
     * @param  list<array{ym: string, label: string}>  $monthBuckets
     * @return array<string, mixed>|null
     */
    private function receivableAnalytics(
        Company $company,
        Branch $branch,
        User $actor,
        array $monthBuckets,
        string $trendStart,
        string $trendEnd,
    ): ?array {
        $capabilities = $this->capabilities();
        $canOwnFleet = $capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_INVOICES)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::INVOICE_VIEW, $company, $branch);
        $canBroker = $capabilities->allowsRead($company, CompanyCapabilities::BROKER_INVOICES)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_INVOICE_VIEW, $company, $branch);
        $canPartload = $capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_INVOICES)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::INVOICE_VIEW, $company, $branch);

        if (! $canOwnFleet && ! $canBroker && ! $canPartload) {
            return null;
        }

        $today = CompanyBusinessClock::now($company)->startOfDay();
        $todayStr = $today->toDateString();
        $next7Str = $today->addDays(7)->toDateString();

        $openInvoices = BrokerInvoice::query()
            ->with('billingCustomer:id,name')
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->where('status', '!=', BrokerInvoiceStatus::Cancelled->value)
            ->where('payment_status', '!=', BrokerInvoicePaymentStatus::Paid->value)
            ->where('balance_due', '>', 0)
            ->get(['id', 'billing_customer_party_id', 'invoice_date', 'due_date', 'created_at', 'balance_due']);

        $buckets = [
            'not_due' => 0.0,
            'd1_30' => 0.0,
            'd31_60' => 0.0,
            'd61_90' => 0.0,
            'd90_plus' => 0.0,
        ];
        $upcomingCount = 0;
        $upcomingAmount = 0.0;
        $overdueByCustomer = [];

        foreach ($openInvoices as $inv) {
            $due = $inv->effectiveDueDate();
            $bal = (float) $inv->balance_due;
            if ($due === null || $due->gte($today)) {
                $buckets['not_due'] += $bal;
                if ($due !== null && $due->toDateString() >= $todayStr && $due->toDateString() <= $next7Str) {
                    $upcomingCount++;
                    $upcomingAmount += $bal;
                }
            } else {
                $daysOverdue = (int) $due->diffInDays($today);
                if ($daysOverdue <= 30) {
                    $buckets['d1_30'] += $bal;
                } elseif ($daysOverdue <= 60) {
                    $buckets['d31_60'] += $bal;
                } elseif ($daysOverdue <= 90) {
                    $buckets['d61_90'] += $bal;
                } else {
                    $buckets['d90_plus'] += $bal;
                }

                $custId = (string) $inv->billing_customer_party_id;
                $overdueByCustomer[$custId] ??= [
                    'name' => $inv->billingCustomer->name ?? 'Customer',
                    'amount' => 0.0,
                    'count' => 0,
                    'oldest_days' => 0,
                ];
                $overdueByCustomer[$custId]['amount'] += $bal;
                $overdueByCustomer[$custId]['count']++;
                if ($daysOverdue > $overdueByCustomer[$custId]['oldest_days']) {
                    $overdueByCustomer[$custId]['oldest_days'] = $daysOverdue;
                }
            }
        }

        usort($overdueByCustomer, static fn (array $a, array $b): int => $b['amount'] <=> $a['amount']);
        $topOverdue = array_map(static fn (array $c): array => [
            'name' => $c['name'],
            'amount' => round($c['amount'], 2),
            'count' => $c['count'],
            'oldest_days' => $c['oldest_days'],
        ], array_slice($overdueByCustomer, 0, 5));

        $invRows = BrokerInvoice::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->where('status', '!=', BrokerInvoiceStatus::Cancelled->value)
            ->whereDate('invoice_date', '>=', $trendStart)
            ->whereDate('invoice_date', '<=', $trendEnd)
            ->selectRaw('EXTRACT(YEAR FROM invoice_date) as yr, EXTRACT(MONTH FROM invoice_date) as mo, COALESCE(SUM(invoice_total), 0) as invoiced, COALESCE(SUM(amount_received), 0) as collected')
            ->groupByRaw('EXTRACT(YEAR FROM invoice_date), EXTRACT(MONTH FROM invoice_date)')
            ->get();

        $byYm = [];
        foreach ($invRows as $row) {
            $ym = sprintf('%04d-%02d', (int) $row->getAttribute('yr'), (int) $row->getAttribute('mo'));
            $byYm[$ym] = [
                'invoiced' => round((float) $row->getAttribute('invoiced'), 2),
                'collected' => round((float) $row->getAttribute('collected'), 2),
            ];
        }

        $invVsCollection = array_map(static fn (array $b): array => [
            'month' => $b['label'],
            'invoiced' => $byYm[$b['ym']]['invoiced'] ?? 0.0,
            'collected' => $byYm[$b['ym']]['collected'] ?? 0.0,
        ], $monthBuckets);

        return [
            'ageing' => [
                ['bucket' => 'Not Due', 'amount' => round($buckets['not_due'], 2)],
                ['bucket' => '1–30 d', 'amount' => round($buckets['d1_30'], 2)],
                ['bucket' => '31–60 d', 'amount' => round($buckets['d31_60'], 2)],
                ['bucket' => '61–90 d', 'amount' => round($buckets['d61_90'], 2)],
                ['bucket' => '90+ d', 'amount' => round($buckets['d90_plus'], 2)],
            ],
            'top_overdue_customers' => $topOverdue,
            'upcoming_collections' => [
                'count' => $upcomingCount,
                'amount' => round($upcomingAmount, 2),
            ],
            'invoice_vs_collection' => $invVsCollection,
        ];
    }

    /**
     * Reuse OwnFleetTripReportService::vehicleUtilization() for eligible vehicle-days & idle vehicles.
     *
     * @return array<string, mixed>
     */
    private function fleetUtilizationAnalytics(
        Company $company,
        Branch $branch,
        string $fromDate,
        string $toDate,
        bool $maySeeFreight,
    ): array {
        $report = $this->ownFleetReports()->build(
            $company,
            $branch,
            'vehicle_utilization',
            ['from_date' => $fromDate, 'to_date' => $toDate],
            $maySeeFreight,
            perPage: 10,
            page: 1,
        );

        return [
            'cards' => $report['summary']['cards'] ?? [],
            'rows' => array_slice($report['rows'], 0, 5),
        ];
    }
}
