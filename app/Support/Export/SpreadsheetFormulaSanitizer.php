<?php

declare(strict_types=1);

namespace App\Support\Export;

/**
 * Prevents CSV / SpreadsheetML / Office Open XML formula injection (CWE-1236)
 * by prefixing untrusted non-numeric cells whose raw or trimmed start matches
 * formula triggers (=, +, -, @, tab, CR, LF, NUL, vertical tab) with a leading quote.
 */
final class SpreadsheetFormulaSanitizer
{
    public static function neutralize(string $value, bool $trim = false, bool $preserveNumeric = true): string
    {
        $candidate = $trim ? trim($value) : $value;
        if ($candidate === '') {
            return '';
        }

        if ($preserveNumeric && is_numeric($candidate)) {
            return $candidate;
        }

        $stripped = ltrim($candidate, " \t\r\n\0\x0B");
        $firstRaw = $candidate[0];
        $firstTrimmed = $stripped !== '' ? $stripped[0] : '';

        if (
            in_array($firstRaw, ['=', '+', '-', '@', "\t", "\r", "\n", "\0", "\x0B"], true)
            || in_array($firstTrimmed, ['=', '+', '-', '@'], true)
        ) {
            return "'".$candidate;
        }

        return $candidate;
    }
}
