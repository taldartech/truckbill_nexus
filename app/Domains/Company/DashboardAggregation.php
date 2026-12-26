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
     * @return array<string, array{count: int, freight: numeric-string}>
     */
    public function biltyTotalsByContext(
        array $companyIds,
        ?string $branchId,
        array $workflowContexts,
        DashboardPeriod $period,
    ): array {
        $totals = [];
        foreach ($workflowContexts as $context) {
            $totals[$context] = ['count' => 0, 'freight' => DecimalMoney::zero()];
        }

        if ($companyIds === [] || $workflowContexts === []) {
            return $totals;
        }

        $rows = $this->biltyQuery($companyIds, $branchId, $workflowContexts)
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

        $periodHires = $this->activeHireQuery($companyIds, $branchId)
            ->whereHas('lorryReceipt', function (Builder $lr) use ($period): void {
                $lr->where('status', '!=', LrStatus::Cancelled->value)
                    ->where('workflow_context', LrWorkflowContext::Broker->value)
                    ->whereDate('lr_date', '>=', $period->from)
                    ->whereDate('lr_date', '<=', $period->to);
            })
            ->with(['adjustments', 'customAmounts', 'vouchers', 'bookBalanceEntries', 'lorryReceipt:id,freight_total'])
            ->get();

        $hireCost = DecimalMoney::zero();
        $hiredFreight = DecimalMoney::zero();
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
            ->when($branchId !== null, fn (Builder $inner) => $inner->where('branch_id', $branchId))
            ->where('status', '!=', LrStatus::Cancelled->value);

        if ($companyWorkflows !== null) {
            $this->constrainCompanyWorkflows($query, $companyWorkflows, 'workflow_context');

            return $query;
        }

        return $query
            ->whereIn('company_id', $companyIds)
            ->whereIn('workflow_context', $workflowContexts);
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
            ->when($branchId !== null, fn (Builder $inner) => $inner->where('branch_id', $branchId))
            ->whereIn('status', [BrokerInvoiceStatus::Issued->value, BrokerInvoiceStatus::Paid->value]);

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
                        $inner->whereIn('company_id', $group['ids'])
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
            ->whereIn('company_id', $companyIds)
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
                    $inner->whereIn('company_id', $group['ids'])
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
