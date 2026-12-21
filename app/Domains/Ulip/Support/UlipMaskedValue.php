<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Support;

/**
 * ULIP TGSARATHI masks personal fields with * or X. Those values are not usable for autofill.
 */
final class UlipMaskedValue
{
    public static function unmasked(mixed $value): ?string
    {
        $text = GstAddressFormatter::text($value);
        if ($text === null || self::isMasked($text)) {
            return null;
        }

        return $text;
    }

    public static function isMasked(string $value): bool
    {
        return str_contains($value, '*')
            || preg_match('/X{2,}/i', $value) === 1;
    }
}
