<?php

declare(strict_types=1);

namespace App\Domains\Accounting\Reporting;

use App\Domains\Accounting\AccountingWorkspaceService;
use App\Domains\Accounting\CostCentreService;
use App\Domains\Accounting\Enums\AccountingVoucherType;
use App\Models\AccountingPeriod;
use App\Models\Branch;
use App\Models\Company;
use App\Models\GlLedger;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Shapes accounting reports into a single export table.
 *
 * Amounts come from {@see AccountingWorkspaceService} (and cost-centre totals from
 * {@see CostCentreService}, which is the existing summary). This class only labels,
 * orders, and formats those figures for Excel, CSV, and print HTML.
 */
final class AccountingReportExportBuilder
{
    public const REPORTS = [
        'trial_balance',
        'profit_and_loss',
        'balance_sheet',
        'cash_flow',
        'funds_flow',
        'day_book',
        'ledger_statement',
        'outstanding',
        'tax_summary',
        'cost_centre_summary',
        'bank_reconciliation',
        'cash_bank_book',
    ];

    public function __construct(
        private readonly AccountingWorkspaceService $workspace,
        private readonly CostCentreService $costCentres,
    ) {}

    /**
     * @param  array{
     *     from_date?: string|null,
     *     to_date?: string|null,
     *     as_of?: string|null,
     *     voucher_type?: string|null,
     *     ledger_id?: string|null,
     *     financial_year_id?: string|null,
     *     book?: string|null,
     *     status?: string|null,
     *     q?: string|null
     * }  $filters
     * @return array{
     *     title: string,
     *     company: string,
     *     period: string,
     *     columns: list<array{key: string, label: string, numeric: bool}>,
     *     rows: list<array<string, string>>,
     *     totals: list<array{label: string, values: array<string, string>}>
     * }
     */
    public function build(Company $company, ?Branch $branch, string $report, array $filters = []): array
    {
        return match ($report) {
            'trial_balance' => $this->trialBalance($company, $branch, $filters),
            'profit_and_loss' => $this->profitAndLoss($company, $branch, $filters),
            'balance_sheet' => $this->balanceSheet($company, $branch, $filters),
            'cash_flow' => $this->cashFlow($company, $branch, $filters),
            'funds_flow' => $this->fundsFlow($company, $branch, $filters),
            'day_book' => $this->dayBook($company, $branch, $filters),
            'ledger_statement' => $this->ledgerStatement($company, $branch, $filters),
            'outstanding' => $this->outstanding($company, $branch, $filters),
            'tax_summary' => $this->taxSummary($company, $branch, $filters),
            'cost_centre_summary' => $this->costCentreSummary($company, $filters),
            'bank_reconciliation' => $this->bankReconciliation($company, $branch, $filters),
            'cash_bank_book' => $this->cashBankBook($company, $branch, $filters),
            default => throw new InvalidArgumentException('Unknown accounting report ['.$report.'].'),
        };
    }

    /**
     * @param  array{from_date?: string|null, to_date?: string|null}  $filters
     * @return array{
     *     title: string,
     *     company: string,
     *     period: string,
     *     columns: list<array{key: string, label: string, numeric: bool}>,
     *     rows: list<array<string, string>>,
     *     totals: list<array{label: string, values: array<string, string>}>
     * }
     */
    private function trialBalance(Company $company, ?Branch $branch, array $filters): array
    {
        $rows = [];
        foreach ($this->workspace->trialBalance($company, $filters['from_date'] ?? null, $filters['to_date'] ?? null, $branch) as $row) {
            $rows[] = [
                'ledger_name' => $this->text($row['ledger_name']),
                'group_name' => $this->text($row['group_name']),
                'opening_debit' => $this->money($row['opening_debit']),
                'opening_credit' => $this->money($row['opening_credit']),
                'period_debit' => $this->money($row['period_debit']),
                'period_credit' => $this->money($row['period_credit']),
                'closing_debit' => $this->money($row['closing_debit']),
                'closing_credit' => $this->money($row['closing_credit']),
            ];
        }

        $closingDebit = $this->sumColumn($rows, 'closing_debit');
        $closingCredit = $this->sumColumn($rows, 'closing_credit');
        $totals = [[
            'label' => 'Total',
            'values' => [
                'opening_debit' => $this->sumColumn($rows, 'opening_debit'),
                'opening_credit' => $this->sumColumn($rows, 'opening_credit'),
                'period_debit' => $this->sumColumn($rows, 'period_debit'),
                'period_credit' => $this->sumColumn($rows, 'period_credit'),
                'closing_debit' => $closingDebit,
                'closing_credit' => $closingCredit,
            ],
        ]];

        if (bccomp($closingDebit, $closingCredit, 2) === 0) {
            $totals[] = [
                'label' => 'Balanced',
                'values' => [
                    'closing_debit' => $closingDebit,
                    'closing_credit' => $closingCredit,
                ],
            ];
        }

        return $this->payload(
            'Trial Balance',
            $company,
            $branch,
            $this->requestedRange($filters['from_date'] ?? null, $filters['to_date'] ?? null, 'Current financial year to date'),
            [
                $this->column('ledger_name', 'Ledger', false),
                $this->column('group_name', 'Group', false),
                $this->column('opening_debit', 'Opening Dr', true),
                $this->column('opening_credit', 'Opening Cr', true),
                $this->column('period_debit', 'Period Dr', true),
                $this->column('period_credit', 'Period Cr', true),
                $this->column('closing_debit', 'Closing Dr', true),
                $this->column('closing_credit', 'Closing Cr', true),
            ],
            $rows,
            $totals,
        );
    }

    /**
     * @param  array{from_date?: string|null, to_date?: string|null}  $filters
     * @return array{
     *     title: string,
     *     company: string,
     *     period: string,
     *     columns: list<array{key: string, label: string, numeric: bool}>,
     *     rows: list<array<string, string>>,
     *     totals: list<array{label: string, values: array<string, string>}>
     * }
     */
    private function profitAndLoss(Company $company, ?Branch $branch, array $filters): array
    {
        $report = $this->workspace->profitAndLoss(
            $company,
            $filters['from_date'] ?? null,
            $filters['to_date'] ?? null,
            $branch,
        );

        $rows = [];
        foreach ([
            'Direct Income' => $report['direct_income'],
            'Indirect Income' => $report['indirect_income'],
            'Direct Expenses' => $report['direct_expenses'],
            'Indirect Expenses' => $report['indirect_expenses'],
        ] as $section => $lines) {
            foreach ($lines as $line) {
                $rows[] = [
                    'section' => $section,
                    'ledger_name' => $this->text($line['ledger_name']),
                    'group_name' => $this->text($line['group_name']),
                    'amount' => $this->money($line['amount']),
                ];
            }
        }

        return $this->payload(
            'Profit and Loss',
            $company,
            $branch,
            $report['from_date'].' to '.$report['to_date'],
            [
                $this->column('section', 'Section', false),
                $this->column('ledger_name', 'Ledger', false),
                $this->column('group_name', 'Group', false),
                $this->column('amount', 'Amount', true),
            ],
            $rows,
            [
                $this->total('Total Income', ['amount' => $this->money($report['total_income'])]),
                $this->total('Total Direct Income', ['amount' => $this->money($report['total_direct_income'])]),
                $this->total('Total Direct Expenses', ['amount' => $this->money($report['total_direct_expense'])]),
                $this->total('Gross Profit', ['amount' => $this->money($report['gross_profit'])]),
                $this->total('Total Indirect Expenses', ['amount' => $this->money($report['total_indirect_expense'])]),
                $this->total('Total Expenses', ['amount' => $this->money($report['total_expenses'])]),
                $this->total('Net Profit', ['amount' => $this->money($report['net_profit'])]),
            ],
            $branch === null,
        );
    }

    /**
     * @param  array{as_of?: string|null}  $filters
     * @return array{
     *     title: string,
     *     company: string,
     *     period: string,
     *     columns: list<array{key: string, label: string, numeric: bool}>,
     *     rows: list<array<string, string>>,
     *     totals: list<array{label: string, values: array<string, string>}>
     * }
     */
    private function balanceSheet(Company $company, ?Branch $branch, array $filters): array
    {
        $report = $this->workspace->balanceSheet($company, $filters['as_of'] ?? null, $branch);
        $rows = [];
        foreach ([
            'Assets' => $report['assets'],
            'Liabilities' => $report['liabilities'],
            'Equity' => $report['equity'],
        ] as $section => $lines) {
            foreach ($lines as $line) {
                $rows[] = [
                    'section' => $section,
                    'ledger_name' => $this->text($line['ledger_name']),
                    'amount' => $this->money($line['amount']),
                ];
            }
        }

        return $this->payload(
            'Balance Sheet',
            $company,
            $branch,
            'As of '.$report['as_of'],
            [
                $this->column('section', 'Section', false),
                $this->column('ledger_name', 'Ledger', false),
                $this->column('amount', 'Amount', true),
            ],
            $rows,
            [
                $this->total('Total Assets', ['amount' => $this->money($report['total_assets'])]),
                $this->total('Total Liabilities', ['amount' => $this->money($report['total_liabilities'])]),
                $this->total('Total Equity', ['amount' => $this->money($report['total_equity'])]),
                $this->total($report['balanced'] ? 'Balanced' : 'Out of balance', [
                    'amount' => $this->money($report['total_assets']),
                ]),
            ],
        );
    }

    /**
     * @param  array{from_date?: string|null, to_date?: string|null}  $filters
     * @return array{
     *     title: string,
     *     company: string,
     *     period: string,
     *     columns: list<array{key: string, label: string, numeric: bool}>,
     *     rows: list<array<string, string>>,
     *     totals: list<array{label: string, values: array<string, string>}>
     * }
     */
    private function cashFlow(Company $company, ?Branch $branch, array $filters): array
    {
        $report = $this->workspace->cashFlow($company, $filters['from_date'] ?? null, $filters['to_date'] ?? null, $branch);
        $rows = [];
        foreach ($report['ledgers'] as $ledger) {
            $rows[] = [
                'ledger_name' => $this->text($ledger['ledger_name']),
                'opening' => $this->money($ledger['opening']),
                'receipts' => $this->money($ledger['receipts']),
                'payments' => $this->money($ledger['payments']),
                'closing' => $this->money($ledger['closing']),
            ];
        }

        return $this->payload(
            'Cash Flow',
            $company,
            $branch,
            $report['from_date'].' to '.$report['to_date'],
            [
                $this->column('ledger_name', 'Ledger', false),
                $this->column('opening', 'Opening', true),
                $this->column('receipts', 'Receipts', true),
                $this->column('payments', 'Payments', true),
                $this->column('closing', 'Closing', true),
            ],
            $rows,
            [
                $this->total('Opening Cash', ['opening' => $this->money($report['opening_cash'])]),
                $this->total('Receipts', ['receipts' => $this->money($report['receipts'])]),
                $this->total('Payments', ['payments' => $this->money($report['payments'])]),
                $this->total('Net Change', ['closing' => $this->money($report['net_change'])]),
                $this->total('Closing Cash', ['closing' => $this->money($report['closing_cash'])]),
            ],
        );
    }

    /**
     * @param  array{from_date?: string|null, to_date?: string|null}  $filters
     * @return array{
     *     title: string,
     *     company: string,
     *     period: string,
     *     columns: list<array{key: string, label: string, numeric: bool}>,
     *     rows: list<array<string, string>>,
     *     totals: list<array{label: string, values: array<string, string>}>
     * }
     */
    private function fundsFlow(Company $company, ?Branch $branch, array $filters): array
    {
        $report = $this->workspace->fundsFlow($company, $filters['from_date'] ?? null, $filters['to_date'] ?? null, $branch);
        $rows = [];
        foreach ($report['sources'] as $line) {
            $rows[] = [
                'section' => 'Sources',
                'particular' => $this->text($line['ledger_name']),
                'amount' => $this->money($line['amount']),
            ];
        }
        foreach ($report['applications'] as $line) {
            $rows[] = [
                'section' => 'Applications',
                'particular' => $this->text($line['ledger_name']),
                'amount' => $this->money($line['amount']),
            ];
        }

        return $this->payload(
            'Funds Flow',
            $company,
            $branch,
            $report['from_date'].' to '.$report['to_date'],
            [
                $this->column('section', 'Section', false),
                $this->column('particular', 'Particular', false),
                $this->column('amount', 'Amount', true),
            ],
            $rows,
            [
                $this->total('Total Sources', ['amount' => $this->money($report['total_sources'])]),
                $this->total('Total Applications', ['amount' => $this->money($report['total_applications'])]),
                $this->total('Net Profit', ['amount' => $this->money($report['net_profit'])]),
                $this->total($report['balanced'] ? 'Balanced' : 'Out of balance', [
                    'amount' => $this->money($report['total_sources']),
                ]),
            ],
        );
    }

    /**
     * Day Book export uses the same query as the screen, then reads every matching
     * voucher. The on-screen paginator is not the export limit.
     *
     * @param  array{
     *     from_date?: string|null,
     *     to_date?: string|null,
     *     voucher_type?: string|null,
     *     financial_year_id?: string|null
     * }  $filters
     * @return array{
     *     title: string,
     *     company: string,
     *     period: string,
     *     columns: list<array{key: string, label: string, numeric: bool}>,
     *     rows: list<array<string, string>>,
     *     totals: list<array{label: string, values: array<string, string>}>
     * }
     */
    private function dayBook(Company $company, ?Branch $branch, array $filters): array
    {
        $from = $filters['from_date'] ?? null;
        $to = $filters['to_date'] ?? null;
        $voucherType = $filters['voucher_type'] ?? null;
        $financialYearId = $filters['financial_year_id'] ?? null;

        $probe = $this->workspace->dayBook($company, $branch, $from, $to, $voucherType, 1, $financialYearId);
        $total = $probe->total();
        $vouchers = $total <= 1
            ? $probe->items()
            : $this->workspace->dayBook($company, $branch, $from, $to, $voucherType, $total, $financialYearId)->items();

        $rows = [];
        foreach ($vouchers as $voucher) {
            $rows[] = [
                'voucher_date' => $voucher->voucher_date->toDateString(),
                'voucher_number' => $this->text($voucher->voucher_number),
                'voucher_type' => $voucher->voucher_type->label(),
                'narration' => $this->text($voucher->narration),
                'debit' => $this->money($voucher->total_debit),
                'credit' => $this->money($voucher->total_credit),
            ];
        }

        $period = $this->requestedRange($from, $to, 'All posted vouchers');
        if (filled($financialYearId)) {
            $year = AccountingPeriod::query()
                ->where('company_id', $company->id)
                ->whereKey($financialYearId)
                ->first();
            if ($year !== null) {
                $period = $year->label.' · '.$period;
            }
        }
        if (filled($voucherType)) {
            $type = AccountingVoucherType::tryFrom((string) $voucherType);
            $period .= ' · '.($type?->label() ?? $voucherType);
        }

        return $this->payload(
            'Day Book',
            $company,
            $branch,
            $period,
            [
                $this->column('voucher_date', 'Date', false),
                $this->column('voucher_number', 'Voucher No', false),
                $this->column('voucher_type', 'Type', false),
                $this->column('narration', 'Narration', false),
                $this->column('debit', 'Debit', true),
                $this->column('credit', 'Credit', true),
            ],
            $rows,
            [
                $this->total('Total', [
                    'debit' => $this->sumColumn($rows, 'debit'),
                    'credit' => $this->sumColumn($rows, 'credit'),
                ]),
            ],
        );
    }

    /**
     * @param  array{from_date?: string|null, to_date?: string|null, ledger_id?: string|null, q?: string|null}  $filters
     * @return array{
     *     title: string,
     *     company: string,
     *     period: string,
     *     columns: list<array{key: string, label: string, numeric: bool}>,
     *     rows: list<array<string, string>>,
     *     totals: list<array{label: string, values: array<string, string>}>
     * }
     */
    private function ledgerStatement(Company $company, ?Branch $branch, array $filters): array
    {
        $ledger = $this->requireLedger($company, $filters['ledger_id'] ?? null);
        $statement = $this->workspace->ledgerStatement(
            $company,
            $ledger,
            $filters['from_date'] ?? null,
            $filters['to_date'] ?? null,
            $branch,
            $filters['q'] ?? null,
        );

        return $this->statementPayload(
            'Ledger — '.$ledger->name,
            $company,
            $branch,
            $this->requestedRange($filters['from_date'] ?? null, $filters['to_date'] ?? null, 'Current financial year to date'),
            $statement,
        );
    }

    /**
     * @param  array{as_of?: string|null}  $filters
     * @return array{
     *     title: string,
     *     company: string,
     *     period: string,
     *     columns: list<array{key: string, label: string, numeric: bool}>,
     *     rows: list<array<string, string>>,
     *     totals: list<array{label: string, values: array<string, string>}>
     * }
     */
    private function outstanding(Company $company, ?Branch $branch, array $filters): array
    {
        $asOf = $filters['as_of'] ?? null;
        $rows = [];
        foreach ($this->workspace->outstandingControlAccounts($company, $asOf, $branch) as $row) {
            $rows[] = [
                'section' => $this->outstandingSection($row['ledger_name']),
                'name' => $this->text($row['ledger_name']),
                'debit' => $this->money($row['debit']),
                'credit' => $this->money($row['credit']),
                'net' => $this->money($row['net']),
                'side' => $this->text($row['side']),
                'bucket_0_30' => '0.00',
                'bucket_31_60' => '0.00',
                'bucket_61_90' => '0.00',
                'bucket_90_plus' => '0.00',
                'pending' => '0.00',
            ];
        }

        $aging = $this->workspace->debtorsAging($company, $asOf, $branch);
        foreach ($aging['customers'] as $customer) {
            $rows[] = [
                'section' => 'Receivable aging',
                'name' => $this->text($customer['customer_name']),
                'debit' => '0.00',
                'credit' => '0.00',
                'net' => '0.00',
                'side' => $customer['has_msme_alert'] ? 'MSME' : 'Dr',
                'bucket_0_30' => $this->money($customer['bucket_0_30']),
                'bucket_31_60' => $this->money($customer['bucket_31_60']),
                'bucket_61_90' => $this->money($customer['bucket_61_90']),
                'bucket_90_plus' => $this->money($customer['bucket_90_plus']),
                'pending' => $this->money($customer['total_pending']),
            ];
        }

        $controlRows = array_values(array_filter(
            $rows,
            static fn (array $row): bool => $row['section'] !== 'Receivable aging',
        ));

        return $this->payload(
            'Outstanding — Receivable and Payable',
            $company,
            $branch,
            'As of '.$aging['as_of'],
            [
                $this->column('section', 'Section', false),
                $this->column('name', 'Name', false),
                $this->column('debit', 'Debit', true),
                $this->column('credit', 'Credit', true),
                $this->column('net', 'Net', true),
                $this->column('side', 'Side', false),
                $this->column('bucket_0_30', '0–30', true),
                $this->column('bucket_31_60', '31–60', true),
                $this->column('bucket_61_90', '61–90', true),
                $this->column('bucket_90_plus', '90+', true),
                $this->column('pending', 'Pending', true),
            ],
            $rows,
            [
                $this->total('Control accounts', [
                    'debit' => $this->sumColumn($controlRows, 'debit'),
                    'credit' => $this->sumColumn($controlRows, 'credit'),
                    'net' => $this->sumColumn($controlRows, 'net'),
                ]),
                $this->total('Debtors aging', [
                    'bucket_0_30' => $this->money($aging['totals']['total_0_30']),
                    'bucket_31_60' => $this->money($aging['totals']['total_31_60']),
                    'bucket_61_90' => $this->money($aging['totals']['total_61_90']),
                    'bucket_90_plus' => $this->money($aging['totals']['total_90_plus']),
                    'pending' => $this->money($aging['totals']['total_receivables']),
                ]),
            ],
        );
    }

    /**
     * @param  array{as_of?: string|null, from_date?: string|null, to_date?: string|null}  $filters
     * @return array{
     *     title: string,
     *     company: string,
     *     period: string,
     *     columns: list<array{key: string, label: string, numeric: bool}>,
     *     rows: list<array<string, string>>,
     *     totals: list<array{label: string, values: array<string, string>}>
     * }
     */
    private function taxSummary(Company $company, ?Branch $branch, array $filters): array
    {
        $asOf = $filters['as_of'] ?? null;
        $rows = [];
        foreach ($this->workspace->taxControlAccounts($company, $asOf, $branch) as $row) {
            $rows[] = [
                'section' => str_contains(mb_strtolower($row['ledger_name']), 'tds') ? 'TDS' : 'GST',
                'particular' => $this->text($row['ledger_name']),
                'reference' => '',
                'debit' => $this->money($row['debit']),
                'credit' => $this->money($row['credit']),
                'net' => $this->money($row['net']),
                'taxable_value' => '0.00',
                'cgst' => '0.00',
                'sgst' => '0.00',
                'igst' => '0.00',
                'total_tax' => '0.00',
                'invoice_value' => '0.00',
            ];
        }

        $gstr1 = $this->workspace->gstr1Summary(
            $company,
            $filters['from_date'] ?? null,
            $filters['to_date'] ?? $asOf,
            $branch,
        );
        foreach (['GSTR-1 Table 4A' => $gstr1['table_4a'], 'GSTR-1 Table 4B' => $gstr1['table_4b']] as $section => $lines) {
            foreach ($lines as $line) {
                $rows[] = [
                    'section' => $section,
                    'particular' => $this->text($line['customer_name']),
                    'reference' => $this->text($line['invoice_number']),
                    'debit' => '0.00',
                    'credit' => '0.00',
                    'net' => '0.00',
                    'taxable_value' => $this->money($line['taxable_value']),
                    'cgst' => $this->money($line['cgst']),
                    'sgst' => $this->money($line['sgst']),
                    'igst' => $this->money($line['igst']),
                    'total_tax' => $this->money($line['total_tax']),
                    'invoice_value' => $this->money($line['invoice_value']),
                ];
            }
        }

        $ledgerRows = array_values(array_filter(
            $rows,
            static fn (array $row): bool => $row['section'] === 'GST' || $row['section'] === 'TDS',
        ));

        return $this->payload(
            'GST / TDS Summary',
            $company,
            $branch,
            'As of '.$gstr1['to_date'].' · GSTR-1 '.$gstr1['from_date'].' to '.$gstr1['to_date'],
            [
                $this->column('section', 'Section', false),
                $this->column('particular', 'Particular', false),
                $this->column('reference', 'Reference', false),
                $this->column('debit', 'Debit', true),
                $this->column('credit', 'Credit', true),
                $this->column('net', 'Net', true),
                $this->column('taxable_value', 'Taxable', true),
                $this->column('cgst', 'CGST', true),
                $this->column('sgst', 'SGST', true),
                $this->column('igst', 'IGST', true),
                $this->column('total_tax', 'Total Tax', true),
                $this->column('invoice_value', 'Invoice Value', true),
            ],
            $rows,
            [
                $this->total('GST / TDS ledgers', [
                    'debit' => $this->sumColumn($ledgerRows, 'debit'),
                    'credit' => $this->sumColumn($ledgerRows, 'credit'),
                    'net' => $this->sumColumn($ledgerRows, 'net'),
                ]),
                $this->total('GSTR-1 Table 4A', [
                    'taxable_value' => $this->money($gstr1['totals']['table_4a_taxable']),
                    'total_tax' => $this->money($gstr1['totals']['table_4a_tax']),
                ]),
                $this->total('GSTR-1 Table 4B', [
                    'taxable_value' => $this->money($gstr1['totals']['table_4b_taxable']),
                    'total_tax' => $this->money($gstr1['totals']['table_4b_tax']),
                ]),
            ],
        );
    }

    /**
     * @param  array{from_date?: string|null, to_date?: string|null}  $filters
     * @return array{
     *     title: string,
     *     company: string,
     *     period: string,
     *     columns: list<array{key: string, label: string, numeric: bool}>,
     *     rows: list<array<string, string>>,
     *     totals: list<array{label: string, values: array<string, string>}>
     * }
     */
    private function costCentreSummary(Company $company, array $filters): array
    {
        $rows = [];
        foreach ($this->costCentres->summary($company, $filters['from_date'] ?? null, $filters['to_date'] ?? null) as $row) {
            $rows[] = [
                'name' => $this->text($row['name']),
                'kind' => $this->text($row['kind']),
                'debit' => $this->money($row['debit']),
                'credit' => $this->money($row['credit']),
                'net' => $this->money($row['net']),
            ];
        }

        return $this->payload(
            'Cost Centre Summary',
            $company,
            null,
            $this->requestedRange($filters['from_date'] ?? null, $filters['to_date'] ?? null, 'Current financial year to date'),
            [
                $this->column('name', 'Cost Centre', false),
                $this->column('kind', 'Kind', false),
                $this->column('debit', 'Debit', true),
                $this->column('credit', 'Credit', true),
                $this->column('net', 'Net', true),
            ],
            $rows,
            [
                $this->total('Total', [
                    'debit' => $this->sumColumn($rows, 'debit'),
                    'credit' => $this->sumColumn($rows, 'credit'),
                    'net' => $this->sumColumn($rows, 'net'),
                ]),
            ],
            true,
        );
    }

    /**
     * @param  array{
     *     ledger_id?: string|null,
     *     from_date?: string|null,
     *     to_date?: string|null,
     *     status?: string|null
     * }  $filters
     * @return array{
     *     title: string,
     *     company: string,
     *     period: string,
     *     columns: list<array{key: string, label: string, numeric: bool}>,
     *     rows: list<array<string, string>>,
     *     totals: list<array{label: string, values: array<string, string>}>
     * }
     */
    private function bankReconciliation(Company $company, ?Branch $branch, array $filters): array
    {
        $ledger = $this->requireLedger($company, $filters['ledger_id'] ?? null);
        $status = $filters['status'] ?? 'all';
        if (! in_array($status, ['all', 'cleared', 'uncleared'], true)) {
            $status = 'all';
        }

        $report = $this->workspace->bankReconciliation(
            $company,
            $ledger,
            $filters['from_date'] ?? null,
            $filters['to_date'] ?? null,
            $branch,
            $status,
        );

        $rows = [];
        foreach ($report['rows'] as $row) {
            $rows[] = [
                'date' => $this->text($row['date']),
                'voucher_number' => $this->text($row['voucher_number']),
                'voucher_type' => $this->text($row['voucher_type']),
                'particulars' => $this->text($row['particulars']),
                'debit' => $this->money($row['debit']),
                'credit' => $this->money($row['credit']),
                'reconciliation_date' => $this->text($row['reconciliation_date']),
            ];
        }

        return $this->payload(
            'Bank Reconciliation — '.$ledger->name,
            $company,
            $branch,
            $report['from_date'].' to '.$report['to_date'].' · '.ucfirst($status),
            [
                $this->column('date', 'Date', false),
                $this->column('voucher_number', 'Voucher No', false),
                $this->column('voucher_type', 'Type', false),
                $this->column('particulars', 'Particulars', false),
                $this->column('debit', 'Debit', true),
                $this->column('credit', 'Credit', true),
                $this->column('reconciliation_date', 'Cleared On', false),
            ],
            $rows,
            [
                $this->total('Book Balance', ['debit' => $this->money($report['book_balance'])]),
                $this->total('Uncleared Receipts', ['debit' => $this->money($report['uncleared_debits'])]),
                $this->total('Uncleared Payments', ['credit' => $this->money($report['uncleared_credits'])]),
                $this->total('Bank Balance', ['debit' => $this->money($report['bank_balance'])]),
            ],
        );
    }

    /**
     * @param  array{book?: string|null, ledger_id?: string|null, from_date?: string|null, to_date?: string|null}  $filters
     * @return array{
     *     title: string,
     *     company: string,
     *     period: string,
     *     columns: list<array{key: string, label: string, numeric: bool}>,
     *     rows: list<array<string, string>>,
     *     totals: list<array{label: string, values: array<string, string>}>
     * }
     */
    private function cashBankBook(Company $company, ?Branch $branch, array $filters): array
    {
        $book = ($filters['book'] ?? 'cash') === 'bank' ? 'bank' : 'cash';
        $statement = $this->workspace->cashBankBookStatement(
            $company,
            $book,
            $filters['ledger_id'] ?? null,
            $filters['from_date'] ?? null,
            $filters['to_date'] ?? null,
            $branch,
        );

        return $this->statementPayload(
            ($book === 'bank' ? 'Bank' : 'Cash').' Book',
            $company,
            $branch,
            $this->requestedRange($filters['from_date'] ?? null, $filters['to_date'] ?? null, 'Current financial year to date'),
            $statement,
        );
    }

    /**
     * @param  array{
     *     ledger: GlLedger,
     *     opening_debit: string,
     *     opening_credit: string,
     *     rows: list<array<string, mixed>>,
     *     period_debit: string,
     *     period_credit: string,
     *     closing_debit: string,
     *     closing_credit: string,
     *     is_negative_cash?: bool
     * }  $statement
     * @return array{
     *     title: string,
     *     company: string,
     *     period: string,
     *     columns: list<array{key: string, label: string, numeric: bool}>,
     *     rows: list<array<string, string>>,
     *     totals: list<array{label: string, values: array<string, string>}>
     * }
     */
    private function statementPayload(string $title, Company $company, ?Branch $branch, string $period, array $statement): array
    {
        if (($statement['is_negative_cash'] ?? false) === true) {
            $period .= ' · Negative cash balance';
        }

        $rows = [[
            'date' => '',
            'voucher_type' => '',
            'voucher_number' => '',
            'particulars' => 'Opening balance',
            'debit' => $this->money($statement['opening_debit']),
            'credit' => $this->money($statement['opening_credit']),
            'balance' => '0.00',
            'balance_side' => '',
        ]];

        foreach ($statement['rows'] as $row) {
            $rows[] = [
                'date' => $this->text($row['date'] ?? ''),
                'voucher_type' => $this->text($row['voucher_type'] ?? ''),
                'voucher_number' => $this->text($row['voucher_number'] ?? ''),
                'particulars' => $this->text($row['particulars'] ?? ''),
                'debit' => $this->money($row['debit'] ?? '0'),
                'credit' => $this->money($row['credit'] ?? '0'),
                'balance' => $this->money($row['balance'] ?? '0'),
                'balance_side' => $this->text($row['balance_side'] ?? ''),
            ];
        }

        $openingNet = bcsub($this->money($statement['opening_debit']), $this->money($statement['opening_credit']), 2);
        $rows[0]['balance'] = $this->money(ltrim($openingNet, '-'));
        $rows[0]['balance_side'] = bccomp($openingNet, '0', 2) >= 0 ? 'Dr' : 'Cr';

        return $this->payload(
            $title,
            $company,
            $branch,
            $period,
            [
                $this->column('date', 'Date', false),
                $this->column('voucher_type', 'Type', false),
                $this->column('voucher_number', 'Voucher No', false),
                $this->column('particulars', 'Particulars', false),
                $this->column('debit', 'Debit', true),
                $this->column('credit', 'Credit', true),
                $this->column('balance', 'Balance', true),
                $this->column('balance_side', 'Side', false),
            ],
            $rows,
            [
                $this->total('Period', [
                    'debit' => $this->money($statement['period_debit']),
                    'credit' => $this->money($statement['period_credit']),
                ]),
                $this->total('Closing', [
                    'debit' => $this->money($statement['closing_debit']),
                    'credit' => $this->money($statement['closing_credit']),
                ]),
            ],
        );
    }

    private function requireLedger(Company $company, ?string $ledgerId): GlLedger
    {
        if ($ledgerId === null || $ledgerId === '') {
            throw ValidationException::withMessages([
                'ledger_id' => 'A ledger is required for this report.',
            ]);
        }

        $ledger = GlLedger::query()
            ->where('company_id', $company->id)
            ->whereKey($ledgerId)
            ->whereNull('deleted_at')
            ->first();

        if ($ledger === null) {
            throw ValidationException::withMessages([
                'ledger_id' => 'Ledger was not found for this company.',
            ]);
        }

        return $ledger;
    }

    private function outstandingSection(string $ledgerName): string
    {
        $name = mb_strtolower($ledgerName);
        if (str_contains($name, 'receivable')) {
            return 'Receivable';
        }
        if (str_contains($name, 'payable')) {
            return 'Payable';
        }
        if (str_contains($name, 'advance')) {
            return 'Advances';
        }

        return 'Outstanding';
    }

    /**
     * @param  list<array<string, string>>  $rows
     * @return numeric-string
     */
    private function sumColumn(array $rows, string $key): string
    {
        $total = '0.00';
        foreach ($rows as $row) {
            $total = bcadd($total, $this->money($row[$key] ?? '0'), 2);
        }

        return $total;
    }

    /**
     * @return array{key: string, label: string, numeric: bool}
     */
    private function column(string $key, string $label, bool $numeric): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'numeric' => $numeric,
        ];
    }

    /**
     * @param  array<string, string>  $values
     * @return array{label: string, values: array<string, string>}
     */
    private function total(string $label, array $values): array
    {
        return [
            'label' => $label,
            'values' => $values,
        ];
    }

    /**
     * @return numeric-string
     */
    private function money(mixed $value): string
    {
        if (! is_numeric($value)) {
            return '0.00';
        }

        return number_format((float) $value, 2, '.', '');
    }

    private function text(mixed $value): string
    {
        return trim((string) ($value ?? ''));
    }

    private function requestedRange(?string $from, ?string $to, string $fallback): string
    {
        if (filled($from) && filled($to)) {
            return $from.' to '.$to;
        }
        if (filled($from)) {
            return 'From '.$from;
        }
        if (filled($to)) {
            return 'Up to '.$to;
        }

        return $fallback;
    }

    /**
     * @param  list<array{key: string, label: string, numeric: bool}>  $columns
     * @param  list<array<string, string>>  $rows
     * @param  list<array{label: string, values: array<string, string>}>  $totals
     * @return array{
     *     title: string,
     *     company: string,
     *     period: string,
     *     columns: list<array{key: string, label: string, numeric: bool}>,
     *     rows: list<array<string, string>>,
     *     totals: list<array{label: string, values: array<string, string>}>
     * }
     */
    private function payload(
        string $title,
        Company $company,
        ?Branch $branch,
        string $period,
        array $columns,
        array $rows,
        array $totals,
        bool $companyWide = false,
    ): array {
        $companyLabel = $company->name;
        if ($companyWide) {
            $companyLabel .= ' (all branches)';
        } elseif ($branch !== null) {
            $companyLabel .= ' — '.$branch->name;
        }

        return [
            'title' => $title,
            'company' => $companyLabel,
            'period' => $period,
            'columns' => $columns,
            'rows' => $rows,
            'totals' => $totals,
        ];
    }
}
