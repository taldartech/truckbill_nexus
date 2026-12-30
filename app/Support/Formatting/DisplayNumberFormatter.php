<?php

declare(strict_types=1);

namespace App\Support\Formatting;

use App\Support\Presentation\IndianNumber;

/**
 * Server-side display formatting standard (Rules.md §Display Formatting); mirrors resources/js/lib/display-format.ts.
 * Presentation only: never persist or calculate with a formatted value.
 */
final class DisplayNumberFormatter
{
    private const EMPTY = '—';

    private const KG_PER_MT = 1000;

    /**
     * Indian grouping, always 2 decimals (₹1,58,400.00).
     */
    public static function amount(mixed $value): string
    {
        if (! is_numeric($value)) {
            return self::EMPTY;
        }

        return ((float) $value < 0 ? '-' : '').'₹'.IndianNumber::format(abs((float) $value));
    }

    public static function rate(mixed $value): string
    {
        return self::amount($value);
    }

    /**
     * Up to 2 decimals without trailing zeros (1%, 2.5%, 2.75%).
     */
    public static function percent(mixed $value): string
    {
        return is_numeric($value) ? self::trimmed((float) $value, 2).'%' : self::EMPTY;
    }

    /**
     * Weight already in MT, up to 3 decimals without trailing zeros (60 MT, 25.125 MT).
     */
    public static function weightMt(mixed $value): string
    {
        return is_numeric($value) ? self::trimmed((float) $value, 3).' MT' : self::EMPTY;
    }

    /**
     * Canonical KG weight shown as MT; storage stays in KG.
     */
    public static function kgAsMt(mixed $kg): string
    {
        return is_numeric($kg) ? self::weightMt((float) $kg / self::KG_PER_MT) : self::EMPTY;
    }

    /**
     * Canonical KG weight shown as KG (Partload / legacy Parchun).
     */
    public static function weightKg(mixed $kg): string
    {
        return is_numeric($kg) ? self::trimmed((float) $kg, 3).' KG' : self::EMPTY;
    }

    /**
     * Print/PDF weight from canonical KG: below 1 MT as KG, otherwise MT.
     */
    public static function printWeightFromKg(mixed $kg): string
    {
        if (! is_numeric($kg)) {
            return self::EMPTY;
        }

        $normalizedKg = number_format((float) $kg, 3, '.', '');

        if (bccomp($normalizedKg, (string) self::KG_PER_MT, 3) < 0) {
            return self::trimmed((float) $normalizedKg, 3).' KG';
        }

        return self::weightMt((float) bcdiv($normalizedKg, (string) self::KG_PER_MT, 6));
    }

    /**
     * Print/PDF weight from a value already expressed in MT.
     */
    public static function printWeightFromMt(mixed $mt): string
    {
        if (! is_numeric($mt)) {
            return self::EMPTY;
        }

        $kg = bcmul(number_format((float) $mt, 3, '.', ''), (string) self::KG_PER_MT, 3);

        return self::printWeightFromKg($kg);
    }

    /**
     * Integer when whole, otherwise up to 3 decimals.
     */
    public static function quantity(mixed $value): string
    {
        return is_numeric($value) ? self::trimmed((float) $value, 3) : self::EMPTY;
    }

    private static function trimmed(float $value, int $maxDecimals): string
    {
        $formatted = IndianNumber::format($value, $maxDecimals);

        return str_contains($formatted, '.') ? rtrim(rtrim($formatted, '0'), '.') : $formatted;
    }
}
