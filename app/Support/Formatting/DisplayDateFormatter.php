<?php

namespace App\Support\Formatting;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Carbon\Exceptions\InvalidFormatException;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Server-side user-facing date formatting (PO: DD-MM-YYYY).
 */
final class DisplayDateFormatter
{
    public static function date(DateTimeInterface|string|null $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        if (is_string($value)) {
            $dateOnly = substr($value, 0, 10);
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $matches) === 1) {
                return $matches[3].'-'.$matches[2].'-'.$matches[1];
            }
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $dateOnly, $matches) === 1
                && preg_match('/[T ]00:00:00/', $value) === 1
                && ! str_contains($value, '+')
                && ! str_ends_with($value, 'Z')) {
                return $matches[3].'-'.$matches[2].'-'.$matches[1];
            }
            $value = Carbon::parse($value);
        }

        return Carbon::parse($value)->timezone('Asia/Kolkata')->format('d-m-Y');
    }

    public static function dateTime(
        DateTimeInterface|string|null $value,
        string $timezone = 'Asia/Kolkata',
    ): string {
        if ($value === null || $value === '') {
            return '—';
        }

        $carbon = $value instanceof CarbonInterface
            ? $value->copy()
            : Carbon::parse($value);

        return $carbon->timezone($timezone)->format('d-m-Y h:i A');
    }

    /**
     * Print date as DD-MMM-YYYY (02-Dec-2026). Empty values stay blank.
     */
    public static function dayMonYear(DateTimeInterface|string|null $value): string
    {
        if ($value === null) {
            return '';
        }

        if ($value instanceof DateTimeInterface) {
            $carbon = Carbon::parse($value)->timezone('Asia/Kolkata');
            $carbon->locale('en');

            return $carbon->format('d-M-Y');
        }

        $trimmed = trim($value);
        if ($trimmed === '' || $trimmed === '—') {
            return '';
        }

        $parsed = self::parseDayMonYearInput($trimmed);
        if ($parsed === null) {
            return '';
        }

        $parsed->locale('en');

        return $parsed->format('d-M-Y');
    }

    private static function parseDayMonYearInput(string $value): ?Carbon
    {
        if (preg_match('/^(\d{2})-([A-Za-z]{3})-(\d{4})$/', $value, $matches) === 1) {
            return self::carbonFromFormat('d-M-Y', $matches[1].'-'.ucfirst(strtolower($matches[2])).'-'.$matches[3]);
        }

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $matches) === 1) {
            return self::carbonFromDateParts((int) $matches[1], (int) $matches[2], (int) $matches[3]);
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}[T\s].*(Z|[+-]\d{2}:?\d{2})$/', $value) === 1) {
            try {
                return Carbon::parse($value)->timezone('Asia/Kolkata');
            } catch (InvalidFormatException|InvalidArgumentException) {
                return null;
            }
        }

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:$|[T\s])/', $value, $matches) === 1) {
            return self::carbonFromDateParts((int) $matches[1], (int) $matches[2], (int) $matches[3]);
        }

        if (preg_match('/^(\d{2})-(\d{2})-(\d{4})$/', $value, $matches) === 1) {
            return self::carbonFromDateParts((int) $matches[3], (int) $matches[2], (int) $matches[1]);
        }

        if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $value, $matches) === 1) {
            return self::carbonFromDateParts((int) $matches[3], (int) $matches[2], (int) $matches[1]);
        }

        try {
            return Carbon::parse($value)->startOfDay();
        } catch (InvalidFormatException|InvalidArgumentException) {
            return null;
        }
    }

    private static function carbonFromFormat(string $format, string $value): ?Carbon
    {
        try {
            $parsed = Carbon::createFromFormat('!'.$format, $value);
        } catch (InvalidFormatException) {
            return null;
        }

        return $parsed instanceof Carbon ? $parsed : null;
    }

    private static function carbonFromDateParts(int $year, int $month, int $day): ?Carbon
    {
        if (! checkdate($month, $day, $year)) {
            return null;
        }

        return Carbon::createFromDate($year, $month, $day)->startOfDay();
    }
}
