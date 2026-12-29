<?php

declare(strict_types=1);

namespace App\Database;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\PostgresConnection as BasePostgresConnection;

/**
 * Persist query-builder DateTime bindings as UTC wall clocks.
 *
 * Eloquent writes already convert through PersistsUtcTimestamps. Query builder
 * updates bind Carbon instances directly, and Laravel formats those in the
 * instance timezone. With the application clock on Asia/Kolkata, an unconverted
 * write would store an IST wall clock that later reads would treat as UTC.
 */
class PostgresConnection extends BasePostgresConnection
{
    /**
     * @param  array<int|string, mixed>  $bindings
     * @return array<int|string, mixed>
     */
    public function prepareBindings(array $bindings)
    {
        foreach ($bindings as $key => $value) {
            if ($value instanceof DateTimeInterface) {
                $bindings[$key] = CarbonImmutable::instance($value)->utc();
            }
        }

        return parent::prepareBindings($bindings);
    }
}
