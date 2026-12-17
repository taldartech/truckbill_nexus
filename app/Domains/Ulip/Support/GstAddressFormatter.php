<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Support;

/**
 * Readable GST place-of-business line. Empty parts and exact repeats are omitted.
 */
final class GstAddressFormatter
{
    /**
     * @param  array<string, mixed>  $address
     */
    public static function line(array $address): string
    {
        $parts = [];
        foreach ([
            'buildingNumber',
            'buildingName',
            'floorNumber',
            'streetName',
            'location',
            'city',
            'districtName',
            'stateName',
            'pincode',
        ] as $key) {
            $value = self::text($address[$key] ?? null);
            if ($value === null) {
                continue;
            }

            $needle = mb_strtolower($value);
            $duplicate = false;
            foreach ($parts as $existing) {
                if (mb_strtolower($existing) === $needle) {
                    $duplicate = true;
                    break;
                }
            }

            if (! $duplicate) {
                $parts[] = $value;
            }
        }

        return implode(', ', $parts);
    }

    public static function text(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
