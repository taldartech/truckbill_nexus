<?php

declare(strict_types=1);

namespace App\Domains\Company;

use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\Enums\LorryHireStatus;
use App\Domains\Broker\LorryHire\LorryHireCalculationService;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Models\BrokerInvoice;
use App\Models\BrokerInvoicePayment;
use App\Models\LorryHire;
use App\Models\LorryReceipt;
use App\Models\TripExpense;
use App\Support\Money\DecimalMoney;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Decimal-safe dashboard aggregates. Queries stay at database level except
 * Lorry Hire cost, which reuses LorryHireCalculationService.
 */
final class DashboardAggregation
{
    public function __construct(
        private readonly LorryHireCalculationService $hireCalculations = new LorryHireCalculationService,
    ) {}

    /**
     * @param  list<string>  $companyIds
     * @param  list<string>  $workflowContexts
     * @param  array<string, list<string>>|null  $companyWorkflows
     * @return array{count: int, freight: numeric-string}
     */
    public function biltyTotals(
        array $companyIds,
        ?string $branchId,
        array $workflowContexts,
        DashboardPeriod $period,
        ?array $companyWorkflows = null,
    ): array {
        if ($companyIds === [] || ($companyWorkflows === null && $workflowContexts === [])) {
            return ['count' => 0, 'freight' => DecimalMoney::zero()];
        }

        $row = $this->biltyQuery($companyIds, $branchId, $workflowContexts, $companyWorkflows)
            ->whereDate('lr_date', '>=', $period->from)
            ->whereDate('lr_date', '<=', $period->to)
            ->toBase()
            ->selectRaw('COUNT(*) as bilty_count')
            ->selectRaw('COALESCE(SUM(freight_total + COALESCE(additional_charges_total, 0)), 0) as freight_total')
            ->first();

        return [
            'count' => (int) ($row->bilty_count ?? 0),
            'freight' => DecimalMoney::normalize($row->freight_total ?? 0),
        ];
    }

    /**
     * @param  list<string>  $companyIds
     * @param  list<string>  $workflowContexts
     * @param  array<string, list<string>>|null  $companyWorkflows
     * @return array<string, array{count: int, freight: numeric-string}>
     */
    public function biltyTotalsByContext(
        array $companyIds,
        ?string $branchId,
        array $workflowContexts,
        DashboardPeriod $period,
        ?array $companyWorkflows = null,
    ): array {
        $totals = [];
        foreach ($workflowContexts as $context) {
            $totals[$context] = ['count' => 0, 'freight' => DecimalMoney::zero()];
        }

        if ($companyIds === [] || ($companyWorkflows === null && $workflowContexts === [])) {
            return $totals;
        }

        $rows = $this->biltyQuery($companyIds, $branchId, $workflowContexts, $companyWorkflows)
            ->whereDate('lr_date', '>=', $period->from)
            ->whereDate('lr_date', '<=', $period->to)
            ->toBase()
            ->select('workflow_context')
            ->selectRaw('COUNT(*) as bilty_count')
            ->selectRaw('COALESCE(SUM(freight_total + COALESCE(additional_charges_total, 0)), 0) as freight_total')
            ->groupBy('workflow_context')
            ->get();

        foreach ($rows as $row) {
            $totals[(string) $row->workflow_context] = [
                'count' => (int) $row->bilty_count,
                'freight' => DecimalMoney::normalize($row->freight_total ?? 0),
            ];
        }

        return $totals;
    }

    /**
     * @param  list<string>  $companyIds
     * @param  list<string>  $workflowContexts
     * @param  array<string, list<string>>|null  $companyWorkflows
     * @return array<string, array{count: int, freight: numeric-string}>
     */
    public function biltyTotalsByCompany(
        array $companyIds,
        array $workflowContexts,
        DashboardPeriod $period,
        ?array $companyWorkflows = null,
    ): array {
        if ($companyIds === [] || ($companyWorkflows === null && $workflowContexts === [])) {
            return [];
        }

        $rows = $this->biltyQuery($companyIds, null, $workflowContexts, $companyWorkflows)
            ->whereDate('lr_date', '>=', $period->from)
            ->whereDate('lr_date', '<=', $period->to)
            ->toBase()
            ->select('company_id')
            ->selectRaw('COUNT(*) as bilty_count')
            ->selectRaw('COALESCE(SUM(freight_total + COALESCE(additional_charges_total, 0)), 0) as freight_total')
            ->groupBy('company_id')
            ->get();

        $totals = [];
        foreach ($rows as $row) {
            $totals[(string) $row->company_id] = [
                'count' => (int) $row->bilty_count,
                'freight' => DecimalMoney::normalize($row->freight_total ?? 0),
            ];
        }

        return $totals;
    }

    /**
     * @param  list<string>  $companyIds
     * @param  list<string>  $workflowContexts
     * @param  array<string, list<string>>|null  $companyWorkflows
     * @param  array<string, bool>|null  $customBrokerByCompany
     * @return array{invoiced: numeric-string, pending_count: int, outstanding: numeric-string}
     */
    public function invoiceTotals(
        array $companyIds,
        ?string $branchId,
        array $workflowContexts,
        bool $includeCustomBroker,
        DashboardPeriod $period,
        ?array $companyWorkflows = null,
        ?array $customBrokerByCompany = null,
    ): array {
        if ($companyIds === [] || ($companyWorkflows === null && $workflowContexts === [] && ! $includeCustomBroker)) {
            return [
                'invoiced' => DecimalMoney::zero(),
                'pending_count' => 0,
                'outstanding' => DecimalMoney::zero(),
            ];
        }

        $periodRow = $this->invoiceQuery(
            $companyIds,
            $branchId,
            $workflowContexts,
            $includeCustomBroker,
            $companyWorkflows,
            $customBrokerByCompany,
        )
            ->whereDate('invoice_date', '>=', $period->from)
            ->whereDate('invoice_date', '<=', $period->to)
            ->toBase()
            ->selectRaw('COALESCE(SUM(invoice_total), 0) as invoiced')
            ->first();

        $open = $this->invoiceQuery(
            $companyIds,
            $branchId,
            $workflowContexts,
            $includeCustomBroker,
            $companyWorkflows,
            $customBrokerByCompany,
        )->where('balance_due', '>', 0);

        return [
            'invoiced' => DecimalMoney::normalize($periodRow->invoiced ?? 0),
            'pending_count' => (clone $open)->count(),
            'outstanding' => DecimalMoney::normalize(
                (clone $open)->toBase()->selectRaw('COALESCE(SUM(balance_due), 0) as outstanding')->value('outstanding') ?? 0,
            ),
        ];
    }

    /**
     * @param  list<string>  $companyIds
     * @param  list<string>  $workflowContexts
     * @param  array<string, list<string>>|null  $companyWorkflows
     * @param  array<string, bool>|null  $customBrokerByCompany
     */
    public function outstandingInvoiceCount(
        array $companyIds,
        ?string $branchId,
        array $workflowContexts,
        bool $includeCustomBroker,
        ?array $companyWorkflows = null,
        ?array $customBrokerByCompany = null,
    ): int {
        if ($companyIds === [] || ($companyWorkflows === null && $workflowContexts === [] && ! $includeCustomBroker)) {
            return 0;
        }

        return $this->invoiceQuery(
            $companyIds,
            $branchId,
            $workflowContexts,
            $includeCustomBroker,
            $companyWorkflows,
            $customBrokerByCompany,
        )->where('balance_due', '>', 0)->count();
    }

    /**
     * Outstanding invoice balances grouped by effective due date.
     *
     * @param  list<string>  $companyIds
     * @param  list<string>  $workflowContexts
     * @param  array<string, list<string>>|null  $companyWorkflows
     * @param  array<string, bool>|null  $customBrokerByCompany
     * @return array{current: numeric-string, overdue_1_30: numeric-string, overdue_30_plus: numeric-string}
     */
    public function receivableAgeing(
        array $companyIds,
        ?string $branchId,
        array $workflowContexts,
        bool $includeCustomBroker,
        string $today,
        ?array $companyWorkflows = null,
        ?array $customBrokerByCompany = null,
    ): array {
        $empty = [
            'current' => DecimalMoney::zero(),
            'overdue_1_30' => DecimalMoney::zero(),
            'overdue_30_plus' => DecimalMoney::zero(),
        ];

        if ($companyIds === [] || ($companyWorkflows === null && $workflowContexts === [] && ! $includeCustomBroker)) {
            return $empty;
        }

        $asOf = CarbonImmutable::parse($today)->startOfDay();
        $rows = $this->invoiceQuery(
            $companyIds,
            $branchId,
            $workflowContexts,
            $includeCustomBroker,
            $companyWorkflows,
            $customBrokerByCompany,
        )
            ->where('balance_due', '>', 0)
            ->get(['balance_due', 'due_date', 'invoice_date']);

        foreach ($rows as $row) {
            $amount = DecimalMoney::normalize($row->balance_due ?? 0);
            $due = $row->due_date !== null
                ? CarbonImmutable::parse((string) $row->due_date)->startOfDay()
                : CarbonImmutable::parse((string) $row->invoice_date)->startOfDay()->addDays(BrokerInvoice::DEFAULT_CREDIT_DAYS);
            $overdueDays = $due->diffInDays($asOf, false);
            if ($overdueDays <= 0) {
                $empty['current'] = bcadd($empty['current'], $amount, 2);
            } elseif ($overdueDays <= 30) {
                $empty['overdue_1_30'] = bcadd($empty['overdue_1_30'], $amount, 2);
            } else {
                $empty['overdue_30_plus'] = bcadd($empty['overdue_30_plus'], $amount, 2);
            }
        }

        return $empty;
    }

    /**
     * @param  list<string>  $companyIds
     * @param  list<string>  $workflowContexts
     * @param  array<string, list<string>>|null  $companyWorkflows
     * @param  array<string, bool>|null  $customBrokerByCompany
     */
    public function overdueInvoiceCount(
        array $companyIds,
        ?string $branchId,
        array $workflowContexts,
        bool $includeCustomBroker,
        string $today,
        ?array $companyWorkflows = null,
        ?array $customBrokerByCompany = null,
    ): int {
        if ($companyIds === [] || ($companyWorkflows === null && $workflowContexts === [] && ! $includeCustomBroker)) {
            return 0;
        }

        return $this->invoiceQuery(
            $companyIds,
            $branchId,
            $workflowContexts,
            $includeCustomBroker,
            $companyWorkflows,
            $customBrokerByCompany,
        )
            ->where('balance_due', '>', 0)
            ->where(function (Builder $query) use ($today): void {
                $query->where(function (Builder $due) use ($today): void {
                    $due->whereNotNull('due_date')->whereDate('due_date', '<', $today);
                })->orWhere(function (Builder $fallback) use ($today): void {
                    $fallback->whereNull('due_date')
                        ->whereDate('invoice_date', '<', CarbonImmutable::parse($today)->subDays(BrokerInvoice::DEFAULT_CREDIT_DAYS)->toDateString());
                });
            })
            ->count();
    }

    /**
     * @param  list<string>  $companyIds
     * @param  list<string>  $workflowContexts
     * @param  array<string, list<string>>|null  $companyWorkflows
     * @param  array<string, bool>|null  $customBrokerByCompany
     * @return array<string, array{invoiced: numeric-string, pending_count: int, outstanding: numeric-string}>
     */
    public function invoiceTotalsByCompany(
        array $companyIds,
        array $workflowContexts,
        bool $includeCustomBroker,
        DashboardPeriod $period,
        ?array $companyWorkflows = null,
        ?array $customBrokerByCompany = null,
    ): array {
        $invoiced = [];
        $pending = [];
        $outstanding = [];

        if ($companyIds !== [] && ($companyWorkflows !== null || $workflowContexts !== [] || $includeCustomBroker)) {
            $periodRows = $this->invoiceQuery(
                $companyIds,
                null,
                $workflowContexts,
                $includeCustomBroker,
                $companyWorkflows,
                $customBrokerByCompany,
            )
                ->whereDate('invoice_date', '>=', $period->from)
                ->whereDate('invoice_date', '<=', $period->to)
                ->toBase()
                ->select('company_id')
                ->selectRaw('COALESCE(SUM(invoice_total), 0) as invoiced')
                ->groupBy('company_id')
                ->get();

            foreach ($periodRows as $row) {
                $invoiced[(string) $row->company_id] = DecimalMoney::normalize($row->invoiced ?? 0);
            }

            $openRows = $this->invoiceQuery(
                $companyIds,
                null,
                $workflowContexts,
                $includeCustomBroker,
                $companyWorkflows,
                $customBrokerByCompany,
            )
                ->where('balance_due', '>', 0)
                ->toBase()
                ->select('company_id')
                ->selectRaw('COUNT(*) as pending_count')
                ->selectRaw('COALESCE(SUM(balance_due), 0) as outstanding')
                ->groupBy('company_id')
                ->get();

            foreach ($openRows as $row) {
                $id = (string) $row->company_id;
                $pending[$id] = (int) $row->pending_count;
                $outstanding[$id] = DecimalMoney::normalize($row->outstanding ?? 0);
            }
        }

        $totals = [];
        foreach ($companyIds as $companyId) {
            $totals[$companyId] = [
                'invoiced' => $invoiced[$companyId] ?? DecimalMoney::zero(),
                'pending_count' => $pending[$companyId] ?? 0,
                'outstanding' => $outstanding[$companyId] ?? DecimalMoney::zero(),
            ];
        }

        return $totals;
    }

    /**
     * @param  list<string>  $companyIds
     * @param  list<string>  $workflowContexts
     * @param  array<string, list<string>>|null  $companyWorkflows
     * @param  array<string, bool>|null  $customBrokerByCompany
     * @return numeric-string
     */
    public function collectedTotal(
        array $companyIds,
        ?string $branchId,
        array $workflowContexts,
        bool $includeCustomBroker,
        DashboardPeriod $period,
        ?array $companyWorkflows = null,
        ?array $customBrokerByCompany = null,
    ): string {
        if ($companyIds === [] || ($companyWorkflows === null && $workflowContexts === [] && ! $includeCustomBroker)) {
            return DecimalMoney::zero();
        }

        $invoiceIds = $this->invoiceQuery(
            $companyIds,
            $branchId,
            $workflowContexts,
            $includeCustomBroker,
            $companyWorkflows,
            $customBrokerByCompany,
        )->select('id');

        $total = BrokerInvoicePayment::query()
            ->whereIn('broker_invoice_id', $invoiceIds)
            ->whereDate('payment_date', '>=', $period->from)
            ->whereDate('payment_date', '<=', $period->to)
            ->toBase()
            ->selectRaw('COALESCE(SUM(amount_received + COALESCE(tds_amount, 0) + COALESCE(deduction_amount, 0)), 0) as collected')
            ->value('collected');

        return DecimalMoney::normalize($total ?? 0);
    }

    /**
     * @param  list<string>  $companyIds
     * @return numeric-string
     */
    public function tripExpenseTotal(array $companyIds, ?string $branchId, DashboardPeriod $period): string
    {
        if ($companyIds === []) {
            return DecimalMoney::zero();
        }

        $total = TripExpense::query()
            ->whereIn('company_id', $companyIds)
            ->whereDate('expense_date', '>=', $period->from)
            ->whereDate('expense_date', '<=', $period->to)
            ->whereHas('trip', function (Builder $trip) use ($companyIds, $branchId): void {
                $trip->whereIn('company_id', $companyIds)
                    ->where('status', '!=', TripStatus::Cancelled->value)
                    ->when($branchId !== null, fn (Builder $query) => $query->where('branch_id', $branchId));
            })
            ->toBase()
            ->selectRaw('COALESCE(SUM(amount), 0) as expenses')
            ->value('expenses');

        return DecimalMoney::normalize($total ?? 0);
    }

    /**
     * @param  list<string>  $companyIds
     * @param  list<string>  $workflowContexts
     * @param  array<string, list<string>>|null  $companyWorkflows
     */
    public function pendingDeliveryCount(
        array $companyIds,
        array $workflowContexts,
        ?array $companyWorkflows = null,
    ): int {
        if ($companyIds === [] || ($companyWorkflows === null && $workflowContexts === [])) {
            return 0;
        }

        return $this->biltyQuery($companyIds, null, $workflowContexts, $companyWorkflows)
            ->where('status', LrStatus::InProgress->value)
            ->count();
    }

    /**
     * Hire cost uses the approved Lorry Hire formulas. Outstanding is as-of now.
     *
     * @param  list<string>  $companyIds
     * @return array{hire_cost: numeric-string, outstanding: numeric-string, hired_freight: numeric-string}
     */
    public function hireTotals(array $companyIds, ?string $branchId, DashboardPeriod $period): array
    {
        if ($companyIds === []) {
            return [
                'hire_cost' => DecimalMoney::zero(),
                'outstanding' => DecimalMoney::zero(),
                'hired_freight' => DecimalMoney::zero(),
            ];
        }

        $hireCost = DecimalMoney::zero();
        $hiredFreight = DecimalMoney::zero();
        $this->activeHireQuery($companyIds, $branchId)
            ->whereHas('lorryReceipt', function (Builder $lr) use ($period): void {
                $lr->where('status', '!=', LrStatus::Cancelled->value)
                    ->where('workflow_context', LrWorkflowContext::Broker->value)
                    ->whereDate('lr_date', '>=', $period->from)
                    ->whereDate('lr_date', '<=', $period->to);
            })
            ->with(['adjustments', 'customAmounts', 'vouchers', 'bookBalanceEntries', 'lorryReceipt:id,freight_total'])
            ->orderBy('id')
            ->chunkById(200, function ($periodHires) use (&$hireCost, &$hiredFreight): void {
                foreach ($periodHires as $hire) {
                    $summary = $this->hireCalculations->summarize($hire);
                    $gross = bcadd($summary['net_payable'], $summary['tds_amount'], 2);
                    $hireCost = bcadd($hireCost, $gross, 2);
                    $hiredFreight = bcadd(
                        $hiredFreight,
                        DecimalMoney::normalize($hire->lorryReceipt->freight_total ?? 0),
                        2,
                    );
                }
            });

        $outstanding = $this->activeHireQuery($companyIds, $branchId)
            ->where('outstanding_amount', '>', 0)
            ->toBase()
            ->selectRaw('COALESCE(SUM(outstanding_amount), 0) as outstanding')
            ->value('outstanding');

        return [
            'hire_cost' => $hireCost,
            'outstanding' => DecimalMoney::normalize($outstanding ?? 0),
            'hired_freight' => $hiredFreight,
        ];
    }

    /**
     * @param  list<string>  $companyIds
     * @param  list<string>  $workflowContexts
     * @param  array<string, list<string>>|null  $companyWorkflows
     * @param  array<string, bool>|null  $customBrokerByCompany
     * @return list<array{month: string, bilties: int, invoiced: numeric-string}>
     */
    public function monthlyTrend(
        array $companyIds,
        ?string $branchId,
        array $workflowContexts,
        bool $includeCustomBroker,
        DashboardPeriod $period,
        ?array $companyWorkflows = null,
        ?array $customBrokerByCompany = null,
    ): array {
        $months = [];
        $cursor = CarbonImmutable::parse($period->to)->startOfMonth()->subMonthsNoOverflow(5);
        $end = CarbonImmutable::parse($period->to)->startOfMonth();

        while ($cursor->lessThanOrEqualTo($end)) {
            $months[$cursor->format('Y-m')] = [
                'month' => $cursor->format('Y-m'),
                'bilties' => 0,
                'invoiced' => DecimalMoney::zero(),
            ];
            $cursor = $cursor->addMonthNoOverflow();
        }

        if ($companyIds === []) {
            return array_values($months);
        }

        $pgsql = DB::connection()->getDriverName() === 'pgsql';
        if ($companyWorkflows !== null || $workflowContexts !== []) {
            $biltyQuery = $this->biltyQuery($companyIds, $branchId, $workflowContexts, $companyWorkflows)
                ->whereDate('lr_date', '>=', array_key_first($months).'-01')
                ->whereDate('lr_date', '<=', $period->to)
                ->toBase();
            $biltyRows = ($pgsql
                ? $biltyQuery->selectRaw("to_char(lr_date, 'YYYY-MM') as month_key")
                : $biltyQuery->selectRaw("DATE_FORMAT(lr_date, '%Y-%m') as month_key"))
                ->selectRaw('COUNT(*) as bilty_count')
                ->groupBy('month_key')
                ->get();

            foreach ($biltyRows as $row) {
                $key = (string) $row->month_key;
                if (isset($months[$key])) {
                    $months[$key]['bilties'] = (int) $row->bilty_count;
                }
            }
        }

        if ($companyWorkflows !== null || $workflowContexts !== [] || $includeCustomBroker) {
            $invoiceQuery = $this->invoiceQuery(
                $companyIds,
                $branchId,
                $workflowContexts,
                $includeCustomBroker,
                $companyWorkflows,
                $customBrokerByCompany,
            )
                ->whereDate('invoice_date', '>=', array_key_first($months).'-01')
                ->whereDate('invoice_date', '<=', $period->to)
                ->toBase();
            $invoiceRows = ($pgsql
                ? $invoiceQuery->selectRaw("to_char(invoice_date, 'YYYY-MM') as month_key")
                : $invoiceQuery->selectRaw("DATE_FORMAT(invoice_date, '%Y-%m') as month_key"))
                ->selectRaw('COALESCE(SUM(invoice_total), 0) as invoiced')
                ->groupBy('month_key')
                ->get();

            foreach ($invoiceRows as $row) {
                $key = (string) $row->month_key;
                if (isset($months[$key])) {
                    $months[$key]['invoiced'] = DecimalMoney::normalize($row->invoiced ?? 0);
                }
            }
        }

        return array_values($months);
    }

    /**
     * Canonical goods weight is stored in kilograms.
     *
     * @param  list<string>  $companyIds
     * @param  list<string>  $workflowContexts
     * @param  array<string, list<string>>|null  $companyWorkflows
     * @return array{packages: int, weight_kg: numeric-string}
     */
    public function goodsTotals(
        array $companyIds,
        ?string $branchId,
        array $workflowContexts,
        DashboardPeriod $period,
        ?array $companyWorkflows = null,
    ): array {
        if ($companyIds === [] || ($companyWorkflows === null && $workflowContexts === [])) {
            return ['packages' => 0, 'weight_kg' => '0.000'];
        }

        $receiptIds = $this->biltyQuery($companyIds, $branchId, $workflowContexts, $companyWorkflows)
            ->whereDate('lr_date', '>=', $period->from)
            ->whereDate('lr_date', '<=', $period->to)
            ->select('id');

        $row = DB::table('lr_goods_rows')
            ->whereIn('lorry_receipt_id', $receiptIds)
            ->whereNull('deleted_at')
            ->selectRaw('COALESCE(SUM(package_count), 0) as packages')
            ->selectRaw('COALESCE(SUM(COALESCE(charged_weight, actual_weight, 0)), 0) as weight_kg')
            ->first();

        return [
            'packages' => (int) ($row->packages ?? 0),
            'weight_kg' => DecimalMoney::normalize($row->weight_kg ?? 0, 3),
        ];
    }

    /**
     * @param  list<string>  $companyIds
     * @return numeric-string
     */
    public function generalExpenseTotal(array $companyIds, ?string $branchId, DashboardPeriod $period): string
    {
        if ($companyIds === []) {
            return DecimalMoney::zero();
        }

        $total = DB::table('general_expenses')
            ->whereIn('company_id', $companyIds)
            ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
            ->whereNull('deleted_at')
            ->whereDate('expense_date', '>=', $period->from)
            ->whereDate('expense_date', '<=', $period->to)
            ->selectRaw('COALESCE(SUM(amount), 0) as total')
            ->value('total');

        return DecimalMoney::normalize($total ?? 0);
    }

    /**
     * Recorded Partload operating cost. Child challans attached to a main challan are excluded
     * so truck freight is not counted twice.
     *
     * @param  list<string>  $companyIds
     * @return numeric-string
     */
    public function partloadOperatingCost(array $companyIds, ?string $branchId, DashboardPeriod $period): string
    {
        if ($companyIds === []) {
            return DecimalMoney::zero();
        }

        $challans = DB::table('partload_challans')
            ->whereIn('company_id', $companyIds)
            ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
            ->whereNull('deleted_at')
            ->whereNull('partload_main_challan_id')
            ->where('status', '!=', 'cancelled')
            ->whereDate('challan_date', '>=', $period->from)
            ->whereDate('challan_date', '<=', $period->to)
            ->selectRaw('COALESCE(SUM(COALESCE(truck_freight, 0) + COALESCE(labour_charge, 0) + COALESCE(kat, 0) + COALESCE(home_delivery_charge, 0)), 0) as total')
            ->value('total');

        $mains = DB::table('partload_main_challans')
            ->whereIn('company_id', $companyIds)
            ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
            ->whereNull('deleted_at')
            ->where('status', '!=', 'cancelled')
            ->whereDate('main_challan_date', '>=', $period->from)
            ->whereDate('main_challan_date', '<=', $period->to)
            ->selectRaw('COALESCE(SUM(COALESCE(truck_freight, 0) + COALESCE(labour_charge, 0) + COALESCE(kat, 0) + COALESCE(home_delivery_charge, 0) + COALESCE(other_charge, 0)), 0) as total')
            ->value('total');

        return bcadd(DecimalMoney::normalize($challans ?? 0), DecimalMoney::normalize($mains ?? 0), 2);
    }

    /**
     * @param  list<string>  $companyIds
     * @param  list<string>  $workflowContexts
     * @param  array<string, list<string>>|null  $companyWorkflows
     * @param  array<string, bool>|null  $customBrokerByCompany
     * @return list<array{name: string, amount: numeric-string}>
     */
    public function customerRevenue(
        array $companyIds,
        ?string $branchId,
        array $workflowContexts,
        bool $includeCustomBroker,
        DashboardPeriod $period,
        ?array $companyWorkflows = null,
        ?array $customBrokerByCompany = null,
    ): array {
        if ($companyIds === [] || ($companyWorkflows === null && $workflowContexts === [] && ! $includeCustomBroker)) {
            return [];
        }

        $rows = $this->invoiceQuery(
            $companyIds,
            $branchId,
            $workflowContexts,
            $includeCustomBroker,
            $companyWorkflows,
            $customBrokerByCompany,
        )
            ->whereDate('broker_invoices.invoice_date', '>=', $period->from)
            ->whereDate('broker_invoices.invoice_date', '<=', $period->to)
            ->toBase()
            ->leftJoin('parties', 'parties.id', '=', 'broker_invoices.billing_customer_party_id')
            ->selectRaw("COALESCE(parties.name, 'Unassigned') as customer_name")
            ->selectRaw('COALESCE(SUM(broker_invoices.taxable_total), 0) as amount')
            ->groupBy('parties.name')
            ->orderByDesc('amount')
            ->limit(8)
            ->get();

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'name' => (string) $row->customer_name,
                'amount' => DecimalMoney::normalize($row->amount ?? 0),
            ];
        }

        return $result;
    }

    /**
     * @param  list<string>  $companyIds
     * @param  list<string>  $workflowContexts
     * @param  array<string, list<string>>|null  $companyWorkflows
     * @return list<array{name: string, amount: numeric-string}>
     */
    public function branchPerformance(array $companyIds, array $workflowContexts, DashboardPeriod $period, ?array $companyWorkflows = null): array
    {
        if ($companyIds === [] || ($companyWorkflows === null && $workflowContexts === [])) {
            return [];
        }

        $rows = $this->biltyQuery($companyIds, null, $workflowContexts, $companyWorkflows)
            ->whereDate('lorry_receipts.lr_date', '>=', $period->from)
            ->whereDate('lorry_receipts.lr_date', '<=', $period->to)
            ->toBase()
            ->leftJoin('branches', 'branches.id', '=', 'lorry_receipts.branch_id')
            ->selectRaw("COALESCE(branches.name, 'Unassigned') as branch_name")
            ->selectRaw('COALESCE(SUM(lorry_receipts.freight_total + COALESCE(lorry_receipts.additional_charges_total, 0)), 0) as amount')
            ->groupBy('branches.name')
            ->orderByDesc('amount')
            ->limit(12)
            ->get();

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'name' => (string) $row->branch_name,
                'amount' => DecimalMoney::normalize($row->amount ?? 0),
            ];
        }

        return $result;
    }

    /**
     * Completed trips use start_at in the company business window already resolved to dates.
     *
     * @param  list<string>  $companyIds
     * @return array{completed: int, distance_km: numeric-string, diesel_litres: numeric-string}
     */
    public function tripPerformance(array $companyIds, ?string $branchId, DashboardPeriod $period): array
    {
        if ($companyIds === []) {
            return ['completed' => 0, 'distance_km' => '0.0', 'diesel_litres' => '0.000'];
        }

        $trips = DB::table('trips')
            ->whereIn('company_id', $companyIds)
            ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
            ->whereNull('deleted_at')
            ->where('status', TripStatus::Completed->value)
            ->whereNotNull('start_at')
            ->where('start_at', '>=', $this->timestampStart($period->from))
            ->where('start_at', '<=', $this->timestampEnd($period->to));

        $completed = (clone $trips)->count();
        $distance = (clone $trips)->selectRaw('COALESCE(SUM(COALESCE(trip_distance, expected_distance, 0)), 0) as km')->value('km');

        $diesel = DB::table('trip_expenses')
            ->join('trips', 'trips.id', '=', 'trip_expenses.trip_id')
            ->whereIn('trips.company_id', $companyIds)
            ->when($branchId !== null, fn ($query) => $query->where('trips.branch_id', $branchId))
            ->whereNull('trip_expenses.deleted_at')
            ->whereNull('trips.deleted_at')
            ->where('trips.status', '!=', TripStatus::Cancelled->value)
            ->where('trip_expenses.is_diesel', true)
            ->whereDate('trip_expenses.expense_date', '>=', $period->from)
            ->whereDate('trip_expenses.expense_date', '<=', $period->to)
            ->selectRaw('COALESCE(SUM(trip_expenses.diesel_litres), 0) as litres')
            ->value('litres');

        return [
            'completed' => $completed,
            'distance_km' => DecimalMoney::normalize($distance ?? 0, 1),
            'diesel_litres' => DecimalMoney::normalize($diesel ?? 0, 3),
        ];
    }

    /**
     * @param  list<string>  $companyIds
     * @return list<array{month: string, trips: int}>
     */
    public function monthlyTripPerformance(array $companyIds, ?string $branchId, DashboardPeriod $period): array
    {
        $months = [];
        $cursor = CarbonImmutable::parse($period->to)->startOfMonth()->subMonthsNoOverflow(5);
        $end = CarbonImmutable::parse($period->to)->startOfMonth();
        while ($cursor->lessThanOrEqualTo($end)) {
            $months[$cursor->format('Y-m')] = ['month' => $cursor->format('Y-m'), 'trips' => 0];
            $cursor = $cursor->addMonthNoOverflow();
        }

        if ($companyIds === []) {
            return array_values($months);
        }

        $pgsql = DB::connection()->getDriverName() === 'pgsql';
        $query = DB::table('trips')
            ->whereIn('company_id', $companyIds)
            ->when($branchId !== null, fn ($inner) => $inner->where('branch_id', $branchId))
            ->whereNull('deleted_at')
            ->where('status', TripStatus::Completed->value)
            ->whereNotNull('start_at')
            ->where('start_at', '>=', $this->timestampStart(array_key_first($months).'-01'))
            ->where('start_at', '<=', $this->timestampEnd($period->to));

        $rows = ($pgsql
            ? $query->selectRaw("to_char(start_at AT TIME ZONE 'Asia/Kolkata', 'YYYY-MM') as month_key")
            : $query->selectRaw("DATE_FORMAT(CONVERT_TZ(start_at, '+00:00', '+05:30'), '%Y-%m') as month_key"))
            ->selectRaw('COUNT(*) as trip_count')
            ->groupBy('month_key')
            ->get();

        foreach ($rows as $row) {
            $key = (string) $row->month_key;
            if (isset($months[$key])) {
                $months[$key]['trips'] = (int) $row->trip_count;
            }
        }

        return array_values($months);
    }

    /**
     * Vehicle profit reuses trip freight and trip expense totals from completed trips.
     *
     * @param  list<string>  $companyIds
     * @return list<array{name: string, amount: numeric-string}>
     */
    public function vehicleProfitability(array $companyIds, ?string $branchId, DashboardPeriod $period): array
    {
        if ($companyIds === []) {
            return [];
        }

        $freightRows = DB::table('trips')
            ->join('vehicles', 'vehicles.id', '=', 'trips.vehicle_id')
            ->join('lorry_receipts', function ($join): void {
                $join->on('lorry_receipts.company_id', '=', 'trips.company_id')
                    ->where(function ($scope): void {
                        $scope->whereColumn('lorry_receipts.trip_id', 'trips.id')
                            ->orWhereColumn('lorry_receipts.id', 'trips.lorry_receipt_id');
                    });
            })
            ->whereIn('trips.company_id', $companyIds)
            ->when($branchId !== null, fn ($query) => $query->where('trips.branch_id', $branchId))
            ->whereNull('trips.deleted_at')
            ->where('trips.status', '!=', TripStatus::Cancelled->value)
            ->whereNotNull('trips.start_at')
            ->where('trips.start_at', '>=', $this->timestampStart($period->from))
            ->where('trips.start_at', '<=', $this->timestampEnd($period->to))
            ->whereNull('lorry_receipts.deleted_at')
            ->where('lorry_receipts.status', '!=', LrStatus::Cancelled->value)
            ->groupBy('vehicles.id', 'vehicles.registration_number')
            ->selectRaw('vehicles.registration_number as vehicle_name')
            ->selectRaw('COALESCE(SUM(lorry_receipts.freight_total + COALESCE(lorry_receipts.additional_charges_total, 0)), 0) as freight')
            ->get();

        $expenseRows = DB::table('trip_expenses')
            ->join('trips', 'trips.id', '=', 'trip_expenses.trip_id')
            ->join('vehicles', 'vehicles.id', '=', 'trips.vehicle_id')
            ->whereIn('trips.company_id', $companyIds)
            ->when($branchId !== null, fn ($query) => $query->where('trips.branch_id', $branchId))
            ->whereNull('trip_expenses.deleted_at')
            ->whereNull('trips.deleted_at')
            ->where('trips.status', '!=', TripStatus::Cancelled->value)
            ->whereNotNull('trips.start_at')
            ->where('trips.start_at', '>=', $this->timestampStart($period->from))
            ->where('trips.start_at', '<=', $this->timestampEnd($period->to))
            ->groupBy('vehicles.id', 'vehicles.registration_number')
            ->selectRaw('vehicles.registration_number as vehicle_name')
            ->selectRaw('COALESCE(SUM(trip_expenses.amount), 0) as expenses')
            ->get();

        $freight = [];
        foreach ($freightRows as $row) {
            $freight[(string) $row->vehicle_name] = DecimalMoney::normalize($row->freight ?? 0);
        }
        $expenses = [];
        foreach ($expenseRows as $row) {
            $expenses[(string) $row->vehicle_name] = DecimalMoney::normalize($row->expenses ?? 0);
        }

        $names = array_values(array_unique([...array_keys($freight), ...array_keys($expenses)]));
        $rows = [];
        foreach ($names as $name) {
            $rows[] = [
                'name' => $name !== '' ? $name : 'Unassigned',
                'amount' => bcsub($freight[$name] ?? DecimalMoney::zero(), $expenses[$name] ?? DecimalMoney::zero(), 2),
            ];
        }

        usort($rows, fn (array $left, array $right): int => bccomp($right['amount'], $left['amount'], 2));

        return array_slice($rows, 0, 8);
    }

    /**
     * Operating contribution across the selected period.
     * Daily buckets when the range is 45 days or shorter; otherwise monthly.
     *
     * @param  list<string>  $companyIds
     * @param  list<string>  $workflowContexts
     * @param  array<string, list<string>>|null  $companyWorkflows
     * @param  list<string>  $hireCompanyIds
     * @param  list<string>  $ownFleetCompanyIds
     * @return list<array{month: string, amount: numeric-string, revenue: numeric-string, expenses: numeric-string, profit: numeric-string, margin: string|null}>
     */
    public function monthlyProfitability(
        array $companyIds,
        ?string $branchId,
        array $workflowContexts,
        DashboardPeriod $period,
        ?array $companyWorkflows = null,
        array $hireCompanyIds = [],
        array $ownFleetCompanyIds = [],
    ): array {
        $fromDate = CarbonImmutable::parse($period->from)->startOfDay();
        $toDate = CarbonImmutable::parse($period->to)->startOfDay();
        $daily = ($fromDate->diffInDays($toDate) + 1) <= 45;
        $buckets = [];
        $cursor = $daily ? $fromDate : $fromDate->startOfMonth();
        $end = $daily ? $toDate : $toDate->startOfMonth();
        while ($cursor->lessThanOrEqualTo($end)) {
            $buckets[$cursor->format($daily ? 'Y-m-d' : 'Y-m')] = [
                'freight' => DecimalMoney::zero(),
                'hire' => DecimalMoney::zero(),
                'trip' => DecimalMoney::zero(),
                'partload' => DecimalMoney::zero(),
            ];
            $cursor = $daily ? $cursor->addDay() : $cursor->addMonthNoOverflow();
        }

        if ($companyIds === []) {
            return $this->profitabilityRows($buckets);
        }

        $from = $period->from;
        $pgsql = DB::connection()->getDriverName() === 'pgsql';

        if ($companyWorkflows !== null || $workflowContexts !== []) {
            $biltyQuery = $this->biltyQuery($companyIds, $branchId, $workflowContexts, $companyWorkflows)
                ->whereDate('lr_date', '>=', $from)
                ->whereDate('lr_date', '<=', $period->to)
                ->toBase();
            $biltyRows = ($pgsql
                ? ($daily
                    ? $biltyQuery->selectRaw("to_char(lr_date, 'YYYY-MM-DD') as month_key")
                    : $biltyQuery->selectRaw("to_char(lr_date, 'YYYY-MM') as month_key"))
                : ($daily
                    ? $biltyQuery->selectRaw("DATE_FORMAT(lr_date, '%Y-%m-%d') as month_key")
                    : $biltyQuery->selectRaw("DATE_FORMAT(lr_date, '%Y-%m') as month_key")))
                ->selectRaw('COALESCE(SUM(freight_total + COALESCE(additional_charges_total, 0)), 0) as freight')
                ->groupBy('month_key')
                ->get();
            foreach ($biltyRows as $row) {
                $key = (string) $row->month_key;
                if (isset($buckets[$key])) {
                    $buckets[$key]['freight'] = DecimalMoney::normalize($row->freight ?? 0);
                }
            }
        }

        if ($ownFleetCompanyIds !== []) {
            $expenseQuery = DB::table('trip_expenses')
                ->join('trips', 'trips.id', '=', 'trip_expenses.trip_id')
                ->whereIn('trips.company_id', $ownFleetCompanyIds)
                ->when($branchId !== null, fn ($query) => $query->where('trips.branch_id', $branchId))
                ->whereNull('trip_expenses.deleted_at')
                ->whereNull('trips.deleted_at')
                ->where('trips.status', '!=', TripStatus::Cancelled->value)
                ->whereDate('trip_expenses.expense_date', '>=', $from)
                ->whereDate('trip_expenses.expense_date', '<=', $period->to);
            $expenseRows = ($pgsql
                ? ($daily
                    ? $expenseQuery->selectRaw("to_char(trip_expenses.expense_date, 'YYYY-MM-DD') as month_key")
                    : $expenseQuery->selectRaw("to_char(trip_expenses.expense_date, 'YYYY-MM') as month_key"))
                : ($daily
                    ? $expenseQuery->selectRaw("DATE_FORMAT(trip_expenses.expense_date, '%Y-%m-%d') as month_key")
                    : $expenseQuery->selectRaw("DATE_FORMAT(trip_expenses.expense_date, '%Y-%m') as month_key")))
                ->selectRaw('COALESCE(SUM(trip_expenses.amount), 0) as expenses')
                ->groupBy('month_key')
                ->get();
            foreach ($expenseRows as $row) {
                $key = (string) $row->month_key;
                if (isset($buckets[$key])) {
                    $buckets[$key]['trip'] = DecimalMoney::normalize($row->expenses ?? 0);
                }
            }
        }

        if ($hireCompanyIds !== []) {
            $this->activeHireQuery($hireCompanyIds, $branchId)
                ->whereHas('lorryReceipt', function (Builder $lr) use ($from, $period): void {
                    $lr->where('status', '!=', LrStatus::Cancelled->value)
                        ->where('workflow_context', LrWorkflowContext::Broker->value)
                        ->whereDate('lr_date', '>=', $from)
                        ->whereDate('lr_date', '<=', $period->to);
                })
                ->with(['adjustments', 'customAmounts', 'vouchers', 'bookBalanceEntries', 'lorryReceipt:id,lr_date'])
                ->orderBy('id')
                ->chunkById(200, function ($hires) use (&$buckets, $daily): void {
                    foreach ($hires as $hire) {
                        $lrDate = $hire->lorryReceipt?->lr_date;
                        $bucket = $lrDate instanceof \DateTimeInterface
                            ? $lrDate->format($daily ? 'Y-m-d' : 'Y-m')
                            : ($daily ? substr((string) $lrDate, 0, 10) : substr((string) $lrDate, 0, 7));
                        if (! isset($buckets[$bucket])) {
                            continue;
                        }
                        $summary = $this->hireCalculations->summarize($hire);
                        $buckets[$bucket]['hire'] = bcadd(
                            $buckets[$bucket]['hire'],
                            bcadd($summary['net_payable'], $summary['tds_amount'], 2),
                            2,
                        );
                    }
                });
        }

        $partloadCompanyIds = $this->partloadCompanyIds($companyIds, $workflowContexts, $companyWorkflows);
        if ($partloadCompanyIds !== []) {
            $this->addMonthlyPartloadCost($buckets, $partloadCompanyIds, $branchId, $from, $period->to, $daily, $pgsql);
        }

        return $this->profitabilityRows($buckets);
    }

    /**
     * @param  list<string>  $companyIds
     * @param  list<string>  $workflowContexts
     * @param  array<string, list<string>>|null  $companyWorkflows
     * @return list<string>
     */
    private function partloadCompanyIds(array $companyIds, array $workflowContexts, ?array $companyWorkflows): array
    {
        if ($companyWorkflows === null) {
            return in_array(LrWorkflowContext::Partload->value, $workflowContexts, true) ? $companyIds : [];
        }

        $ids = [];
        foreach ($companyWorkflows as $companyId => $contexts) {
            if (in_array(LrWorkflowContext::Partload->value, $contexts, true)) {
                $ids[] = (string) $companyId;
            }
        }

        return $ids;
    }

    /**
     * @param  array<string, array{freight: numeric-string, hire: numeric-string, trip: numeric-string, partload: numeric-string}>  $months
     * @param  list<string>  $companyIds
     */
    private function addMonthlyPartloadCost(
        array &$months,
        array $companyIds,
        ?string $branchId,
        string $from,
        string $to,
        bool $daily,
        bool $pgsql,
    ): void {
        $challanQuery = DB::table('partload_challans')
            ->whereIn('company_id', $companyIds)
            ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
            ->whereNull('deleted_at')
            ->whereNull('partload_main_challan_id')
            ->where('status', '!=', 'cancelled')
            ->whereDate('challan_date', '>=', $from)
            ->whereDate('challan_date', '<=', $to);
        $challanRows = ($pgsql
            ? ($daily
                ? $challanQuery->selectRaw("to_char(challan_date, 'YYYY-MM-DD') as month_key")
                : $challanQuery->selectRaw("to_char(challan_date, 'YYYY-MM') as month_key"))
            : ($daily
                ? $challanQuery->selectRaw("DATE_FORMAT(challan_date, '%Y-%m-%d') as month_key")
                : $challanQuery->selectRaw("DATE_FORMAT(challan_date, '%Y-%m') as month_key")))
            ->selectRaw('COALESCE(SUM(COALESCE(truck_freight, 0) + COALESCE(labour_charge, 0) + COALESCE(kat, 0) + COALESCE(home_delivery_charge, 0)), 0) as total')
            ->groupBy('month_key')
            ->get();

        $mainQuery = DB::table('partload_main_challans')
            ->whereIn('company_id', $companyIds)
            ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
            ->whereNull('deleted_at')
            ->where('status', '!=', 'cancelled')
            ->whereDate('main_challan_date', '>=', $from)
            ->whereDate('main_challan_date', '<=', $to);
        $mainRows = ($pgsql
            ? ($daily
                ? $mainQuery->selectRaw("to_char(main_challan_date, 'YYYY-MM-DD') as month_key")
                : $mainQuery->selectRaw("to_char(main_challan_date, 'YYYY-MM') as month_key"))
            : ($daily
                ? $mainQuery->selectRaw("DATE_FORMAT(main_challan_date, '%Y-%m-%d') as month_key")
                : $mainQuery->selectRaw("DATE_FORMAT(main_challan_date, '%Y-%m') as month_key")))
            ->selectRaw('COALESCE(SUM(COALESCE(truck_freight, 0) + COALESCE(labour_charge, 0) + COALESCE(kat, 0) + COALESCE(home_delivery_charge, 0) + COALESCE(other_charge, 0)), 0) as total')
            ->groupBy('month_key')
            ->get();

        foreach ([...$challanRows, ...$mainRows] as $row) {
            $key = (string) $row->month_key;
            if (! isset($months[$key])) {
                continue;
            }
            $months[$key]['partload'] = bcadd($months[$key]['partload'], DecimalMoney::normalize($row->total ?? 0), 2);
        }
    }

    /**
     * @param  list<string>  $companyIds
     */
    public function hireCount(array $companyIds, ?string $branchId, DashboardPeriod $period): int
    {
        if ($companyIds === []) {
            return 0;
        }

        return $this->activeHireQuery($companyIds, $branchId)
            ->whereHas('lorryReceipt', function (Builder $lr) use ($period): void {
                $lr->where('status', '!=', LrStatus::Cancelled->value)
                    ->whereDate('lr_date', '>=', $period->from)
                    ->whereDate('lr_date', '<=', $period->to);
            })
            ->count();
    }

    /**
     * @param  list<string>  $companyIds
     */
    public function pendingHireCount(array $companyIds, ?string $branchId): int
    {
        if ($companyIds === []) {
            return 0;
        }

        return LorryReceipt::query()
            ->whereIn('company_id', $companyIds)
            ->when($branchId !== null, fn (Builder $query) => $query->where('branch_id', $branchId))
            ->where('workflow_context', LrWorkflowContext::Broker->value)
            ->where('status', LrStatus::Pending->value)
            ->whereDoesntHave('lorryHire', fn (Builder $hire) => $hire->whereNull('deleted_at'))
            ->count();
    }

    /**
     * @param  list<string>  $companyIds
     */
    public function pendingPodCount(array $companyIds, ?string $branchId): int
    {
        if ($companyIds === []) {
            return 0;
        }

        return LorryReceipt::query()
            ->whereIn('company_id', $companyIds)
            ->when($branchId !== null, fn (Builder $query) => $query->where('branch_id', $branchId))
            ->where('workflow_context', LrWorkflowContext::Broker->value)
            ->where('status', LrStatus::Delivered->value)
            ->where(function (Builder $outer): void {
                $outer->whereDoesntHave('delivery', fn (Builder $delivery) => $delivery->whereNull('deleted_at'))
                    ->orWhereHas('delivery', function (Builder $delivery): void {
                        $delivery->whereNull('deleted_at')
                            ->where(function (Builder $inner): void {
                                $inner->whereNull('memo_number')
                                    ->orWhere('memo_number', '')
                                    ->orWhere('status', 'pending');
                            });
                    });
            })
            ->count();
    }

    /**
     * @param  list<string>  $companyIds
     * @return array{outgoing_challans: int, completed_deliveries: int, in_transit: int}
     */
    public function partloadVolume(array $companyIds, ?string $branchId, DashboardPeriod $period): array
    {
        if ($companyIds === []) {
            return ['outgoing_challans' => 0, 'completed_deliveries' => 0, 'in_transit' => 0];
        }

        $challans = DB::table('partload_challans')
            ->whereIn('company_id', $companyIds)
            ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
            ->whereNull('deleted_at')
            ->where('status', '!=', 'cancelled')
            ->whereDate('challan_date', '>=', $period->from)
            ->whereDate('challan_date', '<=', $period->to)
            ->count();

        $deliveries = DB::table('partload_delivery_receipts')
            ->whereIn('company_id', $companyIds)
            ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
            ->whereNull('deleted_at')
            ->where('status', '!=', 'cancelled')
            ->whereDate('dr_date', '>=', $period->from)
            ->whereDate('dr_date', '<=', $period->to)
            ->count();

        $inTransit = LorryReceipt::query()
            ->whereIn('company_id', $companyIds)
            ->when($branchId !== null, fn (Builder $query) => $query->where('branch_id', $branchId))
            ->where('workflow_context', LrWorkflowContext::Partload->value)
            ->where('status', LrStatus::InProgress->value)
            ->count();

        return [
            'outgoing_challans' => $challans,
            'completed_deliveries' => $deliveries,
            'in_transit' => $inTransit,
        ];
    }

    /**
     * @param  list<string>  $companyIds
     * @return array{pending_loading: int, pending_forwarding: int, pending_deliveries: int}
     */
    public function partloadPending(array $companyIds, ?string $branchId): array
    {
        if ($companyIds === []) {
            return ['pending_loading' => 0, 'pending_forwarding' => 0, 'pending_deliveries' => 0];
        }

        $pendingLoading = LorryReceipt::query()
            ->whereIn('company_id', $companyIds)
            ->when($branchId !== null, fn (Builder $query) => $query->where('branch_id', $branchId))
            ->where('workflow_context', LrWorkflowContext::Partload->value)
            ->where('status', LrStatus::Pending->value)
            ->whereDoesntHave('partloadChallanLines', function (Builder $query): void {
                $query->whereNull('deleted_at')
                    ->whereHas('challan', fn (Builder $challan) => $challan->whereNull('deleted_at')->where('status', '!=', 'cancelled'));
            })
            ->count();

        $pendingForward = DB::table('partload_inward_lines')
            ->join('partload_inward_registers', 'partload_inward_registers.id', '=', 'partload_inward_lines.partload_inward_register_id')
            ->whereIn('partload_inward_lines.company_id', $companyIds)
            ->when($branchId !== null, fn ($query) => $query->where('partload_inward_registers.branch_id', $branchId))
            ->whereNull('partload_inward_lines.deleted_at')
            ->whereNull('partload_inward_registers.deleted_at')
            ->where('partload_inward_lines.disposition', 'forward')
            ->where('partload_inward_lines.status', 'pending')
            ->count();

        $pendingDeliveries = DB::table('partload_inward_lines')
            ->join('partload_inward_registers', 'partload_inward_registers.id', '=', 'partload_inward_lines.partload_inward_register_id')
            ->whereIn('partload_inward_lines.company_id', $companyIds)
            ->when($branchId !== null, fn ($query) => $query->where('partload_inward_registers.branch_id', $branchId))
            ->whereNull('partload_inward_lines.deleted_at')
            ->whereNull('partload_inward_registers.deleted_at')
            ->where('partload_inward_lines.disposition', 'delivery')
            ->where('partload_inward_lines.status', 'pending')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('partload_delivery_receipts')
                    ->whereColumn('partload_delivery_receipts.partload_inward_line_id', 'partload_inward_lines.id')
                    ->whereNull('partload_delivery_receipts.deleted_at');
            })
            ->count();

        return [
            'pending_loading' => $pendingLoading,
            'pending_forwarding' => $pendingForward,
            'pending_deliveries' => $pendingDeliveries,
        ];
    }

    /**
     * @param  list<string>  $companyIds
     */
    public function vehiclesUsedInPeriod(array $companyIds, ?string $branchId, DashboardPeriod $period): int
    {
        if ($companyIds === []) {
            return 0;
        }

        return (int) DB::table('trips')
            ->whereIn('company_id', $companyIds)
            ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
            ->whereNull('deleted_at')
            ->where('status', '!=', TripStatus::Cancelled->value)
            ->whereNotNull('vehicle_id')
            ->whereNotNull('start_at')
            ->where('start_at', '>=', $this->timestampStart($period->from))
            ->where('start_at', '<=', $this->timestampEnd($period->to))
            ->distinct()
            ->count('vehicle_id');
    }

    /**
     * @param  array<string, array{freight: numeric-string, hire: numeric-string, trip: numeric-string, partload: numeric-string}>  $months
     * @return list<array{month: string, amount: numeric-string, revenue: numeric-string, expenses: numeric-string, profit: numeric-string, margin: string|null}>
     */
    private function profitabilityRows(array $months): array
    {
        $rows = [];
        foreach ($months as $month => $totals) {
            $expenses = bcadd(bcadd($totals['hire'], $totals['trip'], 2), $totals['partload'], 2);
            $profit = bcsub($totals['freight'], $expenses, 2);
            $margin = null;
            if (bccomp($totals['freight'], '0', 2) !== 0) {
                $margin = bcmul(bcdiv($profit, $totals['freight'], 6), '100', 2);
            }
            $rows[] = [
                'month' => (string) $month,
                'revenue' => $totals['freight'],
                'expenses' => $expenses,
                'amount' => $profit,
                'profit' => $profit,
                'margin' => $margin,
            ];
        }

        return $rows;
    }

    /**
     * @param  list<string>  $companyIds
     * @param  list<string>  $workflowContexts
     * @param  array<string, list<string>>|null  $companyWorkflows
     * @return Builder<LorryReceipt>
     */
    private function biltyQuery(
        array $companyIds,
        ?string $branchId,
        array $workflowContexts,
        ?array $companyWorkflows = null,
    ): Builder {
        $query = LorryReceipt::query()
            ->when($branchId !== null, fn (Builder $inner) => $inner->where('lorry_receipts.branch_id', $branchId))
            ->where('lorry_receipts.status', '!=', LrStatus::Cancelled->value);

        if ($companyWorkflows !== null) {
            if ($workflowContexts !== []) {
                $companyWorkflows = array_map(
                    fn (array $contexts): array => array_values(array_intersect($contexts, $workflowContexts)),
                    $companyWorkflows,
                );
            }
            $this->constrainCompanyWorkflows($query, $companyWorkflows, 'lorry_receipts.workflow_context');

            return $query;
        }

        return $query
            ->whereIn('lorry_receipts.company_id', $companyIds)
            ->whereIn('lorry_receipts.workflow_context', $workflowContexts);
    }

    /**
     * @param  list<string>  $companyIds
     * @param  list<string>  $workflowContexts
     * @param  array<string, list<string>>|null  $companyWorkflows
     * @param  array<string, bool>|null  $customBrokerByCompany
     * @return Builder<BrokerInvoice>
     */
    private function invoiceQuery(
        array $companyIds,
        ?string $branchId,
        array $workflowContexts,
        bool $includeCustomBroker,
        ?array $companyWorkflows = null,
        ?array $customBrokerByCompany = null,
    ): Builder {
        $query = BrokerInvoice::query()
            ->when($branchId !== null, fn (Builder $inner) => $inner->where('broker_invoices.branch_id', $branchId))
            ->whereIn('broker_invoices.status', [BrokerInvoiceStatus::Issued->value, BrokerInvoiceStatus::Paid->value]);

        if ($companyWorkflows !== null) {
            $query->where(function (Builder $scope) use ($companyWorkflows, $customBrokerByCompany): void {
                $started = false;
                foreach ($this->groupCompanyWorkflows($companyWorkflows) as $group) {
                    $includeCustom = false;
                    foreach ($group['ids'] as $companyId) {
                        if (($customBrokerByCompany[$companyId] ?? false) === true) {
                            $includeCustom = true;
                            break;
                        }
                    }

                    $method = $started ? 'orWhere' : 'where';
                    $scope->{$method}(function (Builder $inner) use ($group, $includeCustom): void {
                        $inner->whereIn('broker_invoices.company_id', $group['ids'])
                            ->where(function (Builder $invoiceScope) use ($group, $includeCustom): void {
                                if ($group['contexts'] !== []) {
                                    $invoiceScope->whereHas('lines.lorryReceipt', function (Builder $lr) use ($group): void {
                                        $lr->whereIn('workflow_context', $group['contexts']);
                                    });
                                }
                                if ($includeCustom) {
                                    $method = $group['contexts'] === [] ? 'whereDoesntHave' : 'orWhereDoesntHave';
                                    $invoiceScope->{$method}('lines', fn (Builder $line) => $line->whereNotNull('lorry_receipt_id'));
                                }
                                if ($group['contexts'] === [] && ! $includeCustom) {
                                    $invoiceScope->whereRaw('1 = 0');
                                }
                            });
                    });
                    $started = true;
                }
                if (! $started) {
                    $scope->whereRaw('1 = 0');
                }
            });

            return $query;
        }

        return $query
            ->whereIn('broker_invoices.company_id', $companyIds)
            ->where(function (Builder $scope) use ($workflowContexts, $includeCustomBroker): void {
                if ($workflowContexts !== []) {
                    $scope->whereHas('lines.lorryReceipt', function (Builder $lr) use ($workflowContexts): void {
                        $lr->whereIn('workflow_context', $workflowContexts);
                    });
                }
                if ($includeCustomBroker) {
                    $method = $workflowContexts === [] ? 'whereDoesntHave' : 'orWhereDoesntHave';
                    $scope->{$method}('lines', fn (Builder $line) => $line->whereNotNull('lorry_receipt_id'));
                }
            });
    }

    /**
     * @param  Builder<LorryReceipt>  $query
     * @param  array<string, list<string>>  $companyWorkflows
     */
    private function constrainCompanyWorkflows(Builder $query, array $companyWorkflows, string $contextColumn): void
    {
        $query->where(function (Builder $scope) use ($companyWorkflows, $contextColumn): void {
            $started = false;
            foreach ($this->groupCompanyWorkflows($companyWorkflows) as $group) {
                if ($group['contexts'] === []) {
                    continue;
                }

                $method = $started ? 'orWhere' : 'where';
                $scope->{$method}(function (Builder $inner) use ($group, $contextColumn): void {
                    $inner->whereIn('lorry_receipts.company_id', $group['ids'])
                        ->whereIn($contextColumn, $group['contexts']);
                });
                $started = true;
            }
            if (! $started) {
                $scope->whereRaw('1 = 0');
            }
        });
    }

    /**
     * @param  array<string, list<string>>  $companyWorkflows
     * @return list<array{ids: list<string>, contexts: list<string>}>
     */
    private function groupCompanyWorkflows(array $companyWorkflows): array
    {
        $groups = [];
        foreach ($companyWorkflows as $companyId => $contexts) {
            $normalized = array_values(array_unique($contexts));
            sort($normalized);
            $key = implode(',', $normalized);
            if (! isset($groups[$key])) {
                $groups[$key] = ['ids' => [], 'contexts' => $normalized];
            }
            $groups[$key]['ids'][] = (string) $companyId;
        }

        return array_values($groups);
    }

    private function timestampStart(string $date): string
    {
        return CarbonImmutable::parse($date.' 00:00:00', 'Asia/Kolkata')->utc()->format('Y-m-d H:i:s');
    }

    private function timestampEnd(string $date): string
    {
        return CarbonImmutable::parse($date.' 23:59:59', 'Asia/Kolkata')->utc()->format('Y-m-d H:i:s');
    }

    /**
     * @param  list<string>  $companyIds
     * @return Builder<LorryHire>
     */
    private function activeHireQuery(array $companyIds, ?string $branchId): Builder
    {
        return LorryHire::query()
            ->whereIn('company_id', $companyIds)
            ->when($branchId !== null, fn (Builder $query) => $query->where('branch_id', $branchId))
            ->where('status', '!=', LorryHireStatus::Cancelled->value)
            ->whereHas('lorryReceipt', function (Builder $lr): void {
                $lr->where('status', '!=', LrStatus::Cancelled->value)
                    ->where('workflow_context', LrWorkflowContext::Broker->value);
            });
    }
}
