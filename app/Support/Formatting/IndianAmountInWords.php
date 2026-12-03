<?php

declare(strict_types=1);

namespace App\Support\Formatting;

final class IndianAmountInWords
{
    private const ONES = [
        '', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine',
        'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen',
        'Seventeen', 'Eighteen', 'Nineteen',
    ];

    private const TENS = [
        '', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety',
    ];

    public static function format(mixed $value): ?string
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        $numeric = (float) $value;
        if ($numeric < 0) {
            return null;
        }

        $totalPaise = (int) round($numeric * 100);
        $rupees = intdiv($totalPaise, 100);
        $paise = $totalPaise % 100;

        $text = 'Rupees '.self::integerWords($rupees);
        if ($paise > 0) {
            $text .= ' and '.self::twoDigits($paise).' Paise';
        }

        return $text.' Only';
    }

    private static function twoDigits(int $n): string
    {
        if ($n < 20) {
            return self::ONES[$n] ?? '';
        }

        $ten = self::TENS[intdiv($n, 10)] ?? '';
        $one = self::ONES[$n % 10];

        return trim($ten.' '.$one);
    }

    private static function integerWords(int $num): string
    {
        if ($num === 0) {
            return 'Zero';
        }

        $parts = [];
        $crore = intdiv($num, 10_000_000);
        $rem = $num % 10_000_000;

        $lakh = intdiv($rem, 100_000);
        $rem %= 100_000;

        $thousand = intdiv($rem, 1_000);
        $rem %= 1_000;

        $hundred = intdiv($rem, 100);
        $lastTwo = $rem % 100;

        if ($crore > 0) {
            $parts[] = self::integerWords($crore).' Crore';
        }
        if ($lakh > 0) {
            $parts[] = self::twoDigits($lakh).' Lakh';
        }
        if ($thousand > 0) {
            $parts[] = self::twoDigits($thousand).' Thousand';
        }
        if ($hundred > 0) {
            $parts[] = self::ONES[$hundred].' Hundred';
        }
        if ($lastTwo > 0) {
            $parts[] = self::twoDigits($lastTwo);
        }

        return trim(implode(' ', $parts));
    }
}
