<?php

declare(strict_types=1);

namespace App\Domains\Accounting\Tally;

use App\Support\Export\SpreadsheetFormulaSanitizer;

final class TallySpreadsheetSanitizer
{
    public static function cellString(string $value): string
    {
        return SpreadsheetFormulaSanitizer::neutralize($value, trim: true, preserveNumeric: false);
    }

    public static function money(?string $amount): float
    {
        if ($amount === null || $amount === '') {
            return 0.0;
        }

        return round((float) $amount, 2);
    }
}
