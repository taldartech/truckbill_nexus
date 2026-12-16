<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Support;

final class UlipNullish
{
    public static function normalize(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '' || strcasecmp($trimmed, 'null') === 0 || strcasecmp($trimmed, 'na') === 0) {
                return null;
            }

            if (strcasecmp($trimmed, 'true') === 0) {
                return true;
            }

            if (strcasecmp($trimmed, 'false') === 0) {
                return false;
            }

            return $value;
        }

        return $value;
    }

    /**
     * @param  array<mixed>  $values
     * @return array<mixed>
     */
    public static function normalizeArray(array $values): array
    {
        $normalized = [];
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $normalized[$key] = self::normalizeArray($value);

                continue;
            }

            $normalized[$key] = self::normalize($value);
        }

        return $normalized;
    }
}
