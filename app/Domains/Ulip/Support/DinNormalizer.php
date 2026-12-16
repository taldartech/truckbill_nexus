<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Support;

final class DinNormalizer
{
    public static function normalize(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $string = trim((string) $value);
        if ($string === '') {
            return null;
        }

        if (! ctype_digit($string)) {
            return null;
        }

        if (strlen($string) > 8) {
            return null;
        }

        return str_pad($string, 8, '0', STR_PAD_LEFT);
    }

    public static function isValid(mixed $value): bool
    {
        $normalized = self::normalize($value);

        return $normalized !== null && strlen($normalized) === 8;
    }

    public static function normalizeOrFail(mixed $value): string
    {
        $normalized = self::normalize($value);
        if ($normalized === null) {
            throw new \InvalidArgumentException('Invalid DIN format.');
        }

        return $normalized;
    }
}
