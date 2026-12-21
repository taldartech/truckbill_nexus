<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Support;

/**
 * Driving-licence numbers for ULIP SARATHI.
 * SARATHI/01 uses the documented spaced/hyphen form; SARATHI/02 accepts a compact value.
 */
final class DlNumberNormalizer
{
    private const SARATHI_01_PATTERN = '/^(([A-Z]{2}(-)[0-9]{2})|([A-Z]{2}[0-9]{2} ))((19|20)[0-9][0-9])[0-9]{7}$/';

    private const COMPACT_PATTERN = '/^[A-Z]{2}[0-9]{2}((19|20)[0-9]{2})[0-9]{7}$/';

    public static function normalize(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $dlNumber = strtoupper(trim((string) $value));
        $dlNumber = preg_replace('/\s+/', ' ', $dlNumber) ?? $dlNumber;

        return $dlNumber === '' ? null : $dlNumber;
    }

    public static function compact(mixed $value): ?string
    {
        $normalized = self::normalize($value);
        if ($normalized === null) {
            return null;
        }

        $compact = preg_replace('/[\s-]+/', '', $normalized) ?? $normalized;

        return $compact === '' ? null : $compact;
    }

    /**
     * Documented SARATHI/01 request form, e.g. "GJ04 20120005008".
     */
    public static function sarathi01Form(mixed $value): ?string
    {
        $normalized = self::normalize($value);
        if ($normalized !== null && preg_match(self::SARATHI_01_PATTERN, $normalized) === 1) {
            return $normalized;
        }

        $compact = self::compact($value);
        if ($compact === null || preg_match(self::COMPACT_PATTERN, $compact) !== 1) {
            return null;
        }

        return substr($compact, 0, 4).' '.substr($compact, 4);
    }

    public static function isValidSarathi01(mixed $value): bool
    {
        return self::sarathi01Form($value) !== null;
    }

    public static function isValidSarathi02(mixed $value): bool
    {
        return self::sarathi02Form($value) !== null;
    }

    /**
     * SARATHI/02 accepts a compact licence number. Reject short or digit-only probes.
     */
    public static function sarathi02Form(mixed $value): ?string
    {
        $compact = self::compact($value);
        if ($compact === null || preg_match('/^(?=.*[A-Z])[A-Z0-9]{8,25}$/', $compact) !== 1) {
            return null;
        }

        return $compact;
    }

    /**
     * Documented TGSARATHI/01 form: compact alphanumeric, max 25.
     */
    public static function tgsarathiForm(mixed $value): ?string
    {
        $compact = self::compact($value);
        if ($compact === null || preg_match('/^(?=.*[A-Z])[A-Z0-9]{8,25}$/', $compact) !== 1) {
            return null;
        }

        return $compact;
    }

    public static function isValidTgsarathi(mixed $value): bool
    {
        return self::tgsarathiForm($value) !== null;
    }

    public static function sameLicence(?string $left, ?string $right): bool
    {
        $compactLeft = self::compact($left);
        $compactRight = self::compact($right);

        return $compactLeft !== null && $compactLeft === $compactRight;
    }
}
