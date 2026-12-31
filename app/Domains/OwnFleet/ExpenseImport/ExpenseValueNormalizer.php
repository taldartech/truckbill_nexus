<?php

declare(strict_types=1);

namespace App\Domains\OwnFleet\ExpenseImport;

use App\Domains\OwnFleet\ExpenseImport\Enums\ExpenseDateFormat;
use App\Support\Money\DecimalMoney;
use Carbon\CarbonImmutable;

final class ExpenseValueNormalizer
{
    private const MONTHS = [
        'jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6,
        'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12,
    ];

    /**
     * Indian statements are DD/MM unless a value in the file proves MM/DD.
     *
     * @param  iterable<string>  $values
     */
    public function inferDateFormat(iterable $values): ExpenseDateFormat
    {
        $monthFirst = false;
        foreach ($values as $value) {
            if (preg_match('/^\s*(\d{1,2})[\/.\-](\d{1,2})[\/.\-]\d{2,4}/', $value, $match) !== 1) {
                continue;
            }
            if ((int) $match[1] > 12) {
                return ExpenseDateFormat::Dmy;
            }
            if ((int) $match[2] > 12) {
                $monthFirst = true;
            }
        }

        return $monthFirst ? ExpenseDateFormat::Mdy : ExpenseDateFormat::Dmy;
    }

    /**
     * @return array{at: CarbonImmutable, has_time: bool}|null
     */
    public function parseDateTime(string $date, string $time, ExpenseDateFormat $format, string $timezone): ?array
    {
        $parsed = $this->inspectDateTime($date, $time, $format, $timezone);
        if ($parsed['date_error'] !== null || $parsed['time_error'] !== null || $parsed['at'] === null) {
            return null;
        }

        return ['at' => $parsed['at'], 'has_time' => $parsed['has_time']];
    }

    /**
     * @return array{at: CarbonImmutable|null, has_time: bool, date_error: string|null, time_error: string|null}
     */
    public function inspectDateTime(string $date, string $time, ExpenseDateFormat $format, string $timezone): array
    {
        $date = trim($date);
        $time = trim($time);
        if ($date === '') {
            return $this->inspection(null, false, 'Date is required.', $this->timeError($time));
        }

        $parsed = $this->parseDate($date, $format, $timezone);
        if ($parsed === null) {
            return $this->inspection(null, false, 'Date "'.$date.'" is invalid.', $this->timeError($time));
        }

        $clockSource = $time !== '' ? $time : $parsed['rest'];
        if ($clockSource === '') {
            return $this->inspection($parsed['at'], false, null, null);
        }

        $clock = $this->parseTime($clockSource);
        if ($clock === null) {
            return $this->inspection($parsed['at'], false, null, 'Time "'.$clockSource.'" is invalid.');
        }

        return $this->inspection($parsed['at']->setTime(...$clock), true, null, null);
    }

    /**
     * @return array{at: CarbonImmutable|null, has_time: bool, date_error: string|null, time_error: string|null}
     */
    private function inspection(?CarbonImmutable $at, bool $hasTime, ?string $dateError, ?string $timeError): array
    {
        return [
            'at' => $at,
            'has_time' => $hasTime,
            'date_error' => $dateError,
            'time_error' => $timeError,
        ];
    }

    private function timeError(string $time): ?string
    {
        if ($time === '' || $this->parseTime($time) !== null) {
            return null;
        }

        return 'Time "'.$time.'" is invalid.';
    }

    /**
     * Signed decimal string, or null when the cell is not a number.
     *
     * @return numeric-string|null
     */
    public function parseDecimal(string $value, int $scale = 2): ?string
    {
        $clean = trim($value);
        if ($clean === '') {
            return null;
        }

        $negative = str_starts_with($clean, '(') && str_ends_with($clean, ')');
        $clean = trim($clean, '() ');
        $clean = preg_replace('/^(?:inr|rs\.?|₹)\s*/iu', '', $clean) ?? $clean;
        $clean = preg_replace('/\s*(?:inr|rs\.?|₹|dr\.?|l|ltrs?|litres?|liters?)$/iu', '', $clean) ?? $clean;
        $clean = str_replace([',', ' '], '', $clean);

        if (preg_match('/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)$/', $clean) !== 1) {
            return null;
        }

        $number = DecimalMoney::roundHalfUp($clean, $scale);

        return $negative ? DecimalMoney::roundHalfUp('-'.ltrim($number, '-'), $scale) : $number;
    }

    public function isBlank(string $value): bool
    {
        return in_array(strtolower(trim($value)), ['', '-', '--', 'na', 'n/a', 'nil', 'null'], true);
    }

    public function clean(string $value, int $max = 255): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);

        return $this->isBlank($value) ? '' : mb_substr($value, 0, $max);
    }

    /**
     * @return array{at: CarbonImmutable, rest: string}|null
     */
    private function parseDate(string $value, ExpenseDateFormat $format, string $timezone): ?array
    {
        if (preg_match('/^\d{5}(?:\.\d+)?$/', $value) === 1) {
            $serial = (float) $value;
            $days = (int) floor($serial);
            $seconds = (int) round(($serial - $days) * 86400);
            $at = CarbonImmutable::create(1899, 12, 30, 0, 0, 0, $timezone)->addDays($days)->addSeconds($seconds);

            return ['at' => $at, 'rest' => $seconds > 0 ? gmdate('H:i:s', $seconds) : ''];
        }

        if (preg_match('/^(\d{4})[\/.\-](\d{1,2})[\/.\-](\d{1,2})(?:[T\s,]+(.*))?$/', $value, $m) === 1) {
            [$year, $month, $day, $rest] = [(int) $m[1], (int) $m[2], (int) $m[3], $m[4] ?? ''];
        } elseif (preg_match('/^(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d{2}|\d{4})(?:[\s,]+(.*))?$/', $value, $m) === 1) {
            [$first, $second, $year, $rest] = [(int) $m[1], (int) $m[2], (int) $m[3], $m[4] ?? ''];
            [$day, $month] = $format === ExpenseDateFormat::Mdy ? [$second, $first] : [$first, $second];
        } elseif (preg_match('/^(\d{1,2})[\s\/.\-]+([a-z]{3,9})[\s\/.\-,]+(\d{2}|\d{4})(?:[\s,]+(.*))?$/i', $value, $m) === 1) {
            [$day, $month, $year, $rest] = [(int) $m[1], $this->month($m[2]), (int) $m[3], $m[4] ?? ''];
        } elseif (preg_match('/^([a-z]{3,9})[\s\/.\-]+(\d{1,2})[\s\/.\-,]+(\d{4})(?:[\s,]+(.*))?$/i', $value, $m) === 1) {
            [$day, $month, $year, $rest] = [(int) $m[2], $this->month($m[1]), (int) $m[3], $m[4] ?? ''];
        } else {
            return null;
        }

        if ($year < 100) {
            $year += 2000;
        }
        if (! checkdate($month, $day, $year)) {
            return null;
        }

        return [
            'at' => CarbonImmutable::create($year, $month, $day, 0, 0, 0, $timezone),
            'rest' => trim($rest),
        ];
    }

    /**
     * @return array{0: int, 1: int, 2: int}|null
     */
    private function parseTime(string $value): ?array
    {
        $value = trim($value);
        if (preg_match('/^1[89]\d{2}-\d{2}-\d{2}(?:\s+(.*))?$/', $value, $m) === 1) {
            $value = $m[1] ?? '00:00:00';
        }
        if ($value === '0') {
            return [0, 0, 0];
        }
        if (preg_match('/^0?\.\d+$/', $value) === 1) {
            $seconds = (int) round((float) $value * 86400) % 86400;

            return [intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60];
        }

        $pattern = '/^(\d{1,2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?\s*([ap]\.?m\.?)?(?:\s*(?:z|ist|[+-]\d{2}:?\d{2}))?$/i';
        if (preg_match($pattern, $value, $m) !== 1) {
            return null;
        }

        $hour = (int) $m[1];
        $minute = (int) $m[2];
        $second = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : 0;
        $meridiem = strtolower($m[4] ?? '');

        if ($meridiem !== '') {
            if ($hour < 1 || $hour > 12) {
                return null;
            }
            $hour = ($hour % 12) + (str_starts_with($meridiem, 'p') ? 12 : 0);
        }

        if ($hour > 23 || $minute > 59 || $second > 59) {
            return null;
        }

        return [$hour, $minute, $second];
    }

    private function month(string $name): int
    {
        return self::MONTHS[strtolower(substr($name, 0, 3))] ?? 0;
    }
}
