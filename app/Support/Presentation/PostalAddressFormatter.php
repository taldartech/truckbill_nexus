<?php

declare(strict_types=1);

namespace App\Support\Presentation;


final class PostalAddressFormatter
{
    public static function line(
        ?string $address,
        ?string $city = null,
        ?string $state = null,
        ?string $pin = null,
    ): string {
        $line = trim((string) $address);

        foreach ([$city, $state, $pin] as $part) {
            $trimmed = trim((string) $part);
            if ($trimmed === '') {
                continue;
            }

            if ($line === '') {
                $line = $trimmed;

                continue;
            }

            if (self::alreadyContains($line, $trimmed)) {
                continue;
            }

            $line .= ', '.$trimmed;
        }

        return $line;
    }

    private static function alreadyContains(string $haystack, string $needle): bool
    {
        if (mb_stripos($haystack, $needle) !== false) {
            return true;
        }

        return (bool) preg_match(
            '/(^|[\s,;\/\-])'.preg_quote($needle, '/').'($|[\s,;\/\-])/iu',
            $haystack,
        );
    }
}
