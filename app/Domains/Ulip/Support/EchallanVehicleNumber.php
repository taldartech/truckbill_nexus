<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Support;

/**
 * ULIP ECHALLAN_01 vehicle number: alphanumeric, length 5–11.
 */
final class EchallanVehicleNumber
{
    public const PATTERN = '/^[A-Z0-9]{5,11}$/';

    public static function normalize(mixed $value): string
    {
        return strtoupper(trim((string) $value));
    }

    public static function isValid(string $normalized): bool
    {
        return preg_match(self::PATTERN, $normalized) === 1;
    }
}
