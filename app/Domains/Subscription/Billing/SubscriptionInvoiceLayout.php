<?php

declare(strict_types=1);

namespace App\Domains\Subscription\Billing;

use App\Domains\Subscription\Support\DecimalMath;
use App\Models\SubscriptionInvoice;
use App\Support\Formatting\DisplayNumberFormatter;
use Carbon\CarbonImmutable;

/**
 * Builds the customer-facing subscription invoice layout from immutable snapshots.
 */
final class SubscriptionInvoiceLayout
{
    /**
     * @param  array<string, mixed>  $presentation
     * @return array<string, mixed>
     */
    public function fromPresentation(SubscriptionInvoice $invoice, array $presentation): array
    {
        $invoice->loadMissing('paymentIntent');

        $supplier = is_array($presentation['supplier'] ?? null) ? $presentation['supplier'] : [];
        $customer = is_array($presentation['customer'] ?? null) ? $presentation['customer'] : [];
        $invoiceMeta = is_array($presentation['invoice'] ?? null) ? $presentation['invoice'] : [];
        $totals = is_array($presentation['totals'] ?? null) ? $presentation['totals'] : [];
        $pricing = is_array($presentation['pricing_snapshot'] ?? null) ? $presentation['pricing_snapshot'] : [];
        $lineItems = is_array($presentation['line_items'] ?? null) ? $presentation['line_items'] : [];

        $isCreditNote = ($invoiceMeta['document_type'] ?? $invoice->document_type) === 'credit_note';
        $heading = $this->heading((string) ($presentation['document_title'] ?? ''), $isCreditNote);
        $invoiceNumber = filled($invoiceMeta['invoice_number'] ?? null)
            ? (string) $invoiceMeta['invoice_number']
            : 'Pending Approval';
        $invoiceDate = $this->printDate($invoiceMeta['invoice_date'] ?? $invoiceMeta['payment_date'] ?? null);
        $paymentDate = $this->printDate($invoiceMeta['payment_date'] ?? $invoiceMeta['invoice_date'] ?? null);
        $includes = $this->includesFromCapacity(
            is_array($pricing['included_capacity'] ?? null) ? $pricing['included_capacity'] : null,
        );
        $validity = $this->validityLine(
            $invoiceMeta['service_period_start'] ?? null,
            $invoiceMeta['service_period_end'] ?? null,
        );
        $tenureLabel = $this->tenureChargeLabel($pricing['tenure'] ?? $invoice->purchase_type);
        $currentSac = (string) config('subscription.billing.default_sac_code', '998315');
        $storedSac = filled($invoiceMeta['sac_code'] ?? null)
            ? (string) $invoiceMeta['sac_code']
            : (filled($invoice->sac_code) ? (string) $invoice->sac_code : $currentSac);
        $sacReview = $invoice->isApprovedForCustomer() && $storedSac !== '' && $storedSac !== $currentSac
            ? 'Historical SAC '.$storedSac.' differs from current subscription SAC '.$currentSac.'. Issued invoice data was not rewritten.'
            : null;

        $items = [];
        foreach ($lineItems as $index => $item) {
            if (! is_array($item)) {
                continue;
            }
            $quantity = DecimalMath::of((string) ($item['quantity'] ?? '1'), 3);
            if (DecimalMath::compare($quantity, '0', 3) === 0) {
                $quantity = '1.000';
            }
            $amount = DecimalMath::of((string) ($item['amount'] ?? '0.00'), 2);
            $price = DecimalMath::div($amount, $quantity, 2);
            $title = $this->itemTitle($item);
            $subtitle = $this->itemSubtitle($item, $title, $tenureLabel);

            $items[] = [
                'title' => $title,
                'subtitle' => $subtitle,
                'includes' => $index === 0 ? $includes : [],
                'quantity' => DisplayNumberFormatter::quantity($quantity),
                'price' => DisplayNumberFormatter::amount($price),
                'amount' => DisplayNumberFormatter::amount($amount),
            ];
        }

        $summary = [
            ['label' => 'Subtotal:', 'amount' => DisplayNumberFormatter::amount($totals['subtotal_amount'] ?? '0.00'), 'emphasis' => false],
        ];
        if (DecimalMath::compare(DecimalMath::of((string) ($totals['discount_amount'] ?? '0.00'), 2), '0.00', 2) > 0) {
            $summary[] = [
                'label' => 'Discount:',
                'amount' => '- '.DisplayNumberFormatter::amount($totals['discount_amount'] ?? '0.00'),
                'emphasis' => false,
            ];
        }

        $gstin = filled($supplier['gstin'] ?? null) ? (string) $supplier['gstin'] : null;
        $gstPercent = DisplayNumberFormatter::percent($totals['gst_rate_percent'] ?? 0);
        $halfPercent = DisplayNumberFormatter::percent(((float) ($totals['gst_rate_percent'] ?? 0)) / 2);
        if ((bool) ($invoiceMeta['is_inter_state'] ?? false) || DecimalMath::compare(DecimalMath::of((string) ($totals['igst_amount'] ?? '0.00'), 2), '0.00', 2) > 0) {
            $summary[] = [
                'label' => $this->taxLabel('IGST', $gstPercent, $gstin),
                'amount' => DisplayNumberFormatter::amount($totals['igst_amount'] ?? '0.00'),
                'emphasis' => false,
            ];
        } elseif (
            DecimalMath::compare(DecimalMath::of((string) ($totals['cgst_amount'] ?? '0.00'), 2), '0.00', 2) > 0
            || DecimalMath::compare(DecimalMath::of((string) ($totals['sgst_amount'] ?? '0.00'), 2), '0.00', 2) > 0
        ) {
            $summary[] = [
                'label' => $this->taxLabel('CGST', $halfPercent, $gstin),
                'amount' => DisplayNumberFormatter::amount($totals['cgst_amount'] ?? '0.00'),
                'emphasis' => false,
            ];
            $summary[] = [
                'label' => $this->taxLabel('SGST', $halfPercent, $gstin),
                'amount' => DisplayNumberFormatter::amount($totals['sgst_amount'] ?? '0.00'),
                'emphasis' => false,
            ];
        }

        $summary[] = [
            'label' => 'Total:',
            'amount' => DisplayNumberFormatter::amount($totals['amount'] ?? '0.00'),
            'emphasis' => true,
        ];

        $payments = [];
        if (! $isCreditNote && (bool) ($presentation['is_approved'] ?? false)) {
            $payments[] = [
                'label' => 'Payment on '.$paymentDate.' using '.$this->paymentMethodLabel($invoice).':',
                'amount' => DisplayNumberFormatter::amount($totals['amount'] ?? '0.00'),
            ];
        }

        $kind = $isCreditNote ? 'Tax Credit Note' : ($heading === 'TAX INVOICE' ? 'Tax Invoice' : 'Subscription Invoice');

        return [
            'heading' => $heading,
            'document_kind' => $kind,
            'invoice_number' => $invoiceNumber,
            'invoice_date' => $invoiceDate,
            'sac_code' => $currentSac,
            'stored_sac_code' => $storedSac,
            'sac_review' => $sacReview,
            'footer_label' => $kind.' #'.$invoiceNumber,
            'supplier' => $this->supplierBlock($supplier),
            'customer' => $this->customerBlock($customer),
            'items' => $items,
            'validity' => $validity,
            'totals' => $summary,
            'payments' => $payments,
            'notes_terms' => filled($supplier['notes_terms'] ?? null) ? (string) $supplier['notes_terms'] : null,
            'bank' => $this->bankBlock($supplier),
            'credit_note_reason' => filled($invoiceMeta['credit_note_reason'] ?? null)
                ? (string) $invoiceMeta['credit_note_reason']
                : null,
        ];
    }

    private function heading(string $documentTitle, bool $isCreditNote): string
    {
        if ($isCreditNote) {
            return 'TAX CREDIT NOTE';
        }

        return strtoupper($documentTitle !== '' ? $documentTitle : 'Subscription Invoice');
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function itemTitle(array $item): string
    {
        $name = trim((string) ($item['name'] ?? ''));
        if ($name !== '') {
            return $name;
        }

        $description = trim((string) ($item['description'] ?? ''));

        return $description !== '' ? $description : 'Subscription Item';
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function itemSubtitle(array $item, string $title, ?string $tenureLabel): ?string
    {
        $description = trim((string) ($item['description'] ?? ''));
        if ($description === '') {
            return $tenureLabel;
        }
        if ($description === $title) {
            return null;
        }

        $remainder = $description;
        if (str_starts_with($description, $title)) {
            $remainder = trim(substr($description, strlen($title)));
            $remainder = trim($remainder, " \t:-");
            $remainder = $this->unwrapParentheses($remainder);
        }

        if (preg_match('/^x\s*\d+(?:\s+(.+))?$/i', $remainder, $matches) === 1) {
            $remainder = $this->unwrapParentheses(trim((string) ($matches[1] ?? '')));
        }

        $normalized = $this->subscriptionPeriodLabel($remainder);
        if ($normalized !== null) {
            return $normalized;
        }

        if ($remainder === '') {
            return $tenureLabel;
        }

        return $remainder;
    }

    private function unwrapParentheses(string $value): string
    {
        $value = trim($value);
        if (str_starts_with($value, '(') && str_ends_with($value, ')')) {
            return trim(substr($value, 1, -1));
        }

        return $value;
    }

    private function subscriptionPeriodLabel(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        if (preg_match('/^(Renewal|Prorated|Mid-term add|Upgrade delta(?: prorated)?)\s*·\s*(.+)$/i', $value, $matches) === 1) {
            $inner = $this->subscriptionPeriodLabel(trim($matches[2])) ?? trim($matches[2]);

            return $matches[1].' · '.$inner;
        }

        if (preg_match('/^(Yearly|Annual|Monthly)\s*\((.+)\)$/i', $value, $matches) === 1) {
            $period = strcasecmp($matches[1], 'Monthly') === 0 ? 'Monthly' : 'Yearly';

            return $period.' Subscription ('.$matches[2].')';
        }

        if (preg_match('/^(Yearly|Annual|Monthly)$/i', $value) === 1) {
            return (strcasecmp($value, 'Monthly') === 0 ? 'Monthly' : 'Yearly').' Subscription';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $supplier
     * @return array<string, mixed>
     */
    private function supplierBlock(array $supplier): array
    {
        $cityLine = $this->cityStatePinLine(
            (string) ($supplier['city'] ?? ''),
            (string) ($supplier['state_name'] ?? ''),
            (string) ($supplier['pin_code'] ?? ''),
        );

        return [
            'legal_name' => (string) ($supplier['legal_name'] ?? ''),
            'gstin_line' => filled($supplier['gstin'] ?? null)
                ? '( GSTIN '.(string) $supplier['gstin'].' )'
                : null,
            'address_lines' => array_values(array_filter([
                ...$this->splitAddress((string) ($supplier['registered_address'] ?? '')),
                $cityLine !== '' ? $cityLine : null,
                'India',
            ])),
            'phone' => filled($supplier['contact_number'] ?? null) ? (string) $supplier['contact_number'] : null,
            'website' => filled($supplier['website'] ?? null) ? (string) $supplier['website'] : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $customer
     * @return array<string, mixed>
     */
    private function customerBlock(array $customer): array
    {
        $name = (string) ($customer['legal_name'] ?? '');
        $gstin = filled($customer['gstin'] ?? null) ? (string) $customer['gstin'] : null;
        $cityLine = $this->cityStatePinLine(
            (string) ($customer['city'] ?? ''),
            (string) ($customer['state'] ?? ''),
            (string) ($customer['pin_code'] ?? ''),
        );

        return [
            'name_line' => $gstin !== null ? $name.' (GSTIN: '.$gstin.')' : $name,
            'contact_person' => filled($customer['contact_person'] ?? null) ? (string) $customer['contact_person'] : null,
            'address_lines' => array_values(array_filter([
                ...$this->splitAddress((string) ($customer['registered_address'] ?? '')),
                $cityLine !== '' ? $cityLine : null,
                'India',
            ])),
            'phone' => filled($customer['contact_number'] ?? null) ? (string) $customer['contact_number'] : null,
            'email' => filled($customer['email'] ?? null) ? (string) $customer['email'] : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $supplier
     * @return array<string, string>|null
     */
    private function bankBlock(array $supplier): ?array
    {
        if (! filled($supplier['bank_account_number'] ?? null) && ! filled($supplier['bank_ifsc'] ?? null) && ! filled($supplier['bank_name'] ?? null)) {
            return null;
        }

        $legal = (string) ($supplier['legal_name'] ?? '');
        $pan = filled($supplier['pan'] ?? null) ? (string) $supplier['pan'] : null;

        return [
            'legal_name_pan' => $pan !== null ? $legal.' (PAN no. : '.$pan.')' : $legal,
            'account_line' => 'A/C No. : '.(filled($supplier['bank_account_number'] ?? null) ? (string) $supplier['bank_account_number'] : '—')
                .' || IFSC : '.(filled($supplier['bank_ifsc'] ?? null) ? (string) $supplier['bank_ifsc'] : '—'),
            'bank_name' => filled($supplier['bank_name'] ?? null) ? (string) $supplier['bank_name'] : null,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $capacity
     * @return list<string>
     */
    private function includesFromCapacity(?array $capacity): array
    {
        if ($capacity === null) {
            return [];
        }

        $lines = [];
        $brokerUnlimited = (bool) ($capacity['broker_credits_unlimited'] ?? false);
        $partloadUnlimited = (bool) ($capacity['partload_credits_unlimited'] ?? false);
        if ($brokerUnlimited || $partloadUnlimited) {
            $lines[] = 'Unlimited LRs';
        } else {
            $lrCredits = (int) ($capacity['lr_credits_broker'] ?? 0) + (int) ($capacity['lr_credits_partload'] ?? 0);
            if ($lrCredits > 0) {
                $lines[] = $lrCredits.' LRs';
            }
        }

        if ((bool) ($capacity['branches_unlimited'] ?? false)) {
            $lines[] = 'Unlimited branches';
        } elseif ((int) ($capacity['included_branches'] ?? 0) > 0) {
            $branches = (int) $capacity['included_branches'];
            $lines[] = $branches.' '.($branches === 1 ? 'branch' : 'branches');
        }

        if ((bool) ($capacity['seats_unlimited'] ?? false)) {
            $lines[] = 'Unlimited users';
        } elseif ((int) ($capacity['seats_per_included_branch'] ?? 0) > 0) {
            $seats = (int) $capacity['seats_per_included_branch'];
            $lines[] = $seats.' '.($seats === 1 ? 'user' : 'users').' per branch';
        } elseif ((int) ($capacity['included_seats'] ?? 0) > 0) {
            $seats = (int) $capacity['included_seats'];
            $lines[] = $seats.' '.($seats === 1 ? 'user' : 'users');
        }

        if ((bool) ($capacity['storage_unlimited'] ?? false)) {
            $lines[] = 'Unlimited storage';
        } elseif ((int) ($capacity['included_storage_gb'] ?? 0) > 0) {
            $lines[] = ((int) $capacity['included_storage_gb']).' GB storage';
        }

        if ((bool) ($capacity['vehicles_unlimited'] ?? false)) {
            $lines[] = 'Unlimited vehicles';
        } elseif (is_numeric($capacity['ownfleet_vehicles'] ?? null) && (int) $capacity['ownfleet_vehicles'] > 0) {
            $vehicles = (int) $capacity['ownfleet_vehicles'];
            $lines[] = $vehicles.' '.($vehicles === 1 ? 'vehicle' : 'vehicles');
        }

        return $lines;
    }

    private function validityLine(mixed $start, mixed $end): ?string
    {
        if (! filled($start) || ! filled($end)) {
            return null;
        }

        return 'Valid from '.$this->validityDate((string) $start).' to '.$this->validityDate((string) $end).'.';
    }

    private function tenureChargeLabel(mixed $tenure): ?string
    {
        $value = strtolower(trim((string) $tenure));
        if ($value === '') {
            return null;
        }

        if (str_contains($value, 'month') && ! str_contains($value, '12')) {
            return 'Monthly Subscription (1 month)';
        }

        if (str_contains($value, 'year') || str_contains($value, 'annual')) {
            return 'Yearly Subscription (12 months)';
        }

        return ucfirst(str_replace('_', ' ', $value));
    }

    private function taxLabel(string $tax, string $percent, ?string $gstin): string
    {
        return $gstin !== null
            ? $tax.' '.$percent.' (GSTIN '.$gstin.'):'
            : $tax.' '.$percent.':';
    }

    private function paymentMethodLabel(SubscriptionInvoice $invoice): string
    {
        $intent = $invoice->paymentIntent;
        $gateway = strtolower((string) ($intent !== null ? $intent->gateway : ''));

        return match ($gateway) {
            'direct_payment', 'bank', 'offline', 'manual' => 'a bank payment',
            'razorpay' => 'Razorpay',
            default => 'a recorded payment',
        };
    }

    private function printDate(mixed $value): string
    {
        if (! filled($value)) {
            return '—';
        }

        return CarbonImmutable::parse((string) $value, 'Asia/Kolkata')->format('F j, Y');
    }

    private function validityDate(string $value): string
    {
        return CarbonImmutable::parse($value, 'Asia/Kolkata')->format('j F Y');
    }

    private function cityStatePinLine(string $city, string $state, string $pin): string
    {
        $locality = trim(implode(', ', array_filter([trim($city), trim($state)])));

        return trim($locality.($pin !== '' ? ' '.trim($pin) : ''));
    }

    /**
     * @return list<string>
     */
    private function splitAddress(string $address): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", trim($address));
        if ($normalized === '') {
            return [];
        }

        return array_values(array_filter(array_map(trim(...), explode("\n", $normalized))));
    }
}
