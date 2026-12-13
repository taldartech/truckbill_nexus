<?php

namespace App\Domains\Consignment;

use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Support\Money\DecimalMoney;

/**
 * Normalizes branch-level Bilty print configuration, per-copy visibility, and GST exemption math.
 */
final class BiltyPrintConfig
{
    /** @var list<string> */
    public const array COPY_KEYS = ['consignor', 'consignee', 'driver', 'office'];

    /** @var list<string> */
    public const array BOB_KEYS = ['paid', 'to_pay', 'tbb', 'foc'];

    /** @var array<string, string> */
    public const array COPY_LABELS = [
        'consignor' => 'Consignor Copy',
        'consignee' => 'Consignee Copy',
        'driver' => 'Driver Copy',
        'office' => 'Office Copy',
    ];

    /**
     * @return array<string, bool>
     */
    public static function defaultShowAmountByBob(): array
    {
        return [
            'paid' => true,
            'to_pay' => true,
            'tbb' => false,
            'foc' => false,
        ];
    }

    /**
     * @return array{
     *     copies: array<string, bool>,
     *     show_amount_by_bob: array<string, bool>,
     *     show_amount?: bool
     * }
     */
    public static function defaultConfig(): array
    {
        return [
            'copies' => [
                'consignor' => true,
                'consignee' => true,
                'driver' => true,
                'office' => true,
            ],
            'show_amount_by_bob' => self::defaultShowAmountByBob(),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $config
     * @return array{
     *     copies: array<string, bool>,
     *     show_amount_by_bob: array<string, bool>,
     *     show_amount?: bool
     * }
     */
    public static function normalizeConfig(?array $config): array
    {
        $defaults = self::defaultConfig();
        $raw = $config ?? [];

        $copies = [];
        $rawCopies = is_array($raw['copies'] ?? null) ? $raw['copies'] : [];
        foreach (self::COPY_KEYS as $copyKey) {
            $copies[$copyKey] = array_key_exists($copyKey, $rawCopies)
                ? (bool) $rawCopies[$copyKey]
                : $defaults['copies'][$copyKey];
        }

        $legacyShowAmount = array_key_exists('show_amount', $raw) ? (bool) $raw['show_amount'] : null;
        $rawShowByBob = is_array($raw['show_amount_by_bob'] ?? null) ? $raw['show_amount_by_bob'] : [];

        $showByBob = [];
        foreach (self::BOB_KEYS as $bobKey) {
            if (array_key_exists($bobKey, $rawShowByBob)) {
                $showByBob[$bobKey] = (bool) $rawShowByBob[$bobKey];
            } elseif ($legacyShowAmount !== null) {
                $showByBob[$bobKey] = $legacyShowAmount;
            } else {
                $showByBob[$bobKey] = $defaults['show_amount_by_bob'][$bobKey];
            }
        }

        $normalized = [
            'copies' => $copies,
            'show_amount_by_bob' => $showByBob,
        ];

        if ($legacyShowAmount !== null) {
            $normalized['show_amount'] = $legacyShowAmount;
        }

        return $normalized;
    }

    public static function paymentTypeToBobKey(PartloadFreightPaymentTerm|string|null $term): ?string
    {
        $value = $term instanceof PartloadFreightPaymentTerm ? $term->value : strtolower(trim((string) $term));

        return match ($value) {
            'paid', 'p' => 'paid',
            'to_pay', 'to pay', 'tp' => 'to_pay',
            'tbb', 'to be billed' => 'tbb',
            'foc' => 'foc',
            default => null,
        };
    }

    public static function basisOfBookingLabel(PartloadFreightPaymentTerm|string|null $term): string
    {
        return match (self::paymentTypeToBobKey($term)) {
            'paid' => 'Paid',
            'to_pay' => 'To Pay',
            'tbb' => 'To Be Billed',
            'foc' => 'FOC',
            default => '',
        };
    }

    /**
     * @param  array<string, mixed>|null  $config
     */
    public static function shouldShowAmount(?array $config, PartloadFreightPaymentTerm|string|null $term): bool
    {
        $normalized = self::normalizeConfig($config);
        $bobKey = self::paymentTypeToBobKey($term);

        if ($bobKey === null) {
            return true;
        }

        return $normalized['show_amount_by_bob'][$bobKey] ?? true;
    }

    /**
     * @param  array<string, mixed>|null  $config
     */
    public static function paymentStampLabel(?array $config, PartloadFreightPaymentTerm|string|null $term): string
    {
        $bobKey = self::paymentTypeToBobKey($term);

        if ($bobKey === null) {
            return '';
        }

        if ($bobKey === 'to_pay' && ! self::shouldShowAmount($config, $term)) {
            return 'TBB';
        }

        return match ($bobKey) {
            'paid' => 'PAID',
            'to_pay' => 'TO PAY',
            'tbb' => 'TBB',
            'foc' => 'FOC',
            default => '',
        };
    }

    /**
     * @param  array<string, mixed>|null  $config
     * @return list<array{key: string, label: string, show_amount: bool, payment_stamp: string}>
     */
    public static function copiesToPrint(?array $config, PartloadFreightPaymentTerm|string|null $term): array
    {
        $normalized = self::normalizeConfig($config);
        $showAmount = self::shouldShowAmount($normalized, $term);
        $stamp = self::paymentStampLabel($normalized, $term);

        $copies = [];
        foreach (self::COPY_KEYS as $copyKey) {
            if (! ($normalized['copies'][$copyKey] ?? false)) {
                continue;
            }

            $copies[] = [
                'key' => $copyKey,
                'label' => self::COPY_LABELS[$copyKey],
                'show_amount' => $showAmount,
                'payment_stamp' => $stamp,
            ];
        }

        return $copies;
    }

    /**
     * Branch bilty settings control copies, stamps, and amount visibility unless an
     * explicit company or branch print-template copy row is stored.
     *
     * @param  array<string, mixed>|null  $branchConfig
     * @param  list<array<string, mixed>>  $templateCopies
     * @return list<array{key: string, label: string, show_amount: bool, payment_stamp: string}>
     */
    public static function resolvePrintCopies(
        ?array $branchConfig,
        string $copiesSource,
        array $templateCopies,
        PartloadFreightPaymentTerm|string|null $term,
        bool $withFreight = true,
    ): array {
        $config = is_array($branchConfig) ? $branchConfig : null;

        if ($copiesSource === 'branch_configuration' || $copiesSource === 'company_configuration') {
            $stamp = self::paymentStampLabel($config, $term);
            $showAmount = $withFreight && self::shouldShowAmount($config, $term);
            $copies = [];
            foreach ($templateCopies as $copy) {
                if (($copy['enabled'] ?? true) !== true) {
                    continue;
                }

                $copyKey = (string) $copy['key'];
                $copies[] = [
                    'key' => $copyKey,
                    'label' => (string) ($copy['label'] ?? self::COPY_LABELS[$copyKey] ?? $copyKey),
                    'show_amount' => $showAmount && (bool) ($copy['show_freight'] ?? true),
                    'payment_stamp' => $stamp,
                ];
            }

            return $copies;
        }

        $copies = self::copiesToPrint($config, $term);
        if (! $withFreight) {
            foreach ($copies as $index => $copy) {
                $copies[$index]['show_amount'] = false;
            }
        }

        return $copies;
    }

    /**
     * Compute print-ready GST visibility & figures respecting branch/company exemption limits.
     *
     * @return array{
     *     gst_rate_percent: float,
     *     gst_exemption_limit: float,
     *     exempted: bool,
     *     gst_amount: float,
     *     grand_total: float,
     *     gst_liability_by: string|null,
     * }
     */
    public static function calculatePrintGstSummary(
        float|int|string $subtotalAmount,
        float|int|string $gstRatePercent,
        float|int|string $exemptionLimit,
        ?string $gstLiabilityBy = null,
    ): array {
        $subtotalDec = DecimalMoney::normalize($subtotalAmount, 2);
        $rateDec = DecimalMoney::normalize($gstRatePercent, 4);
        $limitDec = DecimalMoney::normalize($exemptionLimit, 2);

        $normalizedLiability = $gstLiabilityBy !== null && trim($gstLiabilityBy) !== '' ? trim($gstLiabilityBy) : null;
        $isExemptedByLiability = $normalizedLiability !== null && strcasecmp($normalizedLiability, 'Exempted') === 0;
        $isExemptedByLimit = bccomp($limitDec, '0.00', 2) === 1 && bccomp($subtotalDec, $limitDec, 2) <= 0;
        $isRateZero = bccomp($rateDec, '0.0000', 4) <= 0;

        $exempted = $isExemptedByLiability || $isExemptedByLimit || $isRateZero;
        $gstDec = $exempted ? '0.00' : DecimalMoney::percentage($subtotalDec, $rateDec, 2);
        $grandDec = bcadd($subtotalDec, $gstDec, 2);

        return [
            'gst_rate_percent' => (float) $rateDec,
            'gst_exemption_limit' => (float) $limitDec,
            'exempted' => $exempted,
            'gst_amount' => (float) $gstDec,
            'grand_total' => (float) $grandDec,
            'gst_liability_by' => $normalizedLiability,
        ];
    }
}
