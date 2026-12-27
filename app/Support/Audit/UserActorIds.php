<?php

declare(strict_types=1);

namespace App\Support\Audit;

/**
 * Filters audit actor identifiers down to numeric user primary keys.
 *
 * System actors such as `phase1-system` and `scheduled_job:…` are stored as
 * strings and must not be queried against users.id, which is a bigint.
 */
final class UserActorIds
{
    /**
     * @param  iterable<mixed>  $actorIds
     * @return list<string>
     */
    public static function numeric(iterable $actorIds): array
    {
        $ids = [];

        foreach ($actorIds as $actorId) {
            if ($actorId === null || $actorId === '') {
                continue;
            }

            $value = (string) $actorId;

            if (ctype_digit($value)) {
                $ids[$value] = $value;
            }
        }

        return array_values($ids);
    }
}
