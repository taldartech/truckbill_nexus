<?php

namespace App\Domains\Broker\Reports;

use App\Domains\Broker\Enums\BrokerAdjustmentType;
use App\Domains\Broker\Enums\BrokerDeliveryStatus;
use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\Enums\LorryHireStatus;
use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Broker\Enums\VoucherStatus;
use App\Domains\Broker\Invoice\Enums\BrokerInvoicePaymentStatus;
use App\Domains\Broker\LorryHire\LorryHireCalculationService;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Models\Branch;
use App\Models\BrokerAdjustment;
use App\Models\BrokerInvoice;
use App\Models\BrokerInvoiceLine;
use App\Models\Company;
use App\Models\LorryHire;
use App\Models\LorryReceipt;
use App\Models\Party;
use App\Models\TransporterVoucher;
use App\Support\Database\CaseInsensitiveLike;
use App\Support\Export\SpreadsheetFormulaSanitizer;
use App\Support\Presentation\FreightAmountPresentation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Legacy-aligned Broker operational reports (Stage 4 §16) reusing LorryHireCalculationService
 * and FreightAmountPresentation for tenant-isolated reporting and CSV export.
 *
 * @phpstan-type ReportSummaryMetric array{label: string, value: string, format: 'count'|'amount'|'weight_mt', tone: 'neutral'|'positive'|'negative'|'info'}
 * @phpstan-type ReportColumn array{key: string, label: string, format: 'text'|'amount'|'weight_mt'|'percent'|'badge', align: 'left'|'right', link_key?: string}
 * @phpstan-type ReportDataset array{report: string, title: string, description: string, summary: list<ReportSummaryMetric>, columns: list<ReportColumn>, rows: list<array<string, mixed>>}
 */
final class BrokerOperationalReportService
{
    /** @var list<string> */
    public const REPORTS = [
        'dispatch',
        'transporter',
        'pending_memo',
        'pending_invoice',
        'vouchers',
        'tds',
        'shortage_damage',
    ];

    public function __construct(
        private readonly LorryHireCalculationService $calculations = new LorryHireCalculationService,
        private readonly FreightAmountPresentation $freightPresentation = new FreightAmountPresentation,
    ) {}

    /**
     * @param  array{
     *     from_date?: string|null,
     *     to_date?: string|null,
     *     party_id?: string|null,
     *     payment_mode?: string|null,
     *     status?: string|null,
     *     search?: string|null
     * }  $filters
     * @return ReportDataset
     */
    public function build(
        Company $company,
        Branch $branch,
        string $report,
        array $filters,
        bool $maySeeFreight,
    ): array {
        $normalizedReport = in_array($report, self::REPORTS, true) ? $report : 'dispatch';

        return match ($normalizedReport) {
            'dispatch' => $this->dispatchReport($company, $branch, $filters, $maySeeFreight),
            'transporter' => $this->transporterReport($company, $branch, $filters, $maySeeFreight),
            'pending_memo' => $this->pendingMemoReport($company, $branch, $filters, $maySeeFreight),
            'pending_invoice' => $this->pendingInvoiceReport($company, $branch, $filters, $maySeeFreight),
            'vouchers' => $this->vouchersReport($company, $branch, $filters, $maySeeFreight),
            'tds' => $this->tdsReport($company, $branch, $filters, $maySeeFreight),
            'shortage_damage' => $this->shortageDamageReport($company, $branch, $filters, $maySeeFreight),
        };
    }

    /**
     * @param  array{
     *     from_date?: string|null,
     *     to_date?: string|null,
     *     party_id?: string|null,
     *     payment_mode?: string|null,
     *     status?: string|null,
     *     search?: string|null
     * }  $filters
     */
    public function streamCsv(
        Company $company,
        Branch $branch,
        string $report,
        array $filters,
        bool $maySeeFreight,
    ): StreamedResponse {
        $dataset = $this->build($company, $branch, $report, $filters, $maySeeFreight);
        $filename = 'broker_report_'.$dataset['report'].'_'.now()->format('Ymd_His').'.csv';

        return response()->streamDownload(function () use ($dataset): void {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                return;
            }

            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, array_map(
                fn (array $col): string => SpreadsheetFormulaSanitizer::neutralize($col['label'], preserveNumeric: false),
                $dataset['columns'],
            ));

            foreach ($dataset['rows'] as $row) {
                $line = [];
                foreach ($dataset['columns'] as $column) {
                    $raw = $row[$column['key']] ?? null;
                    $line[] = $this->csvCell($raw, $column['format']);
                }
                fputcsv($handle, $line);
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @param  array<string, string|null>  $filters
     * @return ReportDataset
     */
    private function dispatchReport(Company $company, Branch $branch, array $filters, bool $maySeeFreight): array
    {
        $query = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('workflow_context', LrWorkflowContext::Broker->value)
            ->where('status', '!=', LrStatus::Cancelled->value)
            ->whereNull('deleted_at')
            ->with([
                'vehicle',
                'billingCustomer',
                'consignor',
                'consignee',
                'goodsRows',
                'delivery',
                'intendedPayee',
                'lorryHire' => fn ($hire) => $hire->whereNull('deleted_at')->with([
                    'transporter',
                    'adjustments',
                    'vouchers',
                    'bookBalanceEntries',
                    'customAmounts',
                ]),
            ])
            ->orderByDesc('lr_date')
            ->orderByDesc('created_at');

        $this->applyDateRange($query, 'lr_date', $filters);
        $this->applyReceiptPartyAndSearch($query, $filters);

        $receipts = $query->limit(500)->get();
        /** @var list<string> $lrIds */
        $lrIds = $receipts->pluck('id')->map(static fn (mixed $id): string => (string) $id)->values()->all();
        $invoicesByLr = $this->activeInvoiceNumbersByLr($company, $lrIds);

        $totalWeightMt = 0.0;
        $totalCustomerFreight = '0.00';
        $totalTrFreight = '0.00';
        $totalProfitLoss = '0.00';
        $rows = [];

        foreach ($receipts as $receipt) {
            $chargedKg = $receipt->goodsRows->sum(fn ($row): float => (float) ($row->charged_weight ?? 0));
            $chargedMt = number_format($chargedKg / 1000, 3, '.', '');
            $totalWeightMt += $chargedKg / 1000;

            $customerFreight = $this->money($receipt->freight_total);
            $totalCustomerFreight = bcadd($totalCustomerFreight, $customerFreight, 2);

            $hire = $receipt->lorryHire;
            $hireSummary = $hire !== null && $hire->status !== LorryHireStatus::Cancelled
                ? $this->calculations->summarize($hire)
                : null;

            $trFreight = null;
            $customTotal = null;
            $tdsAmount = null;
            $netPayable = null;
            $profitLoss = null;

            if ($hire !== null && $hireSummary !== null) {
                $trFreight = $hireSummary['freight_total'];
                $customTotal = $this->calculations->customAmountsTotal($hire->customAmounts);
                $tdsAmount = $hireSummary['tds_amount'];
                $netPayable = $hireSummary['net_payable'];
                $totalTrFreight = bcadd($totalTrFreight, $trFreight, 2);
                $grossPayableBeforeTds = bcadd($netPayable, $tdsAmount, 2);
                $profitLoss = bcsub($customerFreight, $grossPayableBeforeTds, 2);
                $totalProfitLoss = bcadd($totalProfitLoss, $profitLoss, 2);
            }

            $rows[] = [
                'id' => $receipt->id,
                'lr_number' => $receipt->lr_number,
                'lr_date' => $receipt->lr_date?->format('d-m-Y') ?? '—',
                'vehicle_registration' => $receipt->vehicle->registration_number ?? '—',
                'customer_name' => $receipt->billingCustomer->name ?? '—',
                'consignor_name' => $receipt->consignor->name ?? '—',
                'consignee_name' => $receipt->consignee->name ?? '—',
                'charged_weight_mt' => $chargedMt,
                'customer_freight' => $this->presentMoney($customerFreight, $maySeeFreight),
                'hire_number' => $hire->hire_number ?? '—',
                'tr_freight' => $this->presentMoney($trFreight, $maySeeFreight),
                'custom_amounts' => $this->presentMoney($customTotal, $maySeeFreight),
                'tds_amount' => $this->presentMoney($tdsAmount, $maySeeFreight),
                'net_payable' => $this->presentMoney($netPayable, $maySeeFreight),
                'profit_loss' => $this->presentMoney($profitLoss, $maySeeFreight),
                'memo_number' => $receipt->delivery->memo_number ?? 'Pending',
                'invoice_number' => $invoicesByLr[$receipt->id] ?? 'Unbilled',
                '_links' => array_filter([
                    'lr_number' => route('branch.lorry-receipts.show', [$receipt], absolute: false),
                    'hire_number' => $hire !== null ? route('branch.broker.lorry-hires.show', [$hire], absolute: false) : null,
                ]),
            ];
        }

        return [
            'report' => 'dispatch',
            'title' => 'Dispatch & Profitability Report',
            'description' => 'Active Broker dispatches with customer freight, lorry hire cost, TDS, profit/loss, memo and billing status.',
            'summary' => [
                ['label' => 'Dispatches', 'value' => (string) count($rows), 'format' => 'count', 'tone' => 'neutral'],
                ['label' => 'Total Charged Wt', 'value' => number_format($totalWeightMt, 3, '.', ''), 'format' => 'weight_mt', 'tone' => 'neutral'],
                ['label' => 'Customer Freight', 'value' => $this->presentMoney($totalCustomerFreight, $maySeeFreight) ?? '—', 'format' => $maySeeFreight ? 'amount' : 'count', 'tone' => 'info'],
                ['label' => 'TR Freight', 'value' => $this->presentMoney($totalTrFreight, $maySeeFreight) ?? '—', 'format' => $maySeeFreight ? 'amount' : 'count', 'tone' => 'neutral'],
                [
                    'label' => 'Net Profit / Loss',
                    'value' => $this->presentMoney($totalProfitLoss, $maySeeFreight) ?? '—',
                    'format' => $maySeeFreight ? 'amount' : 'count',
                    'tone' => bccomp($totalProfitLoss, '0.00', 2) >= 0 ? 'positive' : 'negative',
                ],
            ],
            'columns' => [
                ['key' => 'lr_number', 'label' => 'LR No', 'format' => 'text', 'align' => 'left', 'link_key' => 'lr_number'],
                ['key' => 'lr_date', 'label' => 'LR Date', 'format' => 'text', 'align' => 'left'],
                ['key' => 'vehicle_registration', 'label' => 'Truck No', 'format' => 'text', 'align' => 'left'],
                ['key' => 'customer_name', 'label' => 'Customer', 'format' => 'text', 'align' => 'left'],
                ['key' => 'consignor_name', 'label' => 'Consignor', 'format' => 'text', 'align' => 'left'],
                ['key' => 'consignee_name', 'label' => 'Consignee', 'format' => 'text', 'align' => 'left'],
                ['key' => 'charged_weight_mt', 'label' => 'Charged Wt', 'format' => 'weight_mt', 'align' => 'right'],
                ['key' => 'customer_freight', 'label' => 'Customer Freight', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'hire_number', 'label' => 'Hire No', 'format' => 'text', 'align' => 'left', 'link_key' => 'hire_number'],
                ['key' => 'tr_freight', 'label' => 'TR Freight', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'custom_amounts', 'label' => 'Custom Amt', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'tds_amount', 'label' => 'TDS', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'net_payable', 'label' => 'Net Payable', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'profit_loss', 'label' => 'Profit / Loss', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'memo_number', 'label' => 'Memo', 'format' => 'text', 'align' => 'left'],
                ['key' => 'invoice_number', 'label' => 'Invoice', 'format' => 'text', 'align' => 'left'],
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @param  array<string, string|null>  $filters
     * @return ReportDataset
     */
    private function transporterReport(Company $company, Branch $branch, array $filters, bool $maySeeFreight): array
    {
        $query = LorryHire::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('status', '!=', LorryHireStatus::Cancelled->value)
            ->whereNull('deleted_at')
            ->with(['lorryReceipt', 'vehicle', 'transporter', 'adjustments', 'vouchers', 'bookBalanceEntries', 'customAmounts'])
            ->orderByDesc(
                LorryReceipt::query()
                    ->select('lr_date')
                    ->whereColumn('lorry_receipts.id', 'lorry_hires.lorry_receipt_id')
                    ->limit(1),
            )
            ->orderByDesc('created_at');

        $this->applyHireLrDateRange($query, $filters);
        $this->applyHirePartyAndSearch($query, $filters);

        $hires = $query->limit(500)->get();

        $totalFreight = '0.00';
        $totalNetPayable = '0.00';
        $totalActiveVouchers = '0.00';
        $totalBalanceDue = '0.00';
        $rows = [];

        foreach ($hires as $hire) {
            $summary = $this->calculations->summarize($hire);
            $totalFreight = bcadd($totalFreight, $summary['freight_total'], 2);
            $totalNetPayable = bcadd($totalNetPayable, $summary['net_payable'], 2);
            $totalActiveVouchers = bcadd($totalActiveVouchers, $summary['active_voucher_amount'], 2);
            $totalBalanceDue = bcadd($totalBalanceDue, $summary['balance_due'], 2);

            $rows[] = [
                'id' => $hire->id,
                'hire_number' => $hire->hire_number,
                'lr_date' => $hire->lorryReceipt?->lr_date?->format('d-m-Y') ?? '—',
                'lr_number' => $hire->lorryReceipt->lr_number ?? '—',
                'vehicle_registration' => $hire->vehicle->registration_number ?? '—',
                'transporter_name' => $hire->transporter->name ?? '—',
                'freight_total' => $this->presentMoney($summary['freight_total'], $maySeeFreight),
                'custom_amounts' => $this->presentMoney($this->calculations->customAmountsTotal($hire->customAmounts), $maySeeFreight),
                'tds_amount' => $this->presentMoney($summary['tds_amount'], $maySeeFreight),
                'net_payable' => $this->presentMoney($summary['net_payable'], $maySeeFreight),
                'active_vouchers' => $this->presentMoney($summary['active_voucher_amount'], $maySeeFreight),
                'paid_vouchers' => $this->presentMoney($summary['paid_voucher_amount'], $maySeeFreight),
                'balance_due' => $this->presentMoney($summary['balance_due'], $maySeeFreight),
                '_links' => array_filter([
                    'hire_number' => route('branch.broker.lorry-hires.show', [$hire], absolute: false),
                    'lr_number' => $hire->lorryReceipt !== null
                        ? route('branch.lorry-receipts.show', [$hire->lorryReceipt], absolute: false)
                        : null,
                ]),
            ];
        }

        return [
            'report' => 'transporter',
            'title' => 'Transporter Payable Report',
            'description' => 'Payable summary per Lorry Hire; all active Vouchers (Pending, In Progress and Paid) immediately reduce Balance Due.',
            'summary' => [
                ['label' => 'Lorry Hires', 'value' => (string) count($rows), 'format' => 'count', 'tone' => 'neutral'],
                ['label' => 'Gross TR Freight', 'value' => $this->presentMoney($totalFreight, $maySeeFreight) ?? '—', 'format' => $maySeeFreight ? 'amount' : 'count', 'tone' => 'neutral'],
                ['label' => 'Net Payable', 'value' => $this->presentMoney($totalNetPayable, $maySeeFreight) ?? '—', 'format' => $maySeeFreight ? 'amount' : 'count', 'tone' => 'info'],
                ['label' => 'Active Vouchers', 'value' => $this->presentMoney($totalActiveVouchers, $maySeeFreight) ?? '—', 'format' => $maySeeFreight ? 'amount' : 'count', 'tone' => 'positive'],
                ['label' => 'Balance Due', 'value' => $this->presentMoney($totalBalanceDue, $maySeeFreight) ?? '—', 'format' => $maySeeFreight ? 'amount' : 'count', 'tone' => 'negative'],
            ],
            'columns' => [
                ['key' => 'hire_number', 'label' => 'Hire No', 'format' => 'text', 'align' => 'left', 'link_key' => 'hire_number'],
                ['key' => 'lr_date', 'label' => 'LR Date', 'format' => 'text', 'align' => 'left'],
                ['key' => 'lr_number', 'label' => 'LR No', 'format' => 'text', 'align' => 'left', 'link_key' => 'lr_number'],
                ['key' => 'vehicle_registration', 'label' => 'Truck No', 'format' => 'text', 'align' => 'left'],
                ['key' => 'transporter_name', 'label' => 'Payee (Owner / Agency)', 'format' => 'text', 'align' => 'left'],
                ['key' => 'freight_total', 'label' => 'TR Freight', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'custom_amounts', 'label' => 'Custom Amt', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'tds_amount', 'label' => 'TDS', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'net_payable', 'label' => 'Net Payable', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'active_vouchers', 'label' => 'Active Vouchers', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'paid_vouchers', 'label' => 'Paid Vouchers', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'balance_due', 'label' => 'Balance Due', 'format' => 'amount', 'align' => 'right'],
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @param  array<string, string|null>  $filters
     * @return ReportDataset
     */
    private function pendingMemoReport(Company $company, Branch $branch, array $filters, bool $maySeeFreight): array
    {
        $query = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('workflow_context', LrWorkflowContext::Broker->value)
            ->where('status', '!=', LrStatus::Cancelled->value)
            ->whereNull('deleted_at')
            ->where(function (Builder $outer): void {
                $outer->whereDoesntHave('delivery', fn (Builder $d): Builder => $d->whereNull('deleted_at'))
                    ->orWhereHas('delivery', function (Builder $d): void {
                        $d->whereNull('deleted_at')
                            ->where(function (Builder $inner): void {
                                $inner->whereNull('memo_number')
                                    ->orWhere('memo_number', '')
                                    ->orWhere('status', BrokerDeliveryStatus::Pending->value);
                            });
                    });
            })
            ->with([
                'vehicle',
                'billingCustomer',
                'consignor',
                'consignee',
                'goodsRows',
                'lorryHire' => fn ($hire) => $hire->whereNull('deleted_at')->with('transporter'),
            ])
            ->orderByDesc('lr_date')
            ->orderByDesc('created_at');

        $this->applyDateRange($query, 'lr_date', $filters);
        $this->applyReceiptPartyAndSearch($query, $filters);

        $receipts = $query->limit(500)->get();
        $totalFreight = '0.00';
        $totalWeightMt = 0.0;
        $rows = [];

        foreach ($receipts as $receipt) {
            $chargedKg = $receipt->goodsRows->sum(fn ($row): float => (float) ($row->charged_weight ?? 0));
            $chargedMt = number_format($chargedKg / 1000, 3, '.', '');
            $totalWeightMt += $chargedKg / 1000;
            $freight = $this->money($receipt->freight_total);
            $totalFreight = bcadd($totalFreight, $freight, 2);
            $hire = $receipt->lorryHire;

            $rows[] = [
                'id' => $receipt->id,
                'lr_number' => $receipt->lr_number,
                'lr_date' => $receipt->lr_date?->format('d-m-Y') ?? '—',
                'vehicle_registration' => $receipt->vehicle->registration_number ?? '—',
                'customer_name' => $receipt->billingCustomer->name ?? '—',
                'consignor_name' => $receipt->consignor->name ?? '—',
                'consignee_name' => $receipt->consignee->name ?? '—',
                'hire_number' => $hire->hire_number ?? 'Not Created',
                'transporter_name' => $hire?->transporter->name ?? '—',
                'charged_weight_mt' => $chargedMt,
                'customer_freight' => $this->presentMoney($freight, $maySeeFreight),
                'status_label' => $receipt->status->label(),
                '_links' => array_filter([
                    'lr_number' => route('branch.lorry-receipts.show', [$receipt], absolute: false),
                    'hire_number' => $hire !== null ? route('branch.broker.lorry-hires.show', [$hire], absolute: false) : null,
                ]),
            ];
        }

        return [
            'report' => 'pending_memo',
            'title' => 'Pending Memo / POD Report',
            'description' => 'Active Broker Bilties without assigned Memo / POD delivery.',
            'summary' => [
                ['label' => 'Pending Memo Bilties', 'value' => (string) count($rows), 'format' => 'count', 'tone' => 'info'],
                ['label' => 'Charged Weight', 'value' => number_format($totalWeightMt, 3, '.', ''), 'format' => 'weight_mt', 'tone' => 'neutral'],
                ['label' => 'Customer Freight', 'value' => $this->presentMoney($totalFreight, $maySeeFreight) ?? '—', 'format' => $maySeeFreight ? 'amount' : 'count', 'tone' => 'neutral'],
            ],
            'columns' => [
                ['key' => 'lr_number', 'label' => 'LR No', 'format' => 'text', 'align' => 'left', 'link_key' => 'lr_number'],
                ['key' => 'lr_date', 'label' => 'LR Date', 'format' => 'text', 'align' => 'left'],
                ['key' => 'vehicle_registration', 'label' => 'Truck No', 'format' => 'text', 'align' => 'left'],
                ['key' => 'customer_name', 'label' => 'Customer', 'format' => 'text', 'align' => 'left'],
                ['key' => 'consignor_name', 'label' => 'Consignor', 'format' => 'text', 'align' => 'left'],
                ['key' => 'consignee_name', 'label' => 'Consignee', 'format' => 'text', 'align' => 'left'],
                ['key' => 'hire_number', 'label' => 'Hire No', 'format' => 'text', 'align' => 'left', 'link_key' => 'hire_number'],
                ['key' => 'transporter_name', 'label' => 'Payee', 'format' => 'text', 'align' => 'left'],
                ['key' => 'charged_weight_mt', 'label' => 'Charged Wt', 'format' => 'weight_mt', 'align' => 'right'],
                ['key' => 'customer_freight', 'label' => 'Customer Freight', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'status_label', 'label' => 'Bilty Status', 'format' => 'badge', 'align' => 'left'],
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @param  array<string, string|null>  $filters
     * @return ReportDataset
     */
    private function pendingInvoiceReport(Company $company, Branch $branch, array $filters, bool $maySeeFreight): array
    {
        $unbilledQuery = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('workflow_context', LrWorkflowContext::Broker->value)
            ->where('status', LrStatus::Delivered->value)
            ->whereNull('deleted_at')
            ->whereDoesntHave('brokerInvoiceLines', function (Builder $line): void {
                $line->whereNull('deleted_at')
                    ->whereHas('brokerInvoice', fn (Builder $inv): Builder => $inv
                        ->whereNull('deleted_at')
                        ->where('status', '!=', BrokerInvoiceStatus::Cancelled->value));
            })
            ->with(['vehicle', 'billingCustomer', 'delivery', 'goodsRows'])
            ->orderByDesc('lr_date');

        $this->applyDateRange($unbilledQuery, 'lr_date', $filters);
        $this->applyReceiptPartyAndSearch($unbilledQuery, $filters);
        $unbilledLrs = $unbilledQuery->limit(250)->get();

        $unpaidQuery = BrokerInvoice::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('status', '!=', BrokerInvoiceStatus::Cancelled->value)
            ->where('payment_status', '!=', BrokerInvoicePaymentStatus::Paid->value)
            ->where('balance_due', '>', 0)
            ->whereNull('deleted_at')
            ->with(['billingCustomer', 'lines.lorryReceipt'])
            ->orderByDesc('invoice_date');

        $this->applyDateRange($unpaidQuery, 'invoice_date', $filters);
        if (filled($filters['party_id'] ?? null)) {
            $unpaidQuery->where('billing_customer_party_id', (string) $filters['party_id']);
        }
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $unpaidQuery->where(function (Builder $q) use ($search): void {
                CaseInsensitiveLike::whereContains($q, 'invoice_number', $search);
                $q->orWhereHas('billingCustomer', fn (Builder $p) => CaseInsensitiveLike::whereContains($p, 'name', $search));
            });
        }
        $unpaidInvoices = $unpaidQuery->limit(250)->get();

        $unbilledTotal = '0.00';
        $unpaidTotal = '0.00';
        $rows = [];

        foreach ($unbilledLrs as $receipt) {
            $freight = $this->money($receipt->freight_total);
            $unbilledTotal = bcadd($unbilledTotal, $freight, 2);

            $rows[] = [
                'id' => 'lr-'.$receipt->id,
                'item_type' => 'Unbilled Delivered Bilty',
                'reference_number' => $receipt->lr_number,
                'record_date' => $receipt->lr_date?->format('d-m-Y') ?? '—',
                'customer_name' => $receipt->billingCustomer->name ?? '—',
                'memo_or_lr' => $receipt->delivery->memo_number ?? $receipt->vehicle->registration_number ?? '—',
                'gross_amount' => $this->presentMoney($freight, $maySeeFreight),
                'settled_amount' => $this->presentMoney('0.00', $maySeeFreight),
                'pending_amount' => $this->presentMoney($freight, $maySeeFreight),
                'status_label' => 'Ready to Invoice',
                '_links' => [
                    'reference_number' => route('branch.lorry-receipts.show', [$receipt], absolute: false),
                ],
            ];
        }

        foreach ($unpaidInvoices as $invoice) {
            $total = $this->money($invoice->invoice_total);
            $balance = $this->money($invoice->balance_due);
            $settled = bcsub($total, $balance, 2);
            $unpaidTotal = bcadd($unpaidTotal, $balance, 2);
            $lrRefs = $invoice->lines
                ->map(fn (BrokerInvoiceLine $line): ?string => $line->lorryReceipt?->lr_number)
                ->filter()
                ->unique()
                ->implode(', ');

            $rows[] = [
                'id' => 'inv-'.$invoice->id,
                'item_type' => $invoice->payment_status === BrokerInvoicePaymentStatus::Partial
                    ? 'Partial Customer Invoice'
                    : 'Unpaid Customer Invoice',
                'reference_number' => $invoice->manual_invoice_number ?: $invoice->invoice_number,
                'record_date' => $invoice->invoice_date?->format('d-m-Y') ?? '—',
                'customer_name' => $invoice->billingCustomer->name ?? '—',
                'memo_or_lr' => $lrRefs !== '' ? $lrRefs : ($invoice->custom_invoice_type ?? 'Custom'),
                'gross_amount' => $this->presentMoney($total, $maySeeFreight),
                'settled_amount' => $this->presentMoney($settled, $maySeeFreight),
                'pending_amount' => $this->presentMoney($balance, $maySeeFreight),
                'status_label' => ucfirst($invoice->payment_status->value),
                '_links' => [
                    'reference_number' => route('branch.broker.invoices.show', [$invoice], absolute: false),
                ],
            ];
        }

        $combinedPending = bcadd($unbilledTotal, $unpaidTotal, 2);

        return [
            'report' => 'pending_invoice',
            'title' => 'Pending Invoice & Receivables Report',
            'description' => 'Delivered Broker Bilties awaiting Customer Invoice plus open Customer Invoice receivables.',
            'summary' => [
                ['label' => 'Unbilled Delivered Bilties', 'value' => (string) $unbilledLrs->count(), 'format' => 'count', 'tone' => 'info'],
                ['label' => 'Unbilled Freight', 'value' => $this->presentMoney($unbilledTotal, $maySeeFreight) ?? '—', 'format' => $maySeeFreight ? 'amount' : 'count', 'tone' => 'neutral'],
                ['label' => 'Open Invoices', 'value' => (string) $unpaidInvoices->count(), 'format' => 'count', 'tone' => 'info'],
                ['label' => 'Receivable Balance', 'value' => $this->presentMoney($unpaidTotal, $maySeeFreight) ?? '—', 'format' => $maySeeFreight ? 'amount' : 'count', 'tone' => 'negative'],
                ['label' => 'Total Pending Customer Billing', 'value' => $this->presentMoney($combinedPending, $maySeeFreight) ?? '—', 'format' => $maySeeFreight ? 'amount' : 'count', 'tone' => 'negative'],
            ],
            'columns' => [
                ['key' => 'item_type', 'label' => 'Category', 'format' => 'text', 'align' => 'left'],
                ['key' => 'reference_number', 'label' => 'LR / Invoice No', 'format' => 'text', 'align' => 'left', 'link_key' => 'reference_number'],
                ['key' => 'record_date', 'label' => 'Date', 'format' => 'text', 'align' => 'left'],
                ['key' => 'customer_name', 'label' => 'Customer', 'format' => 'text', 'align' => 'left'],
                ['key' => 'memo_or_lr', 'label' => 'Memo / LR Ref', 'format' => 'text', 'align' => 'left'],
                ['key' => 'gross_amount', 'label' => 'Gross / Invoice Total', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'settled_amount', 'label' => 'Received / Settled', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'pending_amount', 'label' => 'Pending Amount', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'status_label', 'label' => 'Status', 'format' => 'badge', 'align' => 'left'],
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @param  array<string, string|null>  $filters
     * @return ReportDataset
     */
    private function vouchersReport(Company $company, Branch $branch, array $filters, bool $maySeeFreight): array
    {
        $query = TransporterVoucher::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->with(['transporter', 'vehicle', 'lorryHire.lorryReceipt', 'bankCashAccount'])
            ->orderByDesc('voucher_date')
            ->orderByDesc('created_at');

        $this->applyDateRange($query, 'voucher_date', $filters);
        if (filled($filters['party_id'] ?? null)) {
            $query->where('transporter_party_id', (string) $filters['party_id']);
        }
        if (filled($filters['payment_mode'] ?? null)) {
            $query->where('payment_mode', (string) $filters['payment_mode']);
        }
        if (filled($filters['status'] ?? null)) {
            $query->where('status', (string) $filters['status']);
        }
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $query->where(function (Builder $q) use ($search): void {
                CaseInsensitiveLike::whereContains($q, 'voucher_number', $search);
                $q->orWhereHas('transporter', fn (Builder $p) => CaseInsensitiveLike::whereContains($p, 'name', $search));
                $q->orWhereHas('lorryHire', fn (Builder $h) => CaseInsensitiveLike::whereContains($h, 'hire_number', $search));
                $q->orWhereHas('lorryHire.lorryReceipt', fn (Builder $lr) => CaseInsensitiveLike::whereContains($lr, 'lr_number', $search));
            });
        }

        $vouchers = $query->limit(500)->get();
        $totalAmount = '0.00';
        $paidAmount = '0.00';
        $rows = [];

        foreach ($vouchers as $voucher) {
            $amount = $this->money($voucher->amount);
            $totalAmount = bcadd($totalAmount, $amount, 2);
            if ($voucher->status === VoucherStatus::Paid) {
                $paidAmount = bcadd($paidAmount, $amount, 2);
            }

            $accountLabel = match ($voucher->payment_mode) {
                VoucherPaymentMode::Bank => $voucher->bankCashAccount->name ?? 'Bank',
                VoucherPaymentMode::Cash => $voucher->bankCashAccount->name ?? ($voucher->cash_reference ?: 'Cash'),
                VoucherPaymentMode::PaidToPump => $voucher->pump_reference ?: 'Pump',
                VoucherPaymentMode::AdjustInAdvance => 'Book Balance Advance',
                default => '—',
            };

            $hire = $voucher->lorryHire;
            $lr = $hire?->lorryReceipt;

            $rows[] = [
                'id' => $voucher->id,
                'voucher_number' => $voucher->voucher_number,
                'voucher_date' => $voucher->voucher_date?->format('d-m-Y') ?? '—',
                'transporter_name' => $voucher->transporter->name ?? '—',
                'vehicle_registration' => $voucher->vehicle->registration_number ?? $hire?->vehicle->registration_number ?? '—',
                'lr_number' => $lr->lr_number ?? '—',
                'hire_number' => $hire->hire_number ?? '—',
                'payment_type' => $voucher->payment_type->label(),
                'payment_mode' => $voucher->payment_mode?->label() ?? '—',
                'account_label' => $accountLabel,
                'status_label' => $voucher->status->label(),
                'amount' => $this->presentMoney($amount, $maySeeFreight),
                '_links' => array_filter([
                    'voucher_number' => route('branch.broker.vouchers.show', [$voucher], absolute: false),
                    'hire_number' => $hire !== null ? route('branch.broker.lorry-hires.show', [$hire], absolute: false) : null,
                    'lr_number' => $lr !== null ? route('branch.lorry-receipts.show', [$lr], absolute: false) : null,
                ]),
            ];
        }

        return [
            'report' => 'vouchers',
            'title' => 'Voucher Disbursement Report (Bank / Cash / Pump / Advance)',
            'description' => 'Active Transporter Vouchers across Bank, Cash, Paid to Pump and Adjust in Advance.',
            'summary' => [
                ['label' => 'Vouchers', 'value' => (string) count($rows), 'format' => 'count', 'tone' => 'neutral'],
                ['label' => 'Total Voucher Amount', 'value' => $this->presentMoney($totalAmount, $maySeeFreight) ?? '—', 'format' => $maySeeFreight ? 'amount' : 'count', 'tone' => 'info'],
                ['label' => 'Paid Vouchers Total', 'value' => $this->presentMoney($paidAmount, $maySeeFreight) ?? '—', 'format' => $maySeeFreight ? 'amount' : 'count', 'tone' => 'positive'],
            ],
            'columns' => [
                ['key' => 'voucher_number', 'label' => 'Voucher No', 'format' => 'text', 'align' => 'left', 'link_key' => 'voucher_number'],
                ['key' => 'voucher_date', 'label' => 'Date', 'format' => 'text', 'align' => 'left'],
                ['key' => 'transporter_name', 'label' => 'Payee', 'format' => 'text', 'align' => 'left'],
                ['key' => 'vehicle_registration', 'label' => 'Truck No', 'format' => 'text', 'align' => 'left'],
                ['key' => 'lr_number', 'label' => 'LR No', 'format' => 'text', 'align' => 'left', 'link_key' => 'lr_number'],
                ['key' => 'hire_number', 'label' => 'Hire No', 'format' => 'text', 'align' => 'left', 'link_key' => 'hire_number'],
                ['key' => 'payment_type', 'label' => 'Type', 'format' => 'text', 'align' => 'left'],
                ['key' => 'payment_mode', 'label' => 'Mode', 'format' => 'text', 'align' => 'left'],
                ['key' => 'account_label', 'label' => 'Account / Pump', 'format' => 'text', 'align' => 'left'],
                ['key' => 'status_label', 'label' => 'Status', 'format' => 'badge', 'align' => 'left'],
                ['key' => 'amount', 'label' => 'Amount', 'format' => 'amount', 'align' => 'right'],
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @param  array<string, string|null>  $filters
     * @return ReportDataset
     */
    private function tdsReport(Company $company, Branch $branch, array $filters, bool $maySeeFreight): array
    {
        $query = LorryHire::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('status', '!=', LorryHireStatus::Cancelled->value)
            ->whereNull('deleted_at')
            ->with(['lorryReceipt', 'vehicle', 'transporter.roles', 'tdsSnapshot', 'adjustments', 'vouchers', 'bookBalanceEntries', 'customAmounts'])
            ->orderByDesc(
                LorryReceipt::query()
                    ->select('lr_date')
                    ->whereColumn('lorry_receipts.id', 'lorry_hires.lorry_receipt_id')
                    ->limit(1),
            )
            ->orderByDesc('created_at');

        $this->applyHireLrDateRange($query, $filters);
        $this->applyHirePartyAndSearch($query, $filters);

        $hires = $query->limit(500)->get();
        $totalBasis = '0.00';
        $totalTds = '0.00';
        $rows = [];

        foreach ($hires as $hire) {
            $summary = $this->calculations->summarize($hire);
            $basis = $hire->tdsSnapshot?->freight_basis !== null
                ? $this->money($hire->tdsSnapshot->freight_basis)
                : $summary['freight_total'];
            $totalBasis = bcadd($totalBasis, $basis, 2);
            $totalTds = bcadd($totalTds, $summary['tds_amount'], 2);

            $declarationLabel = $this->resolveDeclarationLabel($hire);

            $rows[] = [
                'id' => $hire->id,
                'hire_number' => $hire->hire_number,
                'lr_date' => $hire->lorryReceipt?->lr_date?->format('d-m-Y') ?? '—',
                'lr_number' => $hire->lorryReceipt->lr_number ?? '—',
                'transporter_name' => $hire->transporter->name ?? '—',
                'pan' => $hire->transporter?->pan ?: '—',
                'declaration_status' => $declarationLabel,
                'freight_basis' => $this->presentMoney($basis, $maySeeFreight),
                'tds_percent' => number_format((float) $hire->tds_percent, 2, '.', ''),
                'tds_amount' => $this->presentMoney($summary['tds_amount'], $maySeeFreight),
                'net_payable' => $this->presentMoney($summary['net_payable'], $maySeeFreight),
                '_links' => array_filter([
                    'hire_number' => route('branch.broker.lorry-hires.show', [$hire], absolute: false),
                    'lr_number' => $hire->lorryReceipt !== null
                        ? route('branch.lorry-receipts.show', [$hire->lorryReceipt], absolute: false)
                        : null,
                ]),
            ];
        }

        return [
            'report' => 'tds',
            'title' => 'Transporter TDS & Declaration Report',
            'description' => 'TDS deducted per Lorry Hire alongside payee PAN and Declaration submission status.',
            'summary' => [
                ['label' => 'Lorry Hires', 'value' => (string) count($rows), 'format' => 'count', 'tone' => 'neutral'],
                ['label' => 'Total Freight Basis', 'value' => $this->presentMoney($totalBasis, $maySeeFreight) ?? '—', 'format' => $maySeeFreight ? 'amount' : 'count', 'tone' => 'neutral'],
                ['label' => 'Total TDS Withheld', 'value' => $this->presentMoney($totalTds, $maySeeFreight) ?? '—', 'format' => $maySeeFreight ? 'amount' : 'count', 'tone' => 'info'],
            ],
            'columns' => [
                ['key' => 'hire_number', 'label' => 'Hire No', 'format' => 'text', 'align' => 'left', 'link_key' => 'hire_number'],
                ['key' => 'lr_date', 'label' => 'LR Date', 'format' => 'text', 'align' => 'left'],
                ['key' => 'lr_number', 'label' => 'LR No', 'format' => 'text', 'align' => 'left', 'link_key' => 'lr_number'],
                ['key' => 'transporter_name', 'label' => 'Payee (Owner / Agency)', 'format' => 'text', 'align' => 'left'],
                ['key' => 'pan', 'label' => 'PAN', 'format' => 'text', 'align' => 'left'],
                ['key' => 'declaration_status', 'label' => 'Declaration', 'format' => 'badge', 'align' => 'left'],
                ['key' => 'freight_basis', 'label' => 'Freight Basis', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'tds_percent', 'label' => 'TDS %', 'format' => 'percent', 'align' => 'right'],
                ['key' => 'tds_amount', 'label' => 'TDS Amount', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'net_payable', 'label' => 'Net Payable', 'format' => 'amount', 'align' => 'right'],
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @param  array<string, string|null>  $filters
     * @return ReportDataset
     */
    private function shortageDamageReport(Company $company, Branch $branch, array $filters, bool $maySeeFreight): array
    {
        $query = LorryHire::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('status', '!=', LorryHireStatus::Cancelled->value)
            ->whereNull('deleted_at')
            ->whereHas('adjustments', fn (Builder $adj): Builder => $adj->whereNull('deleted_at'))
            ->with(['lorryReceipt', 'vehicle', 'transporter', 'goodsLines', 'adjustments' => fn ($adj) => $adj->whereNull('deleted_at')])
            ->orderByDesc(
                LorryReceipt::query()
                    ->select('lr_date')
                    ->whereColumn('lorry_receipts.id', 'lorry_hires.lorry_receipt_id')
                    ->limit(1),
            )
            ->orderByDesc('created_at');

        $this->applyHireLrDateRange($query, $filters);
        $this->applyHirePartyAndSearch($query, $filters);

        $hires = $query->limit(500)->get();
        $totalShortage = '0.00';
        $totalDamage = '0.00';
        $totalCredits = '0.00';
        $rows = [];

        foreach ($hires as $hire) {
            $loadingKg = $hire->goodsLines->sum(fn ($line): float => (float) ($line->loading_weight ?? 0));
            $loadingMt = number_format($loadingKg / 1000, 3, '.', '');

            /** @var array<string, BrokerAdjustment> $byType */
            $byType = [];
            foreach ($hire->adjustments as $adjustment) {
                $byType[$adjustment->type->value] = $adjustment;
            }

            $unloading = $byType[BrokerAdjustmentType::UnloadingWeight->value] ?? null;
            $unloadingWeight = $unloading !== null && $unloading->new_weight !== null
                ? number_format((float) $unloading->new_weight, 3, '.', '')
                : null;

            $shortageAdj = $byType[BrokerAdjustmentType::Shortage->value] ?? null;
            $damageAdj = $byType[BrokerAdjustmentType::Damage->value] ?? null;
            $detentionAdj = $byType[BrokerAdjustmentType::Detention->value] ?? null;
            $deviationAdj = $byType[BrokerAdjustmentType::Deviation->value] ?? null;
            $miscAdj = $byType[BrokerAdjustmentType::MiscExpense->value] ?? null;

            $shortage = $this->money($shortageAdj !== null ? $shortageAdj->amount : '0');
            $damage = $this->money($damageAdj !== null ? $damageAdj->amount : '0');
            $detention = $this->money($detentionAdj !== null ? $detentionAdj->amount : '0');
            $deviation = $this->money($deviationAdj !== null ? $deviationAdj->amount : '0');
            $misc = $this->money($miscAdj !== null ? $miscAdj->amount : '0');

            $totalShortage = bcadd($totalShortage, $shortage, 2);
            $totalDamage = bcadd($totalDamage, $damage, 2);
            $totalCredits = bcadd($totalCredits, bcadd($detention, $deviation, 2), 2);

            $rows[] = [
                'id' => $hire->id,
                'hire_number' => $hire->hire_number,
                'lr_date' => $hire->lorryReceipt?->lr_date?->format('d-m-Y') ?? '—',
                'lr_number' => $hire->lorryReceipt->lr_number ?? '—',
                'vehicle_registration' => $hire->vehicle->registration_number ?? '—',
                'transporter_name' => $hire->transporter->name ?? '—',
                'loading_weight_mt' => $loadingMt,
                'unloading_weight_mt' => $unloadingWeight,
                'shortage' => $this->presentMoney($shortage, $maySeeFreight),
                'damage' => $this->presentMoney($damage, $maySeeFreight),
                'detention' => $this->presentMoney($detention, $maySeeFreight),
                'deviation' => $this->presentMoney($deviation, $maySeeFreight),
                'misc_expense' => $this->presentMoney($misc, $maySeeFreight),
                '_links' => array_filter([
                    'hire_number' => route('branch.broker.lorry-hires.show', [$hire], absolute: false),
                    'lr_number' => $hire->lorryReceipt !== null
                        ? route('branch.lorry-receipts.show', [$hire->lorryReceipt], absolute: false)
                        : null,
                ]),
            ];
        }

        return [
            'report' => 'shortage_damage',
            'title' => 'Shortage, Damage & Adjustments Report',
            'description' => 'Unloading weight, Shortage, Damage, Detention, Deviation and Misc Expense recorded on Lorry Hires.',
            'summary' => [
                ['label' => 'Adjusted Hires', 'value' => (string) count($rows), 'format' => 'count', 'tone' => 'neutral'],
                ['label' => 'Total Shortage', 'value' => $this->presentMoney($totalShortage, $maySeeFreight) ?? '—', 'format' => $maySeeFreight ? 'amount' : 'count', 'tone' => 'negative'],
                ['label' => 'Total Damage', 'value' => $this->presentMoney($totalDamage, $maySeeFreight) ?? '—', 'format' => $maySeeFreight ? 'amount' : 'count', 'tone' => 'negative'],
                ['label' => 'Detention + Deviation', 'value' => $this->presentMoney($totalCredits, $maySeeFreight) ?? '—', 'format' => $maySeeFreight ? 'amount' : 'count', 'tone' => 'positive'],
            ],
            'columns' => [
                ['key' => 'hire_number', 'label' => 'Hire No', 'format' => 'text', 'align' => 'left', 'link_key' => 'hire_number'],
                ['key' => 'lr_date', 'label' => 'LR Date', 'format' => 'text', 'align' => 'left'],
                ['key' => 'lr_number', 'label' => 'LR No', 'format' => 'text', 'align' => 'left', 'link_key' => 'lr_number'],
                ['key' => 'vehicle_registration', 'label' => 'Truck No', 'format' => 'text', 'align' => 'left'],
                ['key' => 'transporter_name', 'label' => 'Payee', 'format' => 'text', 'align' => 'left'],
                ['key' => 'loading_weight_mt', 'label' => 'Loading Wt', 'format' => 'weight_mt', 'align' => 'right'],
                ['key' => 'unloading_weight_mt', 'label' => 'Unloading Wt', 'format' => 'weight_mt', 'align' => 'right'],
                ['key' => 'shortage', 'label' => 'Shortage', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'damage', 'label' => 'Damage', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'detention', 'label' => 'Detention', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'deviation', 'label' => 'Deviation', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'misc_expense', 'label' => 'Misc Expense', 'format' => 'amount', 'align' => 'right'],
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  array<string, string|null>  $filters
     */
    private function applyDateRange(Builder $query, string $column, array $filters): void
    {
        if (filled($filters['from_date'] ?? null)) {
            $query->whereDate($column, '>=', (string) $filters['from_date']);
        }
        if (filled($filters['to_date'] ?? null)) {
            $query->whereDate($column, '<=', (string) $filters['to_date']);
        }
    }

    /**
     * @param  Builder<LorryHire>  $query
     * @param  array<string, string|null>  $filters
     */
    private function applyHireLrDateRange(Builder $query, array $filters): void
    {
        if (! filled($filters['from_date'] ?? null) && ! filled($filters['to_date'] ?? null)) {
            return;
        }

        $query->whereHas('lorryReceipt', function (Builder $lr) use ($filters): void {
            $this->applyDateRange($lr, 'lr_date', $filters);
        });
    }

    /**
     * @param  Builder<LorryReceipt>  $query
     * @param  array<string, string|null>  $filters
     */
    private function applyReceiptPartyAndSearch(Builder $query, array $filters): void
    {
        if (filled($filters['party_id'] ?? null)) {
            $partyId = (string) $filters['party_id'];
            $query->where(function (Builder $q) use ($partyId): void {
                $q->where('billing_customer_party_id', $partyId)
                    ->orWhere('consignor_party_id', $partyId)
                    ->orWhere('consignee_party_id', $partyId)
                    ->orWhere('intended_payee_party_id', $partyId);
            });
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $query->where(function (Builder $q) use ($search): void {
                CaseInsensitiveLike::whereContains($q, 'lr_number', $search);
                $q->orWhereHas('vehicle', fn (Builder $v) => CaseInsensitiveLike::whereContains($v, 'registration_number', $search));
                $q->orWhereHas('billingCustomer', fn (Builder $p) => CaseInsensitiveLike::whereContains($p, 'name', $search));
                $q->orWhereHas('consignor', fn (Builder $p) => CaseInsensitiveLike::whereContains($p, 'name', $search));
                $q->orWhereHas('consignee', fn (Builder $p) => CaseInsensitiveLike::whereContains($p, 'name', $search));
            });
        }
    }

    /**
     * @param  Builder<LorryHire>  $query
     * @param  array<string, string|null>  $filters
     */
    private function applyHirePartyAndSearch(Builder $query, array $filters): void
    {
        if (filled($filters['party_id'] ?? null)) {
            $partyId = (string) $filters['party_id'];
            $query->where(function (Builder $q) use ($partyId): void {
                $q->where('transporter_party_id', $partyId)
                    ->orWhereHas('lorryReceipt', fn (Builder $lr): Builder => $lr->where('billing_customer_party_id', $partyId));
            });
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $query->where(function (Builder $q) use ($search): void {
                CaseInsensitiveLike::whereContains($q, 'hire_number', $search);
                $q->orWhereHas('transporter', fn (Builder $p) => CaseInsensitiveLike::whereContains($p, 'name', $search));
                $q->orWhereHas('vehicle', fn (Builder $v) => CaseInsensitiveLike::whereContains($v, 'registration_number', $search));
                $q->orWhereHas('lorryReceipt', fn (Builder $lr) => CaseInsensitiveLike::whereContains($lr, 'lr_number', $search));
            });
        }
    }

    /**
     * @param  list<string>  $lrIds
     * @return array<string, string>
     */
    private function activeInvoiceNumbersByLr(Company $company, array $lrIds): array
    {
        if ($lrIds === []) {
            return [];
        }

        /** @var Collection<int, BrokerInvoiceLine> $lines */
        $lines = BrokerInvoiceLine::query()
            ->where('company_id', $company->id)
            ->whereIn('lorry_receipt_id', $lrIds)
            ->whereNull('deleted_at')
            ->whereHas('brokerInvoice', fn (Builder $inv): Builder => $inv
                ->whereNull('deleted_at')
                ->where('status', '!=', BrokerInvoiceStatus::Cancelled->value))
            ->with('brokerInvoice')
            ->get();

        $map = [];
        foreach ($lines as $line) {
            if ($line->lorry_receipt_id !== null && $line->brokerInvoice !== null) {
                $map[$line->lorry_receipt_id] = $line->brokerInvoice->manual_invoice_number
                    ?: $line->brokerInvoice->invoice_number;
            }
        }

        return $map;
    }

    private function resolveDeclarationLabel(LorryHire $hire): string
    {
        $snapshotStatus = $hire->tdsSnapshot?->declaration_status;
        if ($snapshotStatus !== null) {
            return $snapshotStatus === 'valid' ? 'Submitted' : 'Not Submitted';
        }

        $transporter = $hire->transporter;
        if (! $transporter instanceof Party) {
            return 'Not Submitted';
        }

        $payableRoles = PartyRoleType::payableFamilyValues();
        foreach ($transporter->roles as $role) {
            if ($role->deleted_at !== null || $role->deactivated_at !== null) {
                continue;
            }
            if (! in_array($role->role, $payableRoles, true)) {
                continue;
            }
            $attrs = is_array($role->role_attributes) ? $role->role_attributes : [];
            $flag = $attrs['declaration'] ?? null;
            if ($flag !== null && (filter_var($flag, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? (bool) $flag)) {
                return 'Submitted';
            }
        }

        return 'Not Submitted';
    }

    private function presentMoney(?string $value, bool $maySeeFreight): ?string
    {
        return $this->freightPresentation->presentAmount($value, $maySeeFreight);
    }

    /**
     * @return numeric-string
     */
    private function money(mixed $value): string
    {
        /** @var numeric-string */
        return number_format(is_numeric($value) ? (float) $value : 0.0, 2, '.', '');
    }

    private function csvCell(mixed $value, string $format): string
    {
        if ($value === null || $value === '') {
            return $format === 'amount' || $format === 'weight_mt' ? '' : '-';
        }

        return SpreadsheetFormulaSanitizer::neutralize((string) $value, preserveNumeric: true);
    }
}
