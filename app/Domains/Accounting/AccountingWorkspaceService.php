<?php

namespace App\Domains\Accounting;

use App\Domains\Accounting\Enums\AccountingPostingStatus;
use App\Domains\Accounting\Enums\AccountingVoucherStatus;
use App\Domains\Accounting\Enums\AccountingVoucherType;
use App\Domains\Accounting\Enums\AccountNature;
use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Models\AccountingPeriod;
use App\Models\AccountingPostingLink;
use App\Models\AccountingVoucher;
use App\Models\AccountingVoucherLine;
use App\Models\Branch;
use App\Models\BrokerInvoice;
use App\Models\Company;
use App\Models\GlLedger;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Branch/Company accounting workspace queries — Day Book, Ledger, Trial Balance.
 */
final class AccountingWorkspaceService
{
    /**
     * Year-end close vouchers are omitted from statements so historical profit and loss
     * stays unchanged. A year-end opening voucher on or before the report start replaces
     * earlier history so balance-sheet accounts open at the carried amounts without
     * being added twice.
     *
     * @var array<string, array{exclude_ids: list<string>, opening_voucher_id: string|null, opening_on: string|null}>
     */
    private array $yearEndCarryCache = [];

    public function __construct(
        private readonly ChartOfAccountsBootstrapService $coa = new ChartOfAccountsBootstrapService,
        private readonly AccountingPeriodService $periods = new AccountingPeriodService,
    ) {}

    /**
     * @return array{groups: int, ledgers: int, period_label: string|null}
     */
    public function bootstrap(Company $company): array
    {
        $seeded = $this->coa->ensureDefaults($company);
        $period = $this->periods->ensureCurrentFinancialYear($company);

        return [
            'groups' => $seeded['groups'],
            'ledgers' => $seeded['ledgers'],
            'period_label' => $period->label,
        ];
    }

    /**
     * Authoritative dashboard KPIs from posted GL closing balances (current FY to today).
     *
     * @param  list<string>|null  $branchIds
     * @return list<array{key: string, label: string, amount: numeric-string, href: string|null}>
     */
    public function dashboardMetrics(Company $company, ?Branch $branch = null, ?array $branchIds = null): array
    {
        $this->coa->ensureDefaults($company);
        $period = $this->periods->ensureCurrentFinancialYear($company);
        $fyStart = $period->starts_on->toDateString();
        $asOf = CompanyBusinessClock::today($company);
        $pnl = $this->profitAndLoss($company, $fyStart, $asOf, $branch, $branchIds);

        $balance = function (string $name) use ($company, $fyStart, $asOf, $branch, $branchIds): string {
            $ledger = GlLedger::query()
                ->where('company_id', $company->id)
                ->where('name', $name)
                ->whereNull('deleted_at')
                ->first();
            if ($ledger === null) {
                return '0.00';
            }
            $statement = $this->ledgerStatement($company, $ledger, $fyStart, $asOf, $branch, null, $branchIds);

            return $this->absoluteNet($statement['closing_debit'], $statement['closing_credit']);
        };

        $directExpenses = '0.00';
        $indirectExpenses = '0.00';
        foreach ($this->activeLedgers($company) as $ledger) {
            if ($ledger->nature !== AccountNature::Expense) {
                continue;
            }
            $statement = $this->ledgerStatement($company, $ledger, $fyStart, $asOf, $branch, null, $branchIds);
            $amount = $this->absoluteNet($statement['closing_debit'], $statement['closing_credit']);
            $groupName = $ledger->accountGroup?->name;
            if ($groupName === 'Indirect Expenses') {
                $indirectExpenses = bcadd($indirectExpenses, $amount, 2);
            } else {
                $directExpenses = bcadd($directExpenses, $amount, 2);
            }
        }

        $gstLiability = bcadd(
            bcadd($balance('Output CGST'), $balance('Output SGST'), 2),
            $balance('Output IGST'),
            2,
        );

        return [
            ['key' => 'cash', 'label' => 'Cash Balance', 'amount' => $this->cashOrBankBookBalance($company, 'cash', $fyStart, $asOf, $branch, $branchIds), 'href' => route('branch.accounting.reports.cash-book', absolute: false)],
            ['key' => 'bank', 'label' => 'Bank Balance', 'amount' => $this->cashOrBankBookBalance($company, 'bank', $fyStart, $asOf, $branch, $branchIds), 'href' => route('branch.accounting.reports.bank-book', absolute: false)],
            ['key' => 'receivable', 'label' => 'Accounts Receivable', 'amount' => $balance('Customer Receivables'), 'href' => route('branch.accounting.reports.outstanding', absolute: false)],
            ['key' => 'payable', 'label' => 'Accounts Payable', 'amount' => bcadd(bcadd($balance('Transporter Payables'), $balance('Vendor Payables'), 2), $balance('Driver Payables'), 2), 'href' => route('branch.accounting.reports.outstanding', absolute: false)],
            ['key' => 'revenue', 'label' => 'Revenue', 'amount' => $pnl['total_income'], 'href' => route('branch.accounting.reports.profit-and-loss', absolute: false)],
            ['key' => 'direct_expenses', 'label' => 'Direct Expenses', 'amount' => $directExpenses, 'href' => route('branch.accounting.reports.profit-and-loss', absolute: false)],
            ['key' => 'indirect_expenses', 'label' => 'Indirect Expenses', 'amount' => $indirectExpenses, 'href' => route('branch.accounting.reports.profit-and-loss', absolute: false)],
            ['key' => 'gross_profit', 'label' => 'Gross Profit', 'amount' => bcsub($pnl['total_income'], $directExpenses, 2), 'href' => route('branch.accounting.reports.profit-and-loss', absolute: false)],
            ['key' => 'net_profit', 'label' => 'Net Profit', 'amount' => $pnl['net_profit'], 'href' => route('branch.accounting.reports.profit-and-loss', absolute: false)],
            ['key' => 'gst', 'label' => 'GST Liability', 'amount' => $gstLiability, 'href' => route('branch.accounting.reports.tax-summary', absolute: false)],
            ['key' => 'tds_payable', 'label' => 'TDS Payable', 'amount' => $balance('TDS Payable'), 'href' => route('branch.accounting.reports.tax-summary', absolute: false)],
            ['key' => 'tds_receivable', 'label' => 'TDS Receivable', 'amount' => $balance('TDS Receivable'), 'href' => route('branch.accounting.reports.tax-summary', absolute: false)],
            ['key' => 'advances', 'label' => 'Outstanding Advances', 'amount' => bcadd(bcadd($balance('Customer Advances'), $balance('Transporter Advances'), 2), $balance('Driver Advances'), 2), 'href' => route('branch.accounting.reports.outstanding', absolute: false)],
        ];
    }

    /**
     * @return LengthAwarePaginator<int, AccountingVoucher>
     */
    public function dayBook(
        Company $company,
        ?Branch $branch = null,
        ?string $fromDate = null,
        ?string $toDate = null,
        ?string $voucherType = null,
        int $perPage = 25,
        ?string $financialYearId = null,
    ): LengthAwarePaginator {
        $builder = AccountingVoucher::query()
            ->where('company_id', $company->id)
            ->where('status', AccountingVoucherStatus::Posted->value)
            ->whereNull('deleted_at')
            ->with(['lines.ledger', 'branch'])
            ->orderByDesc('voucher_date')
            ->orderByDesc('created_at');

        if ($branch !== null) {
            $builder->where(function ($query) use ($branch): void {
                $query->where('branch_id', $branch->id)->orWhereNull('branch_id');
            });
        }

        if (filled($financialYearId)) {
            $financialYear = AccountingPeriod::query()
                ->where('company_id', $company->id)
                ->whereKey($financialYearId)
                ->firstOrFail();
            $builder->whereDate('voucher_date', '>=', $financialYear->starts_on->toDateString())
                ->whereDate('voucher_date', '<=', $financialYear->ends_on->toDateString());
        }

        if (filled($fromDate)) {
            $builder->whereDate('voucher_date', '>=', $fromDate);
        }

        if (filled($toDate)) {
            $builder->whereDate('voucher_date', '<=', $toDate);
        }

        if (filled($voucherType)) {
            $builder->where('voucher_type', $voucherType);
        }

        return $builder->paginate($perPage);
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public function financialYearOptions(Company $company): array
    {
        return array_values(AccountingPeriod::query()
            ->where('company_id', $company->id)
            ->orderByDesc('starts_on')
            ->get(['id', 'label'])
            ->map(fn (AccountingPeriod $period): array => [
                'value' => (string) $period->id,
                'label' => (string) $period->label,
            ])
            ->all());
    }

    /**
     * @param  list<string>|null  $branchIds
     * @return array{
     *     ledger: GlLedger,
     *     opening_debit: numeric-string,
     *     opening_credit: numeric-string,
     *     rows: list<array{
     *         date: string,
     *         voucher_type: string,
     *         voucher_number: string,
     *         particulars: string,
     *         narration: string|null,
     *         debit: numeric-string,
     *         credit: numeric-string,
     *         balance: numeric-string,
     *         balance_side: string,
     *         voucher_id: string
     *     }>,
     *     period_debit: numeric-string,
     *     period_credit: numeric-string,
     *     unfiltered_count: int,
     *     is_filtered: bool,
     *     is_negative_cash: bool,
     *     closing_debit: numeric-string,
     *     closing_credit: numeric-string
     * }
     */
    public function ledgerStatement(
        Company $company,
        GlLedger $ledger,
        ?string $fromDate = null,
        ?string $toDate = null,
        ?Branch $branch = null,
        ?string $searchQuery = null,
        ?array $branchIds = null,
    ): array {
        if ($ledger->company_id !== $company->id) {
            throw new Exceptions\AccountingDomainException('Ledger does not belong to company.');
        }

        if ($branchIds === []) {
            return [
                'ledger' => $ledger,
                'opening_debit' => '0.00',
                'opening_credit' => '0.00',
                'period_debit' => '0.00',
                'period_credit' => '0.00',
                'rows' => [],
                'unfiltered_count' => 0,
                'is_filtered' => trim((string) ($searchQuery ?? '')) !== '',
                'is_negative_cash' => false,
                'closing_debit' => '0.00',
                'closing_credit' => '0.00',
            ];
        }

        $from = filled($fromDate)
            ? CarbonImmutable::parse($fromDate)->startOfDay()
            : $this->periods->ensureCurrentFinancialYear($company)->starts_on->toImmutable()->startOfDay();
        $to = filled($toDate)
            ? CarbonImmutable::parse($toDate)->endOfDay()
            : CompanyBusinessClock::now($company)->endOfDay();

        $carry = $this->yearEndCarry($company, $from->toDateString());

        $openingQuery = AccountingVoucherLine::query()
            ->join('accounting_vouchers', 'accounting_vouchers.id', '=', 'accounting_voucher_lines.accounting_voucher_id')
            ->where('accounting_voucher_lines.company_id', $company->id)
            ->where('accounting_voucher_lines.gl_ledger_id', $ledger->id)
            ->where('accounting_vouchers.status', AccountingVoucherStatus::Posted->value)
            ->whereNull('accounting_vouchers.deleted_at');

        if ($carry['opening_voucher_id'] !== null && $carry['opening_on'] !== null) {
            $openingQuery->where(function ($query) use ($carry, $from): void {
                $query->where('accounting_vouchers.id', $carry['opening_voucher_id'])
                    ->orWhere(function ($query) use ($carry, $from): void {
                        $query->whereDate('accounting_vouchers.voucher_date', '>=', $carry['opening_on'])
                            ->whereDate('accounting_vouchers.voucher_date', '<', $from->toDateString());
                        if ($carry['exclude_ids'] !== []) {
                            $query->whereNotIn('accounting_vouchers.id', $carry['exclude_ids']);
                        }
                    });
            });
        } else {
            $openingQuery->whereDate('accounting_vouchers.voucher_date', '<', $from->toDateString());
            if ($carry['exclude_ids'] !== []) {
                $openingQuery->whereNotIn('accounting_vouchers.id', $carry['exclude_ids']);
            }
        }

        if ($branchIds !== null) {
            $openingQuery->where(function ($query) use ($branchIds): void {
                $query->whereIn('accounting_vouchers.branch_id', $branchIds)
                    ->orWhereNull('accounting_vouchers.branch_id');
            });
        } elseif ($branch !== null) {
            $openingQuery->where(function ($query) use ($branch): void {
                $query->where('accounting_vouchers.branch_id', $branch->id)
                    ->orWhereNull('accounting_vouchers.branch_id');
            });
        }

        $openingDebit = (string) ($openingQuery->clone()->sum('accounting_voucher_lines.debit_amount') ?: '0');
        $openingCredit = (string) ($openingQuery->clone()->sum('accounting_voucher_lines.credit_amount') ?: '0');
        $openingDebit = number_format((float) $openingDebit, 2, '.', '');
        $openingCredit = number_format((float) $openingCredit, 2, '.', '');

        $linesQuery = AccountingVoucherLine::query()
            ->join('accounting_vouchers', 'accounting_vouchers.id', '=', 'accounting_voucher_lines.accounting_voucher_id')
            ->where('accounting_voucher_lines.company_id', $company->id)
            ->where('accounting_voucher_lines.gl_ledger_id', $ledger->id)
            ->where('accounting_vouchers.status', AccountingVoucherStatus::Posted->value)
            ->whereNull('accounting_vouchers.deleted_at')
            ->whereDate('accounting_vouchers.voucher_date', '>=', $from->toDateString())
            ->whereDate('accounting_vouchers.voucher_date', '<=', $to->toDateString())
            ->when($carry['exclude_ids'] !== [], function ($query) use ($carry) {
                $query->whereNotIn('accounting_vouchers.id', $carry['exclude_ids']);
            })
            ->orderBy('accounting_vouchers.voucher_date')
            ->orderBy('accounting_vouchers.created_at')
            ->select([
                'accounting_voucher_lines.*',
                'accounting_vouchers.voucher_date',
                'accounting_vouchers.voucher_type',
                'accounting_vouchers.voucher_number',
                'accounting_vouchers.narration as voucher_narration',
            ]);

        if ($branchIds !== null) {
            $linesQuery->where(function ($query) use ($branchIds): void {
                $query->whereIn('accounting_vouchers.branch_id', $branchIds)
                    ->orWhereNull('accounting_vouchers.branch_id');
            });
        } elseif ($branch !== null) {
            $linesQuery->where(function ($query) use ($branch): void {
                $query->where('accounting_vouchers.branch_id', $branch->id)
                    ->orWhereNull('accounting_vouchers.branch_id');
            });
        }

        $running = bcsub($openingDebit, $openingCredit, 2);
        $rows = [];
        $periodDebit = '0.00';
        $periodCredit = '0.00';

        foreach ($linesQuery->get() as $line) {
            $debit = number_format((float) $line->debit_amount, 2, '.', '');
            $credit = number_format((float) $line->credit_amount, 2, '.', '');
            $periodDebit = bcadd($periodDebit, $debit, 2);
            $periodCredit = bcadd($periodCredit, $credit, 2);
            $running = bcadd($running, bcsub($debit, $credit, 2), 2);
            $side = bccomp($running, '0', 2) >= 0 ? 'Dr' : 'Cr';
            $rows[] = [
                'date' => CarbonImmutable::parse((string) $line->voucher_date)->toDateString(),
                'voucher_type' => (string) $line->voucher_type,
                'voucher_number' => (string) $line->voucher_number,
                'particulars' => (string) ($line->narration ?: $line->voucher_narration ?: $ledger->name),
                'narration' => $line->voucher_narration ? (string) $line->voucher_narration : null,
                'debit' => $debit,
                'credit' => $credit,
                'balance' => number_format(abs((float) $running), 2, '.', ''),
                'balance_side' => $side,
                'voucher_id' => (string) $line->accounting_voucher_id,
            ];
        }

        $unfilteredCount = count($rows);
        $cleanSearch = trim((string) ($searchQuery ?? ''));
        $isFiltered = $cleanSearch !== '';
        if ($isFiltered) {
            $needle = mb_strtolower($cleanSearch);
            $rows = array_values(array_filter(
                $rows,
                static function (array $row) use ($needle): bool {
                    $haystack = mb_strtolower(
                        $row['voucher_number'].' '.$row['particulars'].' '.($row['narration'] ?? '').' '.$row['date'],
                    );

                    return str_contains($haystack, $needle);
                },
            ));
        }

        $closing = bcadd(bcsub($openingDebit, $openingCredit, 2), bcsub($periodDebit, $periodCredit, 2), 2);
        $closingDebit = bccomp($closing, '0', 2) >= 0 ? $closing : '0.00';
        $closingCredit = bccomp($closing, '0', 2) < 0 ? number_format(abs((float) $closing), 2, '.', '') : '0.00';

        return [
            'ledger' => $ledger,
            'opening_debit' => $openingDebit,
            'opening_credit' => $openingCredit,
            'period_debit' => $periodDebit,
            'period_credit' => $periodCredit,
            'rows' => $rows,
            'unfiltered_count' => $unfilteredCount,
            'is_filtered' => $isFiltered,
            'is_negative_cash' => $ledger->name === 'Cash' && bccomp($closingCredit, '0', 2) === 1,
            'closing_debit' => $closingDebit,
            'closing_credit' => $closingCredit,
        ];
    }

    /**
     * @return list<array{
     *     ledger_id: string,
     *     ledger_name: string,
     *     group_name: string,
     *     opening_debit: numeric-string,
     *     opening_credit: numeric-string,
     *     period_debit: numeric-string,
     *     period_credit: numeric-string,
     *     closing_debit: numeric-string,
     *     closing_credit: numeric-string
     * }>
     */
    public function trialBalance(
        Company $company,
        ?string $fromDate = null,
        ?string $toDate = null,
        ?Branch $branch = null,
    ): array {
        $from = filled($fromDate)
            ? CarbonImmutable::parse($fromDate)->toDateString()
            : $this->periods->ensureCurrentFinancialYear($company)->starts_on->toDateString();
        $to = filled($toDate)
            ? CarbonImmutable::parse($toDate)->toDateString()
            : CarbonImmutable::now('Asia/Kolkata')->toDateString();

        $ledgers = GlLedger::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->with('accountGroup')
            ->orderBy('name')
            ->get();

        $rows = [];
        foreach ($ledgers as $ledger) {
            $statement = $this->ledgerStatement($company, $ledger, $from, $to, $branch);
            $periodDebit = '0.00';
            $periodCredit = '0.00';
            foreach ($statement['rows'] as $row) {
                $periodDebit = bcadd($periodDebit, $row['debit'], 2);
                $periodCredit = bcadd($periodCredit, $row['credit'], 2);
            }

            if (
                bccomp($statement['opening_debit'], '0', 2) === 0
                && bccomp($statement['opening_credit'], '0', 2) === 0
                && bccomp($periodDebit, '0', 2) === 0
                && bccomp($periodCredit, '0', 2) === 0
            ) {
                continue;
            }

            $rows[] = [
                'ledger_id' => $ledger->id,
                'ledger_name' => $ledger->name,
                'group_name' => $ledger->accountGroup->name ?? '',
                'opening_debit' => $statement['opening_debit'],
                'opening_credit' => $statement['opening_credit'],
                'period_debit' => $periodDebit,
                'period_credit' => $periodCredit,
                'closing_debit' => $statement['closing_debit'],
                'closing_credit' => $statement['closing_credit'],
            ];
        }

        return $rows;
    }

    /**
     * @param  list<string>|null  $branchIds
     * @return array{
     *     from_date: string,
     *     to_date: string,
     *     income: list<array{ledger_id: string, ledger_name: string, group_name: string, amount: numeric-string}>,
     *     expenses: list<array{ledger_id: string, ledger_name: string, group_name: string, amount: numeric-string}>,
     *     direct_income: list<array{ledger_id: string, ledger_name: string, group_name: string, amount: numeric-string}>,
     *     indirect_income: list<array{ledger_id: string, ledger_name: string, group_name: string, amount: numeric-string}>,
     *     direct_expenses: list<array{ledger_id: string, ledger_name: string, group_name: string, amount: numeric-string}>,
     *     indirect_expenses: list<array{ledger_id: string, ledger_name: string, group_name: string, amount: numeric-string}>,
     *     total_income: numeric-string,
     *     total_expenses: numeric-string,
     *     total_direct_income: numeric-string,
     *     total_direct_expense: numeric-string,
     *     total_indirect_expense: numeric-string,
     *     gross_profit: numeric-string,
     *     net_profit: numeric-string
     * }
     */
    public function profitAndLoss(
        Company $company,
        ?string $fromDate = null,
        ?string $toDate = null,
        ?Branch $branch = null,
        ?array $branchIds = null,
    ): array {
        $from = filled($fromDate)
            ? CarbonImmutable::parse($fromDate)->toDateString()
            : $this->periods->ensureCurrentFinancialYear($company)->starts_on->toDateString();
        $to = filled($toDate)
            ? CarbonImmutable::parse($toDate)->toDateString()
            : CompanyBusinessClock::today($company);

        $income = [];
        $expenses = [];
        $directIncome = [];
        $indirectIncome = [];
        $directExpenses = [];
        $indirectExpenses = [];
        $totalIncome = '0.00';
        $totalExpenses = '0.00';
        $totalDirectIncome = '0.00';
        $totalDirectExpense = '0.00';
        $totalIndirectExpense = '0.00';

        foreach ($this->activeLedgers($company) as $ledger) {
            if (! in_array($ledger->nature, [AccountNature::Income, AccountNature::Expense], true)) {
                continue;
            }

            $statement = $this->ledgerStatement($company, $ledger, $from, $to, $branch, null, $branchIds);
            $periodDebit = '0.00';
            $periodCredit = '0.00';
            foreach ($statement['rows'] as $row) {
                $periodDebit = bcadd($periodDebit, $row['debit'], 2);
                $periodCredit = bcadd($periodCredit, $row['credit'], 2);
            }

            $groupName = (string) ($ledger->accountGroup->name ?? '');

            if ($ledger->nature === AccountNature::Income) {
                $amount = bcsub($periodCredit, $periodDebit, 2);
                if (bccomp($amount, '0', 2) === 0) {
                    continue;
                }
                $item = [
                    'ledger_id' => $ledger->id,
                    'ledger_name' => $ledger->name,
                    'group_name' => $groupName,
                    'amount' => $amount,
                ];
                $income[] = $item;
                $totalIncome = bcadd($totalIncome, $amount, 2);
                if ($groupName === 'Direct Incomes') {
                    $directIncome[] = $item;
                    $totalDirectIncome = bcadd($totalDirectIncome, $amount, 2);
                } else {
                    $indirectIncome[] = $item;
                }

                continue;
            }

            $amount = bcsub($periodDebit, $periodCredit, 2);
            if (bccomp($amount, '0', 2) === 0) {
                continue;
            }
            $item = [
                'ledger_id' => $ledger->id,
                'ledger_name' => $ledger->name,
                'group_name' => $groupName,
                'amount' => $amount,
            ];
            $expenses[] = $item;
            $totalExpenses = bcadd($totalExpenses, $amount, 2);
            if ($groupName === 'Direct Expenses') {
                $directExpenses[] = $item;
                $totalDirectExpense = bcadd($totalDirectExpense, $amount, 2);
            } else {
                $indirectExpenses[] = $item;
                $totalIndirectExpense = bcadd($totalIndirectExpense, $amount, 2);
            }
        }

        return [
            'from_date' => $from,
            'to_date' => $to,
            'income' => $income,
            'expenses' => $expenses,
            'direct_income' => $directIncome,
            'indirect_income' => $indirectIncome,
            'direct_expenses' => $directExpenses,
            'indirect_expenses' => $indirectExpenses,
            'total_income' => $totalIncome,
            'total_expenses' => $totalExpenses,
            'total_direct_income' => $totalDirectIncome,
            'total_direct_expense' => $totalDirectExpense,
            'total_indirect_expense' => $totalIndirectExpense,
            'gross_profit' => bcsub($totalDirectIncome, $totalDirectExpense, 2),
            'net_profit' => bcsub($totalIncome, $totalExpenses, 2),
        ];
    }

    /**
     * @return array{
     *     as_of: string,
     *     assets: list<array{ledger_id: string, ledger_name: string, amount: numeric-string}>,
     *     liabilities: list<array{ledger_id: string, ledger_name: string, amount: numeric-string}>,
     *     equity: list<array{ledger_id: string, ledger_name: string, amount: numeric-string}>,
     *     total_assets: numeric-string,
     *     total_liabilities: numeric-string,
     *     total_equity: numeric-string,
     *     net_profit: numeric-string,
     *     balanced: bool
     * }
     */
    public function balanceSheet(
        Company $company,
        ?string $asOfDate = null,
        ?Branch $branch = null,
    ): array {
        $asOf = filled($asOfDate)
            ? CarbonImmutable::parse($asOfDate)->toDateString()
            : CarbonImmutable::now('Asia/Kolkata')->toDateString();
        $fyStart = $this->periods->ensureCurrentFinancialYear($company)->starts_on->toDateString();
        $pnl = $this->profitAndLoss($company, $fyStart, $asOf, $branch);

        $assets = [];
        $liabilities = [];
        $equity = [];
        $totalAssets = '0.00';
        $totalLiabilities = '0.00';
        $totalEquity = '0.00';

        foreach ($this->activeLedgers($company) as $ledger) {
            if (! in_array($ledger->nature, [AccountNature::Asset, AccountNature::Liability, AccountNature::Equity], true)) {
                continue;
            }

            $statement = $this->ledgerStatement($company, $ledger, $fyStart, $asOf, $branch);
            $closingDebit = $statement['closing_debit'];
            $closingCredit = $statement['closing_credit'];

            if ($ledger->nature === AccountNature::Asset) {
                $amount = bcsub($closingDebit, $closingCredit, 2);
                if (bccomp($amount, '0', 2) === 0) {
                    continue;
                }
                $assets[] = [
                    'ledger_id' => $ledger->id,
                    'ledger_name' => $ledger->name,
                    'amount' => $amount,
                ];
                $totalAssets = bcadd($totalAssets, $amount, 2);

                continue;
            }

            $amount = bcsub($closingCredit, $closingDebit, 2);
            if (bccomp($amount, '0', 2) === 0) {
                continue;
            }

            $row = [
                'ledger_id' => $ledger->id,
                'ledger_name' => $ledger->name,
                'amount' => $amount,
            ];

            if ($ledger->nature === AccountNature::Liability) {
                $liabilities[] = $row;
                $totalLiabilities = bcadd($totalLiabilities, $amount, 2);
            } else {
                $equity[] = $row;
                $totalEquity = bcadd($totalEquity, $amount, 2);
            }
        }

        $netProfit = $pnl['net_profit'];
        if (bccomp($netProfit, '0', 2) !== 0) {
            $equity[] = [
                'ledger_id' => 'current-year-result',
                'ledger_name' => 'Current Year Profit / Loss',
                'amount' => $netProfit,
            ];
            $totalEquity = bcadd($totalEquity, $netProfit, 2);
        }

        $rightSide = bcadd($totalLiabilities, $totalEquity, 2);

        return [
            'as_of' => $asOf,
            'assets' => $assets,
            'liabilities' => $liabilities,
            'equity' => $equity,
            'total_assets' => $totalAssets,
            'total_liabilities' => $totalLiabilities,
            'total_equity' => $totalEquity,
            'net_profit' => $netProfit,
            'balanced' => bccomp($totalAssets, $rightSide, 2) === 0,
        ];
    }

    /**
     * Indirect-style cash movement summary from Cash and Bank ledgers.
     *
     * @return array{
     *     from_date: string,
     *     to_date: string,
     *     opening_cash: numeric-string,
     *     receipts: numeric-string,
     *     payments: numeric-string,
     *     net_change: numeric-string,
     *     closing_cash: numeric-string,
     *     ledgers: list<array{ledger_id: string, ledger_name: string, opening: numeric-string, receipts: numeric-string, payments: numeric-string, closing: numeric-string}>
     * }
     */
    public function cashFlow(
        Company $company,
        ?string $fromDate = null,
        ?string $toDate = null,
        ?Branch $branch = null,
    ): array {
        $from = filled($fromDate)
            ? CarbonImmutable::parse($fromDate)->toDateString()
            : $this->periods->ensureCurrentFinancialYear($company)->starts_on->toDateString();
        $to = filled($toDate)
            ? CarbonImmutable::parse($toDate)->toDateString()
            : CarbonImmutable::now('Asia/Kolkata')->toDateString();

        $cashLedgers = $this->activeLedgers($company)->filter(function (GlLedger $ledger): bool {
            $name = mb_strtolower($ledger->name);

            return $ledger->nature === AccountNature::Asset
                && (str_contains($name, 'cash') || str_contains($name, 'bank'));
        });

        $openingCash = '0.00';
        $receipts = '0.00';
        $payments = '0.00';
        $closingCash = '0.00';
        $ledgerRows = [];

        foreach ($cashLedgers as $ledger) {
            $statement = $this->ledgerStatement($company, $ledger, $from, $to, $branch);
            $opening = bcsub($statement['opening_debit'], $statement['opening_credit'], 2);
            $periodReceipts = $statement['period_debit'];
            $periodPayments = $statement['period_credit'];
            $closing = bcsub($statement['closing_debit'], $statement['closing_credit'], 2);
            $openingCash = bcadd($openingCash, $opening, 2);
            $receipts = bcadd($receipts, $periodReceipts, 2);
            $payments = bcadd($payments, $periodPayments, 2);
            $closingCash = bcadd($closingCash, $closing, 2);

            $ledgerRows[] = [
                'ledger_id' => $ledger->id,
                'ledger_name' => $ledger->name,
                'opening' => $opening,
                'receipts' => $periodReceipts,
                'payments' => $periodPayments,
                'closing' => $closing,
            ];
        }

        return [
            'from_date' => $from,
            'to_date' => $to,
            'opening_cash' => $openingCash,
            'receipts' => $receipts,
            'payments' => $payments,
            'net_change' => bcsub($receipts, $payments, 2),
            'closing_cash' => $closingCash,
            'ledgers' => $ledgerRows,
        ];
    }

    /**
     * Sources and applications of funds from period balance movement (excludes Cash/Bank).
     *
     * @return array{
     *     from_date: string,
     *     to_date: string,
     *     sources: list<array{ledger_id: string, ledger_name: string, amount: numeric-string}>,
     *     applications: list<array{ledger_id: string, ledger_name: string, amount: numeric-string}>,
     *     total_sources: numeric-string,
     *     total_applications: numeric-string,
     *     net_profit: numeric-string,
     *     balanced: bool
     * }
     */
    public function fundsFlow(
        Company $company,
        ?string $fromDate = null,
        ?string $toDate = null,
        ?Branch $branch = null,
    ): array {
        $from = filled($fromDate)
            ? CarbonImmutable::parse($fromDate)->toDateString()
            : $this->periods->ensureCurrentFinancialYear($company)->starts_on->toDateString();
        $to = filled($toDate)
            ? CarbonImmutable::parse($toDate)->toDateString()
            : CarbonImmutable::now('Asia/Kolkata')->toDateString();

        $pnl = $this->profitAndLoss($company, $from, $to, $branch);
        $netProfit = $pnl['net_profit'];

        $sources = [];
        $applications = [];
        $totalSources = '0.00';
        $totalApplications = '0.00';

        if (bccomp($netProfit, '0', 2) === 1) {
            $sources[] = [
                'ledger_id' => 'net-profit',
                'ledger_name' => 'Net Profit for the period',
                'amount' => $netProfit,
            ];
            $totalSources = bcadd($totalSources, $netProfit, 2);
        } elseif (bccomp($netProfit, '0', 2) === -1) {
            $loss = bcmul($netProfit, '-1', 2);
            $applications[] = [
                'ledger_id' => 'net-loss',
                'ledger_name' => 'Net Loss for the period',
                'amount' => $loss,
            ];
            $totalApplications = bcadd($totalApplications, $loss, 2);
        }

        foreach ($this->activeLedgers($company) as $ledger) {
            if (! in_array($ledger->nature, [AccountNature::Asset, AccountNature::Liability, AccountNature::Equity], true)) {
                continue;
            }

            $name = mb_strtolower($ledger->name);
            if (str_contains($name, 'cash') || str_contains($name, 'bank')) {
                continue;
            }

            $statement = $this->ledgerStatement($company, $ledger, $from, $to, $branch);

            $opening = $ledger->nature === AccountNature::Asset
                ? bcsub($statement['opening_debit'], $statement['opening_credit'], 2)
                : bcsub($statement['opening_credit'], $statement['opening_debit'], 2);
            $closing = $ledger->nature === AccountNature::Asset
                ? bcsub($statement['closing_debit'], $statement['closing_credit'], 2)
                : bcsub($statement['closing_credit'], $statement['closing_debit'], 2);

            $change = bcsub($closing, $opening, 2);
            if (bccomp($change, '0', 2) === 0) {
                continue;
            }

            if ($ledger->nature === AccountNature::Asset) {
                if (bccomp($change, '0', 2) === 1) {
                    $applications[] = [
                        'ledger_id' => $ledger->id,
                        'ledger_name' => 'Increase in '.$ledger->name,
                        'amount' => $change,
                    ];
                    $totalApplications = bcadd($totalApplications, $change, 2);
                } else {
                    $amount = bcmul($change, '-1', 2);
                    $sources[] = [
                        'ledger_id' => $ledger->id,
                        'ledger_name' => 'Decrease in '.$ledger->name,
                        'amount' => $amount,
                    ];
                    $totalSources = bcadd($totalSources, $amount, 2);
                }
            } else {
                if (bccomp($change, '0', 2) === 1) {
                    $sources[] = [
                        'ledger_id' => $ledger->id,
                        'ledger_name' => 'Increase in '.$ledger->name,
                        'amount' => $change,
                    ];
                    $totalSources = bcadd($totalSources, $change, 2);
                } else {
                    $amount = bcmul($change, '-1', 2);
                    $applications[] = [
                        'ledger_id' => $ledger->id,
                        'ledger_name' => 'Decrease in '.$ledger->name,
                        'amount' => $amount,
                    ];
                    $totalApplications = bcadd($totalApplications, $amount, 2);
                }
            }
        }

        $cashFlow = $this->cashFlow($company, $from, $to, $branch);
        $cashIncrease = $cashFlow['net_change'];
        if (bccomp($cashIncrease, '0', 2) === 1) {
            $applications[] = [
                'ledger_id' => 'cash-increase',
                'ledger_name' => 'Increase in Cash and Bank',
                'amount' => $cashIncrease,
            ];
            $totalApplications = bcadd($totalApplications, $cashIncrease, 2);
        } elseif (bccomp($cashIncrease, '0', 2) === -1) {
            $amount = bcmul($cashIncrease, '-1', 2);
            $sources[] = [
                'ledger_id' => 'cash-decrease',
                'ledger_name' => 'Decrease in Cash and Bank',
                'amount' => $amount,
            ];
            $totalSources = bcadd($totalSources, $amount, 2);
        }

        return [
            'from_date' => $from,
            'to_date' => $to,
            'sources' => $sources,
            'applications' => $applications,
            'total_sources' => $totalSources,
            'total_applications' => $totalApplications,
            'net_profit' => $netProfit,
            'balanced' => bccomp($totalSources, $totalApplications, 2) === 0,
        ];
    }

    /**
     * Control-account outstanding snapshot from posted GL balances.
     *
     * @return list<array{ledger_id: string, ledger_name: string, debit: numeric-string, credit: numeric-string, net: numeric-string, side: string}>
     */
    public function outstandingControlAccounts(
        Company $company,
        ?string $asOfDate = null,
        ?Branch $branch = null,
    ): array {
        $asOf = filled($asOfDate)
            ? CarbonImmutable::parse($asOfDate)->toDateString()
            : CarbonImmutable::now('Asia/Kolkata')->toDateString();
        $fyStart = $this->periods->ensureCurrentFinancialYear($company)->starts_on->toDateString();

        return $this->controlAccountSnapshot(
            $company,
            [
                'Customer Receivables',
                'Customer Advances',
                'Transporter Payables',
                'Transporter Advances',
                'Vendor Payables',
                'Vendor Advances',
                'Driver Payables',
                'Driver Advances',
                'TDS Payable',
                'TDS Receivable',
            ],
            $fyStart,
            $asOf,
            $branch,
        );
    }

    /**
     * GST / TDS tax ledger snapshot from posted GL balances.
     *
     * @return list<array{ledger_id: string, ledger_name: string, debit: numeric-string, credit: numeric-string, net: numeric-string, side: string}>
     */
    public function taxControlAccounts(
        Company $company,
        ?string $asOfDate = null,
        ?Branch $branch = null,
    ): array {
        $asOf = filled($asOfDate)
            ? CarbonImmutable::parse($asOfDate)->toDateString()
            : CarbonImmutable::now('Asia/Kolkata')->toDateString();
        $fyStart = $this->periods->ensureCurrentFinancialYear($company)->starts_on->toDateString();

        return $this->controlAccountSnapshot(
            $company,
            [
                'Output CGST',
                'Output SGST',
                'Output IGST',
                'Input CGST',
                'Input SGST',
                'Input IGST',
                'TDS Payable',
                'TDS Receivable',
            ],
            $fyStart,
            $asOf,
            $branch,
        );
    }

    /**
     * Absolute net of a ledger balance pair (debit-heavy or credit-heavy).
     *
     * @param  numeric-string  $debit
     * @param  numeric-string  $credit
     * @return numeric-string
     */
    private function absoluteNet(string $debit, string $credit): string
    {
        return bccomp($debit, $credit, 2) >= 0
            ? bcsub($debit, $credit, 2)
            : bcsub($credit, $debit, 2);
    }

    /**
     * @param  list<string>  $names
     * @return list<array{ledger_id: string, ledger_name: string, debit: numeric-string, credit: numeric-string, net: numeric-string, side: string}>
     */
    private function controlAccountSnapshot(
        Company $company,
        array $names,
        string $fyStart,
        string $asOf,
        ?Branch $branch,
    ): array {
        $rows = [];
        foreach ($names as $name) {
            $ledger = GlLedger::query()
                ->where('company_id', $company->id)
                ->where('name', $name)
                ->whereNull('deleted_at')
                ->first();
            if ($ledger === null) {
                continue;
            }

            $statement = $this->ledgerStatement($company, $ledger, $fyStart, $asOf, $branch);
            $debit = $statement['closing_debit'];
            $credit = $statement['closing_credit'];
            if (bccomp($debit, '0', 2) === 0 && bccomp($credit, '0', 2) === 0) {
                continue;
            }

            $net = bccomp($debit, $credit, 2) >= 0
                ? bcsub($debit, $credit, 2)
                : bcsub($credit, $debit, 2);
            $side = bccomp($debit, $credit, 2) >= 0 ? 'Dr' : 'Cr';

            $rows[] = [
                'ledger_id' => $ledger->id,
                'ledger_name' => $ledger->name,
                'debit' => $debit,
                'credit' => $credit,
                'net' => $net,
                'side' => $side,
            ];
        }

        return $rows;
    }

    /**
     * @return array{exclude_ids: list<string>, opening_voucher_id: string|null, opening_on: string|null}
     */
    private function yearEndCarry(Company $company, string $fromDate): array
    {
        $cacheKey = $company->id.'|'.$fromDate;
        if (isset($this->yearEndCarryCache[$cacheKey])) {
            return $this->yearEndCarryCache[$cacheKey];
        }

        $links = AccountingPostingLink::query()
            ->where('company_id', $company->id)
            ->where('source_type', YearEndCloseService::SOURCE_TYPE)
            ->whereIn('posting_purpose', [YearEndCloseService::PURPOSE_CLOSE, YearEndCloseService::PURPOSE_OPENING])
            ->where('status', AccountingPostingStatus::Posted->value)
            ->whereNotNull('accounting_voucher_id')
            ->get(['accounting_voucher_id', 'posting_purpose']);

        $excludeIds = array_values(array_unique(array_map(
            static fn (mixed $id): string => (string) $id,
            $links->pluck('accounting_voucher_id')->filter()->all(),
        )));

        $openingIds = array_values(array_map(
            static fn (mixed $id): string => (string) $id,
            $links
                ->where('posting_purpose', YearEndCloseService::PURPOSE_OPENING)
                ->pluck('accounting_voucher_id')
                ->filter()
                ->all(),
        ));

        $openingVoucherId = null;
        $openingOn = null;
        if ($openingIds !== []) {
            $opening = AccountingVoucher::query()
                ->where('company_id', $company->id)
                ->whereIn('id', $openingIds)
                ->whereDate('voucher_date', '<=', $fromDate)
                ->orderByDesc('voucher_date')
                ->orderByDesc('id')
                ->first();

            if ($opening !== null) {
                $openingVoucherId = $opening->id;
                $openingOn = $opening->voucher_date->toDateString();
            }
        }

        $payload = [
            'exclude_ids' => $excludeIds,
            'opening_voucher_id' => $openingVoucherId,
            'opening_on' => $openingOn,
        ];
        $this->yearEndCarryCache[$cacheKey] = $payload;

        return $payload;
    }

    /**
     * @return Collection<int, GlLedger>
     */
    public function activeLedgers(Company $company): Collection
    {
        return GlLedger::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->with('accountGroup')
            ->orderBy('name')
            ->get();
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public function voucherTypeOptions(): array
    {
        return array_values(collect(AccountingVoucherType::cases())
            ->map(fn (AccountingVoucherType $type): array => [
                'value' => $type->value,
                'label' => $type->label(),
            ])
            ->all());
    }

    /**
     * Debtors aging buckets (0-30, 31-60, 61-90, 90+) with >45-day MSME overdue alert.
     *
     * @return array{
     *     as_of: string,
     *     customers: list<array{
     *         customer_id: string,
     *         customer_name: string,
     *         bucket_0_30: numeric-string,
     *         bucket_31_60: numeric-string,
     *         bucket_61_90: numeric-string,
     *         bucket_90_plus: numeric-string,
     *         total_pending: numeric-string,
     *         has_msme_alert: bool,
     *         msme_overdue_amount: numeric-string
     *     }>,
     *     totals: array{
     *         total_receivables: numeric-string,
     *         total_0_30: numeric-string,
     *         total_31_60: numeric-string,
     *         total_61_90: numeric-string,
     *         total_90_plus: numeric-string,
     *         total_msme_overdue: numeric-string,
     *         msme_alert_customers_count: int
     *     }
     * }
     */
    public function debtorsAging(
        Company $company,
        ?string $asOfDate = null,
        ?Branch $branch = null,
    ): array {
        $asOf = filled($asOfDate)
            ? CarbonImmutable::parse($asOfDate)->startOfDay()
            : CarbonImmutable::now('Asia/Kolkata')->startOfDay();
        $asOfStr = $asOf->toDateString();

        $byCustomer = [];

        $consumeInvoice = function (
            ?string $customerId,
            ?string $customerName,
            mixed $invoiceDate,
            mixed $balanceDue,
        ) use (&$byCustomer, $asOf): void {
            if (! filled($customerId)) {
                return;
            }
            $pending = number_format((float) ($balanceDue ?? 0), 2, '.', '');
            if (bccomp($pending, '0', 2) !== 1) {
                return;
            }

            $date = $invoiceDate !== null
                ? CarbonImmutable::parse((string) $invoiceDate)->startOfDay()
                : $asOf;
            $days = max(0, (int) $date->diffInDays($asOf, false));

            if (! isset($byCustomer[$customerId])) {
                $byCustomer[$customerId] = [
                    'customer_id' => $customerId,
                    'customer_name' => $customerName ?: 'Customer',
                    'bucket_0_30' => '0.00',
                    'bucket_31_60' => '0.00',
                    'bucket_61_90' => '0.00',
                    'bucket_90_plus' => '0.00',
                    'total_pending' => '0.00',
                    'has_msme_alert' => false,
                    'msme_overdue_amount' => '0.00',
                ];
            }

            if ($days <= 30) {
                $byCustomer[$customerId]['bucket_0_30'] = bcadd($byCustomer[$customerId]['bucket_0_30'], $pending, 2);
            } elseif ($days <= 60) {
                $byCustomer[$customerId]['bucket_31_60'] = bcadd($byCustomer[$customerId]['bucket_31_60'], $pending, 2);
            } elseif ($days <= 90) {
                $byCustomer[$customerId]['bucket_61_90'] = bcadd($byCustomer[$customerId]['bucket_61_90'], $pending, 2);
            } else {
                $byCustomer[$customerId]['bucket_90_plus'] = bcadd($byCustomer[$customerId]['bucket_90_plus'], $pending, 2);
            }

            $byCustomer[$customerId]['total_pending'] = bcadd($byCustomer[$customerId]['total_pending'], $pending, 2);
            if ($days > 45) {
                $byCustomer[$customerId]['has_msme_alert'] = true;
                $byCustomer[$customerId]['msme_overdue_amount'] = bcadd(
                    $byCustomer[$customerId]['msme_overdue_amount'],
                    $pending,
                    2,
                );
            }
        };

        $brokerInvoices = BrokerInvoice::query()
            ->where('company_id', $company->id)
            ->when($branch !== null, fn ($q) => $q->where('branch_id', $branch->id))
            ->where('status', '!=', BrokerInvoiceStatus::Cancelled->value)
            ->where('balance_due', '>', 0)
            ->whereDate('invoice_date', '<=', $asOfStr)
            ->whereNull('deleted_at')
            ->with('billingCustomer:id,name')
            ->get();
        foreach ($brokerInvoices as $inv) {
            $consumeInvoice(
                $inv->billing_customer_party_id,
                $inv->billingCustomer?->name,
                $inv->invoice_date?->toDateString(),
                $inv->balance_due,
            );
        }

        $customers = array_values($byCustomer);
        usort($customers, static fn (array $a, array $b): int => bccomp($b['total_pending'], $a['total_pending'], 2));

        $totals = [
            'total_receivables' => '0.00',
            'total_0_30' => '0.00',
            'total_31_60' => '0.00',
            'total_61_90' => '0.00',
            'total_90_plus' => '0.00',
            'total_msme_overdue' => '0.00',
            'msme_alert_customers_count' => 0,
        ];
        foreach ($customers as $row) {
            $totals['total_receivables'] = bcadd($totals['total_receivables'], $row['total_pending'], 2);
            $totals['total_0_30'] = bcadd($totals['total_0_30'], $row['bucket_0_30'], 2);
            $totals['total_31_60'] = bcadd($totals['total_31_60'], $row['bucket_31_60'], 2);
            $totals['total_61_90'] = bcadd($totals['total_61_90'], $row['bucket_61_90'], 2);
            $totals['total_90_plus'] = bcadd($totals['total_90_plus'], $row['bucket_90_plus'], 2);
            $totals['total_msme_overdue'] = bcadd($totals['total_msme_overdue'], $row['msme_overdue_amount'], 2);
            if ($row['has_msme_alert']) {
                $totals['msme_alert_customers_count']++;
            }
        }

        return [
            'as_of' => $asOfStr,
            'customers' => $customers,
            'totals' => $totals,
        ];
    }

    /**
     * Bill-to-bill invoice outstandings for a customer ledger (or Customer Receivables).
     *
     * @return array{
     *     entity_type: string,
     *     unfiltered_count: int,
     *     total_count: int,
     *     total_billed: numeric-string,
     *     total_pending: numeric-string,
     *     bills: list<array{
     *         invoice_id: string,
     *         invoice_number: string,
     *         invoice_date: string|null,
     *         customer_name: string|null,
     *         invoice_total: numeric-string,
     *         balance_due: numeric-string,
     *         status: string
     *     }>
     * }|null
     */
    public function billToBillOutstandings(
        Company $company,
        GlLedger $ledger,
        ?string $statusFilter = null,
        ?Branch $branch = null,
    ): ?array {
        if ($ledger->company_id !== $company->id) {
            return null;
        }

        $partyId = $ledger->party_id;
        if ($partyId === null && $ledger->name !== 'Customer Receivables') {
            return null;
        }

        $allBills = [];
        $push = function (
            string $id,
            string $number,
            ?string $date,
            ?string $customerName,
            mixed $total,
            mixed $due,
        ) use (&$allBills): void {
            $billed = number_format((float) ($total ?? 0), 2, '.', '');
            $pending = number_format((float) ($due ?? 0), 2, '.', '');
            $allBills[] = [
                'invoice_id' => $id,
                'invoice_number' => $number,
                'invoice_date' => $date,
                'customer_name' => $customerName,
                'invoice_total' => $billed,
                'balance_due' => $pending,
                'status' => bccomp($pending, '0', 2) === 1 ? 'pending' : 'settled',
            ];
        };

        $brokerInvoices = BrokerInvoice::query()
            ->where('company_id', $company->id)
            ->when($branch !== null, fn ($q) => $q->where('branch_id', $branch->id))
            ->when($partyId !== null, fn ($q) => $q->where('billing_customer_party_id', $partyId))
            ->where('status', '!=', BrokerInvoiceStatus::Cancelled->value)
            ->whereNull('deleted_at')
            ->with('billingCustomer:id,name')
            ->orderBy('invoice_date')
            ->get();
        foreach ($brokerInvoices as $inv) {
            $push($inv->id, $inv->invoice_number, $inv->invoice_date?->toDateString(), $inv->billingCustomer?->name, $inv->invoice_total, $inv->balance_due);
        }

        $unfilteredCount = count($allBills);
        $totalBilled = '0.00';
        $totalPending = '0.00';
        foreach ($allBills as $bill) {
            $totalBilled = bcadd($totalBilled, $bill['invoice_total'], 2);
            $totalPending = bcadd($totalPending, $bill['balance_due'], 2);
        }

        $filter = strtolower(trim((string) ($statusFilter ?? '')));
        $filteredBills = in_array($filter, ['pending', 'settled'], true)
            ? array_values(array_filter($allBills, static fn (array $b): bool => $b['status'] === $filter))
            : $allBills;

        return [
            'entity_type' => 'Customer',
            'unfiltered_count' => $unfilteredCount,
            'total_count' => count($filteredBills),
            'total_billed' => $totalBilled,
            'total_pending' => $totalPending,
            'bills' => $filteredBills,
        ];
    }

    /**
     * GSTR-1 Table 4A (Forward Charge / FCM) and Table 4B (Reverse Charge / RCM).
     *
     * @return array{
     *     from_date: string,
     *     to_date: string,
     *     table_4a: list<array<string, string>>,
     *     table_4b: list<array<string, string>>,
     *     totals: array{
     *         table_4a_taxable: numeric-string,
     *         table_4a_tax: numeric-string,
     *         table_4b_taxable: numeric-string,
     *         table_4b_tax: numeric-string
     *     }
     * }
     */
    public function gstr1Summary(
        Company $company,
        ?string $fromDate = null,
        ?string $toDate = null,
        ?Branch $branch = null,
    ): array {
        $from = filled($fromDate)
            ? CarbonImmutable::parse($fromDate)->toDateString()
            : $this->periods->ensureCurrentFinancialYear($company)->starts_on->toDateString();
        $to = filled($toDate)
            ? CarbonImmutable::parse($toDate)->toDateString()
            : CarbonImmutable::now('Asia/Kolkata')->toDateString();

        $table4a = [];
        $table4b = [];

        $appendRow = function (
            string $invoiceNumber,
            ?string $invoiceDate,
            ?string $customerName,
            ?string $customerGstin,
            mixed $taxableRaw,
            mixed $gstRaw,
            mixed $totalRaw,
            mixed $snapshotRaw,
        ) use (&$table4a, &$table4b): void {
            /** @var array<string, mixed> $snapshot */
            $snapshot = is_array($snapshotRaw) ? $snapshotRaw : [];
            $isRcm = strtolower((string) ($snapshot['tax_liability'] ?? '')) === 'rcm';
            $taxable = number_format((float) ($taxableRaw ?? 0), 2, '.', '');
            $gst = $isRcm ? '0.00' : number_format((float) ($gstRaw ?? 0), 2, '.', '');
            $invoiceValue = number_format((float) ($totalRaw ?? 0), 2, '.', '');

            $cgst = $isRcm ? '0.00' : number_format((float) ($snapshot['cgst_amount'] ?? 0), 2, '.', '');
            $sgst = $isRcm ? '0.00' : number_format((float) ($snapshot['sgst_amount'] ?? 0), 2, '.', '');
            $igst = $isRcm ? '0.00' : number_format((float) ($snapshot['igst_amount'] ?? 0), 2, '.', '');

            if (! $isRcm && bccomp($gst, '0', 2) === 1
                && bccomp($cgst, '0', 2) === 0
                && bccomp($sgst, '0', 2) === 0
                && bccomp($igst, '0', 2) === 0) {
                $cgst = bcdiv($gst, '2', 2);
                $sgst = bcsub($gst, $cgst, 2);
            }

            $row = [
                'invoice_number' => $invoiceNumber,
                'invoice_date' => $invoiceDate ?? '',
                'customer_name' => $customerName ?? 'Customer',
                'customer_gstin' => $customerGstin ?? '',
                'taxable_value' => $taxable,
                'cgst' => $cgst,
                'sgst' => $sgst,
                'igst' => $igst,
                'total_tax' => $gst,
                'invoice_value' => $invoiceValue,
                'reverse_charge' => $isRcm ? 'Yes' : 'No',
            ];

            if ($isRcm) {
                $table4b[] = $row;
            } else {
                $table4a[] = $row;
            }
        };

        $brokerInvoices = BrokerInvoice::query()
            ->where('company_id', $company->id)
            ->when($branch !== null, fn ($q) => $q->where('branch_id', $branch->id))
            ->where('status', '!=', BrokerInvoiceStatus::Cancelled->value)
            ->whereDate('invoice_date', '>=', $from)
            ->whereDate('invoice_date', '<=', $to)
            ->whereNull('deleted_at')
            ->with('billingCustomer:id,name,gstin')
            ->orderBy('invoice_date')
            ->get();
        foreach ($brokerInvoices as $inv) {
            $appendRow(
                $inv->invoice_number,
                $inv->invoice_date?->toDateString(),
                $inv->billingCustomer?->name,
                $inv->billingCustomer?->gstin,
                $inv->taxable_total,
                $inv->gst_amount,
                $inv->invoice_total,
                $inv->gst_rate_snapshot,
            );
        }

        $sum = static function (array $rows, string $field): string {
            $acc = '0.00';
            foreach ($rows as $row) {
                $acc = bcadd($acc, $row[$field], 2);
            }

            return $acc;
        };

        return [
            'from_date' => $from,
            'to_date' => $to,
            'table_4a' => $table4a,
            'table_4b' => $table4b,
            'totals' => [
                'table_4a_taxable' => $sum($table4a, 'taxable_value'),
                'table_4a_tax' => $sum($table4a, 'total_tax'),
                'table_4b_taxable' => $sum($table4b, 'taxable_value'),
                'table_4b_tax' => $sum($table4b, 'total_tax'),
            ],
        ];
    }

    /**
     * @return Collection<int, GlLedger>
     */
    public function activeBankLedgers(Company $company): Collection
    {
        return $this->cashOrBankBookLedgers($company, 'bank');
    }

    /**
     * Cash-in-Hand or Bank Accounts ledgers, including per-account cash/bank books.
     *
     * @return Collection<int, GlLedger>
     */
    public function cashOrBankBookLedgers(Company $company, string $book): Collection
    {
        $groupName = $book === 'bank' ? 'Bank Accounts' : 'Cash-in-Hand';
        $systemName = $book === 'bank' ? 'Bank' : 'Cash';

        return GlLedger::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->where(function ($query) use ($groupName, $systemName): void {
                $query->where('name', $systemName)
                    ->orWhereHas('accountGroup', static fn ($group) => $group->where('name', $groupName));
            })
            ->orderBy('name')
            ->get();
    }

    /**
     * Combined or single-ledger cash/bank book statement.
     *
     * @param  list<string>|null  $branchIds
     * @return array{
     *     ledger: GlLedger,
     *     ledger_name: string,
     *     opening_debit: numeric-string,
     *     opening_credit: numeric-string,
     *     period_debit: numeric-string,
     *     period_credit: numeric-string,
     *     rows: list<array<string, mixed>>,
     *     closing_debit: numeric-string,
     *     closing_credit: numeric-string,
     *     is_negative_cash: bool
     * }
     */
    public function cashBankBookStatement(
        Company $company,
        string $book,
        ?string $ledgerId = null,
        ?string $fromDate = null,
        ?string $toDate = null,
        ?Branch $branch = null,
        ?array $branchIds = null,
    ): array {
        $ledgers = $this->cashOrBankBookLedgers($company, $book);
        $selected = filled($ledgerId) ? $ledgers->firstWhere('id', $ledgerId) : null;
        if ($selected instanceof GlLedger) {
            $statement = $this->ledgerStatement($company, $selected, $fromDate, $toDate, $branch, null, $branchIds);

            return [
                ...$statement,
                'ledger_name' => $selected->name,
            ];
        }

        if ($ledgers->count() === 1) {
            /** @var GlLedger $only */
            $only = $ledgers->first();
            $statement = $this->ledgerStatement($company, $only, $fromDate, $toDate, $branch, null, $branchIds);

            return [
                ...$statement,
                'ledger_name' => $only->name,
            ];
        }

        $openingDebit = '0.00';
        $openingCredit = '0.00';
        $periodDebit = '0.00';
        $periodCredit = '0.00';
        $rows = [];
        /** @var GlLedger $anchor */
        $anchor = $ledgers->first() ?? app(SystemLedgerResolver::class)->requireByName($company, $book === 'bank' ? 'Bank' : 'Cash');

        foreach ($ledgers as $ledger) {
            $statement = $this->ledgerStatement($company, $ledger, $fromDate, $toDate, $branch, null, $branchIds);
            $openingDebit = bcadd($openingDebit, $statement['opening_debit'], 2);
            $openingCredit = bcadd($openingCredit, $statement['opening_credit'], 2);
            $periodDebit = bcadd($periodDebit, $statement['period_debit'], 2);
            $periodCredit = bcadd($periodCredit, $statement['period_credit'], 2);
            foreach ($statement['rows'] as $row) {
                $row['particulars'] = $ledger->name.' · '.$row['particulars'];
                $rows[] = $row;
            }
        }

        usort($rows, static function (array $left, array $right): int {
            return [$left['date'], $left['voucher_number']] <=> [$right['date'], $right['voucher_number']];
        });

        $running = bcsub($openingDebit, $openingCredit, 2);
        foreach ($rows as $index => $row) {
            $running = bcadd($running, bcsub((string) $row['debit'], (string) $row['credit'], 2), 2);
            $rows[$index]['balance'] = number_format(abs((float) $running), 2, '.', '');
            $rows[$index]['balance_side'] = bccomp($running, '0', 2) >= 0 ? 'Dr' : 'Cr';
        }

        $closing = bcadd(bcsub($openingDebit, $openingCredit, 2), bcsub($periodDebit, $periodCredit, 2), 2);
        $closingDebit = bccomp($closing, '0', 2) >= 0 ? $closing : '0.00';
        $closingCredit = bccomp($closing, '0', 2) < 0 ? number_format(abs((float) $closing), 2, '.', '') : '0.00';

        return [
            'ledger' => $anchor,
            'ledger_name' => $book === 'bank' ? 'All Bank Accounts' : 'All Cash Accounts',
            'opening_debit' => $openingDebit,
            'opening_credit' => $openingCredit,
            'period_debit' => $periodDebit,
            'period_credit' => $periodCredit,
            'rows' => $rows,
            'closing_debit' => $closingDebit,
            'closing_credit' => $closingCredit,
            'is_negative_cash' => $book !== 'bank' && bccomp($closingCredit, '0', 2) === 1,
        ];
    }

    /**
     * @param  list<string>|null  $branchIds
     * @return numeric-string
     */
    private function cashOrBankBookBalance(
        Company $company,
        string $book,
        string $fromDate,
        string $asOf,
        ?Branch $branch,
        ?array $branchIds,
    ): string {
        $signed = '0.00';
        foreach ($this->cashOrBankBookLedgers($company, $book) as $ledger) {
            $statement = $this->ledgerStatement($company, $ledger, $fromDate, $asOf, $branch, null, $branchIds);
            $signed = bcadd($signed, bcsub($statement['closing_debit'], $statement['closing_credit'], 2), 2);
        }

        return $this->absoluteNet(
            bccomp($signed, '0', 2) >= 0 ? $signed : '0.00',
            bccomp($signed, '0', 2) < 0 ? number_format(abs((float) $signed), 2, '.', '') : '0.00',
        );
    }

    /**
     * Bank Reconciliation Statement (BRS): Book Balance vs Bank Balance.
     *
     * @return array{
     *     ledger: GlLedger,
     *     from_date: string,
     *     to_date: string,
     *     book_balance: numeric-string,
     *     uncleared_debits: numeric-string,
     *     uncleared_credits: numeric-string,
     *     bank_balance: numeric-string,
     *     rows: list<array{
     *         line_id: string,
     *         voucher_id: string,
     *         date: string,
     *         voucher_number: string,
     *         voucher_type: string,
     *         particulars: string,
     *         debit: numeric-string,
     *         credit: numeric-string,
     *         reconciliation_date: string|null
     *     }>
     * }
     */
    public function bankReconciliation(
        Company $company,
        GlLedger $bankLedger,
        ?string $fromDate = null,
        ?string $toDate = null,
        ?Branch $branch = null,
        string $statusFilter = 'all',
    ): array {
        if ($bankLedger->company_id !== $company->id) {
            throw new Exceptions\AccountingDomainException('Ledger does not belong to company.');
        }

        $from = filled($fromDate)
            ? CarbonImmutable::parse($fromDate)->toDateString()
            : $this->periods->ensureCurrentFinancialYear($company)->starts_on->toDateString();
        $to = filled($toDate)
            ? CarbonImmutable::parse($toDate)->toDateString()
            : CarbonImmutable::now('Asia/Kolkata')->toDateString();

        $statement = $this->ledgerStatement($company, $bankLedger, $from, $to, $branch);
        $bookBalance = bcsub($statement['closing_debit'], $statement['closing_credit'], 2);

        $linesQuery = AccountingVoucherLine::query()
            ->join('accounting_vouchers', 'accounting_vouchers.id', '=', 'accounting_voucher_lines.accounting_voucher_id')
            ->where('accounting_voucher_lines.company_id', $company->id)
            ->where('accounting_voucher_lines.gl_ledger_id', $bankLedger->id)
            ->where('accounting_vouchers.status', AccountingVoucherStatus::Posted->value)
            ->whereNull('accounting_vouchers.deleted_at')
            ->whereDate('accounting_vouchers.voucher_date', '>=', $from)
            ->whereDate('accounting_vouchers.voucher_date', '<=', $to)
            ->orderBy('accounting_vouchers.voucher_date')
            ->orderBy('accounting_vouchers.created_at')
            ->select([
                'accounting_voucher_lines.*',
                'accounting_vouchers.voucher_date',
                'accounting_vouchers.voucher_type',
                'accounting_vouchers.voucher_number',
                'accounting_vouchers.narration as voucher_narration',
            ]);

        if ($branch !== null) {
            $linesQuery->where(function ($query) use ($branch): void {
                $query->where('accounting_vouchers.branch_id', $branch->id)
                    ->orWhereNull('accounting_vouchers.branch_id');
            });
        }

        $unclearedDebits = '0.00';
        $unclearedCredits = '0.00';
        $rows = [];

        foreach ($linesQuery->get() as $line) {
            $debit = number_format((float) $line->debit_amount, 2, '.', '');
            $credit = number_format((float) $line->credit_amount, 2, '.', '');
            $recDate = $line->reconciliation_date !== null
                ? CarbonImmutable::parse((string) $line->reconciliation_date)->toDateString()
                : null;

            if ($recDate === null) {
                $unclearedDebits = bcadd($unclearedDebits, $debit, 2);
                $unclearedCredits = bcadd($unclearedCredits, $credit, 2);
            }

            if ($statusFilter === 'cleared' && $recDate === null) {
                continue;
            }
            if ($statusFilter === 'uncleared' && $recDate !== null) {
                continue;
            }

            $rows[] = [
                'line_id' => (string) $line->id,
                'voucher_id' => (string) $line->accounting_voucher_id,
                'date' => CarbonImmutable::parse((string) $line->voucher_date)->toDateString(),
                'voucher_number' => (string) $line->voucher_number,
                'voucher_type' => (string) $line->voucher_type,
                'particulars' => (string) ($line->narration ?: $line->voucher_narration ?: $bankLedger->name),
                'debit' => $debit,
                'credit' => $credit,
                'reconciliation_date' => $recDate,
            ];
        }

        // Bank balance = Book balance + Uncleared Payments (Credits) - Uncleared Receipts (Debits).
        $bankBalance = bcsub(bcadd($bookBalance, $unclearedCredits, 2), $unclearedDebits, 2);

        return [
            'ledger' => $bankLedger,
            'from_date' => $from,
            'to_date' => $to,
            'book_balance' => $bookBalance,
            'uncleared_debits' => $unclearedDebits,
            'uncleared_credits' => $unclearedCredits,
            'bank_balance' => $bankBalance,
            'rows' => $rows,
        ];
    }

    public function clearReconciliationLine(
        Company $company,
        AccountingVoucherLine $line,
        ?string $reconciliationDate,
        User $actor,
    ): AccountingVoucherLine {
        if ($line->company_id !== $company->id) {
            throw new Exceptions\AccountingDomainException('Voucher line does not belong to company.');
        }

        $date = filled($reconciliationDate)
            ? CarbonImmutable::parse((string) $reconciliationDate)->toDateString()
            : null;

        if ($date !== null && $line->voucher !== null && $date < $line->voucher->voucher_date->toDateString()) {
            throw ValidationException::withMessages([
                'reconciliation_date' => 'Bank clearing date cannot be earlier than the voucher date.',
            ]);
        }

        return app(AuditedTransaction::class)->run(function () use ($line, $date): AccountingVoucherLine {
            $before = ['reconciliation_date' => $line->reconciliation_date?->toDateString()];
            $line->forceFill(['reconciliation_date' => $date])->save();
            app(AuditWriter::class)->write(
                AuditAction::Updated,
                AccountingVoucherLine::class,
                $line->id,
                remark: $date !== null ? 'Cleared bank reconciliation on '.$date : 'Uncleared bank reconciliation',
                before: $before,
                after: ['reconciliation_date' => $date],
            );

            return $line->fresh() ?? $line;
        });
    }
}
