<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Support;

/**
 * Street-level Udyam enterprise address. City, district, and state stay on
 * the company or party geography fields. Empty parts and exact repeats are omitted.
 */
final class UdyamAddressFormatter
{
    /**
     * @param  array<string, mixed>  $enterprise
     */
    public static function line(array $enterprise): string
    {
        $parts = [];
        foreach ([
            'flat_no',
            'building_name',
            'road_street_lane',
            'village_town',
            'block_name',
            'pincode',
        ] as $key) {
            $value = GstAddressFormatter::text($enterprise[$key] ?? null);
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
}
