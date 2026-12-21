<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Support;

final class UdyamNormalizer
{
    public const PATTERN = '/^UDYAM-[A-Z]{2}-\d{2}-\d{7}\z/';

    public static function normalize(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $udyamNo = strtoupper(trim((string) $value));
        $udyamNo = preg_replace('/\s+/', '', $udyamNo) ?? $udyamNo;

        return $udyamNo === '' ? null : $udyamNo;
    }

    public static function isValid(?string $udyamNo): bool
    {
        return is_string($udyamNo)
            && strlen($udyamNo) === 19
            && preg_match(self::PATTERN, $udyamNo) === 1;
    }

    public static function stateCode(?string $udyamNo): ?string
    {
        if (! self::isValid($udyamNo)) {
            return null;
        }

        return substr((string) $udyamNo, 6, 2);
    }
}
