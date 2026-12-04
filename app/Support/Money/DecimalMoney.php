<?php

declare(strict_types=1);

namespace App\Support\Money;

use InvalidArgumentException;

/**
 * Fixed-precision decimal arithmetic helper using bcmath to eliminate binary
 * IEEE-754 floating-point drift in operational money and weight calculations.
 */
final class DecimalMoney
{
    /**
     * @return numeric-string
     */
    public static function normalize(mixed $value, int $scale = 2): string
    {
        $scale = max(0, $scale);

        if ($value === null || $value === '') {
            return self::zero($scale);
        }

        if (is_int($value)) {
            /** @var numeric-string $formatted */
            $formatted = bcadd((string) $value, '0', $scale);

            return $formatted;
        }

        if (is_float($value)) {
            $raw = sprintf('%.'.($scale + 6).'F', $value);

            return self::roundHalfUp($raw, $scale);
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException('Monetary value must be numeric.');
        }

        $trimmed = trim(str_replace(',', '', $value));
        if ($trimmed === '') {
            return self::zero($scale);
        }

        if (preg_match('/^[+-]?(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?$/', $trimmed) !== 1) {
            throw new InvalidArgumentException("Invalid decimal value [{$value}].");
        }

        if (stripos($trimmed, 'e') !== false) {
            $trimmed = self::expandScientific($trimmed);
        }

        return self::roundHalfUp($trimmed, $scale);
    }

    /**
     * Round half-away-from-zero to `$scale` decimal places using string/bcmath operations.
     *
     * @return numeric-string
     */
    public static function roundHalfUp(string $decimal, int $scale = 2): string
    {
        $scale = max(0, $scale);
        $trimmed = trim($decimal);
        if ($trimmed === '' || ! is_numeric($trimmed)) {
            return self::zero($scale);
        }

        $negative = str_starts_with($trimmed, '-');
        $unsigned = ltrim($trimmed, '+-');
        if (str_starts_with($unsigned, '.')) {
            $unsigned = '0'.$unsigned;
        }

        [$intPart, $fracPart] = array_pad(explode('.', $unsigned, 2), 2, '');
        $intPart = ltrim($intPart, '0');
        if ($intPart === '') {
            $intPart = '0';
        }

        $truncatedFrac = substr(str_pad($fracPart, $scale + 1, '0'), 0, $scale);
        $nextDigit = substr(str_pad($fracPart, $scale + 1, '0'), $scale, 1);

        /** @var numeric-string $base */
        $base = $scale === 0 ? $intPart : $intPart.'.'.$truncatedFrac;

        if ((int) $nextDigit >= 5) {
            $step = $scale === 0 ? '1' : bcdiv('1', bcpow('10', (string) $scale, 0), $scale);
            $base = bcadd($base, $step, $scale);
        } else {
            $base = bcadd($base, '0', $scale);
        }

        if ($negative && bccomp($base, '0', $scale) !== 0) {
            return bcmul($base, '-1', $scale);
        }

        return $base;
    }

    /**
     * @param  iterable<int|string, mixed>  $values
     * @return numeric-string
     */
    public static function sum(iterable $values, int $scale = 2): string
    {
        $total = self::zero($scale);
        foreach ($values as $value) {
            $total = bcadd($total, self::normalize($value, $scale), $scale);
        }

        return $total;
    }

    /**
     * Compute `base * ratePercent / 100` at intermediate precision 8 and round half-up.
     *
     * @return numeric-string
     */
    public static function percentage(mixed $base, mixed $ratePercent, int $scale = 2): string
    {
        $baseNormalized = self::normalize($base, max(4, $scale + 2));
        $rateNormalized = self::normalize($ratePercent, 6);
        $exact = bcdiv(bcmul($baseNormalized, $rateNormalized, 10), '100', 8);

        return self::roundHalfUp($exact, $scale);
    }

    /**
     * @return numeric-string
     */
    public static function zero(int $scale = 2): string
    {
        return bcadd('0', '0', max(0, $scale));
    }

    private static function expandScientific(string $value): string
    {
        $negative = str_starts_with($value, '-');
        $unsigned = ltrim($value, '+-');
        [$mantissa, $expStr] = preg_split('/[eE]/', $unsigned, 2) ?: [$unsigned, '0'];
        $exp = (int) $expStr;

        [$intPart, $fracPart] = array_pad(explode('.', $mantissa, 2), 2, '');
        $digits = $intPart.$fracPart;
        $pointPos = strlen($intPart) + $exp;

        if ($pointPos <= 0) {
            $result = '0.'.str_repeat('0', -$pointPos).$digits;
        } elseif ($pointPos >= strlen($digits)) {
            $result = $digits.str_repeat('0', $pointPos - strlen($digits));
        } else {
            $result = substr($digits, 0, $pointPos).'.'.substr($digits, $pointPos);
        }

        return $negative ? '-'.$result : $result;
    }
}
