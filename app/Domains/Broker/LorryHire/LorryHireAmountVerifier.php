<?php

namespace App\Domains\Broker\LorryHire;

use App\Support\Money\DecimalMoney;
use InvalidArgumentException;

/**
 * Legacy FreightBookingAmountVerifier parity for submitted hire amount consistency.
 */
final class LorryHireAmountVerifier
{
    private const TOLERANCE = '0.01';

    /**
     * @param  array{
     *     is_fixed_amount?: bool,
     *     tr_fr_rate?: float|int|string,
     *     tr_amount?: float|int|string,
     *     loading_weight?: float|int|string,
     *     unloading_weight?: float|int|string,
     *     tds_amount?: float|int|string,
     *     advance_amount?: float|int|string,
     *     balance_amount?: float|int|string,
     *     negative_adjusted_amount?: float|int|string,
     *     shortage_amount?: float|int|string,
     *     damage_amount?: float|int|string,
     *     detention?: float|int|string,
     *     deviation?: float|int|string,
     *     misc_expense?: float|int|string,
     *     custom_amounts_total?: float|int|string,
     *     voucher_payments_total?: float|int|string,
     * }  $amounts
     */
    public static function verify(array $amounts): void
    {
        $isFixedAmount = (bool) ($amounts['is_fixed_amount'] ?? false);
        $trFrRate = DecimalMoney::normalize($amounts['tr_fr_rate'] ?? 0, 4);
        $trAmount = DecimalMoney::normalize($amounts['tr_amount'] ?? 0, 2);
        $loadingWeight = DecimalMoney::normalize($amounts['loading_weight'] ?? 0, 3);
        $unloadingWeight = DecimalMoney::normalize($amounts['unloading_weight'] ?? $loadingWeight, 3);
        $tdsAmount = DecimalMoney::normalize($amounts['tds_amount'] ?? 0, 2);
        $advanceAmount = DecimalMoney::normalize($amounts['advance_amount'] ?? 0, 2);
        $balanceAmount = DecimalMoney::normalize($amounts['balance_amount'] ?? 0, 2);
        $negativeAdjustedAmount = DecimalMoney::normalize($amounts['negative_adjusted_amount'] ?? 0, 2);
        $shortageAmount = DecimalMoney::normalize($amounts['shortage_amount'] ?? 0, 2);
        $damageAmount = DecimalMoney::normalize($amounts['damage_amount'] ?? 0, 2);
        $detention = DecimalMoney::normalize($amounts['detention'] ?? 0, 2);
        $deviation = DecimalMoney::normalize($amounts['deviation'] ?? 0, 2);
        $miscExpense = DecimalMoney::normalize($amounts['misc_expense'] ?? 0, 2);
        $customAmountsTotal = DecimalMoney::normalize($amounts['custom_amounts_total'] ?? 0, 2);
        $voucherPaymentsTotal = DecimalMoney::normalize($amounts['voucher_payments_total'] ?? 0, 2);

        if (! self::amountsMatch($advanceAmount, $voucherPaymentsTotal)) {
            throw new InvalidArgumentException(sprintf(
                'Advance amount (%s) does not match voucher payments total (%s).',
                $advanceAmount,
                $voucherPaymentsTotal,
            ));
        }

        if (! $isFixedAmount) {
            $billableWeight = bccomp($loadingWeight, $unloadingWeight, 3) <= 0 ? $loadingWeight : $unloadingWeight;
            $expectedTrAmount = DecimalMoney::roundHalfUp(bcmul($trFrRate, $billableWeight, 6), 2);

            if (! self::amountsMatch($trAmount, $expectedTrAmount)) {
                throw new InvalidArgumentException(sprintf(
                    'Transporter amount (%s) does not match rate x billable weight (%s).',
                    $trAmount,
                    $expectedTrAmount,
                ));
            }
        }

        $basePayable = bcadd(
            bcsub(
                bcadd(
                    bcadd(
                        bcsub(
                            bcsub(
                                bcsub($trAmount, $tdsAmount, 2),
                                $damageAmount,
                                2,
                            ),
                            $shortageAmount,
                            2,
                        ),
                        $detention,
                        2,
                    ),
                    $deviation,
                    2,
                ),
                $miscExpense,
                2,
            ),
            $customAmountsTotal,
            2,
        );

        $excessAdvance = bcsub($advanceAmount, $basePayable, 2);
        $expectedNegativeAdjusted = bccomp($excessAdvance, '0.00', 2) === 1 ? $excessAdvance : '0.00';
        $expectedBalance = bcsub(bcadd($basePayable, $expectedNegativeAdjusted, 2), $advanceAmount, 2);

        if (! self::amountsMatch($negativeAdjustedAmount, $expectedNegativeAdjusted)) {
            throw new InvalidArgumentException(sprintf(
                'Negative adjusted amount (%s) does not match expected value (%s).',
                $negativeAdjustedAmount,
                $expectedNegativeAdjusted,
            ));
        }

        if (! self::amountsMatch($balanceAmount, $expectedBalance)) {
            throw new InvalidArgumentException(sprintf(
                'Balance amount (%s) does not match expected value (%s).',
                $balanceAmount,
                $expectedBalance,
            ));
        }
    }

    /**
     * @param  numeric-string  $left
     * @param  numeric-string  $right
     */
    private static function amountsMatch(string $left, string $right): bool
    {
        $diff = bcsub($left, $right, 2);
        if (str_starts_with($diff, '-')) {
            $diff = substr($diff, 1);
        }

        /** @var numeric-string $diff */
        return bccomp($diff, self::TOLERANCE, 2) <= 0;
    }
}
