<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Support;

use App\Domains\Company\CompanyProfileValidator;

final class GstinNormalizer
{
    public static function normalize(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $gstin = strtoupper(trim((string) $value));
        $gstin = preg_replace('/\s+/', '', $gstin) ?? $gstin;

        return $gstin === '' ? null : $gstin;
    }

    public static function isValid(?string $gstin): bool
    {
        return is_string($gstin)
            && strlen($gstin) === 15
            && preg_match(CompanyProfileValidator::GSTIN_PATTERN, $gstin) === 1;
    }

    public static function panFromGstin(string $gstin): ?string
    {
        if (! self::isValid($gstin)) {
            return null;
        }

        $pan = substr($gstin, 2, 10);

        return preg_match(CompanyProfileValidator::PAN_PATTERN, $pan) === 1 ? $pan : null;
    }

    public static function stateCode(string $gstin): ?string
    {
        if (! self::isValid($gstin)) {
            return null;
        }

        return substr($gstin, 0, 2);
    }
}
