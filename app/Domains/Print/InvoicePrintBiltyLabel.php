<?php

declare(strict_types=1);

namespace App\Domains\Print;

/**
 * Invoice line label for a Bilty number, with an optional Client Reference Number underneath.
 */
final class InvoicePrintBiltyLabel
{
    public static function format(?string $lrNumber, ?string $clientReferenceNumber): string
    {
        $number = is_string($lrNumber) && trim($lrNumber) !== '' ? trim($lrNumber) : '—';
        $reference = is_string($clientReferenceNumber) ? trim($clientReferenceNumber) : '';

        if ($reference === '') {
            return $number;
        }

        return $number."\n".'Reference Number: '.$reference;
    }

    public static function hasReference(?string $clientReferenceNumber): bool
    {
        return is_string($clientReferenceNumber) && trim($clientReferenceNumber) !== '';
    }
}
