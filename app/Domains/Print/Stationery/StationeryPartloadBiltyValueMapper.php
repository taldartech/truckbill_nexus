<?php

declare(strict_types=1);

namespace App\Domains\Print\Stationery;

use App\Domains\Consignment\BiltyPrintConfig;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Print\BiltyGoodsHsn;
use App\Domains\Print\BiltyGstPayableBy;
use App\Domains\Subscription\Support\DecimalMath;
use App\Domains\Tax\EffectiveGstConfigurationResolver;
use App\Models\LorryReceipt;
use App\Support\Formatting\DisplayNumberFormatter;
use App\Support\Formatting\IndianAmountInWords;
use App\Support\Money\DecimalMoney;
use InvalidArgumentException;

/**
 * Maps a saved Partload Bilty (LorryReceipt) onto stationery registry field keys.
 * Partload goods weights are stored in KG. Print output uses the dynamic KG/MT formatter.
 */
final class StationeryPartloadBiltyValueMapper
{
    public function __construct(
        private readonly EffectiveGstConfigurationResolver $gstResolver = new EffectiveGstConfigurationResolver,
    ) {}

    /**
     * @return array{
     *     values: array<string, string>,
     *     goods_rows: list<array<string, string>>,
     *     charge_rows: list<array{particular: string, amount: string}>
     * }
     */
    public function map(LorryReceipt $lr, bool $includeFreight = true): array
    {
        if ($lr->workflow_context !== LrWorkflowContext::Partload) {
            throw new InvalidArgumentException('Stationery Partload mapper requires a Partload Bilty.');
        }

        $lr->loadMissing([
            'goodsRows.goodsType',
            'goodsRows.packageType',
            'ewayBills',
            'additionalCharges',
            'consignor',
            'consignee',
            'fromStation',
            'toStation',
            'company',
            'branch',
        ]);

        $chargesByLabel = $this->indexedCharges($lr);
        $effectiveGst = $this->gstResolver->resolve($lr->company, $lr->branch);
        $subtotalStr = DecimalMath::add(
            $this->money($lr->freight_total),
            $this->money($lr->additional_charges_total),
            2,
        );
        $gstSummary = BiltyPrintConfig::calculatePrintGstSummary(
            subtotalAmount: $subtotalStr,
            gstRatePercent: (float) ($effectiveGst->gstRateSnapshot['rate_percent'] ?? 0),
            exemptionLimit: (float) $effectiveGst->gstExemptionLimit,
            gstLiabilityBy: $lr->gst_liability_by,
        );

        $totalPackages = 0;
        $totalActual = 0.0;
        $totalCharged = 0.0;
        $goodsRows = [];
        foreach ($lr->goodsRows as $row) {
            $desc = filled($row->goods_description)
                ? (string) $row->goods_description
                : (string) ($row->goodsType->name ?? 'Goods');
            $pkgType = $row->packageType?->name ? ' ('.$row->packageType->name.')' : '';
            $packages = (int) ($row->package_count ?? 0);
            $actual = (float) ($row->actual_weight ?? 0);
            $charged = (float) ($row->charged_weight ?? 0);
            $totalPackages += $packages;
            $totalActual += $actual;
            $totalCharged += $charged;

            $hsn = BiltyGoodsHsn::code($row->hsn_code);
            $goodsRows[] = [
                'packages' => DisplayNumberFormatter::quantity($packages),
                'goods_name' => (string) ($row->goodsType->name ?? $desc),
                'goods_description' => $desc.$pkgType,
                'hsn_code' => $hsn ?? '',
                'packing' => (string) ($row->packageType->name ?? ''),
                'actual_weight_kg' => DisplayNumberFormatter::printWeightFromKg($actual),
                'charged_weight_kg' => DisplayNumberFormatter::printWeightFromKg($charged),
                'freight_type' => (string) $row->freight_rate_type->value,
                'freight_rate' => $includeFreight ? $this->formatMoney($row->freight_rate ?? 0) : '',
                'line_freight' => $includeFreight ? $this->formatMoney($row->freight_amount ?? 0) : '',
            ];
        }

        $chargeRows = [];
        foreach ($lr->additionalCharges as $charge) {
            $chargeRows[] = [
                'particular' => (string) $charge->description,
                'amount' => $this->formatMoney($charge->amount ?? 0),
            ];
        }

        $first = $goodsRows[0] ?? [];
        $ewb = $lr->ewayBills
            ->map(fn ($bill): string => trim((string) $bill->ewb_number))
            ->filter()
            ->implode(', ');

        $advance = $this->money($lr->less_advance_received ?? 0);
        $grand = $this->money($gstSummary['grand_total']);
        $values = [
            'gr_number' => (string) $lr->lr_number,
            'bilty_date' => $lr->lr_date?->format('d-m-Y') ?? '',
            'payment_type' => BiltyPrintConfig::basisOfBookingLabel($lr->freight_payment_term),
            'from_station' => (string) ($lr->fromStation->name ?? $lr->from_text ?? ''),
            'to_station' => (string) ($lr->toStation->name ?? $lr->to_text ?? ''),
            'delivery_at' => (string) ($lr->toStation->name ?? $lr->to_text ?? ''),
            'consignor_name' => (string) ($lr->consignor->name ?? ''),
            'consignor_address' => (string) ($lr->consignor->address ?? ''),
            'consignor_gstin' => (string) ($lr->consignor->gstin ?? ''),
            'consignee_name' => (string) ($lr->consignee->name ?? ''),
            'consignee_address' => (string) ($lr->consignee->address ?? ''),
            'consignee_gstin' => (string) ($lr->consignee->gstin ?? ''),
            'goods_name' => (string) ($first['goods_name'] ?? ''),
            'packing' => (string) ($first['packing'] ?? ''),
            'packages' => (string) ($first['packages'] ?? ''),
            'actual_weight_kg' => (string) ($first['actual_weight_kg'] ?? ''),
            'charged_weight_kg' => (string) ($first['charged_weight_kg'] ?? ''),
            'freight_type' => (string) ($first['freight_type'] ?? ''),
            'freight_rate' => $includeFreight ? (string) ($first['freight_rate'] ?? '') : '',
            'line_freight' => $includeFreight ? (string) ($first['line_freight'] ?? '') : '',
            'goods_description' => (string) ($first['goods_description'] ?? ''),
            'total_freight' => $includeFreight ? $this->formatMoney($lr->freight_total ?? 0) : '',
            'bilty_charge' => $includeFreight ? $this->formatMoney($chargesByLabel['bilty'] ?? 0) : '',
            'surcharge' => $includeFreight ? $this->formatMoney($chargesByLabel['surcharge'] ?? 0) : '',
            'handling_charge' => $includeFreight ? $this->formatMoney($chargesByLabel['handling'] ?? 0) : '',
            'cartage' => $includeFreight ? $this->formatMoney($chargesByLabel['cartage'] ?? 0) : '',
            'door_delivery' => $includeFreight ? $this->formatMoney($chargesByLabel['door'] ?? 0) : '',
            'addon_charges' => $includeFreight ? $this->formatMoney($lr->additional_charges_total ?? 0) : '',
            'gst_amount' => $includeFreight ? $this->formatMoney($gstSummary['gst_amount']) : '',
            'gst_payable_by' => (string) ($lr->gst_liability_by ?? ''),
            'gst_payable_by_declaration' => $this->gstPayableByDeclaration($lr),
            'hsn_code' => (string) ($first['hsn_code'] ?? ''),
            'sub_total' => $includeFreight ? $this->formatMoney($subtotalStr) : '',
            'advance_received' => $includeFreight ? $this->formatMoney($advance) : '',
            'total_amount' => $includeFreight ? $this->formatMoney($grand) : '',
            'private_marka' => (string) ($lr->reference_by ?? ''),
            'declared_value' => $this->formatMoney($lr->goods_value ?? 0),
            'invoice_number' => (string) ($lr->client_invoice_number ?? ''),
            'seal_number' => (string) ($lr->seal_number ?? ''),
            'eway_bill_numbers' => $ewb,
            'total_packages' => DisplayNumberFormatter::quantity($totalPackages),
            'total_actual_weight_kg' => DisplayNumberFormatter::printWeightFromKg($totalActual),
            'total_charged_weight_kg' => DisplayNumberFormatter::printWeightFromKg($totalCharged),
            'amount_in_words' => $includeFreight ? (string) (IndianAmountInWords::format($grand) ?? '') : '',
        ];

        return [
            'values' => $values,
            'goods_rows' => $goodsRows,
            'charge_rows' => $chargeRows,
        ];
    }

    private function gstPayableByDeclaration(LorryReceipt $lr): string
    {
        if ($lr->company === null || $lr->branch === null) {
            return '';
        }

        $resolved = app(BiltyGstPayableBy::class)->resolve($lr, $lr->company, $lr->branch);

        return $resolved['applicable'] ? (string) $resolved['print_display'] : '';
    }

    /**
     * @return array{
     *     values: array<string, string>,
     *     goods_rows: list<array<string, string>>,
     *     charge_rows: list<array{particular: string, amount: string}>
     * }
     */
    public function sample(): array
    {
        $sampleWeight = DisplayNumberFormatter::printWeightFromKg(250);

        return [
            'values' => [
                'gr_number' => 'TRL-SAMPLE-001',
                'bilty_date' => '15-12-2026',
                'payment_type' => 'To Pay',
                'from_station' => 'Kota',
                'to_station' => 'Jaipur',
                'delivery_at' => 'Jaipur',
                'consignor_name' => 'Sample Consignor',
                'consignor_address' => 'Industrial Area, Kota',
                'consignor_gstin' => '08AAAAA0000A1Z5',
                'consignee_name' => 'Sample Consignee',
                'consignee_address' => 'Tonk Road, Jaipur',
                'consignee_gstin' => '08BBBBB0000B1Z5',
                'goods_name' => 'General Goods',
                'packing' => 'Bags',
                'packages' => '10',
                'actual_weight_kg' => $sampleWeight,
                'charged_weight_kg' => $sampleWeight,
                'freight_type' => 'Per Kg',
                'freight_rate' => '12.00',
                'line_freight' => '3,000.00',
                'goods_description' => 'General Goods (Bags)',
                'hsn_code' => '2523',
                'total_freight' => '3,000.00',
                'bilty_charge' => '50.00',
                'surcharge' => '0.00',
                'handling_charge' => '0.00',
                'cartage' => '100.00',
                'door_delivery' => '0.00',
                'addon_charges' => '150.00',
                'gst_amount' => '0.00',
                'gst_payable_by' => 'Consignee',
                'gst_payable_by_declaration' => 'Consignee □   Consignor □   Transport Agency ■',
                'sub_total' => '3,150.00',
                'advance_received' => '0.00',
                'total_amount' => '3,150.00',
                'private_marka' => 'PM-01',
                'declared_value' => '25,000.00',
                'invoice_number' => 'INV-1001',
                'seal_number' => 'SEAL-42',
                'eway_bill_numbers' => '123456789012',
                'total_packages' => '10',
                'total_actual_weight_kg' => $sampleWeight,
                'total_charged_weight_kg' => $sampleWeight,
                'amount_in_words' => 'Three Thousand One Hundred Fifty Rupees Only',
            ],
            'goods_rows' => [[
                'packages' => '10',
                'goods_name' => 'General Goods',
                'goods_description' => 'General Goods (Bags)',
                'hsn_code' => '2523',
                'packing' => 'Bags',
                'actual_weight_kg' => $sampleWeight,
                'charged_weight_kg' => $sampleWeight,
                'freight_type' => 'Per Kg',
                'freight_rate' => '12.00',
                'line_freight' => '3,000.00',
            ]],
            'charge_rows' => [
                ['particular' => 'Bilty Charge', 'amount' => '50.00'],
                ['particular' => 'Cartage', 'amount' => '100.00'],
            ],
        ];
    }

    /**
     * @return array<string, float>
     */
    private function indexedCharges(LorryReceipt $lr): array
    {
        $out = [
            'bilty' => 0.0,
            'surcharge' => 0.0,
            'handling' => 0.0,
            'cartage' => 0.0,
            'door' => 0.0,
        ];

        foreach ($lr->additionalCharges as $charge) {
            $label = strtolower(trim((string) $charge->description));
            $amount = (float) ($charge->amount ?? 0);
            if (str_contains($label, 'bilty')) {
                $out['bilty'] += $amount;
            } elseif (str_contains($label, 'surcharge')) {
                $out['surcharge'] += $amount;
            } elseif (str_contains($label, 'handling')) {
                $out['handling'] += $amount;
            } elseif (str_contains($label, 'cartage')) {
                $out['cartage'] += $amount;
            } elseif (str_contains($label, 'door') || str_contains($label, 'risk') || str_contains($label, 'home')) {
                $out['door'] += $amount;
            }
        }

        return $out;
    }

    private function money(mixed $value): string
    {
        return DecimalMoney::normalize($value ?? 0, 2);
    }

    private function formatMoney(mixed $value): string
    {
        return number_format((float) $this->money($value), 2, '.', ',');
    }
}
