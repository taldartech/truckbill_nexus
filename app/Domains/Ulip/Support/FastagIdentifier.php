<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Support;

/**
 * ULIP FASTAG identifiers: vehicle registration / chassis number and FASTag ID.
 */
final class FastagIdentifier
{
    public const VEHICLE_PATTERN = '/^(?:[A-Z0-9]{5,11}|[A-Z0-9]{17,20})$/';

    public const TAG_PATTERN = '/^[A-Z0-9]{1,25}$/';

    public static function normalize(mixed $value): string
    {
        if (! is_scalar($value)) {
            return '';
        }

        return VahanVehicleNumber::normalize($value);
    }

    public static function isValidVehicle(string $normalized): bool
    {
        return preg_match(self::VEHICLE_PATTERN, $normalized) === 1;
    }

    public static function isValidTag(string $normalized): bool
    {
        return preg_match(self::TAG_PATTERN, $normalized) === 1;
    }
}
