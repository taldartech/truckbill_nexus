<?php

declare(strict_types=1);

namespace App\Domains\Print;

/**
 * Print helper for transactional Bilty goods HSN snapshots.
 * Empty codes stay omitted so historical lines never print a placeholder.
 */
final class BiltyGoodsHsn
{
    public static function code(mixed $hsn): ?string
    {
        $code = trim((string) $hsn);

        return $code === '' ? null : $code;
    }

    public static function appendToDescription(string $description, mixed $hsn): string
    {
        $code = self::code($hsn);
        if ($code === null) {
            return $description;
        }

        $trimmed = trim($description);

        return $trimmed === '' ? 'HSN '.$code : $trimmed.' (HSN '.$code.')';
    }
}
