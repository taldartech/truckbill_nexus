<?php

namespace App\Domains\Partload\Reports;

use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Models\Branch;
use App\Models\BrokerInvoice;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\PartloadChallan;
use App\Support\Database\CaseInsensitiveLike;
use App\Support\Export\SpreadsheetFormulaSanitizer;
use App\Support\Money\DecimalMoney;
use App\Support\Presentation\FreightAmountPresentation;
use App\Support\Time\CompanyBusinessClock;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Legacy-aligned Partload operational reports (Stage 6 §20):
 * - bilty_register (Booking Register with station, party, payment term, date range)
 * - challan_register (Challan Register with route, vehicle, truck freight/advance/balance)
 * - customer_billing (Partload Invoice & outstanding receivables register)
 *
 * @phpstan-type ReportSummaryMetric array{label: string, value: string, format: 'count'|'amount'|'weight_kg', tone: 'neutral'|'positive'|'negative'|'info'}
 * @phpstan-type ReportColumn array{key: string, label: string, format: 'text'|'amount'|'weight_kg'|'badge', align: 'left'|'right', link_key?: string}
 * @phpstan-type ReportDataset array{report: string, title: string, description: string, summary: list<ReportSummaryMetric>, columns: list<ReportColumn>, rows: list<array<string, mixed>>}
 */
final class PartloadOperationalReportService
{
    /** @var list<string> */
    public const REPORTS = [
        'bilty_register',
        'challan_register',
        'customer_billing',
    ];

    public function __construct(
        private readonly FreightAmountPresentation $freightPresentation = new FreightAmountPresentation,
    ) {}

    /**
     * @param  array{
     *     from_date?: string|null,
     *     to_date?: string|null,
     *     station_id?: string|null,
     *     party_id?: string|null,
     *     payment_term?: string|null,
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
        $normalized = in_array($report, self::REPORTS, true) ? $report : 'bilty_register';

        return match ($normalized) {
            'bilty_register' => $this->biltyRegister($company, $branch, $filters, $maySeeFreight),
            'challan_register' => $this->challanRegister($company, $branch, $filters, $maySeeFreight),
            'customer_billing' => $this->customerBilling($company, $branch, $filters, $maySeeFreight),
        };
    }

    /**
     * @param  array{
     *     from_date?: string|null,
     *     to_date?: string|null,
     *     station_id?: string|null,
     *     party_id?: string|null,
     *     payment_term?: string|null,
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
        $filename = sprintf('partload-%s-%s.csv', $dataset['report'], now()->format('Ymd-His'));

        return response()->streamDownload(function () use ($dataset): void {
            $out = fopen('php://output', 'wb');
            if ($out === false) {
                return;
            }

            fputcsv($out, array_map(
                static fn (array $col): string => SpreadsheetFormulaSanitizer::neutralize($col['label'], preserveNumeric: false),
                $dataset['columns'],
            ));
            foreach ($dataset['rows'] as $row) {
                $line = [];
                foreach ($dataset['columns'] as $col) {
                    $line[] = $this->csvCell($row[$col['key']] ?? null, $col['format']);
                }
                fputcsv($out, $line);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * @param  array{from_date?: string|null, to_date?: string|null, station_id?: string|null, party_id?: string|null, payment_term?: string|null, status?: string|null, search?: string|null}  $filters
     * @return ReportDataset
     */
    private function biltyRegister(Company $company, Branch $branch, array $filters, bool $maySeeFreight): array
    {
        [$fromDate, $toDate] = $this->resolveReportDateRange($company, $filters);

        $query = LorryReceipt::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->where('workflow_context', LrWorkflowContext::Partload->value)
            ->whereNull('deleted_at')
            ->with(['fromStation', 'toStation', 'consignor', 'consignee', 'billingCustomer', 'goodsRows', 'vehicle'])
            ->whereDate('lr_date', '>=', $fromDate)
            ->whereDate('lr_date', '<=', $toDate)
            ->orderByDesc('lr_date')
            ->orderByDesc('created_at');

        if (filled($filters['station_id'] ?? null)) {
            $stationId = (string) $filters['station_id'];
            $query->where(function ($inner) use ($stationId): void {
                $inner->where('from_station_id', $stationId)->orWhere('to_station_id', $stationId);
            });
        }
        if (filled($filters['party_id'] ?? null)) {
            $partyId = (string) $filters['party_id'];
            $query->where(function ($inner) use ($partyId): void {
                $inner->where('consignor_party_id', $partyId)
                    ->orWhere('consignee_party_id', $partyId)
                    ->orWhere('billing_customer_party_id', $partyId);
            });
        }
        if (filled($filters['payment_term'] ?? null)) {
            $query->where('freight_payment_term', (string) $filters['payment_term']);
        }
        if (filled($filters['status'] ?? null)) {
            $query->where('status', (string) $filters['status']);
        }
        if (filled($filters['search'] ?? null)) {
            $search = trim((string) $filters['search']);
            $query->where(function ($inner) use ($search): void {
                CaseInsensitiveLike::whereContains($inner, 'lr_number', $search);
                $inner->orWhereHas('consignor', fn ($q) => CaseInsensitiveLike::whereContains($q, 'name', $search));
                $inner->orWhereHas('consignee', fn ($q) => CaseInsensitiveLike::whereContains($q, 'name', $search));
            });
        }

        /** @var Collection<int, LorryReceipt> $bilties */
        $bilties = $query->limit(500)->get();

        $totalWeightKg = '0.000';
        $totalFreight = '0.00';
        $totalAmount = '0.00';

        $rows = $bilties->map(function (LorryReceipt $lr) use ($maySeeFreight, &$totalWeightKg, &$totalFreight, &$totalAmount): array {
            $chargedWeightKg = '0.000';
            $packages = 0;
            foreach ($lr->goodsRows as $row) {
                $w = trim((string) ($row->charged_weight ?? '0'));
                if ($w !== '' && is_numeric($w)) {
                    $chargedWeightKg = bcadd($chargedWeightKg, $w, 3);
                }
                $packages += (int) ($row->package_count ?? 0);
            }

            $freight = DecimalMoney::normalize($lr->freight_total, 2);
            $charges = DecimalMoney::normalize($lr->additional_charges_total ?? 0, 2);
            $advance = DecimalMoney::normalize($lr->less_advance_received ?? 0, 2);
            $net = bcsub(bcadd($freight, $charges, 2), $advance, 2);
            $totalWeightKg = bcadd($totalWeightKg, $chargedWeightKg, 3);
            $totalFreight = bcadd($totalFreight, $freight, 2);
            $totalAmount = bcadd($totalAmount, $net, 2);

            return [
                'id' => $lr->id,
                'lr_number' => $lr->lr_number,
                'lr_date' => $lr->lr_date?->toDateString() ?? '-',
                'from_station' => $lr->fromStation->name ?? $lr->from_text ?? '-',
                'to_station' => $lr->toStation->name ?? $lr->to_text ?? '-',
                'consignor' => $lr->consignor->name ?? '-',
                'consignee' => $lr->consignee->name ?? '-',
                'vehicle' => $lr->vehicle->registration_number ?? '-',
                'payment_term' => $lr->freight_payment_term?->label() ?? '-',
                'status' => $lr->status->label(),
                'packages' => (string) $packages,
                'weight_kg' => $chargedWeightKg,
                'freight' => $this->presentMoney($freight, $maySeeFreight),
                'total_amount' => $this->presentMoney($net, $maySeeFreight),
                'show_url' => route('branch.partload.bilties.show', $lr, absolute: false),
            ];
        })->values()->all();

        return [
            'report' => 'bilty_register',
            'title' => 'Partload Bilty Register',
            'description' => 'Partload bookings registered in the branch by date, station, party and payment term.',
            'summary' => [
                ['label' => 'Total Bilties', 'value' => (string) count($rows), 'format' => 'count', 'tone' => 'neutral'],
                ['label' => 'Total Weight (KG)', 'value' => $totalWeightKg, 'format' => 'weight_kg', 'tone' => 'info'],
                ['label' => 'Total Freight', 'value' => $this->presentMoney($totalFreight, $maySeeFreight) ?? '-', 'format' => 'amount', 'tone' => 'neutral'],
                ['label' => 'Net Amount', 'value' => $this->presentMoney($totalAmount, $maySeeFreight) ?? '-', 'format' => 'amount', 'tone' => 'positive'],
            ],
            'columns' => [
                ['key' => 'lr_number', 'label' => 'Bilty No.', 'format' => 'text', 'align' => 'left', 'link_key' => 'show_url'],
                ['key' => 'lr_date', 'label' => 'Date', 'format' => 'text', 'align' => 'left'],
                ['key' => 'from_station', 'label' => 'From', 'format' => 'text', 'align' => 'left'],
                ['key' => 'to_station', 'label' => 'To', 'format' => 'text', 'align' => 'left'],
                ['key' => 'consignor', 'label' => 'Consignor', 'format' => 'text', 'align' => 'left'],
                ['key' => 'consignee', 'label' => 'Consignee', 'format' => 'text', 'align' => 'left'],
                ['key' => 'vehicle', 'label' => 'Truck No.', 'format' => 'text', 'align' => 'left'],
                ['key' => 'payment_term', 'label' => 'Payment Term', 'format' => 'badge', 'align' => 'left'],
                ['key' => 'status', 'label' => 'Status', 'format' => 'badge', 'align' => 'left'],
                ['key' => 'weight_kg', 'label' => 'Weight (KG)', 'format' => 'weight_kg', 'align' => 'right'],
                ['key' => 'freight', 'label' => 'Freight', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'total_amount', 'label' => 'Net Total', 'format' => 'amount', 'align' => 'right'],
            ],
            'rows' => array_values($rows),
        ];
    }

    /**
     * @param  array{from_date?: string|null, to_date?: string|null, station_id?: string|null, status?: string|null, search?: string|null}  $filters
     * @return ReportDataset
     */
    private function challanRegister(Company $company, Branch $branch, array $filters, bool $maySeeFreight): array
    {
        [$fromDate, $toDate] = $this->resolveReportDateRange($company, $filters);

        $query = PartloadChallan::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->with(['fromStation', 'toStation', 'vehicle', 'driver', 'lines'])
            ->whereDate('challan_date', '>=', $fromDate)
            ->whereDate('challan_date', '<=', $toDate)
            ->orderByDesc('challan_date')
            ->orderByDesc('created_at');

        if (filled($filters['station_id'] ?? null)) {
            $stationId = (string) $filters['station_id'];
            $query->where(function ($inner) use ($stationId): void {
                $inner->where('from_station_id', $stationId)->orWhere('to_station_id', $stationId);
            });
        }
        if (filled($filters['status'] ?? null)) {
            $query->where('status', (string) $filters['status']);
        }
        if (filled($filters['search'] ?? null)) {
            $search = trim((string) $filters['search']);
            $query->where(function ($inner) use ($search): void {
                CaseInsensitiveLike::whereContains($inner, 'challan_number', $search);
                $inner->orWhereHas('vehicle', fn ($q) => CaseInsensitiveLike::whereContains($q, 'registration_number', $search));
            });
        }

        /** @var Collection<int, PartloadChallan> $challans */
        $challans = $query->limit(500)->get();

        $totalTruckFreight = '0.00';
        $totalAdvance = '0.00';
        $totalBalance = '0.00';

        $rows = $challans->map(function (PartloadChallan $challan) use ($maySeeFreight, &$totalTruckFreight, &$totalAdvance, &$totalBalance): array {
            $truckFreight = $this->money($challan->truck_freight);
            $advance = $this->money($challan->cash_payment);
            $balance = $this->truckHireBalance($truckFreight, $advance);
            $totalTruckFreight = bcadd($totalTruckFreight, $truckFreight, 2);
            $totalAdvance = bcadd($totalAdvance, $advance, 2);
            $totalBalance = bcadd($totalBalance, $balance, 2);

            return [
                'id' => $challan->id,
                'challan_number' => $challan->challan_number,
                'challan_date' => $challan->challan_date?->toDateString() ?? '-',
                'from_station' => $challan->fromStation->name ?? '-',
                'to_station' => $challan->toStation->name ?? '-',
                'vehicle' => $challan->vehicle->registration_number ?? '-',
                'driver' => $challan->driver->name ?? '-',
                'bilty_count' => (string) $challan->lines->count(),
                'status' => $challan->status->label(),
                'truck_freight' => $this->presentMoney($truckFreight, $maySeeFreight),
                'advance_amount' => $this->presentMoney($advance, $maySeeFreight),
                'balance_amount' => $this->presentMoney($balance, $maySeeFreight),
                'show_url' => route('branch.partload.challans.show', $challan, absolute: false),
            ];
        })->values()->all();

        return [
            'report' => 'challan_register',
            'title' => 'Partload Challan Register',
            'description' => 'Branch dispatch challans with route, vehicle hire freight, advance paid and remaining truck balance.',
            'summary' => [
                ['label' => 'Total Challans', 'value' => (string) count($rows), 'format' => 'count', 'tone' => 'neutral'],
                ['label' => 'Truck Freight', 'value' => $this->presentMoney($totalTruckFreight, $maySeeFreight) ?? '-', 'format' => 'amount', 'tone' => 'info'],
                ['label' => 'Advance', 'value' => $this->presentMoney($totalAdvance, $maySeeFreight) ?? '-', 'format' => 'amount', 'tone' => 'neutral'],
                ['label' => 'Balance', 'value' => $this->presentMoney($totalBalance, $maySeeFreight) ?? '-', 'format' => 'amount', 'tone' => 'positive'],
            ],
            'columns' => [
                ['key' => 'challan_date', 'label' => 'Date', 'format' => 'text', 'align' => 'left'],
                ['key' => 'challan_number', 'label' => 'Challan No.', 'format' => 'text', 'align' => 'left', 'link_key' => 'show_url'],
                ['key' => 'vehicle', 'label' => 'Truck No.', 'format' => 'text', 'align' => 'left'],
                ['key' => 'driver', 'label' => 'Driver', 'format' => 'text', 'align' => 'left'],
                ['key' => 'from_station', 'label' => 'From', 'format' => 'text', 'align' => 'left'],
                ['key' => 'to_station', 'label' => 'To', 'format' => 'text', 'align' => 'left'],
                ['key' => 'bilty_count', 'label' => 'Bilties', 'format' => 'text', 'align' => 'right'],
                ['key' => 'status', 'label' => 'Status', 'format' => 'badge', 'align' => 'left'],
                ['key' => 'truck_freight', 'label' => 'Truck Freight', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'advance_amount', 'label' => 'Advance', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'balance_amount', 'label' => 'Balance', 'format' => 'amount', 'align' => 'right'],
            ],
            'rows' => array_values($rows),
        ];
    }

    /**
     * @param  array{from_date?: string|null, to_date?: string|null, party_id?: string|null, status?: string|null, search?: string|null}  $filters
     * @return ReportDataset
     */
    private function customerBilling(Company $company, Branch $branch, array $filters, bool $maySeeFreight): array
    {
        [$fromDate, $toDate] = $this->resolveReportDateRange($company, $filters);

        $query = BrokerInvoice::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->whereHas('lines.lorryReceipt', fn ($lr) => $lr->where('workflow_context', LrWorkflowContext::Partload->value))
            ->with(['billingCustomer', 'lines'])
            ->whereDate('invoice_date', '>=', $fromDate)
            ->whereDate('invoice_date', '<=', $toDate)
            ->orderByDesc('invoice_date')
            ->orderByDesc('created_at');

        if (filled($filters['party_id'] ?? null)) {
            $query->where('billing_customer_party_id', (string) $filters['party_id']);
        }
        if (filled($filters['status'] ?? null)) {
            $query->where('payment_status', (string) $filters['status']);
        }
        if (filled($filters['search'] ?? null)) {
            $search = trim((string) $filters['search']);
            $query->where(function ($inner) use ($search): void {
                CaseInsensitiveLike::whereContains($inner, 'invoice_number', $search);
                $inner->orWhereHas('billingCustomer', fn ($q) => CaseInsensitiveLike::whereContains($q, 'name', $search));
            });
        }

        /** @var Collection<int, BrokerInvoice> $invoices */
        $invoices = $query->limit(500)->get();

        $totalBilled = '0.00';
        $totalReceived = '0.00';
        $totalBalance = '0.00';

        $rows = $invoices->map(function (BrokerInvoice $inv) use ($maySeeFreight, &$totalBilled, &$totalReceived, &$totalBalance): array {
            $billed = $this->money($inv->invoice_total);
            $received = $this->money($inv->amount_received);
            $balance = $this->money($inv->balance_due);
            if ($inv->status !== BrokerInvoiceStatus::Cancelled) {
                $totalBilled = bcadd($totalBilled, $billed, 2);
                $totalReceived = bcadd($totalReceived, $received, 2);
                $totalBalance = bcadd($totalBalance, $balance, 2);
            }

            return [
                'id' => $inv->id,
                'invoice_number' => $inv->invoice_number,
                'invoice_date' => $inv->invoice_date?->toDateString() ?? '',
                'customer' => $inv->billingCustomer->name ?? '-',
                'line_count' => (string) $inv->lines->count(),
                'status' => ucfirst($inv->status->value),
                'payment_status' => ucfirst(str_replace('_', ' ', $inv->payment_status->value)),
                'invoice_total' => $this->presentMoney($billed, $maySeeFreight),
                'amount_received' => $this->presentMoney($received, $maySeeFreight),
                'balance_due' => $this->presentMoney($balance, $maySeeFreight),
                'show_url' => route('branch.broker.invoices.show', [$inv], absolute: false),
            ];
        })->values()->all();

        return [
            'report' => 'customer_billing',
            'title' => 'Partload Customer Billing & Outstanding',
            'description' => 'Issued and cancelled Partload invoices, customer receipts and outstanding balance due.',
            'summary' => [
                ['label' => 'Invoices', 'value' => (string) count($rows), 'format' => 'count', 'tone' => 'neutral'],
                ['label' => 'Billed Total', 'value' => $this->presentMoney($totalBilled, $maySeeFreight) ?? '-', 'format' => 'amount', 'tone' => 'neutral'],
                ['label' => 'Received', 'value' => $this->presentMoney($totalReceived, $maySeeFreight) ?? '-', 'format' => 'amount', 'tone' => 'positive'],
                ['label' => 'Balance Due', 'value' => $this->presentMoney($totalBalance, $maySeeFreight) ?? '-', 'format' => 'amount', 'tone' => 'info'],
            ],
            'columns' => [
                ['key' => 'invoice_number', 'label' => 'Invoice No.', 'format' => 'text', 'align' => 'left', 'link_key' => 'show_url'],
                ['key' => 'invoice_date', 'label' => 'Date', 'format' => 'text', 'align' => 'left'],
                ['key' => 'customer', 'label' => 'Billing Customer', 'format' => 'text', 'align' => 'left'],
                ['key' => 'line_count', 'label' => 'Bilties', 'format' => 'text', 'align' => 'right'],
                ['key' => 'status', 'label' => 'Status', 'format' => 'badge', 'align' => 'left'],
                ['key' => 'payment_status', 'label' => 'Payment', 'format' => 'badge', 'align' => 'left'],
                ['key' => 'invoice_total', 'label' => 'Invoice Total', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'amount_received', 'label' => 'Received', 'format' => 'amount', 'align' => 'right'],
                ['key' => 'balance_due', 'label' => 'Balance Due', 'format' => 'amount', 'align' => 'right'],
            ],
            'rows' => array_values($rows),
        ];
    }

    /**
     * Legacy report defaults: current calendar month through today.
     *
     * @param  array{from_date?: string|null, to_date?: string|null}  $filters
     * @return array{0: string, 1: string}
     */
    private function resolveReportDateRange(Company $company, array $filters): array
    {
        $fromDate = filled($filters['from_date'] ?? null)
            ? (string) $filters['from_date']
            : CompanyBusinessClock::now($company)->startOfMonth()->toDateString();
        $toDate = filled($filters['to_date'] ?? null)
            ? (string) $filters['to_date']
            : CompanyBusinessClock::today($company);

        return [$fromDate, $toDate];
    }

    private function presentMoney(?string $value, bool $maySeeFreight): ?string
    {
        return $this->freightPresentation->presentAmount($value, $maySeeFreight);
    }

    /**
     * Remaining truck hire payable after cash advance (legacy Challan Register balance column).
     *
     * @param  numeric-string  $truckFreight
     * @param  numeric-string  $advance
     * @return numeric-string
     */
    private function truckHireBalance(string $truckFreight, string $advance): string
    {
        /** @var numeric-string */
        return bcsub($truckFreight, $advance, 2);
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
            return $format === 'amount' || $format === 'weight_kg' ? '' : '-';
        }

        return SpreadsheetFormulaSanitizer::neutralize((string) $value, preserveNumeric: true);
    }
}
