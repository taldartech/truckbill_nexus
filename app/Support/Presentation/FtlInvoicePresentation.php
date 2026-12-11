<?php

declare(strict_types=1);

namespace App\Support\Presentation;

use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceBiltyGroups;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceCalculator;
use App\Models\LorryReceipt;
use App\Models\LrGoodsRow;
use App\Models\Party;

/**
 * Inertia / JSON payloads for the unified FTL invoice screen. Freight, rates and every amount are
 * withheld from No-Freight-View users (PRD §6); weights, counts and identities stay visible.
 */
final class FtlInvoicePresentation
{
    public function __construct(
        private readonly FreightAmountPresentation $freight = new FreightAmountPresentation,
        private readonly FtlInvoiceCalculator $calculator = new FtlInvoiceCalculator,
        private readonly FtlInvoiceBiltyGroups $groups = new FtlInvoiceBiltyGroups,
    ) {}

    /**
     * "Create invoice" link on OwnFleet Bilty / Trip views: the unified FTL screen for the customer
     * once the Bilty is Delivered; actors without the unified screen keep the Trip invoice.
     */
    public function ownFleetInvoiceCreateUrl(LorryReceipt $lr, bool $onUnifiedScreen, bool $mayCreateTripInvoice): ?string
    {
        if ($lr->status === LrStatus::Invoiced || $lr->billing_customer_party_id === null) {
            return null;
        }

        if ($onUnifiedScreen) {
            return $lr->status === LrStatus::Delivered
                ? route('branch.ftl-invoices.create', ['customer_id' => $lr->billing_customer_party_id], absolute: false)
                : null;
        }

        return $mayCreateTripInvoice
            ? route('branch.ftl-invoices.create', ['customer_id' => $lr->billing_customer_party_id], absolute: false)
            : null;
    }

    /**
     * @return array{id: string, name: string, city: string|null, state: string|null, gstin: string|null, contact_number: string|null, address: string|null}
     */
    public function customer(Party $customer): array
    {
        return [
            'id' => $customer->id,
            'name' => $customer->name,
            'city' => $customer->city,
            'state' => $customer->state,
            'gstin' => $customer->gstin,
            'contact_number' => $customer->contact_number,
            'address' => $customer->address,
        ];
    }

    /**
     * Memo / POD groups (NO POD last) with per-Bilty billing columns.
     *
     * @param  iterable<LorryReceipt>  $receipts
     * @return list<array<string, mixed>>
     */
    public function groups(iterable $receipts, bool $maySeeFreight): array
    {
        $amounts = $this->calculator->lineAmounts($receipts);

        return array_map(function (array $group) use ($amounts, $maySeeFreight): array {
            $freight = '0.00';
            $net = '0.00';
            foreach ($group['receipts'] as $receipt) {
                $freight = bcadd($freight, $amounts[$receipt->id]['freight_amount'], 2);
                $net = bcadd($net, $amounts[$receipt->id]['line_total'], 2);
            }

            return [
                'key' => $group['memo_number'] ?? 'no-pod',
                'memo_number' => $group['memo_number'],
                'memo_date' => $group['memo_date']?->toDateString(),
                'label' => $group['memo_number'] ?? FtlInvoiceBiltyGroups::NO_POD_LABEL,
                'bilty_count' => count($group['receipts']),
                'freight_total' => $this->freight->presentAmount($freight, $maySeeFreight),
                'net_total' => $this->freight->presentAmount($net, $maySeeFreight),
                'bilties' => array_map(
                    fn (LorryReceipt $receipt): array => $this->bilty($receipt, $amounts[$receipt->id], $maySeeFreight),
                    $group['receipts'],
                ),
            ];
        }, $this->groups->group($receipts));
    }

    /**
     * @param  array<string, mixed>  $totals  {@see FtlInvoiceCalculator::invoiceTotals()}
     * @return array<string, mixed>
     */
    public function totals(array $totals, bool $maySeeFreight): array
    {
        $snapshot = $totals['gst_rate_snapshot'];
        $amount = fn (mixed $value): ?string => $this->freight->presentAmount($value, $maySeeFreight);

        return [
            'bilty_count' => $totals['bilty_count'],
            'charged_weight_kg' => $totals['charged_weight_kg'],
            'freight_total' => $amount($totals['freight_total']),
            'charges_total' => $amount($totals['charges_total']),
            'invoice_charges_total' => $amount($totals['invoice_charges_total'] ?? '0.00'),
            'invoice_deductions_total' => $amount($totals['invoice_deductions_total'] ?? '0.00'),
            'taxable_deductions_total' => $amount($totals['taxable_deductions_total'] ?? '0.00'),
            'non_taxable_deductions_total' => $amount($totals['non_taxable_deductions_total'] ?? '0.00'),
            'deduction_total' => $amount($totals['deduction_total']),
            'deductions_exceed_total' => (bool) ($totals['deductions_exceed_total'] ?? false),
            'taxable_total' => $amount($totals['taxable_total']),
            'invoice_tds_rate_percent' => $totals['invoice_tds_rate_percent'] ?? null,
            'tds_basis_freight' => $amount($totals['tds_basis_freight'] ?? null),
            'gst_rate_percent' => $snapshot['rate_percent'] ?? null,
            'cgst_rate' => $snapshot['cgst_rate'] ?? null,
            'sgst_rate' => $snapshot['sgst_rate'] ?? null,
            'igst_rate' => $snapshot['igst_rate'] ?? null,
            'cgst_amount' => $amount($snapshot['cgst_amount'] ?? '0.00'),
            'sgst_amount' => $amount($snapshot['sgst_amount'] ?? '0.00'),
            'igst_amount' => $amount($snapshot['igst_amount'] ?? '0.00'),
            'gst_amount' => $amount($totals['gst_amount']),
            'round_off' => $amount($totals['round_off']),
            'invoice_total' => $amount($totals['invoice_total']),
            'supply_type' => $snapshot['supply_type'] ?? null,
            'tax_liability' => $snapshot['tax_liability'] ?? null,
            'supplier_gstin' => $snapshot['supplier_gstin'] ?? null,
            'supplier_state' => $snapshot['supplier_state'] ?? null,
        ];
    }

    /**
     * @param  array{freight_amount: numeric-string, charges_amount: numeric-string, shortage_damage_amount: numeric-string, line_total: numeric-string}  $amounts
     * @return array<string, mixed>
     */
    private function bilty(LorryReceipt $receipt, array $amounts, bool $maySeeFreight): array
    {
        $goods = $receipt->goodsRows->map(fn (LrGoodsRow $row): array => [
            'name' => $row->goodsType->name ?? ($row->goods_description ?: 'Goods'),
            'charged_weight_kg' => number_format((float) $row->charged_weight, 3, '.', ''),
            'rate_type' => $row->freight_rate_type->value,
            'rate' => $this->freight->presentRate($row->freight_rate, $maySeeFreight),
            'amount' => $this->freight->presentAmount($row->freight_amount, $maySeeFreight),
        ])->values()->all();

        $distinctRates = collect($goods)
            ->map(fn (array $row): string => $row['rate_type'].'|'.number_format((float) $row['rate'], 2, '.', ''))
            ->unique();
        $chargedWeight = $receipt->goodsRows->reduce(
            fn (string $sum, LrGoodsRow $row): string => bcadd($sum, number_format((float) $row->charged_weight, 3, '.', ''), 3),
            '0.000',
        );
        $isOwnFleet = $receipt->workflow_context === LrWorkflowContext::OwnFleet;

        return [
            'id' => $receipt->id,
            'lr_number' => $receipt->lr_number,
            'lr_date' => $receipt->lr_date?->toDateString(),
            'workflow' => $receipt->workflow_context->value,
            'workflow_label' => $isOwnFleet ? 'OwnFleet' : 'Broker',
            'vehicle_number' => $receipt->vehicle?->registration_number,
            'from' => $receipt->fromStation->name ?? $receipt->from_text,
            'to' => $receipt->toStation->name ?? $receipt->to_text,
            'memo_number' => $receipt->delivery?->memo_number,
            'pod_number' => $receipt->delivery?->pod_number,
            'goods' => $goods,
            'charged_weight_kg' => $chargedWeight,
            'has_multiple_rates' => $distinctRates->count() > 1,
            'rate_type' => $distinctRates->count() === 1 ? ($goods[0]['rate_type'] ?? null) : null,
            'rate' => $distinctRates->count() === 1 ? ($goods[0]['rate'] ?? null) : null,
            'bilty_amount' => $this->freight->presentAmount($amounts['freight_amount'], $maySeeFreight),
            'additional_charges' => $this->freight->presentAmount($amounts['charges_amount'], $maySeeFreight),
            'deductions' => $this->freight->presentAmount($amounts['shortage_damage_amount'], $maySeeFreight),
            'net_amount' => $this->freight->presentAmount($amounts['line_total'], $maySeeFreight),
        ];
    }
}
