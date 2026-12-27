<?php

declare(strict_types=1);

namespace App\Support\Time;

use Carbon\CarbonInterface;
use Carbon\Exceptions\InvalidFormatException;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;

/**
 * Keep absolute timestamps in UTC while the application clock is Asia/Kolkata.
 *
 * Date-only business fields are stored as calendar dates and are never shifted.
 */
trait PersistsUtcTimestamps
{
    /**
     * @param  string  $key
     * @param  mixed  $value
     */
    public function setAttribute($key, $value): mixed
    {
        if ($value !== null && $value !== '' && $this->isDateOnlyCast((string) $key)) {
            $this->attributes[$key] = $this->normalizeDateOnly($value);

            return $this;
        }

        return parent::setAttribute($key, $value);
    }

    /**
     * @param  mixed  $value
     * @return Carbon
     */
    protected function asDateTime($value)
    {
        if ($value instanceof CarbonInterface) {
            return Carbon::instance($value)->utc();
        }

        if ($value instanceof DateTimeInterface) {
            return Carbon::instance(Date::parse(
                $value->format('Y-m-d H:i:s.u'),
                $value->getTimezone(),
            ))->utc();
        }

        if (is_numeric($value)) {
            return Carbon::instance(Date::createFromTimestamp((int) $value, 'UTC'))->utc();
        }

        if (is_string($value) && $this->isStandardDateFormat($value)) {
            return Carbon::instance(Date::createFromFormat('!Y-m-d', $value, 'UTC'))->startOfDay()->utc();
        }

        if (is_string($value) && preg_match('/(Z|[+-]\d{2}:?\d{2})$/', $value) === 1) {
            return Carbon::instance(Date::parse($value))->utc();
        }

        $format = $this->getDateFormat();

        try {
            $date = Date::createFromFormat($format, is_string($value) ? $value : (string) $value, 'UTC');
        } catch (InvalidFormatException) {
            $date = false;
        }

        return Carbon::instance($date ?: Date::parse((string) $value, 'UTC'))->utc();
    }

    /**
     * @param  mixed  $value
     */
    public function fromDateTime($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $this->asDateTime($value)->format($this->getDateFormat());
    }

    private function isDateOnlyCast(string $key): bool
    {
        $cast = $this->getCasts()[$key] ?? null;
        if (! is_string($cast)) {
            return false;
        }

        return $cast === 'date'
            || $cast === 'immutable_date'
            || str_starts_with($cast, 'date:')
            || str_starts_with($cast, 'immutable_date:');
    }

    private function normalizeDateOnly(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        $raw = trim((string) $value);
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $raw, $matches) === 1) {
            return $matches[1];
        }

        return Date::parse($raw)->toDateString();
    }
}
