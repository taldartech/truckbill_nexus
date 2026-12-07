<?php

declare(strict_types=1);

namespace App\Domains\Subscription\Billing;

use App\Models\SubscriptionInvoice;

/**
 * Allocates editable subscription tax-invoice numbers scoped by supplier registration and financial year.
 * Sequence is derived from the highest numeric suffix among issued numbers (not lexical sort).
 */
class SubscriptionInvoiceNumberingService
{
    public function suggestNext(
        ?string $supplierRegistrationKey,
        string $financialYear,
        ?string $prefix = null,
    ): string {
        $next = $this->maxSequenceForScope($supplierRegistrationKey, $financialYear) + 1;

        return $this->formatNumber($next, $financialYear, $prefix);
    }

    /**
     * Sequence advancement is implicit: {@see suggestNext()} recomputes from issued numbers.
     */
    public function advanceSequenceAfterIssue(
        string $issuedNumber,
        ?string $supplierRegistrationKey,
        string $financialYear,
    ): void {
        // No persistent counter — max issued numeric suffix is the source of truth.
    }

    public function extractSequenceInt(string $invoiceNumber): ?int
    {
        $trimmed = trim($invoiceNumber);
        if ($trimmed === '') {
            return null;
        }

        $lastSlash = strrpos($trimmed, '/');
        if ($lastSlash === false) {
            return null;
        }

        $suffix = substr($trimmed, $lastSlash + 1);
        if ($suffix === '' || ! preg_match('/^\d+$/', $suffix)) {
            return null;
        }

        return (int) $suffix;
    }

    public function formatNumber(int $sequence, string $financialYear, ?string $prefix = null): string
    {
        $effectivePrefix = $prefix ?? (string) config('subscription.billing.invoice_number_prefix', 'TB');

        return sprintf(
            '%s/%s/%s',
            $effectivePrefix,
            $financialYear,
            str_pad((string) max(1, $sequence), 6, '0', STR_PAD_LEFT),
        );
    }

    private function maxSequenceForScope(?string $supplierRegistrationKey, string $financialYear): int
    {
        if ($supplierRegistrationKey === null || trim($supplierRegistrationKey) === '') {
            return 0;
        }

        $numbers = SubscriptionInvoice::query()
            ->where('supplier_registration_key', $supplierRegistrationKey)
            ->where('financial_year', $financialYear)
            ->where('document_type', 'tax_invoice')
            ->whereNotNull('invoice_number')
            ->where(function ($query): void {
                $query->whereNotNull('approved_at')
                    ->orWhereNotNull('issued_at');
            })
            ->pluck('invoice_number');

        $max = 0;
        foreach ($numbers as $number) {
            $sequence = $this->extractSequenceInt((string) $number);
            if ($sequence !== null && $sequence > $max) {
                $max = $sequence;
            }
        }

        return $max;
    }
}
