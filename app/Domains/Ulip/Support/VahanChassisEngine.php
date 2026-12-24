<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Support;

/**
 * Official VAHAN/05 chassis and engine inputs from VAHAN Integration Requirement Document Version 7.0.
 */
final class VahanChassisEngine
{
    public const CHASSIS_PATTERN = '/^[^\s]{5,24}$/';

    public const ENGINE_PATTERN = '/^[^\s]{1,30}$/';

    public static function normalize(mixed $value): string
    {
        return trim((string) $value);
    }

    public static function isValidChassis(string $normalized): bool
    {
        return preg_match(self::CHASSIS_PATTERN, $normalized) === 1;
    }

    public static function isValidEngine(string $normalized): bool
    {
        return preg_match(self::ENGINE_PATTERN, $normalized) === 1;
    }
}
