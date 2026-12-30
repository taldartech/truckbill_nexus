<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Support;

/**
 * ULIP VAHAN/04 vehicle number: alphanumeric, length 5–11.
 */
final class VahanVehicleNumber
{
    public const PATTERN = '/^[A-Z0-9]{5,11}$/';

    public static function normalize(mixed $value): string
    {
        $normalized = strtoupper(trim((string) $value));

        return preg_replace('/[\s-]+/', '', $normalized) ?? $normalized;
    }

    public static function isValid(string $normalized): bool
    {
        return preg_match(self::PATTERN, $normalized) === 1;
    }
}
