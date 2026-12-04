<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Support;

/**
 * Deterministic decimal arithmetic helper for inventory quantities, unit costs, and monetary values.
 */
final class FleetDecimal
{
    /**
     * @return numeric-string
     */
    public static function scale(mixed $value, int $scale): string
    {
        $raw = is_string($value) || is_int($value) || is_float($value) ? trim((string) $value) : '0';
        if ($raw === '' || ! is_numeric($raw)) {
            return bcadd('0', '0', $scale);
        }

        return self::round($raw, $scale);
    }

    /**
     * @param  numeric-string  $value
     * @return numeric-string
     */
    public static function round(string $value, int $scale): string
    {
        $negative = str_starts_with($value, '-');
        $abs = $negative ? substr($value, 1) : $value;
        if (! is_numeric($abs)) {
            return bcadd('0', '0', $scale);
        }

        $half = bcdiv('5', bcpow('10', (string) ($scale + 1), 0), $scale + 1);
        $rounded = bcadd($abs, $half, $scale);
        $zero = bcadd('0', '0', $scale);

        if ($negative && bccomp($rounded, $zero, $scale) !== 0) {
            return bcmul($rounded, '-1', $scale);
        }

        return $rounded;
    }
}
