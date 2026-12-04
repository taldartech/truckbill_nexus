<?php

namespace App\Domains\Enquiry;

use App\Domains\Consignment\Enums\FreightRateSemantics;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Freight\FreightCalculator;
use App\Models\Enquiry;
use App\Models\EnquiryGoodsRow;
use App\Models\EnquiryQuotation;
use App\Support\Money\DecimalMoney;

/**
 * Normalizes transporter quotations for fair comparison without auto-selecting.
 */
final class EnquiryQuotationComparisonService
{
    public function __construct(
        private readonly FreightCalculator $freightCalculator = new FreightCalculator,
    ) {}

    /**
     * @return array{
     *     by_quotation_id: array<string, array{
     *         comparable_total: ?string,
     *         is_comparable: bool,
     *         is_lowest_comparable: bool,
     *         comparison_note: ?string
     *     }>,
     *     lowest_quotation_id: ?string
     * }
     */
    public function analyze(Enquiry $enquiry): array
    {
        $enquiry->loadMissing(['goodsRows', 'quotations']);

        $activeQuotes = $enquiry->quotations
            ->filter(fn (EnquiryQuotation $q): bool => $q->deleted_at === null)
            ->values();

        [$actualWeightKg, $chargedWeightKg, $packageCount] = $this->authoritativeTotals($enquiry);

        $results = [];
        $lowestId = null;
        $lowestAmount = null;

        foreach ($activeQuotes as $quote) {
            $computed = $this->comparableTotalForQuotation(
                $quote,
                $actualWeightKg,
                $chargedWeightKg,
                $packageCount,
            );

            $results[$quote->id] = [
                'comparable_total' => $computed['total'],
                'is_comparable' => $computed['total'] !== null,
                'is_lowest_comparable' => false,
                'comparison_note' => $computed['note'],
            ];

            if ($computed['total'] !== null) {
                $comparableTotal = DecimalMoney::normalize($computed['total'], 2);
                if ($lowestAmount === null || bccomp($comparableTotal, $lowestAmount, 2) < 0) {
                    $lowestAmount = $comparableTotal;
                    $lowestId = $quote->id;
                }
            }
        }

        if ($lowestId !== null && isset($results[$lowestId])) {
            $results[$lowestId]['is_lowest_comparable'] = true;
        }

        return [
            'by_quotation_id' => $results,
            'lowest_quotation_id' => $lowestId,
        ];
    }

    /**
     * Authoritative comparable total freight for a single quotation given explicit weight/package totals.
     *
     * @return array{total: ?string, note: ?string}
     */
    public function comparableTotalForQuotation(
        EnquiryQuotation $quote,
        ?string $actualWeightKg,
        ?string $chargedWeightKg,
        ?string $packageCount,
    ): array {
        $base = DecimalMoney::normalize((string) ($quote->agreed_freight ?? $quote->quoted_freight ?? '0'), 2);
        $extra = DecimalMoney::normalize((string) ($quote->extra_charges_amount ?? '0'), 2);
        $rawBasis = strtolower(trim((string) ($quote->rate_basis ?? 'fixed_amount')));

        if ($rawBasis === '' || $rawBasis === 'fixed' || $rawBasis === 'fixed_amount' || $rawBasis === 'lump sum' || $rawBasis === 'lump_sum') {
            return [
                'total' => bcadd($base, $extra, 2),
                'note' => null,
            ];
        }

        $rateType = FreightRateType::tryFrom($rawBasis);
        if ($rateType === null) {
            return [
                'total' => null,
                'note' => 'Rate type '.$quote->rate_basis.' cannot be compared directly without conversion rules.',
            ];
        }

        $semantics = FreightRateSemantics::tryFrom((string) ($quote->rate_semantics ?? ''))
            ?? FreightRateSemantics::WeightMt;

        if ($rateType === FreightRateType::PerChargedWeight) {
            $normalizedCharged = $chargedWeightKg !== null ? DecimalMoney::normalize($chargedWeightKg, 3) : null;
            if ($normalizedCharged === null || bccomp($normalizedCharged, '0.000', 3) <= 0) {
                return [
                    'total' => null,
                    'note' => 'Charged weight is required to compute equivalent freight.',
                ];
            }

            $freight = DecimalMoney::normalize($this->freightCalculator->compute(
                FreightRateType::PerChargedWeight,
                $base,
                chargedWeight: $normalizedCharged,
                semantics: $semantics,
            ), 2);

            return [
                'total' => bcadd($freight, $extra, 2),
                'note' => $semantics === FreightRateSemantics::WeightMt ? 'Computed on MT weight' : 'Computed on KG weight',
            ];
        }

        if ($rateType === FreightRateType::PerActualWeight) {
            $normalizedActual = $actualWeightKg !== null ? DecimalMoney::normalize($actualWeightKg, 3) : null;
            if ($normalizedActual === null || bccomp($normalizedActual, '0.000', 3) <= 0) {
                return [
                    'total' => null,
                    'note' => 'Actual weight is required to compute equivalent freight.',
                ];
            }

            $freight = DecimalMoney::normalize($this->freightCalculator->compute(
                FreightRateType::PerActualWeight,
                $base,
                actualWeight: $normalizedActual,
                semantics: $semantics,
            ), 2);

            return [
                'total' => bcadd($freight, $extra, 2),
                'note' => $semantics === FreightRateSemantics::WeightMt ? 'Computed on MT weight' : 'Computed on KG weight',
            ];
        }

        if ($rateType === FreightRateType::PerPackageUnit) {
            $normalizedPackages = $packageCount !== null ? DecimalMoney::normalize($packageCount, 0) : null;
            if ($normalizedPackages === null || bccomp($normalizedPackages, '0', 0) <= 0) {
                return [
                    'total' => null,
                    'note' => 'Unit / package count is required to compute equivalent freight.',
                ];
            }

            $freight = DecimalMoney::normalize($this->freightCalculator->compute(
                FreightRateType::PerPackageUnit,
                $base,
                packageCount: $normalizedPackages,
            ), 2);

            return [
                'total' => bcadd($freight, $extra, 2),
                'note' => 'Computed on package units',
            ];
        }

        return [
            'total' => bcadd($base, $extra, 2),
            'note' => null,
        ];
    }

    /**
     * @return array{0: ?string, 1: ?string, 2: ?string}
     */
    private function authoritativeTotals(Enquiry $enquiry): array
    {
        $booking = is_array($enquiry->booking_details) ? $enquiry->booking_details : [];
        if (is_array($booking['goods'] ?? null) && $booking['goods'] !== []) {
            $actual = '0.000';
            $charged = '0.000';
            $packages = '0';

            foreach ($booking['goods'] as $row) {
                if (! is_array($row)) {
                    continue;
                }
                if (isset($row['actual_weight']) && is_numeric($row['actual_weight'])) {
                    $actual = bcadd($actual, DecimalMoney::normalize((string) $row['actual_weight'], 3), 3);
                }
                $cw = $row['charged_weight'] ?? $row['actual_weight'] ?? null;
                if ($cw !== null && is_numeric($cw)) {
                    $charged = bcadd($charged, DecimalMoney::normalize((string) $cw, 3), 3);
                }
                if (isset($row['package_count']) && is_numeric($row['package_count'])) {
                    $packages = bcadd($packages, (string) (int) $row['package_count'], 0);
                }
            }

            return [
                bccomp($actual, '0.000', 3) > 0 ? $actual : null,
                bccomp($charged, '0.000', 3) > 0 ? $charged : null,
                bccomp($packages, '0', 0) > 0 ? $packages : null,
            ];
        }

        $actual = '0.000';
        $charged = '0.000';
        $packages = '0';

        /** @var EnquiryGoodsRow $row */
        foreach ($enquiry->goodsRows as $row) {
            if ($row->actual_weight !== null) {
                $actual = bcadd($actual, DecimalMoney::normalize((string) $row->actual_weight, 3), 3);
            }
            $cw = $row->charged_weight ?? $row->actual_weight;
            if ($cw !== null) {
                $charged = bcadd($charged, DecimalMoney::normalize((string) $cw, 3), 3);
            }
            if ($row->package_count !== null) {
                $packages = bcadd($packages, (string) (int) $row->package_count, 0);
            }
        }

        return [
            bccomp($actual, '0.000', 3) > 0 ? $actual : null,
            bccomp($charged, '0.000', 3) > 0 ? $charged : null,
            bccomp($packages, '0', 0) > 0 ? $packages : null,
        ];
    }
}
