<?php

declare(strict_types=1);

namespace App\Domains\OwnFleet\Trip;

use App\Models\LrGoodsRow;

/**
 * OwnFleet Bilty goods text. Route-leg tags must never replace the recorded cargo.
 */
final class OwnFleetBiltyGoodsDescription
{
    /**
     * Strip the historical Round Trip prefix "Leg N: Origin → Dest" and keep any recorded cargo text.
     */
    public static function sanitize(?string $description): ?string
    {
        if ($description === null) {
            return null;
        }

        $trimmed = trim($description);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/^Leg \d+: .+ → .+$/u', $trimmed) === 1) {
            $parts = preg_split('/ — /u', $trimmed, 2);
            $recorded = is_array($parts) && isset($parts[1]) ? trim($parts[1]) : '';

            return $recorded !== '' ? $recorded : null;
        }

        return $trimmed;
    }

    public static function label(?string $description, ?string $goodsTypeName): string
    {
        $clean = self::sanitize($description);
        if ($clean !== null) {
            return $clean;
        }

        return trim((string) $goodsTypeName);
    }

    public static function fromGoodsRow(LrGoodsRow $row): string
    {
        return self::label(
            $row->goods_description !== null ? (string) $row->goods_description : null,
            $row->goodsType?->name,
        );
    }

    /**
     * @param  iterable<int, LrGoodsRow>  $rows
     */
    public static function joinGoodsRows(iterable $rows): string
    {
        $labels = [];
        foreach ($rows as $row) {
            $label = self::fromGoodsRow($row);
            if ($label !== '') {
                $labels[] = $label;
            }
        }

        return implode(', ', $labels);
    }
}
