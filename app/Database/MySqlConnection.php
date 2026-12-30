<?php

declare(strict_types=1);

namespace App\Database;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\MySqlConnection as BaseMySqlConnection;

/**
 * Persist query-builder DateTime bindings as UTC wall clocks.
 *
 * @see PostgresConnection
 */
class MySqlConnection extends BaseMySqlConnection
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
