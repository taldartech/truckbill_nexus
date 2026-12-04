<?php

declare(strict_types=1);

namespace App\Support\Time;

use App\Models\Company;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeZone;

/**
 * Authoritative calendar-date and timezone resolver for company operational records.
 *
 * Ensures date-only financial fields (LR date, DR date, invoice date, voucher date,
 * challan date, accounting posting dates) always resolve in the Company's configured
 * business timezone rather than server UTC.
 */
final class CompanyBusinessClock
{
    public const DEFAULT_TIMEZONE = 'Asia/Kolkata';

    public static function timezone(?Company $company): string
    {
        $raw = $company !== null ? trim((string) ($company->timezone ?? '')) : '';
        if ($raw === '') {
            return self::DEFAULT_TIMEZONE;
        }

        return in_array($raw, DateTimeZone::listIdentifiers(), true)
            ? $raw
            : self::DEFAULT_TIMEZONE;
    }

    public static function now(?Company $company, ?CarbonInterface $reference = null): CarbonImmutable
    {
        $timezone = self::timezone($company);

        if ($reference instanceof CarbonInterface) {
            return CarbonImmutable::instance($reference)->setTimezone($timezone);
        }

        return CarbonImmutable::now($timezone);
    }

    public static function today(?Company $company, ?CarbonInterface $reference = null): string
    {
        return self::now($company, $reference)->toDateString();
    }

    public static function dateString(
        ?Company $company,
        ?CarbonInterface $timestamp = null,
        ?CarbonInterface $reference = null,
    ): string {
        if ($timestamp instanceof CarbonInterface) {
            return CarbonImmutable::instance($timestamp)
                ->setTimezone(self::timezone($company))
                ->toDateString();
        }

        return self::today($company, $reference);
    }
}
