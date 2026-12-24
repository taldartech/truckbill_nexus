<?php

declare(strict_types=1);

namespace App\Domains\Subscription\Billing;

use App\Models\SubscriptionPreInvoice;
use Carbon\CarbonImmutable;

/**
 * Allocates a dedicated pre-invoice series such as PI/26-27/0001.
 * Sequence is the highest numeric suffix already issued for the financial year.
 */
final class SubscriptionPreInvoiceNumberingService
{
    public function __construct(
        private readonly SubscriptionInvoiceService $invoices = new SubscriptionInvoiceService,
    ) {}

    public function financialYear(CarbonImmutable $at): string
    {
        return $this->invoices->financialYear($at);
    }

    public function shortFinancialYear(string $financialYear): string
    {
        $parts = explode('-', $financialYear);
        if (count($parts) !== 2) {
            return $financialYear;
        }

        return substr($parts[0], -2).'-'.substr($parts[1], -2);
    }

    public function allocate(CarbonImmutable $preInvoiceDate): string
    {
        $financialYear = $this->financialYear($preInvoiceDate);
        $next = $this->maxSequenceForYear($financialYear) + 1;
        $candidate = $this->formatNumber($next, $financialYear);

        while (SubscriptionPreInvoice::query()->where('pre_invoice_number', $candidate)->exists()) {
            $next++;
            $candidate = $this->formatNumber($next, $financialYear);
        }

        return $candidate;
    }

    public function formatNumber(int $sequence, string $financialYear): string
    {
        return sprintf('PI/%s/%04d', $this->shortFinancialYear($financialYear), $sequence);
    }

    private function maxSequenceForYear(string $financialYear): int
    {
        $numbers = SubscriptionPreInvoice::query()
            ->where('financial_year', $financialYear)
            ->lockForUpdate()
            ->pluck('pre_invoice_number');

        $max = 0;
        foreach ($numbers as $number) {
            $suffix = $this->extractSequenceInt((string) $number);
            if ($suffix !== null && $suffix > $max) {
                $max = $suffix;
            }
        }

        return $max;
    }

    private function extractSequenceInt(string $number): ?int
    {
        $trimmed = trim($number);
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
}
