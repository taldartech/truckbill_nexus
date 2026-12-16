<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Support;

final class CinNormalizer
{
    private const PATTERN = '/^([LU])([0-9]{5})([A-Za-z]{2})([0-9]{4})([A-Za-z]{3})([0-9]{6})$/';

    public static function normalize(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = strtoupper(trim($value));

        return $trimmed === '' ? null : $trimmed;
    }

    public static function isValid(?string $value): bool
    {
        $normalized = self::normalize($value);
        if ($normalized === null) {
            return false;
        }

        return preg_match(self::PATTERN, $normalized) === 1;
    }

    public static function normalizeOrFail(?string $value): string
    {
        $normalized = self::normalize($value);
        if ($normalized === null || ! self::isValid($normalized)) {
            throw new \InvalidArgumentException('Invalid CIN format.');
        }

        return $normalized;
    }
}
