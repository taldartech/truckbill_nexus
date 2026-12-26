<?php

declare(strict_types=1);

namespace App\Domains\Company;

use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\Enums\LorryHireStatus;
use App\Domains\Broker\Invoice\Enums\BrokerInvoicePaymentStatus;
use App\Domains\Broker\LorryHire\LorryHireCalculationService;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\Partload\Enums\PartloadChallanStatus;
use App\Domains\Partload\Enums\PartloadInwardDisposition;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Capacity\CompanyCapacityService;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Entitlement\CoreModuleEntitlementResolver;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Domains\Subscription\Lifecycle\SubscriptionStatusEvaluator;
use App\Models\Branch;
use App\Models\BrokerInvoice;
use App\Models\BrokerInvoicePayment;
use App\Models\Company;
use App\Models\LorryHire;
use App\Models\LorryReceipt;
use App\Models\PartloadChallan;
use App\Models\PartloadInwardLine;
use App\Models\PartloadInwardRegister;
use App\Models\Trip;
use App\Models\TripExpense;
use App\Models\User;
use App\Models\Vehicle;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Support\Time\CompanyBusinessClock;
use App\Support\Workspace\SafeInternalRedirect;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Unified, read-only, subscription- and entitlement-aware calculation layer for all three
 * TruckBill Nexus dashboard scopes:
 *
 * - All Companies (`scope = 'all_companies'`)
 * - Selected Company (`scope = 'company'`)
 * - Branch (`scope = 'branch'`)
 *
 * Guarantees:
 * - Draft & cancelled invoices are excluded everywhere (only finalized `issued`/`paid`).
 * - Overdue status, counts, amounts, ageing buckets, and top-overdue lists all use `effectiveDueDate()`.
 * - Invoice & collection trends attribute collections to actual `payment_date` using `settledTotal()` semantics
 *   (`amount_received + tds_amount + deduction_amount`).
 * - `company_total === sum(branches) + unallocated` (where `unallocated` holds `branch_id IS NULL` records).
 * - Percentages (utilization, margin %, collection rate, avg mileage) are always recalculated from summed
 *   numerators and denominators — never averaged or summed across branches/companies.
 * - Cross-month LR/trip double-counting is prevented by assigning each LR to a single canonical trip/month.
 * - Financial honesty: OwnFleet exposes `trip_margin`, Broker exposes `hired_margin`, Partload exposes `null`.
 *   Unavailable metrics are always `null`, never `0`.
 * - SQL queries stay compatible with both MySQL and PostgreSQL.
 */
final class UnifiedDashboardService
{
    public const SCOPE_ALL_COMPANIES = 'all_companies';

    public const SCOPE_COMPANY = 'company';

    public const SCOPE_BRANCH = 'branch';

    public function __construct(
        private readonly ?CompanyCapabilityResolver $capabilities = null,
        private readonly ?CoreModuleEntitlementResolver $entitlements = null,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly LorryHireCalculationService $brokerCalculations = new LorryHireCalculationService,
        private readonly ?SubscriptionStatusEvaluator $subscriptions = null,
        private readonly ?CompanyCapacityService $capacity = null,
    ) {}

    private function capabilities(): CompanyCapabilityResolver
    {
        return $this->capabilities ?? app(CompanyCapabilityResolver::class);
    }

    private function entitlements(): CoreModuleEntitlementResolver
    {
        return $this->entitlements ?? app(CoreModuleEntitlementResolver::class);
    }

    private function subscriptions(): SubscriptionStatusEvaluator
    {
        return $this->subscriptions ?? app(SubscriptionStatusEvaluator::class);
    }

    private function capacity(): CompanyCapacityService
    {
        return $this->capacity ?? app(CompanyCapacityService::class);
    }

    /**
     * Resolve a period filter with a matching previous period of equal day length.
     *
     * @return array{key: string, label: string, from: string, to: string, previous_from: string, previous_to: string}
     */
    public function resolvePeriod(?Company $company, ?string $period, ?string $fromDate = null, ?string $toDate = null): array
    {
        $now = CompanyBusinessClock::now($company);
        $today = $now->toDateString();

        $base = match ($period) {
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

        $fromCarbon = CarbonImmutable::parse($base['from']);
        $toCarbon = CarbonImmutable::parse($base['to']);
        $days = max(1, (int) $fromCarbon->diffInDays($toCarbon) + 1);

        $previousTo = $fromCarbon->subDay();
        $previousFrom = $previousTo->subDays($days - 1);

        return [
            ...$base,
            'previous_from' => $previousFrom->toDateString(),
            'previous_to' => $previousTo->toDateString(),
        ];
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
     * @return list<array{ym: string, label: string}>
     */
    public function monthBuckets(CarbonImmutable $now, int $months = 6): array
    {
        $buckets = [];
        for ($i = $months - 1; $i >= 0; $i--) {
            $m = $now->subMonthsNoOverflow($i);
            $buckets[] = [
                'ym' => $m->format('Y-m'),
                'label' => $m->format('M y'),
            ];
        }

        return $buckets;
    }

    /**
     * Resolve entitled invoice workflow contexts for a company (and optionally branch + actor permissions).
     *
     * @return array{
     *     contexts: list<string>,
     *     can_ownfleet: bool,
     *     can_broker: bool,
     *     can_partload: bool,
     *     has_any: bool
     * }
     */
    public function entitledInvoiceContexts(Company $company, ?Branch $branch = null, ?User $actor = null): array
    {
        $capabilities = $this->capabilities();

        $canOwnFleet = $capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_INVOICES);
        $canBroker = $capabilities->allowsRead($company, CompanyCapabilities::BROKER_INVOICES);
        $canPartload = $capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_INVOICES);

        if ($actor !== null && $branch !== null) {
            $canOwnFleet = $canOwnFleet && $this->authorizer->allowsCustomer($actor, PermissionCodes::INVOICE_VIEW, $company, $branch);
            $canBroker = $canBroker && $this->authorizer->allowsCustomer($actor, PermissionCodes::BROKER_INVOICE_VIEW, $company, $branch);
            $canPartload = $canPartload && $this->authorizer->allowsCustomer($actor, PermissionCodes::INVOICE_VIEW, $company, $branch);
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

        return [
            'contexts' => $contexts,
            'can_ownfleet' => $canOwnFleet,
            'can_broker' => $canBroker,
            'can_partload' => $canPartload,
            'has_any' => $canOwnFleet || $canBroker || $canPartload,
        ];
    }

    /**
     * Finalized (non-draft, non-cancelled, non-deleted) invoice statuses.
     *
     * @return list<string>
     */
    public static function finalizedInvoiceStatuses(): array
    {
        return [
            BrokerInvoiceStatus::Issued->value,
            BrokerInvoiceStatus::Paid->value,
        ];
    }

    /**
     * @param  Builder<BrokerInvoice>  $query
     * @return Builder<BrokerInvoice>
     */
    public function applyFinalizedInvoiceScope(Builder $query, string $table = 'broker_invoices'): Builder
    {
        return $query
            ->whereNull("{$table}.deleted_at")
            ->whereIn("{$table}.status", self::finalizedInvoiceStatuses());
    }

    /**
     * Scope a BrokerInvoice query to entitled workflow contexts (+ custom_invoice_type for Broker).
     *
     * @param  Builder<BrokerInvoice>  $query
     * @param  array{contexts: list<string>, can_ownfleet: bool, can_broker: bool, can_partload: bool, has_any: bool}  $invoiceScope
     * @return Builder<BrokerInvoice>
     */
    public function applyEntitledInvoiceContextScope(
        Builder $query,
        string $companyId,
        array $invoiceScope,
        string $table = 'broker_invoices',
    ): Builder {
        if (! $invoiceScope['has_any']) {
            return $query->whereRaw('1 = 0');
        }

        $contexts = $invoiceScope['contexts'];
        $canBroker = $invoiceScope['can_broker'];

        return $query->where(function (Builder $q) use ($companyId, $contexts, $canBroker, $table): void {
            if ($contexts !== []) {
                $lrIdsSub = LorryReceipt::query()
                    ->where('company_id', $companyId)
                    ->whereIn('workflow_context', $contexts)
                    ->select('id');

                $q->whereIn("{$table}.lorry_receipt_id", $lrIdsSub)
                    ->orWhereHas('lines.lorryReceipt', fn (Builder $lr) => $lr->whereIn('workflow_context', $contexts));
            }
            if ($canBroker) {
                $q->orWhereNotNull("{$table}.custom_invoice_type");
            }
        });
    }

    /**
     * Compute live receivables KPIs + 5-bucket ageing + top overdue customers using `effectiveDueDate()`.
     * Guaranteed: KPIs === ageing sum === overdue customer breakdown.
     *
     * @return array{
     *     total_outstanding: string,
     *     open_count: int,
     *     overdue_count: int,
     *     overdue_amount: string,
     *     due_today_count: int,
     *     due_today_amount: string,
     *     upcoming_collections: array{count: int, amount: float},
     *     ageing: list<array{bucket: string, amount: float}>,
     *     top_overdue_customers: list<array{name: string, amount: float, count: int, oldest_days: int}>
     * }|null
     */
    public function receivablesSummary(
        Company $company,
        ?Branch $branch = null,
        ?User $actor = null,
        bool $onlyUnallocated = false,
        ?array $preResolvedScope = null,
    ): ?array {
        $invoiceScope = $preResolvedScope ?? $this->entitledInvoiceContexts($company, $branch, $actor);
        if (! $invoiceScope['has_any']) {
            return null;
        }

        $today = CompanyBusinessClock::now($company)->startOfDay();
        $todayStr = $today->toDateString();
        $next7Str = $today->addDays(7)->toDateString();

        $query = BrokerInvoice::query()
            ->with('billingCustomer:id,name')
            ->where('company_id', $company->id)
            ->where('payment_status', '!=', BrokerInvoicePaymentStatus::Paid->value)
            ->where('balance_due', '>', 0);

        $this->applyFinalizedInvoiceScope($query);
        $this->applyEntitledInvoiceContextScope($query, (string) $company->id, $invoiceScope);

        if ($onlyUnallocated) {
            $query->whereNull('branch_id');
        } elseif ($branch !== null) {
            $query->where('branch_id', $branch->id);
        }

        $openInvoices = $query->get([
            'id',
            'billing_customer_party_id',
            'branch_id',
            'invoice_date',
            'due_date',
            'created_at',
            'balance_due',
        ]);

        return $this->aggregateOpenInvoices($openInvoices, $today, $todayStr, $next7Str);
    }

    /**
     * @param  Collection<int, BrokerInvoice>  $openInvoices
     * @return array{
     *     total_outstanding: string,
     *     open_count: int,
     *     overdue_count: int,
     *     overdue_amount: string,
     *     due_today_count: int,
     *     due_today_amount: string,
     *     upcoming_collections: array{count: int, amount: float},
     *     ageing: list<array{bucket: string, amount: float}>,
     *     top_overdue_customers: list<array{name: string, amount: float, count: int, oldest_days: int}>
     * }
     */
    private function aggregateOpenInvoices(
        Collection $openInvoices,
        CarbonImmutable $today,
        string $todayStr,
        string $next7Str,
    ): array {
        $totalOutstanding = 0.0;
        $openCount = 0;
        $overdueCount = 0;
        $overdueAmount = 0.0;
        $dueTodayCount = 0;
        $dueTodayAmount = 0.0;
        $upcomingCount = 0;
        $upcomingAmount = 0.0;

        $buckets = [
            'not_due' => 0.0,
            'd1_30' => 0.0,
            'd31_60' => 0.0,
            'd61_90' => 0.0,
            'd90_plus' => 0.0,
        ];
        $overdueByCustomer = [];

        foreach ($openInvoices as $inv) {
            $bal = max(0.0, (float) $inv->balance_due);
            if ($bal <= 0.0) {
                continue;
            }

            $openCount++;
            $totalOutstanding += $bal;
            $due = $inv->effectiveDueDate();

            if ($due === null || $due->gte($today)) {
                $buckets['not_due'] += $bal;
                if ($due !== null) {
                    $dueStr = $due->toDateString();
                    if ($dueStr === $todayStr) {
                        $dueTodayCount++;
                        $dueTodayAmount += $bal;
                    }
                    if ($dueStr >= $todayStr && $dueStr <= $next7Str) {
                        $upcomingCount++;
                        $upcomingAmount += $bal;
                    }
                }
            } else {
                $overdueCount++;
                $overdueAmount += $bal;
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

                $custId = (string) ($inv->billing_customer_party_id ?? 'unknown');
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

        return [
            'total_outstanding' => number_format($totalOutstanding, 2, '.', ''),
            'open_count' => $openCount,
            'overdue_count' => $overdueCount,
            'overdue_amount' => number_format($overdueAmount, 2, '.', ''),
            'due_today_count' => $dueTodayCount,
            'due_today_amount' => number_format($dueTodayAmount, 2, '.', ''),
            'upcoming_collections' => [
                'count' => $upcomingCount,
                'amount' => round($upcomingAmount, 2),
            ],
            'ageing' => [
                ['bucket' => 'Not Due', 'amount' => round($buckets['not_due'], 2)],
                ['bucket' => '1–30 d', 'amount' => round($buckets['d1_30'], 2)],
                ['bucket' => '31–60 d', 'amount' => round($buckets['d31_60'], 2)],
                ['bucket' => '61–90 d', 'amount' => round($buckets['d61_90'], 2)],
                ['bucket' => '90+ d', 'amount' => round($buckets['d90_plus'], 2)],
            ],
            'top_overdue_customers' => $topOverdue,
        ];
    }

    /**
     * Period invoiced (by `invoice_date`) and collected (by actual `payment_date`, including TDS + deductions).
     *
     * @return array{invoiced: string, collected: string, invoice_count: int, collection_rate: float|null}|null
     */
    public function periodBillingTotals(
        Company $company,
        ?Branch $branch,
        ?User $actor,
        string $fromDate,
        string $toDate,
        bool $onlyUnallocated = false,
        ?array $preResolvedScope = null,
    ): ?array {
        $invoiceScope = $preResolvedScope ?? $this->entitledInvoiceContexts($company, $branch, $actor);
        if (! $invoiceScope['has_any']) {
            return null;
        }

        $invQuery = BrokerInvoice::query()
            ->where('company_id', $company->id)
            ->whereDate('invoice_date', '>=', $fromDate)
            ->whereDate('invoice_date', '<=', $toDate);
        $this->applyFinalizedInvoiceScope($invQuery);
        $this->applyEntitledInvoiceContextScope($invQuery, (string) $company->id, $invoiceScope);

        if ($onlyUnallocated) {
            $invQuery->whereNull('branch_id');
        } elseif ($branch !== null) {
            $invQuery->where('branch_id', $branch->id);
        }

        $invAgg = $invQuery
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(invoice_total), 0) as invoiced')
            ->first();

        $invoicedFloat = (float) ($invAgg->invoiced ?? 0);
        $invoiceCount = (int) ($invAgg->cnt ?? 0);

        $payQuery = BrokerInvoicePayment::query()
            ->join('broker_invoices', 'broker_invoices.id', '=', 'broker_invoice_payments.broker_invoice_id')
            ->where('broker_invoice_payments.company_id', $company->id)
            ->whereNull('broker_invoice_payments.deleted_at')
            ->where('broker_invoices.company_id', $company->id)
            ->whereNull('broker_invoices.deleted_at')
            ->whereIn('broker_invoices.status', self::finalizedInvoiceStatuses())
            ->whereDate('broker_invoice_payments.payment_date', '>=', $fromDate)
            ->whereDate('broker_invoice_payments.payment_date', '<=', $toDate);

        if ($onlyUnallocated) {
            $payQuery->whereNull('broker_invoices.branch_id');
        } elseif ($branch !== null) {
            $payQuery->where('broker_invoices.branch_id', $branch->id);
        }

        // Apply the same entitled invoice context scope via subquery on broker_invoice_id
        $entitledIdsSub = BrokerInvoice::query()
            ->where('company_id', $company->id)
            ->select('id');
        $this->applyFinalizedInvoiceScope($entitledIdsSub);
        $this->applyEntitledInvoiceContextScope($entitledIdsSub, (string) $company->id, $invoiceScope);
        $payQuery->whereIn('broker_invoice_payments.broker_invoice_id', $entitledIdsSub);

        $collectedFloat = (float) ($payQuery
            ->selectRaw('COALESCE(SUM(broker_invoice_payments.amount_received + COALESCE(broker_invoice_payments.tds_amount, 0) + COALESCE(broker_invoice_payments.deduction_amount, 0)), 0) as collected')
            ->value('collected') ?? 0);

        $collectionRate = $invoicedFloat > 0.0
            ? round(($collectedFloat / $invoicedFloat) * 100, 1)
            : null;

        return [
            'invoiced' => number_format($invoicedFloat, 2, '.', ''),
            'collected' => number_format($collectedFloat, 2, '.', ''),
            'invoice_count' => $invoiceCount,
            'collection_rate' => $collectionRate,
        ];
    }

    /**
     * 6-month Invoice vs Collection trend:
     * - `invoiced`: finalized invoices grouped by `invoice_date`.
     * - `collected`: payments grouped by actual `payment_date` (`amount_received + tds_amount + deduction_amount`).
     *
     * @param  list<array{ym: string, label: string}>  $monthBuckets
     * @return list<array{month: string, invoiced: float, collected: float}>|null
     */
    public function invoiceVsCollectionTrend(
        Company $company,
        ?Branch $branch,
        ?User $actor,
        array $monthBuckets,
        string $trendStart,
        string $trendEnd,
        ?array $preResolvedScope = null,
    ): ?array {
        $invoiceScope = $preResolvedScope ?? $this->entitledInvoiceContexts($company, $branch, $actor);
        if (! $invoiceScope['has_any']) {
            return null;
        }

        $invQuery = BrokerInvoice::query()
            ->where('company_id', $company->id)
            ->whereDate('invoice_date', '>=', $trendStart)
            ->whereDate('invoice_date', '<=', $trendEnd);
        $this->applyFinalizedInvoiceScope($invQuery);
        $this->applyEntitledInvoiceContextScope($invQuery, (string) $company->id, $invoiceScope);

        if ($branch !== null) {
            $invQuery->where('branch_id', $branch->id);
        }

        $invRows = $invQuery
            ->selectRaw('EXTRACT(YEAR FROM invoice_date) as yr, EXTRACT(MONTH FROM invoice_date) as mo, COALESCE(SUM(invoice_total), 0) as invoiced')
            ->groupByRaw('EXTRACT(YEAR FROM invoice_date), EXTRACT(MONTH FROM invoice_date)')
            ->get();

        $invoicedByYm = [];
        foreach ($invRows as $row) {
            $ym = sprintf('%04d-%02d', (int) $row->getAttribute('yr'), (int) $row->getAttribute('mo'));
            $invoicedByYm[$ym] = round((float) $row->getAttribute('invoiced'), 2);
        }

        $entitledIdsSub = BrokerInvoice::query()
            ->where('company_id', $company->id)
            ->select('id');
        $this->applyFinalizedInvoiceScope($entitledIdsSub);
        $this->applyEntitledInvoiceContextScope($entitledIdsSub, (string) $company->id, $invoiceScope);

        $payQuery = BrokerInvoicePayment::query()
            ->join('broker_invoices', 'broker_invoices.id', '=', 'broker_invoice_payments.broker_invoice_id')
            ->where('broker_invoice_payments.company_id', $company->id)
            ->whereNull('broker_invoice_payments.deleted_at')
            ->where('broker_invoices.company_id', $company->id)
            ->whereNull('broker_invoices.deleted_at')
            ->whereIn('broker_invoices.status', self::finalizedInvoiceStatuses())
            ->whereIn('broker_invoice_payments.broker_invoice_id', $entitledIdsSub)
            ->whereDate('broker_invoice_payments.payment_date', '>=', $trendStart)
            ->whereDate('broker_invoice_payments.payment_date', '<=', $trendEnd);

        if ($branch !== null) {
            $payQuery->where('broker_invoices.branch_id', $branch->id);
        }

        $payRows = $payQuery
            ->selectRaw('EXTRACT(YEAR FROM broker_invoice_payments.payment_date) as yr, EXTRACT(MONTH FROM broker_invoice_payments.payment_date) as mo, COALESCE(SUM(broker_invoice_payments.amount_received + COALESCE(broker_invoice_payments.tds_amount, 0) + COALESCE(broker_invoice_payments.deduction_amount, 0)), 0) as collected')
            ->groupByRaw('EXTRACT(YEAR FROM broker_invoice_payments.payment_date), EXTRACT(MONTH FROM broker_invoice_payments.payment_date)')
            ->get();

        $collectedByYm = [];
        foreach ($payRows as $row) {
            $ym = sprintf('%04d-%02d', (int) $row->getAttribute('yr'), (int) $row->getAttribute('mo'));
            $collectedByYm[$ym] = round((float) $row->getAttribute('collected'), 2);
        }

        return array_map(static fn (array $b): array => [
            'month' => $b['label'],
            'invoiced' => $invoicedByYm[$b['ym']] ?? 0.0,
            'collected' => $collectedByYm[$b['ym']] ?? 0.0,
        ], $monthBuckets);
    }

    /**
     * OwnFleet period financials (Trip Margin = Freight − Trip Expenses, never claimed as Net Profit).
     *
     * @return array{
     *     trip_count: int,
     *     freight: string,
     *     expenses: string,
     *     trip_margin: string,
     *     profit: string,
     *     profit_label: string,
     *     diesel_litres: string,
     *     total_distance_km: string,
     *     avg_mileage: string
     * }
     */
    public function ownFleetPeriodFinancials(
        Company $company,
        ?Branch $branch,
        string $fromDate,
        string $toDate,
        bool $onlyUnallocated = false,
    ): array {
        $fromBound = CarbonImmutable::parse($fromDate)->startOfDay();
        $toBound = CarbonImmutable::parse($toDate)->endOfDay();

        $tripQuery = Trip::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->where('status', '!=', TripStatus::Cancelled->value)
            ->whereBetween('start_at', [$fromBound, $toBound]);

        if ($onlyUnallocated) {
            $tripQuery->whereNull('branch_id');
        } elseif ($branch !== null) {
            $tripQuery->where('branch_id', $branch->id);
        }

        $tripAgg = (clone $tripQuery)
            ->selectRaw('COUNT(*) as trip_count, COALESCE(SUM(COALESCE(trip_distance, expected_distance, 0)), 0) as total_km')
            ->first();

        $tripCount = (int) ($tripAgg->trip_count ?? 0);
        if ($tripCount === 0) {
            return [
                'trip_count' => 0,
                'freight' => '0.00',
                'expenses' => '0.00',
                'trip_margin' => '0.00',
                'profit' => '0.00',
                'profit_label' => 'Trip Margin',
                'diesel_litres' => '0.00',
                'total_distance_km' => '0.0',
                'avg_mileage' => '0.00',
            ];
        }

        $matchingTripsSub = (clone $tripQuery)->select('id');
        $matchingPrimaryLrsSub = (clone $tripQuery)->whereNotNull('lorry_receipt_id')->select('lorry_receipt_id');

        $freightRow = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->where('status', '!=', LrStatus::Cancelled->value)
            ->where(function (Builder $query) use ($matchingTripsSub, $matchingPrimaryLrsSub): void {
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
        $tripMargin = bcsub($freight, $expenses, 2);
        $dieselLitresFloat = (float) ($expenseRow->diesel_litres ?? 0);
        $totalKmFloat = (float) ($tripAgg->total_km ?? 0);
        $avgMileage = $dieselLitresFloat > 0 ? number_format($totalKmFloat / $dieselLitresFloat, 2, '.', '') : '0.00';

        return [
            'trip_count' => $tripCount,
            'freight' => $freight,
            'expenses' => $expenses,
            'trip_margin' => $tripMargin,
            'profit' => $tripMargin,
            'profit_label' => 'Trip Margin',
            'diesel_litres' => number_format($dieselLitresFloat, 2, '.', ''),
            'total_distance_km' => number_format($totalKmFloat, 1, '.', ''),
            'avg_mileage' => $avgMileage,
        ];
    }

    /**
     * OwnFleet monthly freight by LR deduplicated across ALL trips so an LR linked to
     * multiple trips in different months is counted EXACTLY ONCE in its canonical month.
     *
     * Canonical trip priority: `lorry_receipts.trip_id` first, else earliest `trips.start_at`.
     *
     * @return array<string, float> map of `Y-m` => total freight
     */
    public function ownFleetDeduplicatedFreightByMonth(
        Company $company,
        ?Branch $branch,
        CarbonImmutable $fromBound,
        CarbonImmutable $toBound,
    ): array {
        $query = LorryReceipt::query()
            ->join('trips', function ($join): void {
                $join->on('trips.lorry_receipt_id', '=', 'lorry_receipts.id')
                    ->orOn('lorry_receipts.trip_id', '=', 'trips.id');
            })
            ->where('lorry_receipts.company_id', $company->id)
            ->whereNull('lorry_receipts.deleted_at')
            ->where('lorry_receipts.status', '!=', LrStatus::Cancelled->value)
            ->where('trips.company_id', $company->id)
            ->whereNull('trips.deleted_at')
            ->where('trips.status', '!=', TripStatus::Cancelled->value)
            ->whereBetween('trips.start_at', [$fromBound, $toBound]);

        if ($branch !== null) {
            $query->where('trips.branch_id', $branch->id);
        }

        $rows = $query
            ->select([
                'lorry_receipts.id as lr_id',
                'lorry_receipts.trip_id as lr_trip_id',
                'lorry_receipts.freight_total',
                'lorry_receipts.additional_charges_total',
                'trips.id as trip_id',
                'trips.start_at as trip_start_at',
            ])
            ->get();

        // Deduplicate by lr_id: prefer matching lr.trip_id, else earliest trip.start_at
        $canonicalByLr = [];
        foreach ($rows as $row) {
            $lrId = (string) $row->getAttribute('lr_id');
            $isPrimary = $row->getAttribute('lr_trip_id') !== null
                && (string) $row->getAttribute('lr_trip_id') === (string) $row->getAttribute('trip_id');
            $startAt = (string) $row->getAttribute('trip_start_at');
            $amt = (float) $row->getAttribute('freight_total') + (float) ($row->getAttribute('additional_charges_total') ?? 0);

            if (! isset($canonicalByLr[$lrId])) {
                $canonicalByLr[$lrId] = ['is_primary' => $isPrimary, 'start_at' => $startAt, 'amt' => $amt];
            } elseif ($isPrimary && ! $canonicalByLr[$lrId]['is_primary']) {
                $canonicalByLr[$lrId] = ['is_primary' => true, 'start_at' => $startAt, 'amt' => $amt];
            } elseif ($isPrimary === $canonicalByLr[$lrId]['is_primary'] && $startAt < $canonicalByLr[$lrId]['start_at']) {
                $canonicalByLr[$lrId] = ['is_primary' => $isPrimary, 'start_at' => $startAt, 'amt' => $amt];
            }
        }

        $freightByYm = [];
        foreach ($canonicalByLr as $entry) {
            $ym = CarbonImmutable::parse($entry['start_at'])->format('Y-m');
            $freightByYm[$ym] = ($freightByYm[$ym] ?? 0.0) + $entry['amt'];
        }

        return $freightByYm;
    }

    /**
     * Broker period financials (Hired Margin = hired customer freight − lorry hire gross payable).
     * Respects `lorry_hire_voucher` add-on entitlement: hire metrics are `null` if not entitled.
     *
     * @return array{
     *     lr_count: int,
     *     hired_lr_count: int|null,
     *     customer_freight: string,
     *     hired_customer_freight: string|null,
     *     lorry_hire_cost: string|null,
     *     hired_margin: string|null,
     *     profit: string|null,
     *     profit_label: string,
     *     transporter_outstanding: string|null
     * }
     */
    public function brokerPeriodFinancials(
        Company $company,
        ?Branch $branch,
        string $fromDate,
        string $toDate,
        bool $onlyUnallocated = false,
        ?bool $canReadLorryHire = null,
    ): array {
        $hasLorryHire = $canReadLorryHire ?? $this->capabilities()->allowsRead($company, CompanyCapabilities::BROKER_LORRY_HIRE);

        $lrQuery = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('workflow_context', LrWorkflowContext::Broker->value)
            ->where('status', '!=', LrStatus::Cancelled->value)
            ->whereNull('deleted_at')
            ->whereDate('lr_date', '>=', $fromDate)
            ->whereDate('lr_date', '<=', $toDate);

        if ($onlyUnallocated) {
            $lrQuery->whereNull('branch_id');
        } elseif ($branch !== null) {
            $lrQuery->where('branch_id', $branch->id);
        }

        $lrRow = $lrQuery
            ->selectRaw('COUNT(*) as lr_count, COALESCE(SUM(freight_total), 0) as total_freight')
            ->first();

        if (! $hasLorryHire) {
            return [
                'lr_count' => (int) ($lrRow->lr_count ?? 0),
                'hired_lr_count' => null,
                'customer_freight' => number_format((float) ($lrRow->total_freight ?? 0), 2, '.', ''),
                'hired_customer_freight' => null,
                'lorry_hire_cost' => null,
                'hired_margin' => null,
                'profit' => null,
                'profit_label' => 'Hired Margin (Add-on required)',
                'transporter_outstanding' => null,
            ];
        }

        $hiresQuery = LorryHire::query()
            ->join('lorry_receipts', 'lorry_receipts.id', '=', 'lorry_hires.lorry_receipt_id')
            ->where('lorry_hires.company_id', $company->id)
            ->where('lorry_hires.status', '!=', LorryHireStatus::Cancelled->value)
            ->whereNull('lorry_hires.deleted_at')
            ->where('lorry_receipts.company_id', $company->id)
            ->where('lorry_receipts.workflow_context', LrWorkflowContext::Broker->value)
            ->where('lorry_receipts.status', '!=', LrStatus::Cancelled->value)
            ->whereNull('lorry_receipts.deleted_at')
            ->whereDate('lorry_receipts.lr_date', '>=', $fromDate)
            ->whereDate('lorry_receipts.lr_date', '<=', $toDate);

        if ($onlyUnallocated) {
            $hiresQuery->whereNull('lorry_hires.branch_id');
        } elseif ($branch !== null) {
            $hiresQuery->where('lorry_hires.branch_id', $branch->id)
                ->where('lorry_receipts.branch_id', $branch->id);
        }

        $hiresInPeriod = $hiresQuery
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

        $openHiresQuery = LorryHire::query()
            ->where('company_id', $company->id)
            ->where('status', '!=', LorryHireStatus::Cancelled->value)
            ->whereNull('deleted_at');

        if ($onlyUnallocated) {
            $openHiresQuery->whereNull('branch_id');
        } elseif ($branch !== null) {
            $openHiresQuery->where('branch_id', $branch->id);
        }

        $openHires = $openHiresQuery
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

        $hiredMargin = bcsub($hiredCustomerFreight, $totalLorryHireCost, 2);

        return [
            'lr_count' => (int) ($lrRow->lr_count ?? 0),
            'hired_lr_count' => $hiresInPeriod->count(),
            'customer_freight' => number_format((float) ($lrRow->total_freight ?? 0), 2, '.', ''),
            'hired_customer_freight' => $hiredCustomerFreight,
            'lorry_hire_cost' => $totalLorryHireCost,
            'hired_margin' => $hiredMargin,
            'profit' => $hiredMargin,
            'profit_label' => 'Hired Margin',
            'transporter_outstanding' => $transporterOutstanding,
        ];
    }

    /**
     * Partload period operational & freight summary. Profit is explicitly `null` (requires GL/accounting ledger).
     *
     * @return array{
     *     bilty_count: int,
     *     freight: string,
     *     challan_count: int|null,
     *     inward_count: int,
     *     inward_forward_count: int,
     *     inward_delivery_count: int,
     *     profit: null,
     *     profit_label: string
     * }
     */
    public function partloadPeriodSummary(
        Company $company,
        ?Branch $branch,
        string $fromDate,
        string $toDate,
        bool $onlyUnallocated = false,
        ?bool $canReadChallans = null,
    ): array {
        $hasChallans = $canReadChallans ?? $this->capabilities()->allowsRead($company, CompanyCapabilities::PARTLOAD_CHALLANS);

        $lrQuery = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('workflow_context', LrWorkflowContext::Partload->value)
            ->where('status', '!=', LrStatus::Cancelled->value)
            ->whereNull('deleted_at')
            ->whereDate('lr_date', '>=', $fromDate)
            ->whereDate('lr_date', '<=', $toDate);

        if ($onlyUnallocated) {
            $lrQuery->whereNull('branch_id');
        } elseif ($branch !== null) {
            $lrQuery->where('branch_id', $branch->id);
        }

        $lrRow = $lrQuery
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(freight_total + COALESCE(additional_charges_total, 0)), 0) as total_freight')
            ->first();

        $challanCount = null;
        if ($hasChallans) {
            $challanQuery = PartloadChallan::query()
                ->where('company_id', $company->id)
                ->where('status', '!=', PartloadChallanStatus::Cancelled->value)
                ->whereNull('deleted_at')
                ->whereDate('challan_date', '>=', $fromDate)
                ->whereDate('challan_date', '<=', $toDate);

            if ($onlyUnallocated) {
                $challanQuery->whereNull('branch_id');
            } elseif ($branch !== null) {
                $challanQuery->where('branch_id', $branch->id);
            }

            $challanCount = $challanQuery->count();
        }

        $inwardQuery = PartloadInwardRegister::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->whereDate('inward_date', '>=', $fromDate)
            ->whereDate('inward_date', '<=', $toDate);

        if ($onlyUnallocated) {
            $inwardQuery->whereNull('branch_id');
        } elseif ($branch !== null) {
            $inwardQuery->where('branch_id', $branch->id);
        }

        $inwardLineBase = PartloadInwardLine::query()
            ->join('partload_inward_registers', 'partload_inward_registers.id', '=', 'partload_inward_lines.partload_inward_register_id')
            ->where('partload_inward_lines.company_id', $company->id)
            ->whereNull('partload_inward_lines.deleted_at')
            ->where('partload_inward_registers.company_id', $company->id)
            ->whereNull('partload_inward_registers.deleted_at')
            ->whereDate('partload_inward_registers.inward_date', '>=', $fromDate)
            ->whereDate('partload_inward_registers.inward_date', '<=', $toDate);

        if ($onlyUnallocated) {
            $inwardLineBase->whereNull('partload_inward_registers.branch_id');
        } elseif ($branch !== null) {
            $inwardLineBase->where('partload_inward_registers.branch_id', $branch->id);
        }

        $inwardForwardCount = (clone $inwardLineBase)
            ->where('partload_inward_lines.disposition', PartloadInwardDisposition::Forward->value)
            ->count();
        $inwardDeliveryCount = (clone $inwardLineBase)
            ->where('partload_inward_lines.disposition', PartloadInwardDisposition::Delivery->value)
            ->count();

        return [
            'bilty_count' => (int) ($lrRow->cnt ?? 0),
            'freight' => number_format((float) ($lrRow->total_freight ?? 0), 2, '.', ''),
            'challan_count' => $challanCount,
            'inward_count' => $inwardQuery->count(),
            'inward_forward_count' => $inwardForwardCount,
            'inward_delivery_count' => $inwardDeliveryCount,
            'profit' => null,
            'profit_label' => 'Unavailable (Requires Accounting)',
        ];
    }

    /**
     * Build the full Selected Company dashboard payload (`scope = 'company'`).
     *
     * Guarantees `company_total === sum(branches) + unallocated` across all additive metrics.
     *
     * @param  array{key: string, label: string, from: string, to: string, previous_from: string, previous_to: string}  $period
     * @return array<string, mixed>
     */
    public function forCompany(Company $company, User $owner, array $period): array
    {
        $capabilities = $this->capabilities();
        $modules = array_map(
            static fn (SubscriptionModule $m): string => $m->value,
            $this->entitlements()->historicalModules($company),
        );
        $hasOwnFleet = $capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_LR);
        $hasBroker = $capabilities->allowsRead($company, CompanyCapabilities::BROKER_LR);
        $hasBrokerHire = $capabilities->allowsRead($company, CompanyCapabilities::BROKER_LORRY_HIRE);
        $hasPartload = $capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_LR);
        $hasPartloadChallans = $capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_CHALLANS);
        $invoiceScope = $this->entitledInvoiceContexts($company);

        $from = $period['from'];
        $to = $period['to'];
        $prevFrom = $period['previous_from'];
        $prevTo = $period['previous_to'];

        $ownFleetCurrent = $hasOwnFleet ? $this->ownFleetPeriodFinancials($company, null, $from, $to) : null;
        $ownFleetPrevious = $hasOwnFleet ? $this->ownFleetPeriodFinancials($company, null, $prevFrom, $prevTo) : null;

        $brokerCurrent = $hasBroker ? $this->brokerPeriodFinancials($company, null, $from, $to, false, $hasBrokerHire) : null;
        $brokerPrevious = $hasBroker ? $this->brokerPeriodFinancials($company, null, $prevFrom, $prevTo, false, $hasBrokerHire) : null;

        $partloadCurrent = $hasPartload ? $this->partloadPeriodSummary($company, null, $from, $to, false, $hasPartloadChallans) : null;
        $partloadPrevious = $hasPartload ? $this->partloadPeriodSummary($company, null, $prevFrom, $prevTo, false, $hasPartloadChallans) : null;

        $billingCurrent = $this->periodBillingTotals($company, null, null, $from, $to, false, $invoiceScope);
        $billingPrevious = $this->periodBillingTotals($company, null, null, $prevFrom, $prevTo, false, $invoiceScope);
        $receivables = $this->receivablesSummary($company, null, null, false, $invoiceScope);

        $now = CompanyBusinessClock::now($company);
        $monthBuckets = $this->monthBuckets($now);
        $trendStart = $now->subMonthsNoOverflow(5)->startOfMonth()->toDateString();
        $trendEnd = $now->toDateString();
        $invoiceVsCollection = $this->invoiceVsCollectionTrend($company, null, null, $monthBuckets, $trendStart, $trendEnd, $invoiceScope);

        // Branch-wise breakdown + unallocated bucket so company_total === sum(branches) + unallocated
        $branches = Branch::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get();

        $branchSummaries = [];
        foreach ($branches as $branch) {
            $branchSummaries[] = $this->buildBranchBreakdownRow(
                $company,
                $branch,
                false,
                $from,
                $to,
                $hasOwnFleet,
                $hasBroker,
                $hasBrokerHire,
                $hasPartload,
                $hasPartloadChallans,
                $invoiceScope,
            );
        }

        $unallocatedRow = $this->buildBranchBreakdownRow(
            $company,
            null,
            true,
            $from,
            $to,
            $hasOwnFleet,
            $hasBroker,
            $hasBrokerHire,
            $hasPartload,
            $hasPartloadChallans,
            $invoiceScope,
        );

        $hasUnallocated = $unallocatedRow['lrs_in_period'] > 0
            || (float) ($unallocatedRow['customer_outstanding'] ?? 0) > 0
            || (float) ($unallocatedRow['invoiced'] ?? 0) > 0
            || (float) ($unallocatedRow['collected'] ?? 0) > 0
            || ($unallocatedRow['ownfleet_trips'] ?? 0) > 0
            || ($unallocatedRow['broker_hires'] ?? 0) > 0
            || ($unallocatedRow['partload_challans'] ?? 0) > 0;

        $totalLrs = $this->countCompanyLrs($company, null, $from, $to, false);
        $previousLrs = $this->countCompanyLrs($company, null, $prevFrom, $prevTo, false);

        $lifecycle = $this->subscriptions()->evaluate($company);
        $cap = $this->capacity()->evaluateBatch(collect([$company]))[(string) $company->id] ?? null;

        return [
            'scope' => self::SCOPE_COMPANY,
            'period' => $period,
            'company' => [
                'id' => (string) $company->id,
                'name' => $company->name,
                'status' => $company->isActive() ? 'Active' : 'Deactivated',
                'subscription_status' => $lifecycle['status']->value,
                'modules' => $modules,
                'has_invoices' => $invoiceScope['has_any'],
                'has_lorry_hire' => $hasBrokerHire,
                'has_partload_challans' => $hasPartloadChallans,
                'capacity' => $cap !== null ? [
                    'branches_used' => (int) $cap['used_branches'],
                    'branches_limit' => $cap['branches_unlimited'] ? null : $cap['branch_limit'],
                    'seats_used' => (int) $cap['used_billable_seats'],
                    'seats_limit' => $cap['seats_unlimited'] ? null : $cap['seat_limit'],
                ] : null,
            ],
            'kpis' => [
                'lrs_in_period' => $totalLrs,
                'lrs_previous' => $previousLrs,
                'invoiced' => $billingCurrent['invoiced'] ?? null,
                'invoiced_previous' => $billingPrevious['invoiced'] ?? null,
                'collected' => $billingCurrent['collected'] ?? null,
                'collected_previous' => $billingPrevious['collected'] ?? null,
                'collection_rate' => $billingCurrent['collection_rate'] ?? null,
                'customer_outstanding' => $receivables['total_outstanding'] ?? null,
                'open_invoices' => $receivables['open_count'] ?? null,
                'overdue_count' => $receivables['overdue_count'] ?? null,
                'overdue_amount' => $receivables['overdue_amount'] ?? null,
                'due_today_count' => $receivables['due_today_count'] ?? null,
                'due_today_amount' => $receivables['due_today_amount'] ?? null,
                'transporter_outstanding' => $brokerCurrent['transporter_outstanding'] ?? null,
            ],
            'modules' => [
                'ownfleet' => $hasOwnFleet ? [
                    'current' => $ownFleetCurrent,
                    'previous' => $ownFleetPrevious,
                ] : null,
                'broker' => $hasBroker ? [
                    'current' => $brokerCurrent,
                    'previous' => $brokerPrevious,
                ] : null,
                'partload' => $hasPartload ? [
                    'current' => $partloadCurrent,
                    'previous' => $partloadPrevious,
                ] : null,
            ],
            'profit_availability' => [
                'ownfleet_trip_margin' => $ownFleetCurrent['trip_margin'] ?? null,
                'broker_hired_margin' => $brokerCurrent['hired_margin'] ?? null,
                'partload_profit' => null,
                'consolidated_net_profit' => null,
            ],
            'receivables' => $receivables !== null ? [
                ...$receivables,
                'invoice_vs_collection' => $invoiceVsCollection,
            ] : null,
            'analytics' => $this->buildPortfolioAnalytics(collect([$company]), $period),
            'branches' => $branchSummaries,
            'unallocated' => $unallocatedRow,
            'has_unallocated' => $hasUnallocated,
            'links' => [
                'owner_home' => route('owner.home', absolute: false),
                'settings' => SafeInternalRedirect::route('owner.companies.settings', ['company' => $company]),
                'branches' => SafeInternalRedirect::route('owner.branches.all', ['company' => $company->id]),
                'users' => SafeInternalRedirect::route('owner.users.all', ['company' => $company->id]),
                'subscription' => SafeInternalRedirect::route('owner.companies.subscription', ['company' => $company]),
                'audit' => SafeInternalRedirect::route('owner.audit.all', ['company' => $company->id]),
            ],
        ];
    }

    /**
     * Build consolidated All Companies dashboard payload (`scope = 'all_companies'`).
     *
     * Each company uses its OWN `CompanyBusinessClock`, entitlements, and add-on flags.
     *
     * @param  Collection<int, Company>  $companies
     * @param  array{key: string, label: string, from: string|null, to: string|null}|null  $periodInput
     * @return array<string, mixed>
     */
    public function forAllCompanies(Collection $companies, User $owner, ?array $periodInput = null): array
    {
        $periodKey = $periodInput['key'] ?? 'this_month';
        $fromInput = $periodInput['from'] ?? null;
        $toInput = $periodInput['to'] ?? null;

        $referencePeriod = $this->resolvePeriod($companies->first(), $periodKey, $fromInput, $toInput);

        $totalLrs = 0;
        $totalLrsPrev = 0;
        $totalInvoiced = 0.0;
        $totalInvoicedPrev = 0.0;
        $totalCollected = 0.0;
        $totalCollectedPrev = 0.0;
        $anyInvoicesEntitled = false;

        $totalOutstanding = 0.0;
        $totalOpenInvoices = 0;
        $totalOverdueCount = 0;
        $totalOverdueAmount = 0.0;
        $totalDueTodayCount = 0;
        $totalDueTodayAmount = 0.0;
        $totalUpcomingCount = 0;
        $totalUpcomingAmount = 0.0;
        $ageingTotals = [
            'Not Due' => 0.0,
            '1–30 d' => 0.0,
            '31–60 d' => 0.0,
            '61–90 d' => 0.0,
            '90+ d' => 0.0,
        ];
        $allOverdueCustomers = [];

        $ownFleetTrips = 0;
        $ownFleetFreight = 0.0;
        $ownFleetExpenses = 0.0;
        $ownFleetKm = 0.0;
        $ownFleetDiesel = 0.0;
        $anyOwnFleet = false;

        $brokerLrs = 0;
        $brokerHiredLrs = 0;
        $brokerFreight = 0.0;
        $brokerHiredFreight = 0.0;
        $brokerHireCost = 0.0;
        $brokerTransporterOut = 0.0;
        $anyBroker = false;
        $anyBrokerHire = false;

        $partloadBilties = 0;
        $partloadChallans = 0;
        $partloadInwards = 0;
        $partloadInwardForward = 0;
        $partloadInwardDelivery = 0;
        $partloadFreight = 0.0;
        $anyPartload = false;
        $anyPartloadChallans = false;

        $perCompanyData = [];

        foreach ($companies as $company) {
            $cid = (string) $company->id;
            $companyPeriod = $this->resolvePeriod($company, $periodKey, $fromInput, $toInput);
            $cFrom = $companyPeriod['from'];
            $cTo = $companyPeriod['to'];
            $cPrevFrom = $companyPeriod['previous_from'];
            $cPrevTo = $companyPeriod['previous_to'];

            $capabilities = $this->capabilities();
            $modules = array_map(
                static fn (SubscriptionModule $m): string => $m->value,
                $this->entitlements()->historicalModules($company),
            );
            $hasOwnFleet = $capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_LR);
            $hasBroker = $capabilities->allowsRead($company, CompanyCapabilities::BROKER_LR);
            $hasBrokerHire = $capabilities->allowsRead($company, CompanyCapabilities::BROKER_LORRY_HIRE);
            $hasPartload = $capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_LR);
            $hasPartloadChallans = $capabilities->allowsRead($company, CompanyCapabilities::PARTLOAD_CHALLANS);
            $invoiceScope = $this->entitledInvoiceContexts($company);

            $cLrs = $this->countCompanyLrs($company, null, $cFrom, $cTo, false);
            $cLrsPrev = $this->countCompanyLrs($company, null, $cPrevFrom, $cPrevTo, false);
            $totalLrs += $cLrs;
            $totalLrsPrev += $cLrsPrev;

            $cBilling = $this->periodBillingTotals($company, null, null, $cFrom, $cTo, false, $invoiceScope);
            $cBillingPrev = $this->periodBillingTotals($company, null, null, $cPrevFrom, $cPrevTo, false, $invoiceScope);
            $cReceivables = $this->receivablesSummary($company, null, null, false, $invoiceScope);

            if ($invoiceScope['has_any']) {
                $anyInvoicesEntitled = true;
                $totalInvoiced += (float) ($cBilling['invoiced'] ?? 0);
                $totalInvoicedPrev += (float) ($cBillingPrev['invoiced'] ?? 0);
                $totalCollected += (float) ($cBilling['collected'] ?? 0);
                $totalCollectedPrev += (float) ($cBillingPrev['collected'] ?? 0);

                if ($cReceivables !== null) {
                    $totalOutstanding += (float) $cReceivables['total_outstanding'];
                    $totalOpenInvoices += $cReceivables['open_count'];
                    $totalOverdueCount += $cReceivables['overdue_count'];
                    $totalOverdueAmount += (float) $cReceivables['overdue_amount'];
                    $totalDueTodayCount += $cReceivables['due_today_count'];
                    $totalDueTodayAmount += (float) $cReceivables['due_today_amount'];
                    $totalUpcomingCount += $cReceivables['upcoming_collections']['count'];
                    $totalUpcomingAmount += $cReceivables['upcoming_collections']['amount'];

                    foreach ($cReceivables['ageing'] as $bucket) {
                        $ageingTotals[$bucket['bucket']] = ($ageingTotals[$bucket['bucket']] ?? 0.0) + $bucket['amount'];
                    }
                    foreach ($cReceivables['top_overdue_customers'] as $cust) {
                        $allOverdueCustomers[] = [
                            ...$cust,
                            'company_name' => $company->name,
                        ];
                    }
                }
            }

            $cOwnFleet = $hasOwnFleet ? $this->ownFleetPeriodFinancials($company, null, $cFrom, $cTo) : null;
            if ($cOwnFleet !== null) {
                $anyOwnFleet = true;
                $ownFleetTrips += $cOwnFleet['trip_count'];
                $ownFleetFreight += (float) $cOwnFleet['freight'];
                $ownFleetExpenses += (float) $cOwnFleet['expenses'];
                $ownFleetKm += (float) $cOwnFleet['total_distance_km'];
                $ownFleetDiesel += (float) $cOwnFleet['diesel_litres'];
            }

            $cBroker = $hasBroker ? $this->brokerPeriodFinancials($company, null, $cFrom, $cTo, false, $hasBrokerHire) : null;
            if ($cBroker !== null) {
                $anyBroker = true;
                $brokerLrs += $cBroker['lr_count'];
                $brokerFreight += (float) $cBroker['customer_freight'];
                if ($hasBrokerHire) {
                    $anyBrokerHire = true;
                    $brokerHiredLrs += (int) ($cBroker['hired_lr_count'] ?? 0);
                    $brokerHiredFreight += (float) ($cBroker['hired_customer_freight'] ?? 0);
                    $brokerHireCost += (float) ($cBroker['lorry_hire_cost'] ?? 0);
                    $brokerTransporterOut += (float) ($cBroker['transporter_outstanding'] ?? 0);
                }
            }

            $cPartload = $hasPartload ? $this->partloadPeriodSummary($company, null, $cFrom, $cTo, false, $hasPartloadChallans) : null;
            if ($cPartload !== null) {
                $anyPartload = true;
                $partloadBilties += $cPartload['bilty_count'];
                $partloadInwards += $cPartload['inward_count'];
                $partloadInwardForward += $cPartload['inward_forward_count'];
                $partloadInwardDelivery += $cPartload['inward_delivery_count'];
                $partloadFreight += (float) $cPartload['freight'];
                if ($hasPartloadChallans) {
                    $anyPartloadChallans = true;
                    $partloadChallans += (int) ($cPartload['challan_count'] ?? 0);
                }
            }

            // Per-branch summary + unallocated bucket for this company
            $branches = Branch::query()
                ->where('company_id', $company->id)
                ->whereNull('deleted_at')
                ->orderBy('name')
                ->get();

            $branchRows = [];
            foreach ($branches as $branch) {
                $bRow = $this->buildBranchBreakdownRow(
                    $company,
                    $branch,
                    false,
                    $cFrom,
                    $cTo,
                    $hasOwnFleet,
                    $hasBroker,
                    $hasBrokerHire,
                    $hasPartload,
                    $hasPartloadChallans,
                    $invoiceScope,
                );
                $branchRows[] = [
                    'id' => (string) $branch->id,
                    'name' => $branch->name,
                    'is_active' => $branch->deactivated_at === null,
                    'lrs_in_period' => $bRow['lrs_in_period'],
                    'customer_outstanding' => $bRow['customer_outstanding'] ?? '0.00',
                    'invoiced' => $bRow['invoiced'],
                    'collected' => $bRow['collected'],
                    'enter_url' => $branch->deactivated_at === null
                        ? route('workspace.context.branch', ['company' => $cid, 'branch' => $branch->id], absolute: false)
                        : null,
                ];
            }

            $unallocated = $this->buildBranchBreakdownRow(
                $company,
                null,
                true,
                $cFrom,
                $cTo,
                $hasOwnFleet,
                $hasBroker,
                $hasBrokerHire,
                $hasPartload,
                $hasPartloadChallans,
                $invoiceScope,
            );

            $perCompanyData[$cid] = [
                'modules' => $modules,
                'has_invoices' => $invoiceScope['has_any'],
                'has_lorry_hire' => $hasBrokerHire,
                'has_partload_challans' => $hasPartloadChallans,
                'period' => $companyPeriod,
                'lrs_in_period' => $cLrs,
                'ownfleet_trips' => $cOwnFleet['trip_count'] ?? null,
                'broker_hires' => ($hasBroker && $hasBrokerHire) ? ($cBroker['hired_lr_count'] ?? 0) : null,
                'partload_challans' => ($hasPartload && $hasPartloadChallans) ? ($cPartload['challan_count'] ?? 0) : null,
                'invoiced' => $cBilling['invoiced'] ?? null,
                'collected' => $cBilling['collected'] ?? null,
                'customer_outstanding' => $cReceivables['total_outstanding'] ?? null,
                'overdue_count' => $cReceivables['overdue_count'] ?? 0,
                'overdue_amount' => $cReceivables['overdue_amount'] ?? '0.00',
                'ownfleet_trip_margin' => $cOwnFleet['trip_margin'] ?? null,
                'broker_hired_margin' => ($hasBroker && $hasBrokerHire) ? ($cBroker['hired_margin'] ?? null) : null,
                'partload_profit' => null,
                'branches' => $branchRows,
                'unallocated' => $unallocated,
                'dashboard_url' => route('owner.companies.dashboard', ['company' => $cid], absolute: false),
            ];
        }

        usort($allOverdueCustomers, static fn (array $a, array $b): int => $b['amount'] <=> $a['amount']);

        $consolidatedCollectionRate = ($anyInvoicesEntitled && $totalInvoiced > 0.0)
            ? round(($totalCollected / $totalInvoiced) * 100, 1)
            : null;

        return [
            'scope' => self::SCOPE_ALL_COMPANIES,
            'period' => $referencePeriod,
            'kpis' => [
                'lrs_in_period' => $totalLrs,
                'lrs_previous' => $totalLrsPrev,
                'invoiced' => $anyInvoicesEntitled ? number_format($totalInvoiced, 2, '.', '') : null,
                'invoiced_previous' => $anyInvoicesEntitled ? number_format($totalInvoicedPrev, 2, '.', '') : null,
                'collected' => $anyInvoicesEntitled ? number_format($totalCollected, 2, '.', '') : null,
                'collected_previous' => $anyInvoicesEntitled ? number_format($totalCollectedPrev, 2, '.', '') : null,
                'collection_rate' => $consolidatedCollectionRate,
                'customer_outstanding' => $anyInvoicesEntitled ? number_format($totalOutstanding, 2, '.', '') : null,
                'open_invoices' => $anyInvoicesEntitled ? $totalOpenInvoices : null,
                'overdue_count' => $anyInvoicesEntitled ? $totalOverdueCount : null,
                'overdue_amount' => $anyInvoicesEntitled ? number_format($totalOverdueAmount, 2, '.', '') : null,
                'due_today_count' => $anyInvoicesEntitled ? $totalDueTodayCount : null,
                'due_today_amount' => $anyInvoicesEntitled ? number_format($totalDueTodayAmount, 2, '.', '') : null,
                'transporter_outstanding' => $anyBrokerHire ? number_format($brokerTransporterOut, 2, '.', '') : null,
            ],
            'module_breakdown' => [
                'ownfleet' => $anyOwnFleet ? [
                    'trip_count' => $ownFleetTrips,
                    'freight' => number_format($ownFleetFreight, 2, '.', ''),
                    'expenses' => number_format($ownFleetExpenses, 2, '.', ''),
                    'trip_margin' => number_format($ownFleetFreight - $ownFleetExpenses, 2, '.', ''),
                    'profit_label' => 'Trip Margin',
                    'total_distance_km' => number_format($ownFleetKm, 1, '.', ''),
                    'diesel_litres' => number_format($ownFleetDiesel, 2, '.', ''),
                    'avg_mileage' => $ownFleetDiesel > 0.0 ? number_format($ownFleetKm / $ownFleetDiesel, 2, '.', '') : '0.00',
                ] : null,
                'broker' => $anyBroker ? [
                    'lr_count' => $brokerLrs,
                    'hired_lr_count' => $anyBrokerHire ? $brokerHiredLrs : null,
                    'customer_freight' => number_format($brokerFreight, 2, '.', ''),
                    'hired_customer_freight' => $anyBrokerHire ? number_format($brokerHiredFreight, 2, '.', '') : null,
                    'lorry_hire_cost' => $anyBrokerHire ? number_format($brokerHireCost, 2, '.', '') : null,
                    'hired_margin' => $anyBrokerHire ? number_format($brokerHiredFreight - $brokerHireCost, 2, '.', '') : null,
                    'profit_label' => $anyBrokerHire ? 'Hired Margin' : 'Hired Margin (Add-on required)',
                    'transporter_outstanding' => $anyBrokerHire ? number_format($brokerTransporterOut, 2, '.', '') : null,
                ] : null,
                'partload' => $anyPartload ? [
                    'bilty_count' => $partloadBilties,
                    'challan_count' => $anyPartloadChallans ? $partloadChallans : null,
                    'inward_count' => $partloadInwards,
                    'inward_forward_count' => $partloadInwardForward,
                    'inward_delivery_count' => $partloadInwardDelivery,
                    'freight' => number_format($partloadFreight, 2, '.', ''),
                    'profit' => null,
                    'profit_label' => 'Unavailable (Requires Accounting)',
                ] : null,
            ],
            'receivables' => $anyInvoicesEntitled ? [
                'total_outstanding' => number_format($totalOutstanding, 2, '.', ''),
                'open_count' => $totalOpenInvoices,
                'overdue_count' => $totalOverdueCount,
                'overdue_amount' => number_format($totalOverdueAmount, 2, '.', ''),
                'due_today_count' => $totalDueTodayCount,
                'due_today_amount' => number_format($totalDueTodayAmount, 2, '.', ''),
                'upcoming_collections' => [
                    'count' => $totalUpcomingCount,
                    'amount' => round($totalUpcomingAmount, 2),
                ],
                'ageing' => array_map(
                    static fn (string $label, float $amt): array => ['bucket' => $label, 'amount' => round($amt, 2)],
                    array_keys($ageingTotals),
                    array_values($ageingTotals),
                ),
                'top_overdue_customers' => array_slice($allOverdueCustomers, 0, 5),
            ] : null,
            'per_company' => $perCompanyData,
            'analytics' => $this->buildPortfolioAnalytics($companies, $referencePeriod),
        ];
    }

    /**
     * Consolidated 6-month operations/financial charts and live fleet analytics across authorized companies.
     *
     * @param  Collection<int, Company>  $companies
     * @param  array{key: string, label: string, from: string, to: string, previous_from: string, previous_to: string}  $referencePeriod
     * @return array{
     *     operations: array{volume_trend: list<array{month: string, total_bilties: int, inward_receipts: int}>, has_inwards: bool},
     *     financials: array{monthly_trend: list<array{month: string, freight: float, direct_costs: float, margin: float}>, invoice_vs_collection: list<array{month: string, invoiced: float, collected: float}>, has_financial_trend: bool, has_invoices: bool},
     *     fleet: array{fleet_status: array{total_trucks: int, on_trip: int, available: int, idle: int, unavailable: int}, utilization: array{rate: float, total_fleet: int, period_days: int, available_days: int, running_days: int, idle_days: int, unavailable_days: int, from: string, to: string}}|null
     * }
     */
    private function buildPortfolioAnalytics(Collection $companies, array $referencePeriod): array
    {
        $now = CompanyBusinessClock::now($companies->first());
        $monthBuckets = $this->monthBuckets($now, 6);
        $trendStart = $now->subMonthsNoOverflow(5)->startOfMonth();
        $trendEnd = $now->endOfDay();
        $trendStartDate = $trendStart->toDateString();
        $trendEndDate = $trendEnd->toDateString();

        $biltiesByYm = [];
        $inwardsByYm = [];
        $freightByYm = [];
        $directCostsByYm = [];
        $invByYm = [];
        $colByYm = [];

        $hasInwards = false;
        $hasFinancialTrend = false;
        $hasInvoices = false;
        $hasOwnFleet = false;

        $totalTrucks = 0;
        $onTripCount = 0;
        $availableCount = 0;
        $idleCount = 0;
        $unavailableCount = 0;
        $utilAvailableDays = 0;
        $utilRunningDays = 0;
        $utilIdleDays = 0;
        $utilUnavailableDays = 0;

        $fromDate = $referencePeriod['from'];
        $toDate = $referencePeriod['to'];
        $fromBound = CarbonImmutable::parse($fromDate)->startOfDay();
        $toBound = CarbonImmutable::parse($toDate)->endOfDay();
        $periodDays = max(1, (int) CarbonImmutable::parse($fromDate)->diffInDays(CarbonImmutable::parse($toDate)) + 1);
        $todayStart = $now->startOfDay();

        foreach ($companies as $company) {
            if (! $company->isActive()) {
                continue;
            }
            $caps = $this->capabilities();
            $companyHasOwnFleet = $caps->allowsRead($company, CompanyCapabilities::OWNFLEET_TRIPS);
            $companyHasBrokerHire = $caps->allowsRead($company, CompanyCapabilities::BROKER_LORRY_HIRE);
            $companyHasPartload = $caps->allowsRead($company, CompanyCapabilities::PARTLOAD_LR);
            $invoiceScope = $this->entitledInvoiceContexts($company);

            // 1. Operational volume (non-cancelled LRs by lr_date)
            $lrRows = LorryReceipt::query()
                ->where('company_id', $company->id)
                ->where('status', '!=', LrStatus::Cancelled->value)
                ->whereNull('deleted_at')
                ->whereDate('lr_date', '>=', $trendStartDate)
                ->whereDate('lr_date', '<=', $trendEndDate)
                ->selectRaw('EXTRACT(YEAR FROM lr_date) as yr, EXTRACT(MONTH FROM lr_date) as mo, COUNT(*) as cnt')
                ->groupByRaw('EXTRACT(YEAR FROM lr_date), EXTRACT(MONTH FROM lr_date)')
                ->get();
            foreach ($lrRows as $row) {
                $ym = sprintf('%04d-%02d', (int) $row->getAttribute('yr'), (int) $row->getAttribute('mo'));
                $biltiesByYm[$ym] = ($biltiesByYm[$ym] ?? 0) + (int) $row->getAttribute('cnt');
            }

            if ($companyHasPartload) {
                $hasInwards = true;
                $inwRows = PartloadInwardRegister::query()
                    ->where('company_id', $company->id)
                    ->whereNull('deleted_at')
                    ->whereDate('inward_date', '>=', $trendStartDate)
                    ->whereDate('inward_date', '<=', $trendEndDate)
                    ->selectRaw('EXTRACT(YEAR FROM inward_date) as yr, EXTRACT(MONTH FROM inward_date) as mo, COUNT(*) as cnt')
                    ->groupByRaw('EXTRACT(YEAR FROM inward_date), EXTRACT(MONTH FROM inward_date)')
                    ->get();
                foreach ($inwRows as $row) {
                    $ym = sprintf('%04d-%02d', (int) $row->getAttribute('yr'), (int) $row->getAttribute('mo'));
                    $inwardsByYm[$ym] = ($inwardsByYm[$ym] ?? 0) + (int) $row->getAttribute('cnt');
                }
            }

            // 2. Invoice vs Collection trend
            if ($invoiceScope['has_any']) {
                $hasInvoices = true;
                $invTrend = $this->invoiceVsCollectionTrend($company, null, null, $monthBuckets, $trendStartDate, $trendEndDate, $invoiceScope);
                if ($invTrend !== null) {
                    foreach ($invTrend as $idx => $point) {
                        $ym = $monthBuckets[$idx]['ym'];
                        $invByYm[$ym] = ($invByYm[$ym] ?? 0.0) + (float) $point['invoiced'];
                        $colByYm[$ym] = ($colByYm[$ym] ?? 0.0) + (float) $point['collected'];
                    }
                }
            }

            // 3. Monthly financial trend (freight, direct costs, margin)
            if ($companyHasOwnFleet) {
                $hasFinancialTrend = true;
                $hasOwnFleet = true;

                $ownFreight = $this->ownFleetDeduplicatedFreightByMonth($company, null, $trendStart, $trendEnd);
                foreach ($ownFreight as $ym => $amt) {
                    $freightByYm[$ym] = ($freightByYm[$ym] ?? 0.0) + $amt;
                }

                $expRows = TripExpense::query()
                    ->join('trips', 'trips.id', '=', 'trip_expenses.trip_id')
                    ->where('trip_expenses.company_id', $company->id)
                    ->whereNull('trip_expenses.deleted_at')
                    ->where('trips.company_id', $company->id)
                    ->whereNull('trips.deleted_at')
                    ->where('trips.status', '!=', TripStatus::Cancelled->value)
                    ->whereBetween('trips.start_at', [$trendStart, $trendEnd])
                    ->selectRaw('EXTRACT(YEAR FROM trips.start_at) as yr, EXTRACT(MONTH FROM trips.start_at) as mo, COALESCE(SUM(trip_expenses.amount), 0) as total')
                    ->groupByRaw('EXTRACT(YEAR FROM trips.start_at), EXTRACT(MONTH FROM trips.start_at)')
                    ->get();
                foreach ($expRows as $row) {
                    $ym = sprintf('%04d-%02d', (int) $row->getAttribute('yr'), (int) $row->getAttribute('mo'));
                    $directCostsByYm[$ym] = ($directCostsByYm[$ym] ?? 0.0) + (float) $row->getAttribute('total');
                }

                // Fleet Status & Utilization for this company's own vehicles
                $activeVehicles = Vehicle::query()
                    ->where('company_id', $company->id)
                    ->where('ownership', VehicleOwnership::Own->value)
                    ->where('is_active', true)
                    ->whereNull('deleted_at')
                    ->pluck('id');
                $inactiveVehiclesCount = Vehicle::query()
                    ->where('company_id', $company->id)
                    ->where('ownership', VehicleOwnership::Own->value)
                    ->where('is_active', false)
                    ->whereNull('deleted_at')
                    ->count();

                $unavailableCount += $inactiveVehiclesCount;
                $utilUnavailableDays += $inactiveVehiclesCount * $periodDays;
                $totalTrucks += $activeVehicles->count() + $inactiveVehiclesCount;
                $utilAvailableDays += $activeVehicles->count() * $periodDays;

                if ($activeVehicles->isNotEmpty()) {
                    $vehicleIds = $activeVehicles->all();
                    $liveOnTripIds = Trip::query()
                        ->where('company_id', $company->id)
                        ->whereNull('deleted_at')
                        ->where('status', TripStatus::InProgress->value)
                        ->whereIn('vehicle_id', $vehicleIds)
                        ->pluck('vehicle_id')
                        ->unique()
                        ->all();
                    $liveOnTripSet = array_flip(array_map('strval', $liveOnTripIds));
                    $onTripCount += count($liveOnTripSet);

                    $lastEndedByVehicle = Trip::query()
                        ->where('company_id', $company->id)
                        ->whereNull('deleted_at')
                        ->where('status', '!=', TripStatus::Cancelled->value)
                        ->whereIn('vehicle_id', $vehicleIds)
                        ->selectRaw('vehicle_id, MAX(COALESCE(actual_arrival_at, start_at)) as last_end')
                        ->groupBy('vehicle_id')
                        ->pluck('last_end', 'vehicle_id');

                    foreach ($vehicleIds as $vid) {
                        $vidStr = (string) $vid;
                        if (isset($liveOnTripSet[$vidStr])) {
                            continue;
                        }
                        $lastEndRaw = $lastEndedByVehicle[$vidStr] ?? null;
                        $daysIdle = $lastEndRaw !== null
                            ? max(0, (int) CarbonImmutable::parse((string) $lastEndRaw)->startOfDay()->diffInDays($todayStart))
                            : 9999;
                        if ($daysIdle > 3) {
                            $idleCount++;
                        } else {
                            $availableCount++;
                        }
                    }

                    // Distinct running days inside [from, to] per vehicle
                    $periodTrips = Trip::query()
                        ->where('company_id', $company->id)
                        ->whereNull('deleted_at')
                        ->where('status', '!=', TripStatus::Cancelled->value)
                        ->whereIn('vehicle_id', $vehicleIds)
                        ->where('start_at', '<=', $toBound)
                        ->where(function (Builder $q) use ($fromBound): void {
                            $q->whereNull('actual_arrival_at')->orWhere('actual_arrival_at', '>=', $fromBound);
                        })
                        ->get(['vehicle_id', 'start_at', 'actual_arrival_at']);

                    $runningDatesByVehicle = [];
                    foreach ($periodTrips as $t) {
                        if ($t->start_at === null) {
                            continue;
                        }
                        $vidStr = (string) $t->vehicle_id;
                        $s = CarbonImmutable::parse($t->start_at)->startOfDay();
                        $e = $t->actual_arrival_at !== null
                            ? CarbonImmutable::parse($t->actual_arrival_at)->startOfDay()
                            : $toBound->startOfDay();
                        if ($s->lt($fromBound->startOfDay())) {
                            $s = $fromBound->startOfDay();
                        }
                        if ($e->gt($toBound->startOfDay())) {
                            $e = $toBound->startOfDay();
                        }
                        for ($cur = $s; $cur->lte($e); $cur = $cur->addDay()) {
                            $runningDatesByVehicle[$vidStr][$cur->toDateString()] = true;
                        }
                    }
                    $companyRunningDays = 0;
                    foreach ($runningDatesByVehicle as $dates) {
                        $companyRunningDays += count($dates);
                    }
                    $utilRunningDays += $companyRunningDays;
                    $utilIdleDays += max(0, ($activeVehicles->count() * $periodDays) - $companyRunningDays);
                }
            }

            if ($companyHasBrokerHire) {
                $hasFinancialTrend = true;
                $hires = LorryHire::query()
                    ->join('lorry_receipts', 'lorry_receipts.id', '=', 'lorry_hires.lorry_receipt_id')
                    ->where('lorry_hires.company_id', $company->id)
                    ->where('lorry_hires.status', '!=', LorryHireStatus::Cancelled->value)
                    ->whereNull('lorry_hires.deleted_at')
                    ->where('lorry_receipts.company_id', $company->id)
                    ->where('lorry_receipts.workflow_context', LrWorkflowContext::Broker->value)
                    ->where('lorry_receipts.status', '!=', LrStatus::Cancelled->value)
                    ->whereNull('lorry_receipts.deleted_at')
                    ->whereDate('lorry_receipts.lr_date', '>=', $trendStartDate)
                    ->whereDate('lorry_receipts.lr_date', '<=', $trendEndDate)
                    ->select([
                        'lorry_hires.id',
                        'lorry_hires.freight_total',
                        'lorry_hires.tds_amount',
                        'lorry_receipts.freight_total as lr_freight_total',
                        'lorry_receipts.lr_date as lr_date',
                    ])
                    ->with(['adjustments', 'customAmounts'])
                    ->get();

                foreach ($hires as $hire) {
                    $ym = CarbonImmutable::parse((string) $hire->getAttribute('lr_date'))->format('Y-m');
                    $freightTotal = number_format((float) $hire->freight_total, 2, '.', '');
                    $tdsAmount = number_format((float) $hire->tds_amount, 2, '.', '');
                    $customTotal = $this->brokerCalculations->customAmountsTotal($hire->customAmounts);
                    $netPayable = $this->brokerCalculations->netPayable($freightTotal, $tdsAmount, $customTotal, $hire->adjustments);
                    $grossBeforeTds = (float) bcadd($netPayable, $tdsAmount, 2);

                    $freightByYm[$ym] = ($freightByYm[$ym] ?? 0.0) + (float) $hire->getAttribute('lr_freight_total');
                    $directCostsByYm[$ym] = ($directCostsByYm[$ym] ?? 0.0) + $grossBeforeTds;
                }
            }
        }

        $volumeTrend = [];
        $monthlyFinTrend = [];
        $invVsCollection = [];
        foreach ($monthBuckets as $bucket) {
            $ym = $bucket['ym'];
            $f = round($freightByYm[$ym] ?? 0.0, 2);
            $c = round($directCostsByYm[$ym] ?? 0.0, 2);
            $volumeTrend[] = [
                'month' => $bucket['label'],
                'total_bilties' => $biltiesByYm[$ym] ?? 0,
                'inward_receipts' => $inwardsByYm[$ym] ?? 0,
            ];
            $monthlyFinTrend[] = [
                'month' => $bucket['label'],
                'freight' => $f,
                'direct_costs' => $c,
                'margin' => round($f - $c, 2),
            ];
            $invVsCollection[] = [
                'month' => $bucket['label'],
                'invoiced' => round($invByYm[$ym] ?? 0.0, 2),
                'collected' => round($colByYm[$ym] ?? 0.0, 2),
            ];
        }

        $utilRate = $utilAvailableDays > 0 ? round(($utilRunningDays / $utilAvailableDays) * 100, 1) : 0.0;

        return [
            'operations' => [
                'volume_trend' => $volumeTrend,
                'has_inwards' => $hasInwards,
            ],
            'financials' => [
                'monthly_trend' => $monthlyFinTrend,
                'invoice_vs_collection' => $invVsCollection,
                'has_financial_trend' => $hasFinancialTrend,
                'has_invoices' => $hasInvoices,
            ],
            'fleet' => $hasOwnFleet ? [
                'fleet_status' => [
                    'total_trucks' => $totalTrucks,
                    'on_trip' => $onTripCount,
                    'available' => $availableCount,
                    'idle' => $idleCount,
                    'unavailable' => $unavailableCount,
                ],
                'utilization' => [
                    'rate' => $utilRate,
                    'total_fleet' => $totalTrucks,
                    'period_days' => $periodDays,
                    'available_days' => $utilAvailableDays,
                    'running_days' => $utilRunningDays,
                    'idle_days' => $utilIdleDays,
                    'unavailable_days' => $utilUnavailableDays,
                    'from' => $fromDate,
                    'to' => $toDate,
                ],
            ] : null,
        ];
    }

    /**
     * @param  array{contexts: list<string>, can_ownfleet: bool, can_broker: bool, can_partload: bool, has_any: bool}  $invoiceScope
     * @return array<string, mixed>
     */
    private function buildBranchBreakdownRow(
        Company $company,
        ?Branch $branch,
        bool $onlyUnallocated,
        string $fromDate,
        string $toDate,
        bool $hasOwnFleet,
        bool $hasBroker,
        bool $hasBrokerHire,
        bool $hasPartload,
        bool $hasPartloadChallans,
        array $invoiceScope,
    ): array {
        $lrs = $this->countCompanyLrs($company, $branch, $fromDate, $toDate, $onlyUnallocated);
        $billing = $this->periodBillingTotals($company, $branch, null, $fromDate, $toDate, $onlyUnallocated, $invoiceScope);
        $rec = $this->receivablesSummary($company, $branch, null, $onlyUnallocated, $invoiceScope);
        $of = $hasOwnFleet ? $this->ownFleetPeriodFinancials($company, $branch, $fromDate, $toDate, $onlyUnallocated) : null;
        $br = $hasBroker ? $this->brokerPeriodFinancials($company, $branch, $fromDate, $toDate, $onlyUnallocated, $hasBrokerHire) : null;
        $pl = $hasPartload ? $this->partloadPeriodSummary($company, $branch, $fromDate, $toDate, $onlyUnallocated, $hasPartloadChallans) : null;

        return [
            'id' => $onlyUnallocated ? 'unallocated' : (string) $branch?->id,
            'name' => $onlyUnallocated ? 'Unallocated (Company-level)' : (string) $branch?->name,
            'is_unallocated' => $onlyUnallocated,
            'is_active' => $onlyUnallocated ? true : ($branch?->deactivated_at === null),
            'lrs_in_period' => $lrs,
            'ownfleet_trips' => $of['trip_count'] ?? null,
            'ownfleet_freight' => $of['freight'] ?? null,
            'ownfleet_expenses' => $of['expenses'] ?? null,
            'ownfleet_trip_margin' => $of['trip_margin'] ?? null,
            'broker_lrs' => $br['lr_count'] ?? null,
            'broker_hires' => ($hasBroker && $hasBrokerHire) ? ($br['hired_lr_count'] ?? 0) : null,
            'broker_hired_margin' => ($hasBroker && $hasBrokerHire) ? ($br['hired_margin'] ?? null) : null,
            'partload_bilties' => $pl['bilty_count'] ?? null,
            'partload_challans' => ($hasPartload && $hasPartloadChallans) ? ($pl['challan_count'] ?? 0) : null,
            'partload_profit' => null,
            'invoiced' => $billing['invoiced'] ?? null,
            'collected' => $billing['collected'] ?? null,
            'collection_rate' => $billing['collection_rate'] ?? null,
            'customer_outstanding' => $rec['total_outstanding'] ?? null,
            'overdue_count' => $rec['overdue_count'] ?? null,
            'overdue_amount' => $rec['overdue_amount'] ?? null,
            'enter_url' => (! $onlyUnallocated && $branch !== null && $branch->deactivated_at === null)
                ? route('workspace.context.branch', ['company' => $company->id, 'branch' => $branch->id], absolute: false)
                : null,
        ];
    }

    private function countCompanyLrs(
        Company $company,
        ?Branch $branch,
        string $fromDate,
        string $toDate,
        bool $onlyUnallocated,
    ): int {
        $query = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('status', '!=', LrStatus::Cancelled->value)
            ->whereNull('deleted_at')
            ->whereDate('lr_date', '>=', $fromDate)
            ->whereDate('lr_date', '<=', $toDate);

        if ($onlyUnallocated) {
            $query->whereNull('branch_id');
        } elseif ($branch !== null) {
            $query->where('branch_id', $branch->id);
        }

        return $query->count();
    }
}
