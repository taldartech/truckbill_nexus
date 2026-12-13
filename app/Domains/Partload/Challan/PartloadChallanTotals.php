<?php

namespace App\Domains\Partload\Challan;

use App\Support\Money\DecimalMoney;

/**
 * Rules §12 Challan TOTAL formula (exact):
 * TOTAL = toPay + crossingFreight - labour - kat - homeDelivery - truckFreight + cashPayment - cashReceived
 */
final class PartloadChallanTotals
{
    /**
     * @param  array{
     *     to_pay_amount?: numeric-string|float|int|string|null,
     *     crossing_freight?: numeric-string|float|int|string|null,
     *     labour_charge?: numeric-string|float|int|string|null,
     *     kat?: numeric-string|float|int|string|null,
     *     home_delivery_charge?: numeric-string|float|int|string|null,
     *     truck_freight?: numeric-string|float|int|string|null,
     *     cash_payment?: numeric-string|float|int|string|null,
     *     cash_received?: numeric-string|float|int|string|null,
     *     cartage_dalali_pf?: numeric-string|float|int|string|null,
     *     cash_paid?: numeric-string|float|int|string|null,
     *     other_charge?: numeric-string|float|int|string|null,
     * }  $amounts
     * @return numeric-string
     */
    public static function computeTotal(array $amounts): string
    {
        $total = self::money($amounts['to_pay_amount'] ?? null);
        $total = bcadd($total, self::money($amounts['crossing_freight'] ?? null), 2);
        $total = bcsub($total, self::money($amounts['labour_charge'] ?? null), 2);
        $total = bcsub($total, self::money($amounts['kat'] ?? null), 2);
        $total = bcsub($total, self::money($amounts['home_delivery_charge'] ?? null), 2);
        $total = bcsub($total, self::money($amounts['truck_freight'] ?? null), 2);
        $total = bcadd($total, self::money($amounts['cash_payment'] ?? null), 2);

        return bcsub($total, self::money($amounts['cash_received'] ?? null), 2);
    }

    /**
     * @return numeric-string
     */
    private static function money(mixed $value): string
    {
        return DecimalMoney::normalize($value, 2);
    }
}
