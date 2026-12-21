<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Support;

use DateTimeImmutable;

final class SarathiDate
{
    public static function isIsoDate(mixed $value): bool
    {
        return self::isoDate($value) !== null && is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($value)) === 1;
    }

    public static function isoDate(mixed $value): ?string
    {
        $text = GstAddressFormatter::text($value);
        if ($text === null) {
            return null;
        }

        foreach (['Y-m-d', 'd-m-Y', 'd/m/Y'] as $format) {
            $parsed = DateTimeImmutable::createFromFormat('!'.$format, $text);
            if ($parsed instanceof DateTimeImmutable && $parsed->format($format) === $text) {
                return $parsed->format('Y-m-d');
            }
        }

        return null;
    }

    public static function later(?string $left, ?string $right): ?string
    {
        if ($left === null) {
            return $right;
        }

        if ($right === null) {
            return $left;
        }

        return $left >= $right ? $left : $right;
    }
}
