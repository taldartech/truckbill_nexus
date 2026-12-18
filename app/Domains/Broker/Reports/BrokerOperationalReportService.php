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
 * @phpstan-type ReportDataset array{report: string, title: string, description: string, summary: list<ReportSummaryMetric>, columns: list<ReportColumn>, rows: list<array<string, mixed>>, generated?: bool}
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
        'consignor_consignee',
        'invoice',
        'profitability',
        'party_pending_invoice',
        'party_ledger',
        'eway_bill',
        'pump',
        'transporter_master',
        'bank',
        'cash',
        'lr_copy',
        'memo_copy',
        'party_bill',
    ];

    /** Selection-driven reports — keep current Apply flow (no date-generate gate). */
    /** @var list<string> */
    public const SELECTION_ONLY_REPORTS = [
        'memo_copy',
        'party_bill',
    ];

    public function __construct(
        private readonly LorryHireCalculationService $calculations = new LorryHireCalculationService,
        private readonly FreightAmountPresentation $freightPresentation = new FreightAmountPresentation,
        private readonly BrokerExtendedReportService $extended = new BrokerExtendedReportService,
    ) {}

    public static function usesDateApplyWorkflow(string $report): bool
    {
        return in_array($report, self::REPORTS, true)
            && ! in_array($report, self::SELECTION_ONLY_REPORTS, true);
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

        if (self::usesDateApplyWorkflow($normalizedReport)
            && (! filled($filters['from_date'] ?? null) || ! filled($filters['to_date'] ?? null))) {
            return $this->pendingDateApplyDataset($normalizedReport);
        }

        $dataset = match ($normalizedReport) {
            'dispatch' => $this->dispatchReport($company, $branch, $filters, $maySeeFreight),
            'transporter' => $this->transporterReport($company, $branch, $filters, $maySeeFreight),
            'pending_memo' => $this->pendingMemoReport($company, $branch, $filters, $maySeeFreight),
            'pending_invoice' => $this->pendingInvoiceReport($company, $branch, $filters, $maySeeFreight),
            'vouchers' => $this->vouchersReport($company, $branch, $filters, $maySeeFreight),
            'tds' => $this->tdsReport($company, $branch, $filters, $maySeeFreight),
            'shortage_damage' => $this->shortageDamageReport($company, $branch, $filters, $maySeeFreight),
            'consignor_consignee',
            'invoice',
            'profitability',
            'party_pending_invoice',
            'party_ledger',
            'eway_bill',
            'pump',
            'transporter_master',
            'bank',
            'cash',
            'lr_copy',
            'memo_copy',
            'party_bill' => $this->extended->build($company, $branch, $normalizedReport, $filters, $maySeeFreight),
        };

        if (self::usesDateApplyWorkflow($normalizedReport)) {
            $dataset['generated'] = true;
        }

        return $dataset;
    }

    /**
     * Empty dataset until both dates are Applied (TTC date-filter workflow).
     *
     * @return ReportDataset
     */
    private function pendingDateApplyDataset(string $report): array
    {
        $meta = match ($report) {
            'dispatch' => ['title' => 'Dispatch Report', 'description' => 'Broker dispatch register with freight, hire cost, voucher payments, TDS, Diff, memo and billing status.'],
            'transporter' => ['title' => 'Transporter Report', 'description' => 'Lorry hire payout register with voucher utilisation and outstanding balances.'],
            'pending_memo' => ['title' => 'Pending Memo / POD', 'description' => 'Broker Bilties without assigned Memo / POD (TTC pending-memo parity).'],
            'pending_invoice' => ['title' => 'Pending Invoice', 'description' => 'Unbilled Broker Bilties and unpaid Broker invoices.'],
            'vouchers' => ['title' => 'Voucher Disbursement Report (Bank / Cash / Pump / Advance)', 'description' => 'Transporter voucher disbursements by mode and status.'],
            'tds' => ['title' => 'TDS Payable Report (Transporters u/s 194C)', 'description' => 'TDS liability on transporter freight under section 194C.'],
            'shortage_damage' => ['title' => 'Shortage, Damage & Adjustments Report', 'description' => 'Hire-level shortage, damage and related adjustments.'],
            'consignor_consignee' => ['title' => 'Consignor / Consignee Report', 'description' => 'Broker movements grouped by consignor and consignee parties.'],
            'invoice' => ['title' => 'Invoice Register', 'description' => 'Issued Broker customer invoices with settlement status.'],
            'profitability' => ['title' => 'Trip / Bilty Profitability', 'description' => 'Customer freight versus hire cost and adjustments by bilty.'],
            'party_pending_invoice' => ['title' => 'Party Pending Invoice', 'description' => 'Outstanding Broker invoice balances by billing customer.'],
            'party_ledger' => ['title' => 'Party Ledger', 'description' => 'Customer billing and settlement ledger for Broker invoices.'],
            'eway_bill' => ['title' => 'E-Way Bill Report', 'description' => 'E-Way Bill register linked to Broker Bilties.'],
            'pump' => ['title' => 'Pump Transaction Report', 'description' => 'Diesel / pump voucher payments against Broker hires.'],
            'transporter_master' => ['title' => 'Transporter / Truck Owner Master Report', 'description' => 'Transporter and truck-owner master listing for Broker operations.'],
            'bank' => ['title' => 'Bank Report', 'description' => 'Bank voucher register for Broker disbursements.'],
            'cash' => ['title' => 'Cash Report', 'description' => 'Cash voucher register for Broker disbursements.'],
            'lr_copy' => ['title' => 'Good Receipt (Bilty) Copy', 'description' => 'Select dates and a Bilty to view or print the LR copy.'],
            default => ['title' => 'Broker Report', 'description' => 'Select dates and Apply to generate the report.'],
        };

        return [
            'report' => $report,
            'title' => $meta['title'],
            'description' => $meta['description'],
            'generated' => false,
            'summary' => [],
            'columns' => [],
            'rows' => [],
        ];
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
        $columns = $this->dispatchReportColumns();
        $generated = filled($filters['from_date'] ?? null) && filled($filters['to_date'] ?? null);

        if (! $generated) {
            return [
                'report' => 'dispatch',
                'title' => 'Dispatch Report',
                'description' => 'Broker dispatch register with freight, hire cost, voucher payments, TDS, Diff, memo and billing status.',
                'generated' => false,
                'summary' => [
                    ['label' => 'Dispatches', 'value' => '0', 'format' => 'count', 'tone' => 'neutral'],
                    ['label' => 'Total Charged Wt', 'value' => '0.000', 'format' => 'weight_mt', 'tone' => 'neutral'],
                    ['label' => 'Customer Freight', 'value' => '—', 'format' => 'count', 'tone' => 'info'],
                    ['label' => 'TR Freight', 'value' => '—', 'format' => 'count', 'tone' => 'neutral'],
                    ['label' => 'Net Profit / Loss', 'value' => '—', 'format' => 'count', 'tone' => 'neutral'],
                ],
                'columns' => $columns,
                'rows' => [],
            ];
        }

        $balanceAsOnDate = filled($filters['balance_as_on_date'] ?? null)
            ? (string) $filters['balance_as_on_date']
            : null;

        $query = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('workflow_context', LrWorkflowContext::Broker->value)
            ->where('status', '!=', LrStatus::Cancelled->value)
            ->when(
                filled($filters['status'] ?? null),
                fn (Builder $q): Builder => $q->where('status', (string) $filters['status']),
            )
            ->whereNull('deleted_at')
            ->with([
                'vehicle',
                'billingCustomer',
                'consignor',
                'consignee',
                'goodsRows',
                'delivery',
                'intendedPayee',
                'ewayBills',
                'driver',
                'referenceByParty',
                'toStation',
                'lorryHire' => fn ($hire) => $hire->whereNull('deleted_at')->with([
                    'transporter.roles',
                    'adjustments',
                    'vouchers',
                    'bookBalanceEntries',
                    'customAmounts',
                    'goodsLines',
                ]),
            ])
            ->orderByDesc('lr_date')
            ->orderByDesc('lr_number');

        $this->applyDateRange($query, 'lr_date', $filters);
        $this->applyReceiptPartyAndSearch($query, $filters);

        if (filled($filters['customer_id'] ?? null)) {
            $query->where('billing_customer_party_id', (string) $filters['customer_id']);
        }

        if (filled($filters['transporter_id'] ?? null)) {
            $transporterId = (string) $filters['transporter_id'];
            $query->whereHas(
                'lorryHire',
                fn (Builder $hire): Builder => $hire
                    ->whereNull('deleted_at')
                    ->where('transporter_party_id', $transporterId),
            );
        }

        $receipts = $query->limit(500)->get();
        /** @var list<string> $lrIds */
        $lrIds = $receipts->pluck('id')->map(static fn (mixed $id): string => (string) $id)->values()->all();
        $invoicesByLr = $this->activeInvoiceNumbersByLr($company, $lrIds);

        $totalWeightMt = 0.0;
        $totalCustomerFreight = '0.00';
        $totalTrFreight = '0.00';
        $totalProfitLoss = '0.00';
        $rows = [];

        $sr = 0;
        foreach ($receipts as $receipt) {
            $sr++;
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
            $customTotal = '0.00';
            $tdsAmount = null;
            $profitLoss = null;
            $paymentSummary = [
                'cash' => '0.00',
                'bank' => '0.00',
                'fuel' => '0.00',
                'advance' => '0.00',
                'total_paid' => '0.00',
                'balance' => '0.00',
            ];
            $negativeAdjusted = '0.00';

            if ($hire !== null && $hireSummary !== null) {
                $trFreight = $hireSummary['freight_total'];
                $customTotal = $this->calculations->customAmountsTotal($hire->customAmounts);
                $tdsAmount = $hireSummary['tds_amount'];
                $totalTrFreight = bcadd($totalTrFreight, $trFreight, 2);
                $grossPayableBeforeTds = bcadd($hireSummary['net_payable'], $tdsAmount, 2);
                $profitLoss = bcsub($customerFreight, $grossPayableBeforeTds, 2);
                $totalProfitLoss = bcadd($totalProfitLoss, $profitLoss, 2);
                $paymentSummary = $this->calculations->dispatchPaymentSummary($hire, $balanceAsOnDate);
                $negativeAdjusted = $hireSummary['negative_adjusted_amount'];
            }

            $adjs = $hire?->adjustments ?? collect();
            $damageAmt = $this->money($adjs->filter(fn ($a): bool => $a->type === BrokerAdjustmentType::Damage)->sum('amount'));
            $shortAmt = $this->money($adjs->filter(fn ($a): bool => $a->type === BrokerAdjustmentType::Shortage)->sum('amount'));
            $detentionAmt = $this->money($adjs->filter(fn ($a): bool => $a->type === BrokerAdjustmentType::Detention)->sum('amount'));
            $deviationAmt = $this->money($adjs->filter(fn ($a): bool => $a->type === BrokerAdjustmentType::Deviation)->sum('amount'));
            $miscAmt = $this->money($adjs->filter(
                fn ($a): bool => ! in_array($a->type, [
                    BrokerAdjustmentType::Damage,
                    BrokerAdjustmentType::Shortage,
                    BrokerAdjustmentType::Detention,
                    BrokerAdjustmentType::Deviation,
                ], true),
            )->sum('amount'));

            $loadingWt = (float) $chargedMt;
            $latestUnloadKg = $hire !== null ? $this->calculations->latestUnloadingWeight($hire) : null;
            $unloadingWt = $latestUnloadKg !== null
                ? (float) bcdiv($latestUnloadKg, '1000', 6)
                : (float) ($receipt->unloading_weight_mt ?? $loadingWt);
            $bags = (int) $receipt->goodsRows->sum(fn ($row): float => (float) ($row->package_count ?? 0));
            $frRate = (float) ($receipt->goodsRows->first()?->freight_rate ?? ($loadingWt > 0 ? (float) $customerFreight / $loadingWt : 0));
            $hireLine = $hire?->goodsLines?->first();
            $trRate = $hireLine !== null && is_numeric($hireLine->rate)
                ? (float) $hireLine->rate
                : ($loadingWt > 0 && $trFreight !== null ? (float) $trFreight / $loadingWt : 0.0);
            // Legacy Diff = customer freight rate − transporter freight rate.
            $rateDiff = number_format($frRate - $trRate, 2, '.', '');
            $firstEway = $receipt->ewayBills->first();
            $deliveryStatus = $receipt->delivery?->status;
            $remarks = $deliveryStatus instanceof BrokerDeliveryStatus
                ? str_replace('_', ' ', $deliveryStatus->value)
                : ($receipt->remarks ?? '—');

            $isTruckOwner = $hire?->transporter !== null
                && $hire->transporter->roles->contains(
                    fn ($r): bool => ($r->role instanceof PartyRoleType ? $r->role->value : (string) $r->role) === PartyRoleType::TruckOwner->value,
                );

            $grNumber = filled($receipt->external_gr_number)
                ? (string) $receipt->external_gr_number
                : (string) ($receipt->lr_number ?? '—');
            $partyInvoiceNo = filled($receipt->client_invoice_number)
                ? (string) $receipt->client_invoice_number
                : '—';
            $billNo = $invoicesByLr[(string) $receipt->id] ?? 'Unbilled';
            $state = filled($receipt->toStation?->state)
                ? (string) $receipt->toStation->state
                : (filled($receipt->consignee?->state)
                    ? (string) $receipt->consignee->state
                    : (filled($receipt->billingCustomer?->state)
                        ? (string) $receipt->billingCustomer->state
                        : '—'));
            $disttRaw = filled($receipt->toStation?->city)
                ? (string) $receipt->toStation->city
                : (string) ($receipt->to_text ?? $receipt->toStation?->name ?? '—');
            $distt = $this->districtOnlyLabel($disttRaw, $state);

            $rows[] = [
                'id' => $receipt->id,
                'sr_no' => (string) $sr,
                'lr_date' => $receipt->lr_date?->format('d-m-Y') ?? '—',
                'lr_number' => $receipt->lr_number,
                'gr_number' => $grNumber,
                'hire_number' => $hire?->hire_number ?? '—',
                'vehicle_registration' => $receipt->vehicle->registration_number ?? '—',
                'customer_name' => $receipt->billingCustomer->name ?? '—',
                'destination' => $receipt->to_text ?? $receipt->toStation?->name ?? '—',
                'party_invoice_no' => $partyInvoiceNo,
                'loading_weight' => number_format($loadingWt, 3, '.', ''),
                'charged_weight_mt' => number_format($loadingWt, 3, '.', ''),
                'unloading_weight' => number_format($unloadingWt, 3, '.', ''),
                'bags' => (string) $bags,
                'fr_rate' => $this->presentMoney(number_format($frRate, 2, '.', ''), $maySeeFreight),
                'customer_freight' => $this->presentMoney($customerFreight, $maySeeFreight),
                'unloading_st' => $receipt->toStation?->name ?? $receipt->to_text ?? '—',
                'distt' => $distt,
                'state' => $state,
                'consignor_name' => $receipt->consignor->name ?? '—',
                'consignee_name' => $receipt->consignee->name ?? '—',
                'gst_number' => $receipt->billingCustomer?->gstin ?? $receipt->consignor?->gstin ?? '—',
                'tr_rate' => $this->presentMoney(number_format($trRate, 2, '.', ''), $maySeeFreight),
                'tr_freight' => $this->presentMoney($trFreight, $maySeeFreight),
                'tds_amount' => $this->presentMoney($tdsAmount, $maySeeFreight),
                'cash_advance' => $this->presentMoney($paymentSummary['cash'], $maySeeFreight) ?? '0.00',
                'bank_paid' => $this->presentMoney($paymentSummary['bank'], $maySeeFreight) ?? '0.00',
                'adjust_in_advance' => $this->presentMoney($paymentSummary['advance'], $maySeeFreight) ?? '0.00',
                'diesel_paid' => $this->presentMoney($paymentSummary['fuel'], $maySeeFreight) ?? '0.00',
                'total_paid' => $this->presentMoney($paymentSummary['total_paid'], $maySeeFreight) ?? '0.00',
                'damage_amount' => $this->presentMoney($damageAmt, $maySeeFreight),
                'shortage_amount' => $this->presentMoney($shortAmt, $maySeeFreight),
                'detention' => $this->presentMoney($detentionAmt, $maySeeFreight),
                'deviation' => $this->presentMoney($deviationAmt, $maySeeFreight),
                'misc' => $this->presentMoney($miscAmt, $maySeeFreight),
                'custom_amounts' => $this->presentMoney($customTotal, $maySeeFreight),
                'balance' => $this->presentMoney($paymentSummary['balance'], $maySeeFreight) ?? '0.00',
                'negative_adjusted' => $this->presentMoney($negativeAdjusted, $maySeeFreight),
                'diff' => $this->presentMoney($rateDiff, $maySeeFreight),
                'profit_loss' => $this->presentMoney($profitLoss, $maySeeFreight),
                'memo_number' => $receipt->delivery->memo_number ?? 'Pending',
                'invoice_number' => $billNo,
                'driver_no' => $receipt->driver?->name
                    ?? $receipt->driver?->contact_number
                    ?? '—',
                'transport_name' => $hire?->transporter?->name ?? '—',
                'reference_by' => $receipt->referenceByParty?->name ?? $receipt->reference_by ?? '—',
                'payment_made_to' => $hire?->transporter !== null
                    ? ($isTruckOwner ? 'owner' : 'agency')
                    : '—',
                'tds_deducted' => ((float) ($tdsAmount ?? 0)) > 0 ? 'Yes' : 'No',
                'eway_bill_no' => filled($firstEway?->ewb_number) ? (string) $firstEway->ewb_number : '—',
                'eway_expiry' => $firstEway?->valid_until?->format('d-m-Y') ?? '—',
                'remarks' => $remarks !== '' ? $remarks : '—',
                'pan_no' => $hire?->transporter?->pan ?? '—',
                '_links' => array_filter([
                    'lr_number' => route('branch.lorry-receipts.show', [$receipt], absolute: false),
                    'hire_number' => $hire !== null ? route('branch.broker.lorry-hires.show', [$hire], absolute: false) : null,
                ]),
            ];
        }

        return [
            'report' => 'dispatch',
            'title' => 'Dispatch Report',
            'description' => 'Broker dispatch register with freight, hire cost, voucher payments, TDS, Diff, memo and billing status.',
            'generated' => true,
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
            'columns' => $columns,
            'rows' => $rows,
        ];
    }

    /**
     * @return list<array{key: string, label: string, format: 'text'|'amount'|'weight_mt'|'percent'|'badge', align: 'left'|'right', link_key?: string}>
     */
    private function dispatchReportColumns(): array
    {
        return [
            ['key' => 'sr_no', 'label' => 'Sr No', 'format' => 'text', 'align' => 'left'],
            ['key' => 'lr_date', 'label' => 'GR Date', 'format' => 'text', 'align' => 'left'],
            ['key' => 'lr_number', 'label' => 'LR No', 'format' => 'text', 'align' => 'left', 'link_key' => 'lr_number'],
            ['key' => 'gr_number', 'label' => 'GR No', 'format' => 'text', 'align' => 'left', 'link_key' => 'lr_number'],
            ['key' => 'vehicle_registration', 'label' => 'Truck No', 'format' => 'text', 'align' => 'left'],
            ['key' => 'customer_name', 'label' => 'Customer', 'format' => 'text', 'align' => 'left'],
            ['key' => 'destination', 'label' => 'Destination', 'format' => 'text', 'align' => 'left'],
            ['key' => 'party_invoice_no', 'label' => 'Invoice No', 'format' => 'text', 'align' => 'left'],
            ['key' => 'loading_weight', 'label' => 'Loading Weight', 'format' => 'weight_mt', 'align' => 'right'],
            ['key' => 'unloading_weight', 'label' => 'Unloading Weight', 'format' => 'weight_mt', 'align' => 'right'],
            ['key' => 'bags', 'label' => 'Bags', 'format' => 'text', 'align' => 'right'],
            ['key' => 'fr_rate', 'label' => 'Fr rate', 'format' => 'amount', 'align' => 'right'],
            ['key' => 'customer_freight', 'label' => 'Amount', 'format' => 'amount', 'align' => 'right'],
            ['key' => 'unloading_st', 'label' => 'Unloading st', 'format' => 'text', 'align' => 'left'],
            ['key' => 'distt', 'label' => 'Distt', 'format' => 'text', 'align' => 'left'],
            ['key' => 'state', 'label' => 'State', 'format' => 'text', 'align' => 'left'],
            ['key' => 'consignor_name', 'label' => 'Consignor', 'format' => 'text', 'align' => 'left'],
            ['key' => 'consignee_name', 'label' => 'Consignee', 'format' => 'text', 'align' => 'left'],
            ['key' => 'gst_number', 'label' => 'GST Number', 'format' => 'text', 'align' => 'left'],
            ['key' => 'tr_rate', 'label' => 'Tr Rate', 'format' => 'amount', 'align' => 'right'],
            ['key' => 'tr_freight', 'label' => 'Tr Freight', 'format' => 'amount', 'align' => 'right'],
            ['key' => 'tds_amount', 'label' => 'TDS', 'format' => 'amount', 'align' => 'right'],
            ['key' => 'cash_advance', 'label' => 'Cash Advance', 'format' => 'amount', 'align' => 'right'],
            ['key' => 'bank_paid', 'label' => 'Bank', 'format' => 'amount', 'align' => 'right'],
            ['key' => 'adjust_in_advance', 'label' => 'Adjust In Advance', 'format' => 'amount', 'align' => 'right'],
            ['key' => 'diesel_paid', 'label' => 'Diesel', 'format' => 'amount', 'align' => 'right'],
            ['key' => 'total_paid', 'label' => 'Total', 'format' => 'amount', 'align' => 'right'],
            ['key' => 'damage_amount', 'label' => 'Damage Amount', 'format' => 'amount', 'align' => 'right'],
            ['key' => 'shortage_amount', 'label' => 'Shortage Amount', 'format' => 'amount', 'align' => 'right'],
            ['key' => 'detention', 'label' => 'Detention', 'format' => 'amount', 'align' => 'right'],
            ['key' => 'deviation', 'label' => 'Deviation', 'format' => 'amount', 'align' => 'right'],
            ['key' => 'misc', 'label' => 'Misc', 'format' => 'amount', 'align' => 'right'],
            ['key' => 'custom_amounts', 'label' => 'Custom Amount', 'format' => 'amount', 'align' => 'right'],
            ['key' => 'balance', 'label' => 'Balance', 'format' => 'amount', 'align' => 'right'],
            ['key' => 'negative_adjusted', 'label' => 'Negative Adjusted', 'format' => 'amount', 'align' => 'right'],
            ['key' => 'diff', 'label' => 'Diff', 'format' => 'amount', 'align' => 'right'],
            ['key' => 'memo_number', 'label' => 'Memo No', 'format' => 'text', 'align' => 'left'],
            ['key' => 'invoice_number', 'label' => 'Bill No', 'format' => 'text', 'align' => 'left'],
            ['key' => 'driver_no', 'label' => 'Driver No', 'format' => 'text', 'align' => 'left'],
            ['key' => 'transport_name', 'label' => 'Transport Name', 'format' => 'text', 'align' => 'left'],
            ['key' => 'reference_by', 'label' => 'Reference By', 'format' => 'text', 'align' => 'left'],
            ['key' => 'payment_made_to', 'label' => 'Payment Made to', 'format' => 'text', 'align' => 'left'],
            ['key' => 'tds_deducted', 'label' => 'TDS Deducted', 'format' => 'text', 'align' => 'left'],
            ['key' => 'eway_bill_no', 'label' => 'E-way Bill No', 'format' => 'text', 'align' => 'left'],
            ['key' => 'eway_expiry', 'label' => 'E-way Bill Expiry Date', 'format' => 'text', 'align' => 'left'],
            ['key' => 'remarks', 'label' => 'Remarks', 'format' => 'text', 'align' => 'left'],
            ['key' => 'pan_no', 'label' => 'PAN No', 'format' => 'text', 'align' => 'left'],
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
            ->with(['lorryReceipt.consignor:id,name', 'lorryReceipt.consignee:id,name', 'lorryReceipt.goodsRows', 'vehicle', 'transporter', 'adjustments', 'vouchers', 'bookBalanceEntries', 'customAmounts'])
            ->tap(fn (Builder $q): Builder => $this->orderHiresByLrDateDesc($q));

        $this->applyHireLrDateRange($query, $filters);
        $this->applyHirePartyAndSearch($query, $filters);

        if (filled($filters['transporter_id'] ?? null)) {
            $query->where('transporter_party_id', (string) $filters['transporter_id']);
        }

        if (filled($filters['vehicle_id'] ?? null)) {
            $query->where('vehicle_id', (string) $filters['vehicle_id']);
        }

        if (filled($filters['reference_by'] ?? null)) {
            $ref = (string) $filters['reference_by'];
            $query->whereHas('lorryReceipt', fn (Builder $lr): Builder => $lr->where('reference_by', $ref));
        }

        $hires = $query->limit(500)->get();

        $totalFreight = '0.00';
        $totalNetPayable = '0.00';
        $totalActiveVouchers = '0.00';
        $totalBalanceDue = '0.00';
        $rows = [];

        $hires = $this->sortHiresByLrDateDesc($hires);

        $sr = 0;
        foreach ($hires as $hire) {
            $sr++;
            $summary = $this->calculations->summarize($hire);
            $totalFreight = bcadd($totalFreight, $summary['freight_total'], 2);
            $totalNetPayable = bcadd($totalNetPayable, $summary['net_payable'], 2);
            $totalActiveVouchers = bcadd($totalActiveVouchers, $summary['active_voucher_amount'], 2);
            $totalBalanceDue = bcadd($totalBalanceDue, $summary['balance_due'], 2);

            $lr = $hire->lorryReceipt;
            $chargedKg = (float) ($lr?->goodsRows?->sum(fn ($row): float => (float) ($row->charged_weight ?? 0)) ?? 0);
            $loadingWeight = $chargedKg / 1000;
            $unloadingWeight = (float) ($lr?->unloading_weight_mt ?? $loadingWeight);
            $bags = (int) ($lr?->goodsRows?->sum('quantity') ?? 0);
            $vouchers = $hire->vouchers ?? collect();
            $bankPaid = (float) $vouchers->where('payment_mode', VoucherPaymentMode::Bank)->sum('amount');
            $cashPaid = (float) $vouchers->where('payment_mode', VoucherPaymentMode::Cash)->sum('amount');
            $dieselPaid = (float) $vouchers->where('payment_mode', VoucherPaymentMode::PaidToPump)->sum('amount');
            $adjustInAdvance = (float) $vouchers->where('payment_mode', VoucherPaymentMode::AdjustInAdvance)->sum('amount');
            $damageAmt = (float) ($hire->adjustments?->where('type', 'damage')->sum('amount') ?? 0);
            $shortAmt = (float) ($hire->adjustments?->where('type', 'shortage')->sum('amount') ?? 0);
            $miscAmt = (float) ($hire->adjustments?->whereNotIn('type', ['damage', 'shortage'])->sum('amount') ?? 0);
            $negAdj = (float) ($hire->bookBalanceEntries?->where('amount', '<', 0)->sum('amount') ?? 0);

            $rows[] = [
                'id' => $hire->id,
                'lr_date' => $lr?->lr_date?->format('d-m-Y') ?? '—',
                'lr_number' => $lr?->lr_number ?? '—',
                'gr_number' => filled($lr?->external_gr_number) ? $lr->external_gr_number : ($lr?->lr_number ?? '—'),
                'hire_number' => $hire->hire_number,
                'vehicle_registration' => $hire->vehicle?->registration_number ?? '—',
                'destination' => $lr?->to_text ?? '—',
                'loading_weight' => number_format($loadingWeight, 3, '.', ''),
                'unloading_weight' => number_format($unloadingWeight, 3, '.', ''),
                'bags' => (string) $bags,
                'consignor_name' => $lr?->consignor?->name ?? '—',
                'consignee_name' => $lr?->consignee?->name ?? '—',
                'tr_rate' => $this->presentMoney($hire->rate !== null ? (string) $hire->rate : ($loadingWeight > 0 ? bcdiv($summary['freight_total'], (string) $loadingWeight, 2) : '0.00'), $maySeeFreight),
                'freight_total' => $this->presentMoney($summary['freight_total'], $maySeeFreight),
                'tds_amount' => $this->presentMoney($summary['tds_amount'], $maySeeFreight),
                'bank_paid' => $this->presentMoney((string) $bankPaid, $maySeeFreight),
                'cash_paid' => $this->presentMoney((string) $cashPaid, $maySeeFreight),
                'diesel_paid' => $this->presentMoney((string) $dieselPaid, $maySeeFreight),
                'adjust_in_advance' => $this->presentMoney((string) $adjustInAdvance, $maySeeFreight),
                'damage_amount' => $this->presentMoney((string) $damageAmt, $maySeeFreight),
                'short_amount' => $this->presentMoney((string) $shortAmt, $maySeeFreight),
                'misc_expenses' => $this->presentMoney((string) $miscAmt, $maySeeFreight),
                'balance_due' => $this->presentMoney($summary['balance_due'], $maySeeFreight),
                'negative_adjusted' => $this->presentMoney((string) abs($negAdj), $maySeeFreight),
                '_links' => array_filter([
                    'hire_number' => route('branch.broker.lorry-hires.show', [$hire], absolute: false),
                    'lr_number' => $lr !== null
                        ? route('branch.lorry-receipts.show', [$lr], absolute: false)
                        : null,
                ]),
            ];
        }

        return [
            'report' => 'transporter',
            'title' => 'Transporter Report',
            'description' => 'Transporter & Truck wise report (Broker entries only).',
            'summary' => [
                ['label' => 'Lorry Hires', 'value' => (string) count($rows), 'format' => 'count', 'tone' => 'neutral'],
                ['label' => 'Gross TR Freight', 'value' => $this->presentMoney($totalFreight, $maySeeFreight) ?? '—', 'format' => $maySeeFreight ? 'amount' : 'count', 'tone' => 'neutral'],
                ['label' => 'Net Payable', 'value' => $this->presentMoney($totalNetPayable, $maySeeFreight) ?? '—', 'format' => $maySeeFreight ? 'amount' : 'count', 'tone' => 'info'],
                ['label' => 'Active Vouchers', 'value' => $this->presentMoney($totalActiveVouchers, $maySeeFreight) ?? '—', 'format' => $maySeeFreight ? 'amount' : 'count', 'tone' => 'positive'],
                ['label' => 'Balance Due', 'value' => $this->presentMoney($totalBalanceDue, $maySeeFreight) ?? '—', 'format' => $maySeeFreight ? 'amount' : 'count', 'tone' => 'negative'],
            ],
            'columns' => [
                ['key' => 'lr_date', 'label' => 'GR Date', 'format' => 'text', 'align' => 'left'],
                ['key' => 'lr_number', 'label' => 'LR No', 'format' => 'text', 'align' => 'left', 'link_key' => 'lr_number'],
                ['key' => 'gr_number', 'label' => 'GR No', 'format' => 'text', 'align' => 'left', 'link_key' => 'hire_number'],
                ['key' => 'vehicle_registration', 'label' => 'Truck No', 'format' => 'text', 'align' => 'left'],
                ['key' => 'destination', 'label' => 'Destination', 'format' => 'text', 'align' => 'left'],
                ['key' => 'loading_weight', 'label' => 'Loading Weight', 'format' => 'weight_mt', 'align' => 'right'],
                ['key' => 'unloading_weight', 'label' => 'Unloading Weight', 'format' => 'weight_mt', 'align' => 'right'],
                ['key' => 'bags', 'label' => 'Bags', 'format' => 'text', 'align' => 'right'],
                ['key' => 'consignor_name', 'label' => 'Consignor Name', 'format' => 'text', 'align' => 'left'],
                ['key' => 'consignee_name', 'label' => 'Consignee Name', 'format' => 'text', 'align' => 'left'],
                ['key' => 'tr_rate', 'label' => 'TR Rate', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'freight_total', 'label' => 'Tr Freight', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'tds_amount', 'label' => 'TDS', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'bank_paid', 'label' => 'Bank', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'cash_paid', 'label' => 'Cash', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'diesel_paid', 'label' => 'Diesel', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'adjust_in_advance', 'label' => 'Adjust in Advance', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'damage_amount', 'label' => 'Damage Amount', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'short_amount', 'label' => 'Short Amount', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'misc_expenses', 'label' => 'Misc Expenses', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'balance_due', 'label' => 'Balance', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'negative_adjusted', 'label' => 'Negative Adjusted', 'format' => 'amount', 'align' => 'right'],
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
        // TTC PendingMemoExport / ReportController::pending_memo parity:
        // Broker Bilties with no Memo/POD yet; default status = Delivered; customer = billing customer.
        $statusFilter = strtolower(trim((string) ($filters['status'] ?? 'delivered')));
        if ($statusFilter === '' || $statusFilter === 'all') {
            $statusFilter = 'delivered';
        }

        $query = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('workflow_context', LrWorkflowContext::Broker->value)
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
                'vehicle:id,registration_number',
                'billingCustomer:id,name',
                'goodsRows:id,lorry_receipt_id,charged_weight,freight_rate',
                'lorryHire' => fn ($hire) => $hire->whereNull('deleted_at')->with('adjustments'),
            ])
            ->orderByDesc('lr_date')
            ->orderByDesc('lr_number');

        if ($statusFilter === 'in-progress' || $statusFilter === 'in_progress') {
            $query->where('status', LrStatus::InProgress->value);
        } elseif ($statusFilter === 'both') {
            $query->whereIn('status', [LrStatus::InProgress->value, LrStatus::Delivered->value]);
        } else {
            $query->where('status', LrStatus::Delivered->value);
        }

        $this->applyDateRange($query, 'lr_date', $filters);

        $customerId = filled($filters['customer_id'] ?? null)
            ? (string) $filters['customer_id']
            : (filled($filters['party_id'] ?? null) ? (string) $filters['party_id'] : null);
        if ($customerId !== null) {
            $query->where('billing_customer_party_id', $customerId);
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $query->where(function (Builder $q) use ($search): void {
                CaseInsensitiveLike::whereContains($q, 'lr_number', $search);
                $q->orWhereHas('vehicle', fn (Builder $v) => CaseInsensitiveLike::whereContains($v, 'registration_number', $search));
                $q->orWhereHas('billingCustomer', fn (Builder $p) => CaseInsensitiveLike::whereContains($p, 'name', $search));
            });
        }

        $receipts = $query->limit(500)->get();
        $totalFreight = '0.00';
        $totalWeightMt = 0.0;
        $rows = [];

        foreach ($receipts as $receipt) {
            $chargedKg = (float) $receipt->goodsRows->sum(fn ($row): float => (float) ($row->charged_weight ?? 0));
            $chargedMt = $chargedKg / 1000;
            $totalWeightMt += $chargedMt;
            $freight = $this->money($receipt->freight_total);
            $totalFreight = bcadd($totalFreight, $freight, 2);
            $rate = (float) ($receipt->goodsRows->first()?->freight_rate ?? 0);
            $adjustments = $receipt->lorryHire?->adjustments ?? collect();
            $damage = $this->money($adjustments
                ->filter(fn ($adj): bool => $adj->type === BrokerAdjustmentType::Damage)
                ->sum('amount'));
            $shortage = $this->money($adjustments
                ->filter(fn ($adj): bool => $adj->type === BrokerAdjustmentType::Shortage)
                ->sum('amount'));

            $rows[] = [
                'id' => $receipt->id,
                'lr_date' => $receipt->lr_date?->format('d-m-Y') ?? '—',
                'consignment_no' => $receipt->lr_number,
                'truck_no' => $receipt->vehicle->registration_number ?? '—',
                'customer_name' => $receipt->billingCustomer->name ?? '—',
                'from_place' => $receipt->from_text ?? '—',
                'to_place' => $receipt->to_text ?? '—',
                'lane' => 'Road',
                'qty_mt' => number_format($chargedMt, 3, '.', ''),
                'rate' => $this->presentMoney($this->money($rate), $maySeeFreight),
                'damage' => $this->presentMoney($damage, $maySeeFreight),
                'shortage' => $this->presentMoney($shortage, $maySeeFreight),
                'amount' => $this->presentMoney($freight, $maySeeFreight),
                '_links' => [
                    'consignment_no' => route('branch.lorry-receipts.show', [$receipt], absolute: false),
                ],
            ];
        }

        return [
            'report' => 'pending_memo',
            'title' => 'Pending Memo / POD',
            'description' => 'Broker Bilties without assigned Memo / POD (TTC pending-memo parity).',
            'summary' => [
                ['label' => 'Pending Memo Bilties', 'value' => (string) count($rows), 'format' => 'count', 'tone' => 'info'],
                ['label' => 'Charged Weight', 'value' => number_format($totalWeightMt, 3, '.', ''), 'format' => 'weight_mt', 'tone' => 'neutral'],
                ['label' => 'Customer Freight', 'value' => $this->presentMoney($totalFreight, $maySeeFreight) ?? '—', 'format' => $maySeeFreight ? 'amount' : 'count', 'tone' => 'neutral'],
            ],
            'columns' => [
                ['key' => 'lr_date', 'label' => 'Date', 'format' => 'text', 'align' => 'left'],
                ['key' => 'consignment_no', 'label' => 'Consignment No', 'format' => 'text', 'align' => 'left', 'link_key' => 'consignment_no'],
                ['key' => 'truck_no', 'label' => 'Truck No', 'format' => 'text', 'align' => 'left'],
                ['key' => 'customer_name', 'label' => 'Customer', 'format' => 'text', 'align' => 'left'],
                ['key' => 'from_place', 'label' => 'From Place', 'format' => 'text', 'align' => 'left'],
                ['key' => 'to_place', 'label' => 'To Place', 'format' => 'text', 'align' => 'left'],
                ['key' => 'lane', 'label' => 'Lane', 'format' => 'text', 'align' => 'left'],
                ['key' => 'qty_mt', 'label' => 'QTY(MT)', 'format' => 'weight_mt', 'align' => 'right'],
                ['key' => 'rate', 'label' => 'Rate', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'damage', 'label' => 'Damage', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'shortage', 'label' => 'Shortage', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'amount', 'label' => 'Amt.', 'format' => 'amount', 'align' => 'right'],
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
            ->with(['vehicle', 'billingCustomer', 'delivery', 'goodsRows', 'lorryHire.adjustments'])
            ->orderByDesc('lr_date')
            ->orderByDesc('lr_number');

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
            ->orderByDesc('invoice_date')
            ->orderByDesc('invoice_number');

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
        $rows = [];

        foreach ($unbilledLrs as $receipt) {
            $freight = $this->money($receipt->freight_total);
            $unbilledTotal = bcadd($unbilledTotal, $freight, 2);
            $chargedKg = (float) $receipt->goodsRows->sum(fn ($row): float => (float) ($row->charged_weight ?? 0));
            $rate = (float) ($receipt->goodsRows->first()?->freight_rate ?? 0);

            $rows[] = [
                'id' => 'lr-'.$receipt->id,
                'record_date' => $receipt->lr_date?->format('d-m-Y') ?? '—',
                'consignment_no' => $receipt->lr_number,
                'memo_no' => $receipt->delivery->memo_number ?? '—',
                'truck_no' => $receipt->vehicle->registration_number ?? '—',
                'customer_name' => $receipt->billingCustomer->name ?? '—',
                'from_place' => $receipt->from_text ?? '—',
                'to_place' => $receipt->to_text ?? '—',
                'lane' => 'Road',
                'qty_mt' => number_format($chargedKg, 3, '.', ''),
                'rate' => $this->presentMoney($this->money($rate), $maySeeFreight),
                'damage' => $this->presentMoney($this->money((float) ($receipt->lorryHire?->adjustments?->where('type', 'damage')->sum('amount') ?? 0)), $maySeeFreight),
                'shortage' => $this->presentMoney($this->money((float) ($receipt->lorryHire?->adjustments?->where('type', 'shortage')->sum('amount') ?? 0)), $maySeeFreight),
                'amount' => $this->presentMoney($freight, $maySeeFreight),
                '_links' => [
                    'consignment_no' => route('branch.lorry-receipts.show', [$receipt], absolute: false),
                ],
            ];
        }

        return [
            'report' => 'pending_invoice',
            'title' => 'Pending Invoice',
            'description' => 'Delivered Broker Bilties awaiting Customer Invoice.',
            'summary' => [
                ['label' => 'Pending Bilties', 'value' => (string) $unbilledLrs->count(), 'format' => 'count', 'tone' => 'info'],
                ['label' => 'Total Pending Amount', 'value' => $this->presentMoney($unbilledTotal, $maySeeFreight) ?? '—', 'format' => $maySeeFreight ? 'amount' : 'count', 'tone' => 'negative'],
            ],
            'columns' => [
                ['key' => 'record_date', 'label' => 'Date', 'format' => 'text', 'align' => 'left'],
                ['key' => 'consignment_no', 'label' => 'Consignment No', 'format' => 'text', 'align' => 'left', 'link_key' => 'consignment_no'],
                ['key' => 'memo_no', 'label' => 'Memo No', 'format' => 'text', 'align' => 'left'],
                ['key' => 'truck_no', 'label' => 'Truck No', 'format' => 'text', 'align' => 'left'],
                ['key' => 'customer_name', 'label' => 'Customer', 'format' => 'text', 'align' => 'left'],
                ['key' => 'from_place', 'label' => 'From Place', 'format' => 'text', 'align' => 'left'],
                ['key' => 'to_place', 'label' => 'To Place', 'format' => 'text', 'align' => 'left'],
                ['key' => 'lane', 'label' => 'Lane', 'format' => 'text', 'align' => 'left'],
                ['key' => 'qty_mt', 'label' => 'QTY(MT)', 'format' => 'weight_mt', 'align' => 'right'],
                ['key' => 'rate', 'label' => 'Rate', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'damage', 'label' => 'Damage', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'shortage', 'label' => 'Shortage', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'amount', 'label' => 'Amt.', 'format' => 'amount', 'align' => 'right'],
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
            ->orderByDesc(
                LorryReceipt::query()
                    ->select('lr_date')
                    ->join('lorry_hires', 'lorry_hires.lorry_receipt_id', '=', 'lorry_receipts.id')
                    ->whereColumn('lorry_hires.id', 'transporter_vouchers.lorry_hire_id')
                    ->limit(1),
            )
            ->orderByDesc('voucher_date')
            ->orderByDesc('voucher_number');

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
            ->whereHas('lorryReceipt', fn (Builder $q): Builder => $q->where('workflow_context', LrWorkflowContext::Broker->value))
            ->with(['lorryReceipt', 'vehicle', 'transporter.roles', 'tdsSnapshot', 'adjustments', 'vouchers', 'bookBalanceEntries', 'customAmounts'])
            ->tap(fn (Builder $q): Builder => $this->orderHiresByLrDateDesc($q));

        $this->applyHireLrDateRange($query, $filters);
        $this->applyHirePartyAndSearch($query, $filters);

        if (filled($filters['transporter_id'] ?? null)) {
            $query->where('transporter_party_id', (string) $filters['transporter_id']);
        }

        if (filled($filters['vehicle_id'] ?? null)) {
            $query->where('vehicle_id', (string) $filters['vehicle_id']);
        }

        if (filled($filters['reference_by'] ?? null)) {
            $ref = (string) $filters['reference_by'];
            $query->whereHas('lorryReceipt', fn (Builder $lr): Builder => $lr->where('reference_by', $ref));
        }

        $hires = $query->limit(500)->get();
        $totalBasis = '0.00';
        $totalTds = '0.00';
        $rows = [];
        $hires = $this->sortHiresByLrDateDesc($hires);

        $sr = 0;
        foreach ($hires as $hire) {
            $sr++;
            $summary = $this->calculations->summarize($hire);
            $basis = $hire->tdsSnapshot?->freight_basis !== null
                ? $this->money($hire->tdsSnapshot->freight_basis)
                : $summary['freight_total'];
            $totalBasis = bcadd($totalBasis, $basis, 2);
            $totalTds = bcadd($totalTds, $summary['tds_amount'], 2);

            $rows[] = [
                'id' => $hire->id,
                'sr_no' => (string) $sr,
                'lr_date' => $hire->lorryReceipt?->lr_date?->format('d-m-Y') ?? '—',
                'lr_number' => $hire->lorryReceipt->lr_number ?? '—',
                'truck_no' => $hire->vehicle?->registration_number ?? '—',
                'destination' => $hire->lorryReceipt?->to_text ?? '—',
                'freight_basis' => $this->presentMoney($basis, $maySeeFreight),
                'tds_amount' => $this->presentMoney($summary['tds_amount'], $maySeeFreight),
                'tds_percent' => number_format((float) $hire->tds_percent, 2, '.', ''),
                'transporter_name' => $hire->transporter->name ?? '—',
                'pan' => $hire->transporter?->pan ?: '—',
                '_links' => array_filter([
                    'lr_number' => $hire->lorryReceipt !== null
                        ? route('branch.lorry-receipts.show', [$hire->lorryReceipt], absolute: false)
                        : null,
                ]),
            ];
        }

        return [
            'report' => 'tds',
            'title' => 'TDS Payable Report (Transporters u/s 194C)',
            'description' => 'TDS deducted by company from transporters / truck owners (Govt statutory liability).',
            'summary' => [
                ['label' => 'Lorry Hires', 'value' => (string) count($rows), 'format' => 'count', 'tone' => 'neutral'],
                ['label' => 'Total Freight Basis', 'value' => $this->presentMoney($totalBasis, $maySeeFreight) ?? '—', 'format' => $maySeeFreight ? 'amount' : 'count', 'tone' => 'neutral'],
                ['label' => 'Total TDS Withheld', 'value' => $this->presentMoney($totalTds, $maySeeFreight) ?? '—', 'format' => $maySeeFreight ? 'amount' : 'count', 'tone' => 'info'],
            ],
            'columns' => [
                ['key' => 'sr_no', 'label' => 'Sr No', 'format' => 'text', 'align' => 'left'],
                ['key' => 'lr_date', 'label' => 'Date', 'format' => 'text', 'align' => 'left'],
                ['key' => 'lr_number', 'label' => 'LR No', 'format' => 'text', 'align' => 'left', 'link_key' => 'lr_number'],
                ['key' => 'truck_no', 'label' => 'Truck No', 'format' => 'text', 'align' => 'left'],
                ['key' => 'destination', 'label' => 'Destination', 'format' => 'text', 'align' => 'left'],
                ['key' => 'freight_basis', 'label' => 'TR Freight (₹)', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'tds_amount', 'label' => 'TDS (₹)', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'tds_percent', 'label' => 'Rate', 'format' => 'percent', 'align' => 'right'],
                ['key' => 'transporter_name', 'label' => 'Transport Name', 'format' => 'text', 'align' => 'left'],
                ['key' => 'pan', 'label' => 'PAN No', 'format' => 'text', 'align' => 'left'],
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
            ->with(['lorryReceipt.consignor:id,name', 'lorryReceipt.consignee:id,name', 'lorryReceipt.goodsRows', 'lorryReceipt.vehicle:id,registration_number', 'vehicle', 'transporter', 'goodsLines', 'adjustments' => fn ($adj) => $adj->whereNull('deleted_at')])
            ->tap(fn (Builder $q): Builder => $this->orderHiresByLrDateDesc($q));

        $this->applyHireLrDateRange($query, $filters);
        $this->applyHirePartyAndSearch($query, $filters);

        if (filled($filters['transporter_id'] ?? null)) {
            $query->where('transporter_party_id', (string) $filters['transporter_id']);
        }

        if (filled($filters['vehicle_id'] ?? null)) {
            $query->where('vehicle_id', (string) $filters['vehicle_id']);
        }

        if (filled($filters['reference_by'] ?? null)) {
            $ref = (string) $filters['reference_by'];
            $query->whereHas('lorryReceipt', fn (Builder $lr): Builder => $lr->where('reference_by', $ref));
        }

        $hires = $query->limit(500)->get();
        $totalShortage = '0.00';
        $totalDamage = '0.00';
        $totalCredits = '0.00';
        $rows = [];

        $hires = $this->sortHiresByLrDateDesc($hires);

        $sr = 0;
        foreach ($hires as $hire) {
            $sr++;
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

            $lr = $hire->lorryReceipt;
            $lrAmount = (float) ($lr?->freight_total ?? 0);
            $lrRate = (float) ($lr?->goodsRows?->first()?->freight_rate ?? ((float) $loadingMt > 0 ? $lrAmount / (float) $loadingMt : 0));

            $rows[] = [
                'id' => $hire->id,
                'sr_no' => (string) $sr,
                'lr_number' => $lr?->lr_number ?? '—',
                'lr_date' => $lr?->lr_date?->format('d-m-Y') ?? '—',
                'vehicle_registration' => $hire->vehicle?->registration_number ?? $lr?->vehicle?->registration_number ?? '—',
                'loading_weight_mt' => $loadingMt,
                'unloading_weight_mt' => $unloadingWeight ?: $loadingMt,
                'lr_rate' => $this->presentMoney((string) $lrRate, $maySeeFreight),
                'lr_amount' => $this->presentMoney((string) $lrAmount, $maySeeFreight),
                'consignor_name' => $lr?->consignor?->name ?? '—',
                'consignee_name' => $lr?->consignee?->name ?? '—',
                'destination' => $lr?->to_text ?? '—',
                'shortage' => $this->presentMoney($shortage, $maySeeFreight),
                'damage' => $this->presentMoney($damage, $maySeeFreight),
                '_links' => array_filter([
                    'lr_number' => $lr !== null
                        ? route('branch.lorry-receipts.show', [$lr], absolute: false)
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
                ['key' => 'sr_no', 'label' => 'Sr No', 'format' => 'text', 'align' => 'left'],
                ['key' => 'lr_number', 'label' => 'LR No', 'format' => 'text', 'align' => 'left', 'link_key' => 'lr_number'],
                ['key' => 'lr_date', 'label' => 'GR Date', 'format' => 'text', 'align' => 'left'],
                ['key' => 'vehicle_registration', 'label' => 'Truck No', 'format' => 'text', 'align' => 'left'],
                ['key' => 'loading_weight_mt', 'label' => 'Loading Weight', 'format' => 'weight_mt', 'align' => 'right'],
                ['key' => 'unloading_weight_mt', 'label' => 'Unloading Weight', 'format' => 'weight_mt', 'align' => 'right'],
                ['key' => 'lr_rate', 'label' => 'LR Rate', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'lr_amount', 'label' => 'LR Amount', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'consignor_name', 'label' => 'Consignor', 'format' => 'text', 'align' => 'left'],
                ['key' => 'consignee_name', 'label' => 'Consignee', 'format' => 'text', 'align' => 'left'],
                ['key' => 'destination', 'label' => 'Destination', 'format' => 'text', 'align' => 'left'],
                ['key' => 'shortage', 'label' => 'Shortage Amount', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'damage', 'label' => 'Damage Amount', 'format' => 'amount', 'align' => 'right'],
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @param  Builder<LorryHire>  $query
     * @return Builder<LorryHire>
     */
    private function orderHiresByLrDateDesc(Builder $query): Builder
    {
        return $query
            ->orderByDesc(
                LorryReceipt::query()
                    ->select('lr_date')
                    ->whereColumn('lorry_receipts.id', 'lorry_hires.lorry_receipt_id')
                    ->limit(1),
            )
            ->orderByDesc(
                LorryReceipt::query()
                    ->select('lr_number')
                    ->whereColumn('lorry_receipts.id', 'lorry_hires.lorry_receipt_id')
                    ->limit(1),
            );
    }

    /**
     * @param  Collection<int, LorryHire>  $hires
     * @return Collection<int, LorryHire>
     */
    private function sortHiresByLrDateDesc(Collection $hires): Collection
    {
        return $hires->sort(function (LorryHire $a, LorryHire $b): int {
            $lrA = $a->lorryReceipt;
            $lrB = $b->lorryReceipt;
            $dateA = $lrA?->lr_date?->format('Y-m-d') ?? '';
            $dateB = $lrB?->lr_date?->format('Y-m-d') ?? '';

            if ($dateA !== $dateB) {
                return $dateB <=> $dateA;
            }

            return ((string) ($lrB?->lr_number ?? '')) <=> ((string) ($lrA?->lr_number ?? ''));
        })->values();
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
                $systemNo = (string) ($line->brokerInvoice->invoice_number ?? '');
                $manualNo = filled($line->brokerInvoice->manual_invoice_number)
                    ? (string) $line->brokerInvoice->manual_invoice_number
                    : '';
                if ($systemNo !== '' && $manualNo !== '') {
                    $label = $systemNo.' ('.$manualNo.')';
                } elseif ($manualNo !== '') {
                    $label = $manualNo;
                } elseif ($systemNo !== '') {
                    $label = $systemNo;
                } else {
                    $label = (string) $line->brokerInvoice->id;
                }
                $map[(string) $line->lorry_receipt_id] = $label;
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

    /**
     * Distt column: district/city only — strip trailing ", State" when State is shown separately.
     */
    private function districtOnlyLabel(string $value, string $state): string
    {
        $value = trim($value);
        if ($value === '' || $value === '—') {
            return '—';
        }

        if ($state !== '' && $state !== '—') {
            $suffix = ', '.$state;
            if (str_ends_with($value, $suffix)) {
                $stripped = trim(substr($value, 0, -strlen($suffix)));

                return $stripped !== '' ? $stripped : '—';
            }

            if (str_contains($value, ',')) {
                $parts = array_map(static fn (string $part): string => trim($part), explode(',', $value));
                $last = (string) array_pop($parts);
                if (strcasecmp($last, $state) === 0) {
                    $stripped = trim(implode(', ', $parts));

                    return $stripped !== '' ? $stripped : '—';
                }
            }
        }

        return $value;
    }

    private function csvCell(mixed $value, string $format): string
    {
        if ($value === null || $value === '') {
            return $format === 'amount' || $format === 'weight_mt' ? '' : '-';
        }

        return SpreadsheetFormulaSanitizer::neutralize((string) $value, preserveNumeric: true);
    }
}
