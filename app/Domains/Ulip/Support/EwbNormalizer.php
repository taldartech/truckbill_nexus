<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Support;

final class EwbNormalizer
{
    private const PATTERN = '/^[0-9]{12}\z/';

    public static function normalize(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $ewbNo = preg_replace('/\s+/', '', trim((string) $value)) ?? '';

        return $ewbNo === '' ? null : $ewbNo;
    }

    public static function isValid(?string $ewbNo): bool
    {
        return is_string($ewbNo) && preg_match(self::PATTERN, $ewbNo) === 1;
    }
}
