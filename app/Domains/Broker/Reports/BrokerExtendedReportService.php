<?php

namespace App\Domains\Broker\Reports;

use App\Domains\Broker\Enums\BrokerAdjustmentType;
use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Models\Branch;
use App\Models\BrokerInvoice;
use App\Models\Company;
use App\Models\LorryHire;
use App\Models\LorryReceipt;
use App\Models\LrEwayBill;
use App\Models\Party;
use App\Models\TransporterBookBalanceEntry;
use App\Models\TransporterVoucher;
use App\Models\Vehicle;
use App\Support\Database\CaseInsensitiveLike;
use App\Support\Presentation\FreightAmountPresentation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Extended operational reports aligned with TTC (consignor/consignee, invoice register,
 * profitability, party pending invoices, party ledger, e-way bill, pump, transporter master, bank/cash).
 */
final class BrokerExtendedReportService
{
    public function __construct(
        private readonly FreightAmountPresentation $freightPresentation = new FreightAmountPresentation,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array{
     *     report: string,
     *     title: string,
     *     description: string,
     *     summary: list<array{label: string, value: string, format: 'count'|'amount'|'weight_mt', tone: 'neutral'|'positive'|'negative'|'info'}>,
     *     columns: list<array{key: string, label: string, format: 'text'|'amount'|'weight_mt'|'percent'|'badge', align: 'left'|'right', link_key?: string}>,
     *     rows: list<array<string, mixed>>,
     *     party_bill?: array{invoice_options: array<int, array<string, mixed>>, selected_invoice_id: string, meta: array<string, mixed>|null},
     *     memo_copy?: array<string, mixed>,
     *     lr_copy?: array<string, mixed>
     * }
     */
    public function build(
        Company $company,
        Branch $branch,
        string $report,
        array $filters,
        bool $maySeeFreight,
    ): array {
        return match ($report) {
            'consignor_consignee' => $this->consignorConsigneeReport($company, $branch, $filters, $maySeeFreight),
            'invoice' => $this->invoiceRegisterReport($company, $branch, $filters, $maySeeFreight),
            'profitability' => $this->profitabilityReport($company, $branch, $filters, $maySeeFreight),
            'party_pending_invoice' => $this->partyPendingInvoiceReport($company, $branch, $filters, $maySeeFreight),
            'party_ledger' => $this->partyLedgerReport($company, $branch, $filters, $maySeeFreight),
            'eway_bill' => $this->ewayBillReport($company, $branch, $filters),
            'pump' => $this->pumpReport($company, $branch, $filters, $maySeeFreight),
            'transporter_master' => $this->transporterMasterReport($company, $branch, $filters),
            'bank' => $this->cashBankRegisterReport($company, $branch, $filters, $maySeeFreight, 'bank'),
            'cash' => $this->cashBankRegisterReport($company, $branch, $filters, $maySeeFreight, 'cash'),
            'lr_copy' => $this->lrCopyReport($company, $branch, $filters, $maySeeFreight),
            'memo_copy' => $this->memoCopyReport($company, $branch, $filters, $maySeeFreight),
            'party_bill' => $this->partyBillReport($company, $branch, $filters, $maySeeFreight),
            default => $this->consignorConsigneeReport($company, $branch, $filters, $maySeeFreight),
        };
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{report: string, title: string, description: string, summary: list<array{label: string, value: string, format: 'count'|'amount'|'weight_mt', tone: 'neutral'|'positive'|'negative'|'info'}>, columns: list<array{key: string, label: string, format: 'text'|'amount'|'weight_mt'|'percent'|'badge', align: 'left'|'right', link_key?: string}>, rows: list<array<string, mixed>>}
     */
    private function consignorConsigneeReport(
        Company $company,
        Branch $branch,
        array $filters,
        bool $maySeeFreight,
    ): array {
        $query = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('workflow_context', LrWorkflowContext::Broker->value)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->with(['consignor:id,name', 'consignee:id,name', 'goodsRows:id,lorry_receipt_id,charged_weight']);

        $this->applyDateRange($query, 'lr_date', $filters);

        if (filled($filters['consignor_id'] ?? null)) {
            $query->where('consignor_party_id', (string) $filters['consignor_id']);
        }

        if (filled($filters['consignee_id'] ?? null)) {
            $query->where('consignee_party_id', (string) $filters['consignee_id']);
        }

        if (filled($filters['customer_id'] ?? null)) {
            $query->where('billing_customer_party_id', (string) $filters['customer_id']);
        }

        if (filled($filters['transporter_id'] ?? null)) {
            $transporterId = (string) $filters['transporter_id'];
            $query->whereHas('lorryHire', fn (Builder $h) => $h->where('transporter_party_id', $transporterId));
        }

        if (filled($filters['vehicle_id'] ?? null)) {
            $query->where('vehicle_id', (string) $filters['vehicle_id']);
        }

        if (filled($filters['status'] ?? null)) {
            $query->where('status', (string) $filters['status']);
        }

        $customerFilter = $filters['customer_id'] ?? $filters['party_id'] ?? null;
        if (filled($customerFilter)) {
            $partyId = (string) $customerFilter;
            $query->where(function (Builder $q) use ($partyId): void {
                $q->where('consignor_party_id', $partyId)
                    ->orWhere('consignee_party_id', $partyId);
            });
        }

        if (filled($filters['search'] ?? null)) {
            $like = CaseInsensitiveLike::containsPattern((string) $filters['search']);
            $query->where(function (Builder $q) use ($like): void {
                $q->whereRaw('LOWER(lr_number) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(from_text, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(to_text, \'\')) LIKE ?', [$like])
                    ->orWhereHas('consignor', fn (Builder $p) => $p->whereRaw('LOWER(name) LIKE ?', [$like]))
                    ->orWhereHas('consignee', fn (Builder $p) => $p->whereRaw('LOWER(name) LIKE ?', [$like]));
            });
        }

        $receipts = $query->orderByDesc('lr_date')->orderByDesc('lr_number')->limit(500)->get();

        $totalWeight = 0.0;
        $totalFreight = 0.0;
        $rows = [];
        $sr = 0;

        foreach ($receipts as $lr) {
            $sr++;
            $weight = (float) $lr->goodsRows->sum('charged_weight');
            $freight = (float) ($lr->freight_total ?? 0);
            $rate = $weight > 0 ? $freight / ($weight / 1000) : 0.0;
            $totalWeight += $weight;
            $totalFreight += $freight;

            $rows[] = [
                'id' => $lr->id,
                'sr_no' => (string) $sr,
                'lr_date' => $lr->lr_date?->format('Y-m-d') ?: '—',
                'lr_number' => $lr->lr_number,
                'client_invoice_number' => $lr->client_invoice_number ?? '—',
                'vehicle' => $lr->vehicle->registration_number ?? '—',
                'weight_kg' => number_format($weight, 3, '.', ''),
                'lr_rate' => $this->presentMoney($rate, $maySeeFreight),
                'freight' => $this->presentMoney($freight, $maySeeFreight),
                'consignor' => $lr->consignor->name ?? '—',
                'consignee' => $lr->consignee->name ?? '—',
                'destination' => $lr->to_text ?? '—',
                'transporter' => $lr->lorryHire->transporter->name ?? '—',
                '_links' => [
                    'lr_number' => route('branch.lorry-receipts.show', [$lr], absolute: false),
                ],
            ];
        }

        return [
            'report' => 'consignor_consignee',
            'title' => 'Consignor / Consignee Report',
            'description' => 'Bilty register filtered by Consignor or Consignee with route, weight, and freight.',
            'summary' => [
                ['label' => 'Bilties', 'value' => (string) count($rows), 'format' => 'count', 'tone' => 'neutral'],
                ['label' => 'Total Weight', 'value' => number_format($totalWeight, 3, '.', ''), 'format' => 'weight_mt', 'tone' => 'info'],
                ['label' => 'Total Freight', 'value' => $this->presentMoney($totalFreight, $maySeeFreight), 'format' => 'amount', 'tone' => 'positive'],
            ],
            'columns' => [
                ['key' => 'sr_no', 'label' => 'Sr No', 'format' => 'text', 'align' => 'left'],
                ['key' => 'lr_date', 'label' => 'Date', 'format' => 'text', 'align' => 'left'],
                ['key' => 'lr_number', 'label' => 'LR No', 'format' => 'text', 'align' => 'left', 'link_key' => 'lr_number'],
                ['key' => 'client_invoice_number', 'label' => 'Inv No of Factory', 'format' => 'text', 'align' => 'left'],
                ['key' => 'vehicle', 'label' => 'Truck No', 'format' => 'text', 'align' => 'left'],
                ['key' => 'weight_kg', 'label' => 'Weight', 'format' => 'weight_mt', 'align' => 'right'],
                ['key' => 'lr_rate', 'label' => 'LR Rate', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'freight', 'label' => 'LR Amt', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'consignor', 'label' => 'Consignor Name', 'format' => 'text', 'align' => 'left'],
                ['key' => 'consignee', 'label' => 'Consignee Name', 'format' => 'text', 'align' => 'left'],
                ['key' => 'destination', 'label' => 'Destination', 'format' => 'text', 'align' => 'left'],
                ['key' => 'transporter', 'label' => 'Transport/ Truck Owner Name', 'format' => 'text', 'align' => 'left'],
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{report: string, title: string, description: string, summary: list<array{label: string, value: string, format: 'count'|'amount'|'weight_mt', tone: 'neutral'|'positive'|'negative'|'info'}>, columns: list<array{key: string, label: string, format: 'text'|'amount'|'weight_mt'|'percent'|'badge', align: 'left'|'right', link_key?: string}>, rows: list<array<string, mixed>>}
     */
    private function invoiceRegisterReport(
        Company $company,
        Branch $branch,
        array $filters,
        bool $maySeeFreight,
    ): array {
        $query = BrokerInvoice::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->with(['billingCustomer:id,name,gstin,state']);

        $this->applyDateRange($query, 'invoice_date', $filters);

        if (filled($filters['consignor_id'] ?? null)) {
            $query->where('consignor_party_id', (string) $filters['consignor_id']);
        }

        if (filled($filters['consignee_id'] ?? null)) {
            $query->where('consignee_party_id', (string) $filters['consignee_id']);
        }

        if (filled($filters['customer_id'] ?? null)) {
            $query->where('billing_customer_party_id', (string) $filters['customer_id']);
        }

        if (filled($filters['transporter_id'] ?? null)) {
            $transporterId = (string) $filters['transporter_id'];
            $query->whereHas('lorryHire', fn (Builder $h) => $h->where('transporter_party_id', $transporterId));
        }

        if (filled($filters['vehicle_id'] ?? null)) {
            $query->where('vehicle_id', (string) $filters['vehicle_id']);
        }

        if (filled($filters['status'] ?? null)) {
            $query->where('status', (string) $filters['status']);
        }

        if (filled($filters['party_id'] ?? null)) {
            $query->where('billing_customer_party_id', (string) $filters['party_id']);
        }

        if (filled($filters['status'] ?? null)) {
            $status = (string) $filters['status'];
            $query->where(function (Builder $q) use ($status): void {
                $q->where('payment_status', $status)->orWhere('status', $status);
            });
        }

        if (filled($filters['search'] ?? null)) {
            $like = CaseInsensitiveLike::containsPattern((string) $filters['search']);
            $query->where(function (Builder $q) use ($like): void {
                $q->whereRaw('LOWER(invoice_number) LIKE ?', [$like])
                    ->orWhereHas('billingCustomer', fn (Builder $p) => $p->whereRaw('LOWER(name) LIKE ?', [$like]));
            });
        }

        $invoices = $query->orderByDesc('invoice_date')->orderByDesc('invoice_number')->limit(500)->get();

        $totalBilled = 0.0;
        $totalReceived = 0.0;
        $totalBalance = 0.0;
        $rows = [];
        $sr = 0;

        foreach ($invoices as $inv) {
            $sr++;
            $total = (float) ($inv->invoice_total ?? 0);
            $received = (float) ($inv->amount_received ?? 0);
            $balance = (float) ($inv->balance_due ?? 0);
            $totalBilled += $total;
            $totalReceived += $received;
            $totalBalance += $balance;
            $snapshot = is_array($inv->gst_rate_snapshot) ? $inv->gst_rate_snapshot : [];
            $taxLiability = (string) ($snapshot['tax_liability'] ?? 'fcm');
            $gstRate = (string) ($snapshot['rate_percent'] ?? '0');

            $rows[] = [
                'id' => $inv->id,
                'sr_no' => (string) $sr,
                'gstin' => $inv->billingCustomer->gstin ?? '—',
                'customer' => $inv->billingCustomer->name ?? '—',
                'invoice_number' => $inv->invoice_number,
                'invoice_date' => $inv->invoice_date?->format('Y-m-d') ?: '—',
                'invoice_total' => $this->presentMoney($total, $maySeeFreight),
                'place_of_supply' => $inv->getAttribute('place_of_supply') ?: ($inv->billingCustomer?->state ?: ($branch->state ?? '—')),
                'reverse_charge' => $taxLiability === 'rcm' ? 'Y' : 'N',
                'applicable_percent' => $gstRate,
                'invoice_type' => 'Regular',
                'rate' => '5.00',
                'taxable_total' => $this->presentMoney((float) ($inv->taxable_total ?? 0), $maySeeFreight),
                '_links' => [
                    'invoice_number' => route('branch.broker.invoices.show', [$inv], absolute: false),
                ],
            ];
        }

        return [
            'report' => 'invoice',
            'title' => 'Invoice Register',
            'description' => 'Complete customer invoice register with GSTIN, place of supply, tax rate, and taxable value.',
            'summary' => [
                ['label' => 'Invoices', 'value' => (string) count($rows), 'format' => 'count', 'tone' => 'neutral'],
                ['label' => 'Total Billed', 'value' => $this->presentMoney($totalBilled, $maySeeFreight), 'format' => 'amount', 'tone' => 'info'],
                ['label' => 'Total Received', 'value' => $this->presentMoney($totalReceived, $maySeeFreight), 'format' => 'amount', 'tone' => 'positive'],
                ['label' => 'Balance Due', 'value' => $this->presentMoney($totalBalance, $maySeeFreight), 'format' => 'amount', 'tone' => $totalBalance > 0 ? 'negative' : 'neutral'],
            ],
            'columns' => [
                ['key' => 'sr_no', 'label' => 'Sr No', 'format' => 'text', 'align' => 'left'],
                ['key' => 'gstin', 'label' => 'GSTIN/UIN of Recipient', 'format' => 'text', 'align' => 'left'],
                ['key' => 'customer', 'label' => 'Receiver', 'format' => 'text', 'align' => 'left'],
                ['key' => 'invoice_number', 'label' => 'Invoice Number', 'format' => 'text', 'align' => 'left', 'link_key' => 'invoice_number'],
                ['key' => 'invoice_date', 'label' => 'Invoice Date', 'format' => 'text', 'align' => 'left'],
                ['key' => 'invoice_total', 'label' => 'Invoice Value', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'place_of_supply', 'label' => 'Place of Supply', 'format' => 'text', 'align' => 'left'],
                ['key' => 'reverse_charge', 'label' => 'Reverse Charge', 'format' => 'text', 'align' => 'left'],
                ['key' => 'applicable_percent', 'label' => 'Applicable % of Tax', 'format' => 'percent', 'align' => 'right'],
                ['key' => 'invoice_type', 'label' => 'Invoice Type', 'format' => 'text', 'align' => 'left'],
                ['key' => 'rate', 'label' => 'Rate', 'format' => 'text', 'align' => 'right'],
                ['key' => 'taxable_total', 'label' => 'Taxable Value', 'format' => 'amount', 'align' => 'right'],
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{report: string, title: string, description: string, summary: list<array{label: string, value: string, format: 'count'|'amount'|'weight_mt', tone: 'neutral'|'positive'|'negative'|'info'}>, columns: list<array{key: string, label: string, format: 'text'|'amount'|'weight_mt'|'percent'|'badge', align: 'left'|'right', link_key?: string}>, rows: list<array<string, mixed>>}
     */
    private function profitabilityReport(
        Company $company,
        Branch $branch,
        array $filters,
        bool $maySeeFreight,
    ): array {
        $query = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('workflow_context', LrWorkflowContext::Broker->value)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->with([
                'billingCustomer:id,name',
                'branch:id,name',
                'vehicle:id,registration_number',
                'lorryHire' => fn ($q) => $q->whereNull('deleted_at')->with('transporter:id,name'),
            ]);

        $this->applyDateRange($query, 'lr_date', $filters);

        if (filled($filters['consignor_id'] ?? null)) {
            $query->where('consignor_party_id', (string) $filters['consignor_id']);
        }

        if (filled($filters['consignee_id'] ?? null)) {
            $query->where('consignee_party_id', (string) $filters['consignee_id']);
        }

        if (filled($filters['customer_id'] ?? null)) {
            $query->where('billing_customer_party_id', (string) $filters['customer_id']);
        }

        if (filled($filters['transporter_id'] ?? null)) {
            $transporterId = (string) $filters['transporter_id'];
            $query->whereHas('lorryHire', fn (Builder $h) => $h->where('transporter_party_id', $transporterId));
        }

        if (filled($filters['vehicle_id'] ?? null)) {
            $query->where('vehicle_id', (string) $filters['vehicle_id']);
        }

        if (filled($filters['status'] ?? null)) {
            $query->where('status', (string) $filters['status']);
        }

        $customerFilter = $filters['customer_id'] ?? $filters['party_id'] ?? null;
        if (filled($customerFilter)) {
            $partyId = (string) $customerFilter;
            $query->where(function (Builder $q) use ($partyId): void {
                $q->where('billing_customer_party_id', $partyId)
                    ->orWhereHas('lorryHire', fn (Builder $h) => $h->where('transporter_party_id', $partyId));
            });
        }

        if (filled($filters['search'] ?? null)) {
            $like = CaseInsensitiveLike::containsPattern((string) $filters['search']);
            $query->where(function (Builder $q) use ($like): void {
                $q->whereRaw('LOWER(lr_number) LIKE ?', [$like])
                    ->orWhereHas('vehicle', fn (Builder $v) => $v->whereRaw('LOWER(registration_number) LIKE ?', [$like]))
                    ->orWhereHas('billingCustomer', fn (Builder $p) => $p->whereRaw('LOWER(name) LIKE ?', [$like]));
            });
        }

        $receipts = $query->orderByDesc('lr_date')->orderByDesc('lr_number')->limit(500)->get();

        $totalRevenue = 0.0;
        $totalHire = 0.0;
        $rows = [];

        foreach ($receipts as $lr) {
            /** @var LorryHire|null $hire */
            $hire = $lr->lorryHire;
            $revenue = (float) ($lr->freight_total ?? 0);
            $hireCost = (float) ($hire->freight_total ?? 0);
            $profit = $revenue - $hireCost;
            $profitLoss = (string) ($filters['profit_loss'] ?? '');
            if ($profitLoss === 'profit' && $profit < 0) {
                continue;
            }
            if ($profitLoss === 'loss' && $profit >= 0) {
                continue;
            }
            $margin = $revenue > 0 ? ($profit / $revenue) * 100 : 0.0;

            $totalRevenue += $revenue;
            $totalHire += $hireCost;

            $rows[] = [
                'id' => $lr->id,
                'lr_number' => $lr->lr_number,
                'lr_date' => $lr->lr_date?->format('Y-m-d') ?: '—',
                'branch' => $lr->branch->name ?? '—',
                'customer' => $lr->billingCustomer->name ?? '—',
                'transporter' => $hire->transporter->name ?? '—',
                'vehicle' => $lr->vehicle->registration_number ?? '—',
                'revenue' => $this->presentMoney($revenue, $maySeeFreight),
                'hire_cost' => $this->presentMoney($hireCost, $maySeeFreight),
                'profit' => $this->presentMoney($profit, $maySeeFreight),
                'margin' => $maySeeFreight ? number_format($margin, 2, '.', '') : '—',
                'status' => $lr->status->value,
                '_links' => [
                    'lr_number' => route('branch.lorry-receipts.show', [$lr], absolute: false),
                ],
            ];
        }

        $netProfit = $totalRevenue - $totalHire;

        return [
            'report' => 'profitability',
            'title' => 'Trip / Bilty Profitability',
            'description' => 'Customer freight revenue compared against lorry hire cost and net margin per bilty.',
            'summary' => [
                ['label' => 'Total Revenue', 'value' => $this->presentMoney($totalRevenue, $maySeeFreight), 'format' => 'amount', 'tone' => 'info'],
                ['label' => 'Total Cost', 'value' => $this->presentMoney($totalHire, $maySeeFreight), 'format' => 'amount', 'tone' => 'neutral'],
                ['label' => 'Total Profit', 'value' => $this->presentMoney($netProfit, $maySeeFreight), 'format' => 'amount', 'tone' => $netProfit >= 0 ? 'positive' : 'negative'],
                ['label' => 'Margin', 'value' => $maySeeFreight && $totalRevenue > 0 ? number_format(($netProfit / $totalRevenue) * 100, 2, '.', '').'%' : '0.00%', 'format' => 'count', 'tone' => 'neutral'],
            ],
            'columns' => [
                ['key' => 'lr_number', 'label' => 'LR / Bilty', 'format' => 'text', 'align' => 'left', 'link_key' => 'lr_number'],
                ['key' => 'lr_date', 'label' => 'Date', 'format' => 'text', 'align' => 'left'],
                ['key' => 'branch', 'label' => 'Branch', 'format' => 'text', 'align' => 'left'],
                ['key' => 'customer', 'label' => 'Customer', 'format' => 'text', 'align' => 'left'],
                ['key' => 'transporter', 'label' => 'Transporter', 'format' => 'text', 'align' => 'left'],
                ['key' => 'vehicle', 'label' => 'Vehicle', 'format' => 'text', 'align' => 'left'],
                ['key' => 'revenue', 'label' => 'Revenue', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'hire_cost', 'label' => 'Cost', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'profit', 'label' => 'Profit', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'margin', 'label' => 'Margin %', 'format' => 'percent', 'align' => 'right'],
                ['key' => 'status', 'label' => 'Status', 'format' => 'badge', 'align' => 'left'],
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{report: string, title: string, description: string, summary: list<array{label: string, value: string, format: 'count'|'amount'|'weight_mt', tone: 'neutral'|'positive'|'negative'|'info'}>, columns: list<array{key: string, label: string, format: 'text'|'amount'|'weight_mt'|'percent'|'badge', align: 'left'|'right', link_key?: string}>, rows: list<array<string, mixed>>}
     */
    private function partyPendingInvoiceReport(
        Company $company,
        Branch $branch,
        array $filters,
        bool $maySeeFreight,
    ): array {
        $query = BrokerInvoice::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->where('status', '!=', BrokerInvoiceStatus::Cancelled->value)
            ->where('balance_due', '>', 0)
            ->whereHas('lines.lorryReceipt', fn (Builder $q): Builder => $q->whereIn('workflow_context', [LrWorkflowContext::Broker->value, LrWorkflowContext::OwnFleet->value]))
            ->with(['billingCustomer:id,name,gstin,state']);

        $this->applyDateRange($query, 'invoice_date', $filters);

        if (filled($filters['consignor_id'] ?? null)) {
            $query->where('consignor_party_id', (string) $filters['consignor_id']);
        }

        if (filled($filters['consignee_id'] ?? null)) {
            $query->where('consignee_party_id', (string) $filters['consignee_id']);
        }

        if (filled($filters['customer_id'] ?? null)) {
            $query->where('billing_customer_party_id', (string) $filters['customer_id']);
        }

        if (filled($filters['transporter_id'] ?? null)) {
            $transporterId = (string) $filters['transporter_id'];
            $query->whereHas('lorryHire', fn (Builder $h) => $h->where('transporter_party_id', $transporterId));
        }

        if (filled($filters['vehicle_id'] ?? null)) {
            $query->where('vehicle_id', (string) $filters['vehicle_id']);
        }

        if (filled($filters['status'] ?? null)) {
            $query->where('status', (string) $filters['status']);
        }

        if (filled($filters['party_id'] ?? null)) {
            $query->where('billing_customer_party_id', (string) $filters['party_id']);
        }

        if (filled($filters['search'] ?? null)) {
            $like = CaseInsensitiveLike::containsPattern((string) $filters['search']);
            $query->whereHas('billingCustomer', fn (Builder $p) => $p->whereRaw('LOWER(name) LIKE ?', [$like]));
        }

        $invoices = $query->orderBy('due_date')->get();

        /** @var Collection<string, Collection<int, BrokerInvoice>> $grouped */
        $grouped = $invoices->groupBy('billing_customer_party_id');

        $totalBilled = 0.0;
        $totalPaid = 0.0;
        $totalBalance = 0.0;
        $rows = [];

        foreach ($grouped as $partyId => $partyInvoices) {
            $billed = (float) $partyInvoices->sum('invoice_total');
            $received = (float) $partyInvoices->sum('amount_received');
            $balance = (float) $partyInvoices->sum('balance_due');

            $totalBilled += $billed;
            $totalPaid += $received;
            $totalBalance += $balance;

            $rows[] = [
                'id' => (string) $partyId,
                'customer' => $partyInvoices->first()->billingCustomer->name ?? 'Unknown Party',
                'pending_count' => (string) $partyInvoices->count(),
                'billed_total' => $this->presentMoney($billed, $maySeeFreight),
                'received_total' => $this->presentMoney($received, $maySeeFreight),
                'balance_due' => $this->presentMoney($balance, $maySeeFreight),
            ];
        }

        usort($rows, fn (array $a, array $b): int => strcmp((string) $a['customer'], (string) $b['customer']));

        return [
            'report' => 'party_pending_invoice',
            'title' => 'Party Pending Invoice',
            'description' => 'Party-wise pending and partial invoices with amount to collect, paid amount, and pending amount.',
            'summary' => [
                ['label' => 'Parties', 'value' => (string) count($rows), 'format' => 'count', 'tone' => 'neutral'],
                ['label' => 'Total to Collect', 'value' => $this->presentMoney($totalBilled, $maySeeFreight), 'format' => 'amount', 'tone' => 'info'],
                ['label' => 'Total Paid', 'value' => $this->presentMoney($totalPaid, $maySeeFreight), 'format' => 'amount', 'tone' => 'positive'],
                ['label' => 'Total Pending', 'value' => $this->presentMoney($totalBalance, $maySeeFreight), 'format' => 'amount', 'tone' => $totalBalance > 0 ? 'negative' : 'positive'],
            ],
            'columns' => [
                ['key' => 'customer', 'label' => 'Party Name', 'format' => 'text', 'align' => 'left'],
                ['key' => 'pending_count', 'label' => 'Pending Invoices', 'format' => 'text', 'align' => 'right'],
                ['key' => 'billed_total', 'label' => 'Amount to Collect', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'received_total', 'label' => 'Paid Amount', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'balance_due', 'label' => 'Pending Amount', 'format' => 'amount', 'align' => 'right'],
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{report: string, title: string, description: string, summary: list<array{label: string, value: string, format: 'count'|'amount'|'weight_mt', tone: 'neutral'|'positive'|'negative'|'info'}>, columns: list<array{key: string, label: string, format: 'text'|'amount'|'weight_mt'|'percent'|'badge', align: 'left'|'right', link_key?: string}>, rows: list<array<string, mixed>>}
     */
    private function partyLedgerReport(
        Company $company,
        Branch $branch,
        array $filters,
        bool $maySeeFreight,
    ): array {
        $query = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('workflow_context', LrWorkflowContext::Broker->value)
            ->whereNull('deleted_at')
            ->whereHas('brokerInvoiceLines', fn (Builder $q): Builder => $q->whereNull('deleted_at')
                ->whereHas('brokerInvoice', fn (Builder $inv): Builder => $inv->whereNull('deleted_at')->where('status', '!=', BrokerInvoiceStatus::Cancelled->value)))
            ->with([
                'vehicle:id,registration_number',
                'goodsRows:id,lorry_receipt_id,freight_rate',
                'brokerInvoiceLines' => fn ($q) => $q->whereNull('deleted_at')
                    ->whereHas('brokerInvoice', fn (Builder $inv): Builder => $inv->whereNull('deleted_at')->where('status', '!=', BrokerInvoiceStatus::Cancelled->value))
                    ->with('brokerInvoice'),
            ]);

        $this->applyDateRange($query, 'lr_date', $filters);

        $customerFilter = $filters['customer_id'] ?? $filters['party_id'] ?? null;
        if (filled($customerFilter)) {
            $partyId = (string) $customerFilter;
            $query->where(function (Builder $q) use ($partyId): void {
                $q->where('billing_customer_party_id', $partyId)
                    ->orWhere('consignor_party_id', $partyId)
                    ->orWhere('consignee_party_id', $partyId);
            });
        }

        if (filled($filters['search'] ?? null)) {
            $like = CaseInsensitiveLike::containsPattern((string) $filters['search']);
            $query->where(function (Builder $q) use ($like): void {
                $q->whereRaw('LOWER(lr_number) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(to_text, \'\')) LIKE ?', [$like])
                    ->orWhereHas('vehicle', fn (Builder $v) => $v->whereRaw('LOWER(registration_number) LIKE ?', [$like]));
            });
        }

        $receipts = $query->orderByDesc('lr_date')->orderByDesc('lr_number')->limit(500)->get();

        $totalLrAmt = 0.0;
        $totalBillAmt = 0.0;
        $totalDueAmt = 0.0;
        $rows = [];
        $sr = 0;

        foreach ($receipts as $lr) {
            $sr++;
            $firstGoods = $lr->goodsRows->first();
            $rate = (float) ($firstGoods !== null ? $firstGoods->freight_rate : 0);
            $lrAmt = (float) ($lr->freight_total ?? 0);
            $invoice = $lr->brokerInvoiceLines->first()?->brokerInvoice;
            $billAmt = (float) ($invoice !== null ? ($invoice->invoice_total ?? 0) : 0);
            $dueAmt = (float) ($invoice !== null ? ($invoice->balance_due ?? 0) : 0);
            $paymentStatus = $invoice !== null ? $invoice->payment_status->value : 'unbilled';

            $totalLrAmt += $lrAmt;
            $totalBillAmt += $billAmt;
            $totalDueAmt += $dueAmt;

            $rows[] = [
                'id' => $lr->id,
                'sr_no' => (string) $sr,
                'lr_date' => $lr->lr_date?->format('d-m-Y') ?: '—',
                'lr_number' => $lr->lr_number,
                'truck_no' => $lr->vehicle->registration_number ?? '—',
                'destination' => $lr->to_text ?? '—',
                'lr_rate' => $this->presentMoney($rate, $maySeeFreight),
                'lr_amt' => $this->presentMoney($lrAmt, $maySeeFreight),
                'bill_no' => $invoice?->invoice_number ?: '—',
                'bill_date' => $invoice?->invoice_date?->format('d-m-Y') ?: '—',
                'bill_amount' => $this->presentMoney($billAmt, $maySeeFreight),
                'due_amount' => $this->presentMoney($dueAmt, $maySeeFreight),
                'payment_status' => $paymentStatus,
                '_links' => array_filter([
                    'lr_number' => route('branch.lorry-receipts.show', [$lr], absolute: false),
                    'bill_no' => $invoice !== null ? route('branch.broker.invoices.show', [$invoice], absolute: false) : null,
                ]),
            ];
        }

        return [
            'report' => 'party_ledger',
            'title' => 'Party Ledger',
            'description' => 'Broker bilty-wise party ledger with LR amount, invoice number, bill amount, due amount, and payment status.',
            'summary' => [
                ['label' => 'Bilties', 'value' => (string) count($rows), 'format' => 'count', 'tone' => 'neutral'],
                ['label' => 'Total LR Amt', 'value' => $this->presentMoney($totalLrAmt, $maySeeFreight), 'format' => 'amount', 'tone' => 'info'],
                ['label' => 'Total Bill Amt', 'value' => $this->presentMoney($totalBillAmt, $maySeeFreight), 'format' => 'amount', 'tone' => 'positive'],
                ['label' => 'Total Due Amt', 'value' => $this->presentMoney($totalDueAmt, $maySeeFreight), 'format' => 'amount', 'tone' => $totalDueAmt > 0 ? 'negative' : 'positive'],
            ],
            'columns' => [
                ['key' => 'sr_no', 'label' => 'Sr No', 'format' => 'text', 'align' => 'left'],
                ['key' => 'lr_date', 'label' => 'Date', 'format' => 'text', 'align' => 'left'],
                ['key' => 'lr_number', 'label' => 'LR Number', 'format' => 'text', 'align' => 'left', 'link_key' => 'lr_number'],
                ['key' => 'truck_no', 'label' => 'Truck No', 'format' => 'text', 'align' => 'left'],
                ['key' => 'destination', 'label' => 'Disptach (Destination)', 'format' => 'text', 'align' => 'left'],
                ['key' => 'lr_rate', 'label' => 'LR Rate', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'lr_amt', 'label' => 'LR Amt', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'bill_no', 'label' => 'Bill no', 'format' => 'text', 'align' => 'left', 'link_key' => 'bill_no'],
                ['key' => 'bill_date', 'label' => 'Bill Date', 'format' => 'text', 'align' => 'left'],
                ['key' => 'bill_amount', 'label' => 'Amount', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'due_amount', 'label' => 'Due Amount', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'payment_status', 'label' => 'Payment Status', 'format' => 'badge', 'align' => 'left'],
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{report: string, title: string, description: string, summary: list<array{label: string, value: string, format: 'count'|'amount'|'weight_mt', tone: 'neutral'|'positive'|'negative'|'info'}>, columns: list<array{key: string, label: string, format: 'text'|'amount'|'weight_mt'|'percent'|'badge', align: 'left'|'right', link_key?: string}>, rows: list<array<string, mixed>>}
     */
    private function ewayBillReport(Company $company, Branch $branch, array $filters): array
    {
        $query = LrEwayBill::query()
            ->whereHas('lorryReceipt', function (Builder $q) use ($company, $branch, $filters): void {
                $q->where('company_id', $company->id)
                    ->whereIn('workflow_context', [LrWorkflowContext::Broker->value, LrWorkflowContext::OwnFleet->value])
                    ->where('branch_id', $branch->id)
                    ->whereNull('deleted_at');
                $this->applyDateRange($q, 'lr_date', $filters);
                if (filled($filters['consignor_id'] ?? null)) {
                    $q->where('consignor_party_id', (string) $filters['consignor_id']);
                }

                if (filled($filters['consignee_id'] ?? null)) {
                    $q->where('consignee_party_id', (string) $filters['consignee_id']);
                }

                if (filled($filters['customer_id'] ?? null)) {
                    $q->where('billing_customer_party_id', (string) $filters['customer_id']);
                }

                if (filled($filters['transporter_id'] ?? null)) {
                    $transporterId = (string) $filters['transporter_id'];
                    $q->whereHas('lorryHire', fn (Builder $h) => $h->where('transporter_party_id', $transporterId));
                }

                if (filled($filters['vehicle_id'] ?? null)) {
                    $q->where('vehicle_id', (string) $filters['vehicle_id']);
                }

                if (filled($filters['status'] ?? null)) {
                    $q->where('status', (string) $filters['status']);
                }

                if (filled($filters['party_id'] ?? null)) {
                    $partyId = (string) $filters['party_id'];
                    $q->where(fn (Builder $p) => $p->where('consignor_party_id', $partyId)->orWhere('consignee_party_id', $partyId));
                }
            })
            ->with([
                'lorryReceipt.consignor:id,name',
                'lorryReceipt.consignee:id,name',
                'lorryReceipt.vehicle:id,registration_number',
                'lorryReceipt.goodsRows:id,lorry_receipt_id,charged_weight,freight_rate',
                'lorryReceipt.lorryHire.transporter:id,name,contact_number',
            ]);

        if (filled($filters['search'] ?? null)) {
            $like = CaseInsensitiveLike::containsPattern((string) $filters['search']);
            $query->where(function (Builder $q) use ($like): void {
                $q->whereRaw('LOWER(ewb_number) LIKE ?', [$like])
                    ->orWhereHas('lorryReceipt', fn (Builder $lr) => $lr->whereRaw('LOWER(lr_number) LIKE ?', [$like]));
            });
        }

        $bills = $query->orderBy('valid_until')->limit(500)->get();
        $today = now('Asia/Kolkata')->toDateString();
        $expiredCount = 0;
        $rows = [];
        $sr = 0;

        foreach ($bills as $bill) {
            $sr++;
            $validUntil = $bill->valid_until?->format('Y-m-d');
            $isExpired = $validUntil !== null && $validUntil < $today;
            if ($isExpired) {
                $expiredCount++;
            }

            $lr = $bill->lorryReceipt;
            $weightKg = $lr !== null ? (float) $lr->goodsRows->sum('charged_weight') : 0.0;
            $rate = $lr !== null ? (float) (($g = $lr->goodsRows->first()) !== null ? $g->freight_rate : 0) : 0.0;
            $amount = $lr !== null ? (float) ($lr->freight_total ?? 0) : 0.0;
            $transporter = $lr?->lorryHire?->transporter;

            $rows[] = [
                'id' => $bill->id,
                'sr_no' => (string) $sr,
                'lr_number' => $lr?->lr_number ?: '—',
                'gr_date' => $lr?->lr_date?->format('d-m-Y') ?: '—',
                'vehicle' => $lr?->vehicle?->registration_number ?: '—',
                'weight_kg' => number_format($weightKg, 3, '.', ''),
                'lr_rate' => $this->presentMoney($rate, true),
                'lr_amount' => $this->presentMoney($amount, true),
                'consignor' => $lr?->consignor?->name ?: '—',
                'consignee' => $lr?->consignee?->name ?: '—',
                'destination' => $lr?->to_text ?: '—',
                'ewb_number' => $bill->ewb_number,
                'valid_until' => $validUntil ?? '—',
                'transporter_name' => $transporter?->name ?: '—',
                'transporter_mobile' => $transporter?->contact_number ?: '—',
                '_links' => $lr ? ['lr_number' => route('branch.lorry-receipts.show', [$lr], absolute: false)] : [],
            ];
        }

        return [
            'report' => 'eway_bill',
            'title' => 'E-Way Bill Report',
            'description' => 'Active and expired E-Way bills linked to broker bilties with validity dates.',
            'summary' => [
                ['label' => 'E-Way Bills', 'value' => (string) count($rows), 'format' => 'count', 'tone' => 'neutral'],
                ['label' => 'Expired', 'value' => (string) $expiredCount, 'format' => 'count', 'tone' => $expiredCount > 0 ? 'negative' : 'positive'],
            ],
            'columns' => [
                ['key' => 'sr_no', 'label' => 'Sr No', 'format' => 'text', 'align' => 'left'],
                ['key' => 'lr_number', 'label' => 'LR No', 'format' => 'text', 'align' => 'left', 'link_key' => 'lr_number'],
                ['key' => 'gr_date', 'label' => 'GR Date', 'format' => 'text', 'align' => 'left'],
                ['key' => 'vehicle', 'label' => 'Truck No', 'format' => 'text', 'align' => 'left'],
                ['key' => 'weight_kg', 'label' => 'Weight', 'format' => 'weight_mt', 'align' => 'right'],
                ['key' => 'lr_rate', 'label' => 'LR Rate', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'lr_amount', 'label' => 'LR Amount', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'consignor', 'label' => 'Consignor', 'format' => 'text', 'align' => 'left'],
                ['key' => 'consignee', 'label' => 'Consignee', 'format' => 'text', 'align' => 'left'],
                ['key' => 'destination', 'label' => 'Destination', 'format' => 'text', 'align' => 'left'],
                ['key' => 'ewb_number', 'label' => 'Eway Bill No.', 'format' => 'text', 'align' => 'left'],
                ['key' => 'valid_until', 'label' => 'Eway Bill Expiry Date', 'format' => 'text', 'align' => 'left'],
                ['key' => 'transporter_name', 'label' => 'Transporter/Truck Owner Name', 'format' => 'text', 'align' => 'left'],
                ['key' => 'transporter_mobile', 'label' => 'Transporter/Truck Owner Mobile No.', 'format' => 'text', 'align' => 'left'],
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{report: string, title: string, description: string, summary: list<array{label: string, value: string, format: 'count'|'amount'|'weight_mt', tone: 'neutral'|'positive'|'negative'|'info'}>, columns: list<array{key: string, label: string, format: 'text'|'amount'|'weight_mt'|'percent'|'badge', align: 'left'|'right', link_key?: string}>, rows: list<array<string, mixed>>}
     */
    private function pumpReport(Company $company, Branch $branch, array $filters, bool $maySeeFreight): array
    {
        $query = TransporterVoucher::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->where('payment_mode', VoucherPaymentMode::PaidToPump->value)
            ->whereHas('lorryHire.lorryReceipt', fn (Builder $q): Builder => $q->where('workflow_context', LrWorkflowContext::Broker->value))
            ->with(['pumpVendor:id,name', 'transporter:id,name', 'lorryHire.lorryReceipt.vehicle:id,registration_number']);

        $this->applyDateRange($query, 'voucher_date', $filters);

        if (filled($filters['consignor_id'] ?? null)) {
            $query->where('consignor_party_id', (string) $filters['consignor_id']);
        }

        if (filled($filters['consignee_id'] ?? null)) {
            $query->where('consignee_party_id', (string) $filters['consignee_id']);
        }

        if (filled($filters['customer_id'] ?? null)) {
            $query->where('billing_customer_party_id', (string) $filters['customer_id']);
        }

        if (filled($filters['transporter_id'] ?? null)) {
            $transporterId = (string) $filters['transporter_id'];
            $query->whereHas('lorryHire', fn (Builder $h) => $h->where('transporter_party_id', $transporterId));
        }

        if (filled($filters['vehicle_id'] ?? null)) {
            $query->where('vehicle_id', (string) $filters['vehicle_id']);
        }

        if (filled($filters['status'] ?? null)) {
            $query->where('status', (string) $filters['status']);
        }

        $customerFilter = $filters['customer_id'] ?? $filters['party_id'] ?? null;
        if (filled($customerFilter)) {
            $partyId = (string) $customerFilter;
            $query->where(fn (Builder $q) => $q->where('pump_vendor_party_id', $partyId)->orWhere('transporter_party_id', $partyId));
        }

        if (filled($filters['search'] ?? null)) {
            $like = CaseInsensitiveLike::containsPattern((string) $filters['search']);
            $query->where(function (Builder $q) use ($like): void {
                $q->whereRaw('LOWER(voucher_number) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(pump_reference, \'\')) LIKE ?', [$like])
                    ->orWhereHas('pumpVendor', fn (Builder $p) => $p->whereRaw('LOWER(name) LIKE ?', [$like]));
            });
        }

        $vouchers = $query
            ->orderByDesc(
                LorryReceipt::query()
                    ->select('lr_date')
                    ->join('lorry_hires', 'lorry_hires.lorry_receipt_id', '=', 'lorry_receipts.id')
                    ->whereColumn('lorry_hires.id', 'transporter_vouchers.lorry_hire_id')
                    ->limit(1),
            )
            ->orderByDesc('voucher_date')
            ->orderByDesc('voucher_number')
            ->limit(500)
            ->get();
        $totalAmount = 0.0;
        $rows = [];
        $sr = 0;

        foreach ($vouchers as $v) {
            $sr++;
            $amt = (float) ($v->amount ?? 0);
            $totalAmount += $amt;
            $lr = $v->lorryHire?->lorryReceipt;
            $rows[] = [
                'id' => $v->id,
                'sr_no' => (string) $sr,
                'lr_number' => $lr?->lr_number ?: $v->voucher_number,
                'voucher_date' => $v->voucher_date?->format('d-m-Y') ?: '—',
                'truck_no' => $lr?->vehicle?->registration_number ?: '—',
                'destination' => $lr?->to_text ?: '—',
                'amount' => $this->presentMoney($amt, $maySeeFreight),
                'status' => $v->status->value,
                '_links' => $lr !== null ? ['lr_number' => route('branch.lorry-receipts.show', [$lr], absolute: false)] : [],
            ];
        }

        return [
            'report' => 'pump',
            'title' => 'Pump Transaction Report',
            'description' => 'Fuel advances and pump-paid transporter vouchers.',
            'summary' => [
                ['label' => 'Slips / Vouchers', 'value' => (string) count($rows), 'format' => 'count', 'tone' => 'neutral'],
                ['label' => 'Grand Total', 'value' => $this->presentMoney($totalAmount, $maySeeFreight), 'format' => 'amount', 'tone' => 'info'],
            ],
            'columns' => [
                ['key' => 'sr_no', 'label' => 'Sr.no', 'format' => 'text', 'align' => 'left'],
                ['key' => 'lr_number', 'label' => 'LR Number', 'format' => 'text', 'align' => 'left', 'link_key' => 'lr_number'],
                ['key' => 'voucher_date', 'label' => 'Date', 'format' => 'text', 'align' => 'left'],
                ['key' => 'truck_no', 'label' => 'Truck No.', 'format' => 'text', 'align' => 'left'],
                ['key' => 'destination', 'label' => 'Destination', 'format' => 'text', 'align' => 'left'],
                ['key' => 'amount', 'label' => 'Diesel Amount', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'status', 'label' => 'Status', 'format' => 'badge', 'align' => 'left'],
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{report: string, title: string, description: string, summary: list<array{label: string, value: string, format: 'count'|'amount'|'weight_mt', tone: 'neutral'|'positive'|'negative'|'info'}>, columns: list<array{key: string, label: string, format: 'text'|'amount'|'weight_mt'|'percent'|'badge', align: 'left'|'right', link_key?: string}>, rows: list<array<string, mixed>>}
     */
    private function transporterMasterReport(Company $company, Branch $branch, array $filters): array
    {
        $type = (string) ($filters['status'] ?? $filters['type'] ?? '');
        $roleValues = match ($type) {
            'transporter' => [PartyRoleType::Transporter->value],
            'truck_owner', 'owner' => [PartyRoleType::TruckOwner->value],
            default => [PartyRoleType::Transporter->value, PartyRoleType::TruckOwner->value],
        };

        $query = Party::query()
            ->visibleInBranch($company->id, $branch->id)
            ->whereNull('deleted_at')
            ->whereHas('roles', fn (Builder $q) => $q->whereIn('role', $roleValues)->whereNull('deleted_at'))
            ->when(
                $type === 'transporter',
                fn (Builder $q): Builder => $q->whereDoesntHave('roles', fn (Builder $r) => $r->where('role', PartyRoleType::TruckOwner->value)->whereNull('deleted_at')),
            )
            ->when(
                in_array($type, ['truck_owner', 'owner'], true),
                fn (Builder $q): Builder => $q->whereDoesntHave('roles', fn (Builder $r) => $r->where('role', PartyRoleType::Transporter->value)->whereNull('deleted_at')),
            )
            ->when(
                $type === 'both',
                fn (Builder $q): Builder => $q
                    ->whereHas('roles', fn (Builder $r) => $r->where('role', PartyRoleType::Transporter->value)->whereNull('deleted_at'))
                    ->whereHas('roles', fn (Builder $r) => $r->where('role', PartyRoleType::TruckOwner->value)->whereNull('deleted_at')),
            )
            ->with(['roles']);

        if (filled($filters['search'] ?? null)) {
            $like = CaseInsensitiveLike::containsPattern((string) $filters['search']);
            $query->where(function (Builder $q) use ($like): void {
                $q->whereRaw('LOWER(name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(pan, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(gstin, \'\')) LIKE ?', [$like]);
            });
        }

        $parties = $query->orderBy('name')->limit(500)->get();
        $partyIds = $parties->pluck('id')->all();

        $truckCounts = Vehicle::query()
            ->where('company_id', $company->id)
            ->whereIn('owner_party_id', $partyIds)
            ->whereNull('deleted_at')
            ->selectRaw('owner_party_id, COUNT(*) as cnt')
            ->groupBy('owner_party_id')
            ->pluck('cnt', 'owner_party_id');

        $hireAggs = LorryHire::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereIn('transporter_party_id', $partyIds)
            ->whereNull('deleted_at')
            ->selectRaw('transporter_party_id, COUNT(DISTINCT vehicle_id) as truck_cnt, MAX(tds_percent) as max_tds')
            ->groupBy('transporter_party_id')
            ->get()
            ->keyBy('transporter_party_id');

        $advanceSums = TransporterBookBalanceEntry::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereIn('transporter_party_id', $partyIds)
            ->whereNull('deleted_at')
            ->selectRaw('transporter_party_id, COALESCE(SUM(amount), 0) as adv_sum')
            ->groupBy('transporter_party_id')
            ->pluck('adv_sum', 'transporter_party_id');

        $rows = [];
        $sr = 0;

        foreach ($parties as $party) {
            $sr++;
            $roles = $party->roles->pluck('role')->map(fn ($r) => $r instanceof PartyRoleType ? $r->value : (string) $r)->all();
            $isOwner = in_array(PartyRoleType::TruckOwner->value, $roles, true);
            $isTransporter = in_array(PartyRoleType::Transporter->value, $roles, true);
            $typeLabel = ($isOwner && $isTransporter) ? 'Both' : ($isOwner ? 'Truck Owner' : 'Transporter');

            $agg = $hireAggs->get($party->id);
            $totalTrucks = (int) ($truckCounts->get($party->id) ?? ($agg !== null ? $agg->getAttribute('truck_cnt') : 0) ?? 0);
            $advanceAmt = (float) ($advanceSums->get($party->id) ?? 0);
            $roleTdsPct = $party->roles
                ->map(function ($r) {
                    $attrsArr = is_array($r->role_attributes) ? $r->role_attributes : [];

                    return $attrsArr['applicable_tds_rate']
                        ?? $attrsArr['tds_percentage']
                        ?? $r->getAttribute('applicable_tds_rate')
                        ?? null;
                })
                ->first(fn ($v): bool => $v !== null);
            $tdsPct = $roleTdsPct ?? $party->getAttribute('applicable_tds_rate') ?? $party->getAttribute('tds_percent') ?? ($agg !== null ? $agg->getAttribute('max_tds') : null);

            $rows[] = [
                'id' => $party->id,
                'sr_no' => (string) $sr,
                'type' => $typeLabel,
                'name' => $party->name,
                'short_name' => $party->getAttribute('short_name') ?: '—',
                'contact_person' => $party->getAttribute('contact_person') ?: '—',
                'contact_number' => $party->contact_number ?? '—',
                'address' => $party->address ?? '—',
                'city' => $party->city ?? '—',
                'state' => $party->state ?? '—',
                'country' => $party->getAttribute('country') ?: 'India',
                'pan' => $party->pan ?? '—',
                'pan_active' => filled($party->pan) ? 'Yes' : 'No',
                'gstin' => $party->gstin ?? '—',
                'beneficiary_id' => $party->getAttribute('beneficiary_id') ?: '—',
                'tds_percent' => $tdsPct !== null ? number_format((float) $tdsPct, 2, '.', '').'%' : '—',
                'declaration_given' => $party->getAttribute('tds_declaration_given') ? 'Yes' : 'No',
                'total_trucks' => (string) $totalTrucks,
                'advance_amount' => number_format($advanceAmt, 2, '.', ''),
            ];
        }

        return [
            'report' => 'transporter_master',
            'title' => 'Transporter / Truck Owner Master Report',
            'description' => 'Directory of transporters and truck owners.',
            'summary' => [
                ['label' => 'Transporters', 'value' => (string) count($rows), 'format' => 'count', 'tone' => 'neutral'],
            ],
            'columns' => [
                ['key' => 'sr_no', 'label' => 'S. No', 'format' => 'text', 'align' => 'left'],
                ['key' => 'type', 'label' => 'Type', 'format' => 'text', 'align' => 'left'],
                ['key' => 'name', 'label' => 'Name', 'format' => 'text', 'align' => 'left'],
                ['key' => 'short_name', 'label' => 'Short Name', 'format' => 'text', 'align' => 'left'],
                ['key' => 'contact_person', 'label' => 'Contact Person Name', 'format' => 'text', 'align' => 'left'],
                ['key' => 'contact_number', 'label' => 'Mobile Number', 'format' => 'text', 'align' => 'left'],
                ['key' => 'address', 'label' => 'Address', 'format' => 'text', 'align' => 'left'],
                ['key' => 'city', 'label' => 'City', 'format' => 'text', 'align' => 'left'],
                ['key' => 'state', 'label' => 'State', 'format' => 'text', 'align' => 'left'],
                ['key' => 'country', 'label' => 'Country', 'format' => 'text', 'align' => 'left'],
                ['key' => 'pan', 'label' => 'PAN Number', 'format' => 'text', 'align' => 'left'],
                ['key' => 'pan_active', 'label' => 'PAN Active', 'format' => 'text', 'align' => 'left'],
                ['key' => 'gstin', 'label' => 'GST Number', 'format' => 'text', 'align' => 'left'],
                ['key' => 'beneficiary_id', 'label' => 'Beneficiary ID', 'format' => 'text', 'align' => 'left'],
                ['key' => 'tds_percent', 'label' => 'TDS Percentage', 'format' => 'text', 'align' => 'right'],
                ['key' => 'declaration_given', 'label' => 'Declaration Given', 'format' => 'text', 'align' => 'left'],
                ['key' => 'total_trucks', 'label' => 'Total Trucks', 'format' => 'text', 'align' => 'right'],
                ['key' => 'advance_amount', 'label' => 'Advance Amount', 'format' => 'amount', 'align' => 'right'],
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{report: string, title: string, description: string, summary: list<array{label: string, value: string, format: 'count'|'amount'|'weight_mt', tone: 'neutral'|'positive'|'negative'|'info'}>, columns: list<array{key: string, label: string, format: 'text'|'amount'|'weight_mt'|'percent'|'badge', align: 'left'|'right', link_key?: string}>, rows: list<array<string, mixed>>}
     */
    private function cashBankRegisterReport(
        Company $company,
        Branch $branch,
        array $filters,
        bool $maySeeFreight,
        string $mode,
    ): array {
        $isCash = $mode === 'cash';

        $vQuery = TransporterVoucher::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->where('payment_mode', $isCash ? VoucherPaymentMode::Cash->value : VoucherPaymentMode::Bank->value)
            ->whereHas('lorryHire.lorryReceipt', fn (Builder $q): Builder => $q->where('workflow_context', LrWorkflowContext::Broker->value))
            ->with(['transporter', 'lorryHire.lorryReceipt.vehicle:id,registration_number']);

        $this->applyDateRange($vQuery, 'voucher_date', $filters);

        if (filled($filters['status'] ?? null)) {
            $vQuery->where('status', (string) $filters['status']);
        }

        if (filled($filters['party_id'] ?? null)) {
            $vQuery->where('transporter_party_id', (string) $filters['party_id']);
        }

        if (filled($filters['search'] ?? null)) {
            $like = CaseInsensitiveLike::containsPattern((string) $filters['search']);
            $vQuery->where(function (Builder $q) use ($like): void {
                $q->whereRaw('LOWER(voucher_number) LIKE ?', [$like])
                    ->orWhereHas('transporter', fn (Builder $p) => $p->whereRaw('LOWER(name) LIKE ?', [$like]))
                    ->orWhereHas('lorryHire.lorryReceipt', fn (Builder $lr) => $lr->whereRaw('LOWER(lr_number) LIKE ?', [$like]));
            });
        }

        $vouchers = $vQuery
            ->orderByDesc(
                LorryReceipt::query()
                    ->select('lr_date')
                    ->join('lorry_hires', 'lorry_hires.lorry_receipt_id', '=', 'lorry_receipts.id')
                    ->whereColumn('lorry_hires.id', 'transporter_vouchers.lorry_hire_id')
                    ->limit(1),
            )
            ->orderByDesc('voucher_date')
            ->orderByDesc('voucher_number')
            ->limit(500)
            ->get();
        $totalAmount = 0.0;
        $rows = [];
        $sr = 0;

        foreach ($vouchers as $v) {
            $sr++;
            $amt = (float) ($v->amount ?? 0);
            $totalAmount += $amt;
            $lr = $v->lorryHire?->lorryReceipt;
            $lrNo = $lr?->lr_number ?: $v->voucher_number;
            $narration = 'GR NO '.$lrNo;
            $tdsDeducted = (float) ($v->lorryHire !== null ? ($v->lorryHire->tds_amount ?? 0) : 0) > 0 ? 'Yes' : 'No';
            $shortName = $v->transporter?->getAttribute('short_name');
            $beneficiaryId = $v->transporter?->getAttribute('beneficiary_id');

            $rows[] = [
                'id' => $v->id,
                'sr_no' => (string) $sr,
                'voucher_date' => $v->voucher_date?->format('d-m-Y') ?: '—',
                'lr_number' => $lrNo,
                'truck_number' => $lr?->vehicle?->registration_number ?: '—',
                'transporter_name' => $v->transporter->name ?? '—',
                'short_name' => filled($shortName) ? (string) $shortName : 'N/A',
                'beneficiary_id' => filled($beneficiaryId) ? (string) $beneficiaryId : 'N/A',
                'amount' => $this->presentMoney($amt, $maySeeFreight),
                'narration' => $narration,
                'tds_deducted' => $tdsDeducted,
                'status' => $v->status->value,
                '_links' => $lr !== null ? ['lr_number' => route('branch.lorry-receipts.show', [$lr], absolute: false)] : [],
            ];
        }

        return [
            'report' => $mode,
            'title' => $isCash ? 'Cash Report' : 'Bank Report',
            'description' => $isCash ? 'Broker cash voucher disbursements.' : 'Broker bank voucher disbursements.',
            'summary' => [
                ['label' => 'Transactions', 'value' => (string) count($rows), 'format' => 'count', 'tone' => 'neutral'],
                ['label' => 'Grand Total', 'value' => $this->presentMoney($totalAmount, $maySeeFreight), 'format' => 'amount', 'tone' => 'info'],
            ],
            'columns' => [
                ['key' => 'sr_no', 'label' => 'Sr.no', 'format' => 'text', 'align' => 'left'],
                ['key' => 'voucher_date', 'label' => 'Date', 'format' => 'text', 'align' => 'left'],
                ['key' => 'lr_number', 'label' => 'LR Number', 'format' => 'text', 'align' => 'left', 'link_key' => 'lr_number'],
                ['key' => 'truck_number', 'label' => 'Truck Number', 'format' => 'text', 'align' => 'left'],
                ['key' => 'transporter_name', 'label' => 'Transporter/Truck Owner Name', 'format' => 'text', 'align' => 'left'],
                ['key' => 'short_name', 'label' => 'Short Name', 'format' => 'text', 'align' => 'left'],
                ['key' => 'beneficiary_id', 'label' => 'Beneficiary ID', 'format' => 'text', 'align' => 'left'],
                ['key' => 'amount', 'label' => 'Amount', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'narration', 'label' => 'Narration', 'format' => 'text', 'align' => 'left'],
                ['key' => 'tds_deducted', 'label' => 'TDS Deducted', 'format' => 'text', 'align' => 'left'],
                ['key' => 'status', 'label' => 'Status', 'format' => 'badge', 'align' => 'left'],
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{report: string, title: string, description: string, summary: list<array{label: string, value: string, format: 'count'|'amount'|'weight_mt', tone: 'neutral'|'positive'|'negative'|'info'}>, columns: list<array{key: string, label: string, format: 'text'|'amount'|'weight_mt'|'percent'|'badge', align: 'left'|'right', link_key?: string}>, rows: list<array<string, mixed>>}
     */
    private function lrCopyReport(Company $company, Branch $branch, array $filters, bool $maySeeFreight): array
    {
        $query = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('workflow_context', LrWorkflowContext::Broker->value)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->with(['consignor:id,name', 'consignee:id,name', 'vehicle:id,registration_number']);

        $this->applyDateRange($query, 'lr_date', $filters);

        if (filled($filters['consignor_id'] ?? null)) {
            $query->where('consignor_party_id', (string) $filters['consignor_id']);
        }

        if (filled($filters['consignee_id'] ?? null)) {
            $query->where('consignee_party_id', (string) $filters['consignee_id']);
        }

        if (filled($filters['customer_id'] ?? null)) {
            $query->where('billing_customer_party_id', (string) $filters['customer_id']);
        }

        if (filled($filters['transporter_id'] ?? null)) {
            $transporterId = (string) $filters['transporter_id'];
            $query->whereHas('lorryHire', fn (Builder $h) => $h->where('transporter_party_id', $transporterId));
        }

        if (filled($filters['vehicle_id'] ?? null)) {
            $query->where('vehicle_id', (string) $filters['vehicle_id']);
        }

        if (filled($filters['status'] ?? null)) {
            $query->where('status', (string) $filters['status']);
        }

        $customerFilter = $filters['customer_id'] ?? $filters['party_id'] ?? null;
        if (filled($customerFilter)) {
            $partyId = (string) $customerFilter;
            $query->where(fn (Builder $q) => $q->where('consignor_party_id', $partyId)->orWhere('consignee_party_id', $partyId)->orWhere('billing_customer_party_id', $partyId));
        }

        if (filled($filters['search'] ?? null)) {
            $like = CaseInsensitiveLike::containsPattern((string) $filters['search']);
            $query->whereRaw('LOWER(lr_number) LIKE ?', [$like]);
        }

        $receipts = $query->orderByDesc('lr_date')->orderByDesc('lr_number')->limit(500)->get();
        $rows = [];

        foreach ($receipts as $lr) {
            $rows[] = [
                'id' => $lr->id,
                'lr_number' => $lr->lr_number,
                'lr_date' => $lr->lr_date?->format('Y-m-d') ?: '—',
                'consignor' => $lr->consignor->name ?? '—',
                'consignee' => $lr->consignee->name ?? '—',
                'vehicle' => $lr->vehicle->registration_number ?? '—',
                'freight' => $this->presentMoney((float) ($lr->freight_total ?? 0), $maySeeFreight),
                'print' => 'Open / Print',
                '_links' => [
                    'lr_number' => route('branch.lorry-receipts.show', [$lr], absolute: false),
                    'print' => route('branch.lorry-receipts.print', [$lr], absolute: false),
                ],
            ];
        }

        $lrOptions = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('workflow_context', LrWorkflowContext::Broker->value)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->orderByDesc('lr_date')
            ->orderByDesc('lr_number')
            ->limit(500)
            ->get(['id', 'lr_number', 'billing_customer_party_id', 'lr_date'])
            ->map(fn (LorryReceipt $opt): array => [
                'id' => $opt->id,
                'lr_number' => $opt->lr_number,
                'customer_id' => $opt->billing_customer_party_id ?? '',
                'lr_date' => $opt->lr_date?->format('d-m-Y') ?: '',
            ])
            ->values()
            ->all();

        $selectedLr = null;
        if (filled($filters['lr_id'] ?? null)) {
            $lrModel = LorryReceipt::query()
                ->where('company_id', $company->id)
                ->where('workflow_context', LrWorkflowContext::Broker->value)
                ->where('branch_id', $branch->id)
                ->whereNull('deleted_at')
                ->where('id', (string) $filters['lr_id'])
                ->first();

            if ($lrModel !== null) {
                $showFreightFlag = $maySeeFreight && (bool) ($filters['show_freight'] ?? false) ? 1 : 0;
                $selectedLr = [
                    'id' => $lrModel->id,
                    'lr_number' => $lrModel->lr_number,
                    'print_url' => route('branch.broker.reports.lr-copy-export', [
                        'lr_id' => $lrModel->id,
                        'show_freight' => $showFreightFlag,
                    ], absolute: false),
                    'export_url' => route('branch.broker.reports.lr-copy-export', [
                        'lr_id' => $lrModel->id,
                        'show_freight' => $showFreightFlag,
                        'print' => 1,
                    ], absolute: false),
                ];
            }
        }

        return [
            'report' => 'lr_copy',
            'title' => 'Good Receipt (Bilty) Copy',
            'description' => 'Select Customer and LR Number to view or print the LR Copy.',
            'summary' => [
                ['label' => 'Bilties', 'value' => (string) count($rows), 'format' => 'count', 'tone' => 'neutral'],
            ],
            'columns' => [
                ['key' => 'lr_number', 'label' => 'Bilty No', 'format' => 'text', 'align' => 'left', 'link_key' => 'lr_number'],
                ['key' => 'lr_date', 'label' => 'Date', 'format' => 'text', 'align' => 'left'],
                ['key' => 'consignor', 'label' => 'Consignor', 'format' => 'text', 'align' => 'left'],
                ['key' => 'consignee', 'label' => 'Consignee', 'format' => 'text', 'align' => 'left'],
                ['key' => 'vehicle', 'label' => 'Truck', 'format' => 'text', 'align' => 'left'],
                ['key' => 'freight', 'label' => 'Freight', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'print', 'label' => 'Print', 'format' => 'text', 'align' => 'left', 'link_key' => 'print'],
            ],
            'rows' => $rows,
            'lr_copy' => [
                'lr_options' => $lrOptions,
                'selected_lr' => $selectedLr,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{
     *     report: string,
     *     title: string,
     *     description: string,
     *     summary: list<array{label: string, value: string, format: 'count'|'amount'|'weight_mt', tone: 'neutral'|'positive'|'negative'|'info'}>,
     *     columns: list<array{key: string, label: string, format: 'text'|'amount'|'weight_mt'|'percent'|'badge', align: 'left'|'right', link_key?: string}>,
     *     rows: list<array<string, mixed>>,
     *     memo_copy: array<string, mixed>
     * }
     */
    private function memoCopyReport(Company $company, Branch $branch, array $filters, bool $maySeeFreight): array
    {
        $query = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('workflow_context', LrWorkflowContext::Broker->value)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->whereHas('delivery', fn (Builder $q) => $q->whereNotNull('memo_number')->where('memo_number', '!=', ''))
            ->with(['delivery:id,lorry_receipt_id,memo_number', 'billingCustomer:id,name', 'lorryHire' => fn ($q) => $q->whereNull('deleted_at')]);

        $this->applyDateRange($query, 'lr_date', $filters);

        if (filled($filters['consignor_id'] ?? null)) {
            $query->where('consignor_party_id', (string) $filters['consignor_id']);
        }

        if (filled($filters['consignee_id'] ?? null)) {
            $query->where('consignee_party_id', (string) $filters['consignee_id']);
        }

        if (filled($filters['customer_id'] ?? null)) {
            $query->where('billing_customer_party_id', (string) $filters['customer_id']);
        }

        if (filled($filters['transporter_id'] ?? null)) {
            $transporterId = (string) $filters['transporter_id'];
            $query->whereHas('lorryHire', fn (Builder $h) => $h->where('transporter_party_id', $transporterId));
        }

        if (filled($filters['vehicle_id'] ?? null)) {
            $query->where('vehicle_id', (string) $filters['vehicle_id']);
        }

        if (filled($filters['status'] ?? null)) {
            $query->where('status', (string) $filters['status']);
        }

        if (filled($filters['party_id'] ?? null)) {
            $query->where('billing_customer_party_id', (string) $filters['party_id']);
        }

        if (filled($filters['search'] ?? null)) {
            $like = CaseInsensitiveLike::containsPattern((string) $filters['search']);
            $query->whereHas('delivery', fn (Builder $q) => $q->whereRaw('LOWER(memo_number) LIKE ?', [$like]));
        }

        $grouped = $query->orderByDesc('lr_date')->orderByDesc('lr_number')->get()->groupBy(fn (LorryReceipt $lr): string => (string) ($lr->delivery->memo_number ?? ''));
        $rows = [];

        foreach ($grouped as $memo => $bilties) {
            $freight = (float) $bilties->sum('freight_total');
            $rows[] = [
                'id' => (string) $memo,
                'memo_number' => (string) $memo,
                'bilty_count' => (string) $bilties->count(),
                'customer' => $bilties->first()->billingCustomer->name ?? '—',
                'latest_date' => $bilties->pluck('lr_date')->filter()->sortDesc()->first()->format('Y-m-d'),
                'freight' => $this->presentMoney($freight, $maySeeFreight),
            ];
        }

        return [
            'report' => 'memo_copy',
            'title' => 'Memo Copy Register',
            'description' => 'POD / Memo-wise grouped bilty summary for dispatch and billing verification.',
            'summary' => [
                ['label' => 'Memos', 'value' => (string) count($rows), 'format' => 'count', 'tone' => 'neutral'],
            ],
            'columns' => [
                ['key' => 'memo_number', 'label' => 'Memo / POD No', 'format' => 'text', 'align' => 'left'],
                ['key' => 'bilty_count', 'label' => 'Bilties', 'format' => 'text', 'align' => 'right'],
                ['key' => 'customer', 'label' => 'Customer', 'format' => 'text', 'align' => 'left'],
                ['key' => 'latest_date', 'label' => 'Date', 'format' => 'text', 'align' => 'left'],
                ['key' => 'freight', 'label' => 'Total Freight', 'format' => 'amount', 'align' => 'right'],
            ],
            'rows' => $rows,
            'memo_copy' => $this->buildMemoCopyPayload($company, $branch, $filters),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function buildMemoCopyPayload(Company $company, Branch $branch, array $filters): array
    {
        $selectedMemo = trim((string) ($filters['memo_number'] ?? ''));
        $selectedCustomerId = trim((string) ($filters['customer_id'] ?? $filters['party_id'] ?? ''));

        $memoOptions = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('workflow_context', LrWorkflowContext::Broker->value)
            ->whereNull('deleted_at')
            ->whereHas('delivery', fn (Builder $q) => $q->whereNotNull('memo_number')->where('memo_number', '!=', ''))
            ->with(['delivery:id,lorry_receipt_id,memo_number'])
            ->orderByDesc('lr_date')
            ->orderByDesc('lr_number')
            ->limit(300)
            ->get()
            ->map(fn (LorryReceipt $lr): array => [
                'memo_number' => (string) ($lr->delivery->memo_number ?? ''),
                'customer_id' => (string) ($lr->billing_customer_party_id ?? ''),
            ])
            ->filter(fn (array $m): bool => $m['memo_number'] !== '')
            ->unique(fn (array $m): string => $m['memo_number'].'|'.$m['customer_id'])
            ->values()
            ->all();

        $detailRows = [];
        $summaryByLane = [];
        $totals = ['loading_mt' => 0.0, 'unloading_mt' => 0.0, 'damage' => 0.0, 'shortage' => 0.0, 'amount' => 0.0];
        $customer = null;

        if ($selectedMemo !== '') {
            $receipts = LorryReceipt::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->whereNull('deleted_at')
                ->whereHas('delivery', fn (Builder $d) => $d->where('memo_number', $selectedMemo)->whereNull('deleted_at'))
                ->when($selectedCustomerId !== '', fn (Builder $q) => $q->where('billing_customer_party_id', $selectedCustomerId))
                ->with(['vehicle:id,registration_number', 'billingCustomer:id,name,address,city', 'goodsRows', 'lorryHire.adjustments'])
                ->orderByDesc('lr_date')
                ->orderByDesc('lr_number')
                ->get();

            $customer = $receipts->first()?->billingCustomer;

            foreach ($receipts as $lr) {
                $loadingMt = (float) $lr->goodsRows->sum('charged_weight') / 1000;
                $unloadingMt = $loadingMt;
                $firstGoods = $lr->goodsRows->first();
                $rate = (float) ($firstGoods !== null ? $firstGoods->freight_rate : 0);
                $hireAdjustments = $lr->lorryHire?->adjustments ?: collect();
                $damage = (float) $hireAdjustments->where('type', 'damage')->sum('amount');
                $shortage = (float) $hireAdjustments->where('type', 'shortage')->sum('amount');
                $amount = (float) ($lr->freight_total ?? 0);
                $lane = 'Road';

                $detailRows[] = [
                    'truck_no' => $lr->vehicle?->registration_number ?: '—',
                    'from_place' => $lr->from_text ?? '—',
                    'to_place' => $lr->to_text ?? '—',
                    'lr_number' => $lr->lr_number,
                    'lr_date' => $lr->lr_date?->format('d-m-Y') ?: '—',
                    'lane' => $lane,
                    'loading_mt' => $loadingMt,
                    'unloading_mt' => $unloadingMt,
                    'rate' => $rate,
                    'damage' => $damage,
                    'shortage' => $shortage,
                    'amount' => $amount,
                ];

                $summaryByLane[$lane]['lane'] = $lane;
                $summaryByLane[$lane]['weight'] = ($summaryByLane[$lane]['weight'] ?? 0.0) + $loadingMt;
                $summaryByLane[$lane]['amount'] = ($summaryByLane[$lane]['amount'] ?? 0.0) + $amount;

                $totals['loading_mt'] += $loadingMt;
                $totals['unloading_mt'] += $unloadingMt;
                $totals['damage'] += $damage;
                $totals['shortage'] += $shortage;
                $totals['amount'] += $amount;
            }
        }

        return [
            'memos' => $memoOptions,
            'selected_memo' => $selectedMemo,
            'selected_customer_id' => $selectedCustomerId,
            'company' => [
                'name' => $company->name,
                'address' => trim(($branch->address ?? $company->address ?? '').(filled($branch->city ?? null) ? ', '.$branch->city : '')),
                'phone' => $branch->contact_number ?? $company->contact_number ?? '—',
            ],
            'customer' => $customer !== null ? [
                'name' => $customer->name,
                'address' => trim(($customer->address ?? '').(filled($customer->city ?? null) ? ', '.$customer->city : '')),
            ] : null,
            'date' => date('d-m-Y'),
            'summary_rows' => array_values($summaryByLane),
            'rows' => $detailRows,
            'totals' => $totals,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{
     *     report: string,
     *     title: string,
     *     description: string,
     *     summary: list<array{label: string, value: string, format: 'count'|'amount'|'weight_mt', tone: 'neutral'|'positive'|'negative'|'info'}>,
     *     columns: list<array{key: string, label: string, format: 'text'|'amount'|'weight_mt'|'percent'|'badge', align: 'left'|'right', link_key?: string}>,
     *     rows: list<array<string, mixed>>,
     *     party_bill: array{invoice_options: array<int, array<string, mixed>>, selected_invoice_id: string, meta: array<string, mixed>|null}
     * }
     */
    private function partyBillReport(Company $company, Branch $branch, array $filters, bool $maySeeFreight): array
    {
        $partyId = filled($filters['party_id'] ?? null) ? (string) $filters['party_id'] : null;
        $invoiceId = filled($filters['invoice_id'] ?? null) ? (string) $filters['invoice_id'] : null;

        // TTC parity: invoice list loads only after Party is selected; bill copy only after Party + Invoice.
        $invoiceOptions = [];
        if ($partyId !== null) {
            $invoiceOptions = BrokerInvoice::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->whereNull('deleted_at')
                ->where('status', '!=', BrokerInvoiceStatus::Cancelled->value)
                ->where('billing_customer_party_id', $partyId)
                ->with('billingCustomer:id,name')
                ->orderByDesc('invoice_date')
                ->orderByDesc('created_at')
                ->limit(200)
                ->get()
                ->map(fn (BrokerInvoice $inv): array => [
                    'id' => $inv->id,
                    'invoice_number' => $inv->invoice_number,
                    'customer_id' => $inv->billing_customer_party_id,
                    'customer_name' => $inv->billingCustomer->name ?? '—',
                ])
                ->values()
                ->all();
        }

        $selected = null;
        if ($partyId !== null && $invoiceId !== null) {
            $selected = BrokerInvoice::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->whereKey($invoiceId)
                ->where('billing_customer_party_id', $partyId)
                ->whereNull('deleted_at')
                ->where('status', '!=', BrokerInvoiceStatus::Cancelled->value)
                ->with([
                    'billingCustomer',
                    'lines.lorryReceipt.vehicle:id,registration_number',
                    'lines.lorryReceipt.goodsRows:id,lorry_receipt_id,actual_weight,charged_weight,package_count,freight_rate',
                    'lines.lorryReceipt.lorryHire.adjustments',
                ])
                ->first();
        }

        $rows = [];
        $sr = 0;

        if ($selected !== null) {
            $lines = $selected->lines->sortByDesc(function ($line): string {
                $lr = $line->lorryReceipt;

                return ($lr?->lr_date?->format('Y-m-d') ?: '0000-00-00').'|'.(string) ($line->lr_number ?? '');
            })->values();

            foreach ($lines as $line) {
                $sr++;
                $lr = $line->lorryReceipt;
                $loadingWt = $lr !== null ? (float) $lr->goodsRows->sum('actual_weight') : 0.0;
                $unloadingWt = $lr !== null ? (float) $lr->goodsRows->sum('charged_weight') : 0.0;
                $bags = $lr !== null ? (int) $lr->goodsRows->sum('package_count') : 0;
                $rate = $lr !== null ? (float) (($g = $lr->goodsRows->first()) !== null ? $g->freight_rate : 0) : 0.0;
                $adjustments = $lr?->lorryHire?->adjustments ?: collect();
                $shortage = (float) $adjustments
                    ->filter(fn ($adj): bool => $adj->type === BrokerAdjustmentType::Shortage)
                    ->sum('amount');
                $damage = (float) $adjustments
                    ->filter(fn ($adj): bool => $adj->type === BrokerAdjustmentType::Damage)
                    ->sum('amount');

                $rows[] = [
                    'id' => $line->id,
                    'sr_no' => (string) $sr,
                    'gr_no' => $lr?->lr_number ?: ($line->description ?: '—'),
                    'truck_no' => $lr?->vehicle?->registration_number ?: '—',
                    'destination' => $lr?->to_text ?: '—',
                    'client_invoice_no' => $lr?->client_invoice_number ?: '—',
                    'invoice_date' => $selected->invoice_date?->format('d-m-Y') ?: '—',
                    'loading_wt' => number_format($loadingWt / 1000, 3, '.', ''),
                    'unloading_wt' => number_format($unloadingWt / 1000, 3, '.', ''),
                    'bags' => (string) $bags,
                    'fr_rate' => $this->presentMoney($rate, $maySeeFreight),
                    'shortage' => $this->presentMoney($shortage, $maySeeFreight),
                    'damage' => $this->presentMoney($damage, $maySeeFreight),
                    'amount' => $this->presentMoney((float) ($line->line_total ?? 0), $maySeeFreight),
                ];
            }
        }

        $snapshot = is_array($selected?->gst_rate_snapshot) ? $selected->gst_rate_snapshot : [];
        $meta = $selected !== null ? [
            'company_name' => $company->name,
            'company_address' => implode(', ', array_filter([$company->registered_address, $company->city, $company->state, $company->pin])),
            'company_pan' => $company->pan ?? '—',
            'company_gstin' => $company->gstin ?? '—',
            'customer_name' => $selected->billingCustomer?->name ?: '—',
            'customer_address' => implode(', ', array_filter([$selected->billingCustomer?->address, $selected->billingCustomer?->city])),
            'customer_gstin' => $selected->billingCustomer?->gstin ?: '—',
            'customer_pan' => $selected->billingCustomer?->pan ?: '—',
            'customer_state' => $selected->billingCustomer?->state ?: '—',
            'bill_no' => $selected->invoice_number,
            'bill_date' => $selected->invoice_date?->format('Y-m-d') ?: '—',
            'reverse_charge' => ($snapshot['tax_liability'] ?? 'fcm') === 'rcm' ? 'Yes' : 'No',
            'sac_code' => '996511',
            'total_amount' => $this->presentMoney((float) ($selected->invoice_total ?? 0), $maySeeFreight),
            // Download through unified Customer Invoice PDF so Print Config
            // (standard / broker_classic / legacy_*) selects the layout.
            'print_url' => route('branch.documents.pdf', ['broker_invoice', $selected->id], absolute: false),
            'browser_print_url' => route('branch.broker.invoices.print', [$selected], absolute: false),
        ] : null;

        return [
            'report' => 'party_bill',
            'title' => 'Party Bill',
            'description' => 'Select Party and Invoice Number, then Apply to view, export, or print the Transportation Bill.',
            'summary' => [
                ['label' => 'Line Items', 'value' => (string) count($rows), 'format' => 'count', 'tone' => 'neutral'],
                ['label' => 'Bill Amount', 'value' => $meta !== null ? $meta['total_amount'] : '0.00', 'format' => 'amount', 'tone' => 'positive'],
            ],
            'columns' => [
                ['key' => 'sr_no', 'label' => 'Sr.No.', 'format' => 'text', 'align' => 'left'],
                ['key' => 'gr_no', 'label' => 'Gr.no.', 'format' => 'text', 'align' => 'left'],
                ['key' => 'truck_no', 'label' => 'Truck No.', 'format' => 'text', 'align' => 'left'],
                ['key' => 'destination', 'label' => 'Destination', 'format' => 'text', 'align' => 'left'],
                ['key' => 'client_invoice_no', 'label' => 'Invoice No.', 'format' => 'text', 'align' => 'left'],
                ['key' => 'invoice_date', 'label' => 'Invoice date', 'format' => 'text', 'align' => 'left'],
                ['key' => 'loading_wt', 'label' => 'Loading Wt.', 'format' => 'text', 'align' => 'right'],
                ['key' => 'unloading_wt', 'label' => 'Unloading Wt.', 'format' => 'text', 'align' => 'right'],
                ['key' => 'bags', 'label' => 'Bags', 'format' => 'text', 'align' => 'right'],
                ['key' => 'fr_rate', 'label' => 'Fr rate', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'shortage', 'label' => 'Shortage', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'damage', 'label' => 'Damage', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'amount', 'label' => 'Amount', 'format' => 'amount', 'align' => 'right'],
            ],
            'rows' => $rows,
            'party_bill' => [
                'invoice_options' => $invoiceOptions,
                'selected_invoice_id' => $selected?->id ?: ($invoiceId ?? ''),
                'meta' => $meta,
            ],
        ];
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  array<string, mixed>  $filters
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

    private function presentMoney(float $amount, bool $maySeeFreight): string
    {
        return $this->freightPresentation->presentAmount(number_format($amount, 2, '.', ''), $maySeeFreight) ?? '—';
    }
}
