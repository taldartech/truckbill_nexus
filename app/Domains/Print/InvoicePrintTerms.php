<?php

declare(strict_types=1);

namespace App\Domains\Print;

use App\Models\Branch;
use App\Models\BrokerInvoice;
use App\Models\Company;
use App\Models\SubscriptionInvoice;
use App\Rules\IndianMobileNumber;

/**
 * Central invoice Terms & Conditions resolution for print, PDF, and attachments.
 *
 * Issued customer invoices use the snapshot captured at issue time. Sample
 * previews use the company's live configuration. Subscription invoices use the
 * Platform Billing Profile snapshot, never company print settings.
 *
 * Invoice print phone and email are optional customer-invoice header contacts.
 * They override branch and company master contacts independently and never
 * change the company's primary registered mobile or email.
 */
final class InvoicePrintTerms
{
    public const MAX_LENGTH = 4000;

    public const PHONE_MAX_LENGTH = 20;

    public const EMAIL_MAX_LENGTH = 255;

    /**
     * @return array{enabled: bool, terms: string|null, phone: string|null, email: string|null}
     */
    public function snapshotForCompany(Company|string $company): array
    {
        $record = $company instanceof Company
            ? $company
            : Company::query()->whereKey($company)->first();

        if ($record === null) {
            return ['enabled' => false, 'terms' => null, 'phone' => null, 'email' => null];
        }

        $terms = $this->normalize($record->invoice_terms);

        return [
            'enabled' => (bool) $record->invoice_terms_enabled && $terms !== null,
            'terms' => $terms,
            'phone' => $this->normalizePhone($record->invoice_print_phone),
            'email' => $this->normalizeEmail($record->invoice_print_email),
        ];
    }

    public function textForInvoice(BrokerInvoice $invoice): ?string
    {
        $snapshot = $invoice->print_terms_snapshot;
        if (! is_array($snapshot)) {
            return null;
        }

        if (! (bool) ($snapshot['enabled'] ?? false)) {
            return null;
        }

        return $this->normalize($snapshot['terms'] ?? null);
    }

    /**
     * @return array{phone: string|null, email: string|null}
     */
    public function contactForInvoice(BrokerInvoice $invoice): array
    {
        $snapshot = $invoice->print_terms_snapshot;
        if (! is_array($snapshot)) {
            return ['phone' => null, 'email' => null];
        }

        return [
            'phone' => $this->normalizePhone($snapshot['phone'] ?? null),
            'email' => $this->normalizeEmail($snapshot['email'] ?? null),
        ];
    }

    public function textForCompanyPreview(Company $company, ?bool $enabled = null, mixed $terms = null): ?string
    {
        $resolvedEnabled = $enabled ?? (bool) $company->invoice_terms_enabled;
        $resolvedTerms = $this->normalize($terms ?? $company->invoice_terms);

        if (! $resolvedEnabled) {
            return null;
        }

        return $resolvedTerms;
    }

    /**
     * @return array{phone: string|null, email: string|null}
     */
    public function contactForCompanyPreview(Company $company, mixed $phone = null, mixed $email = null): array
    {
        return [
            'phone' => $this->normalizePhone($phone ?? $company->invoice_print_phone),
            'email' => $this->normalizeEmail($email ?? $company->invoice_print_email),
        ];
    }

    /**
     * Resolve invoice header contacts: custom print values, then branch, then company.
     *
     * @return array{phone: string|null, email: string|null}
     */
    public function headerContactForInvoice(BrokerInvoice $invoice, Company $company, ?Branch $branch): array
    {
        $custom = $this->contactForInvoice($invoice);

        return $this->resolveHeaderContact($custom['phone'], $custom['email'], $company, $branch);
    }

    /**
     * @return array{phone: string|null, email: string|null}
     */
    public function headerContactForCompanyPreview(Company $company, ?Branch $branch, mixed $phone = null, mixed $email = null): array
    {
        $custom = $this->contactForCompanyPreview($company, $phone, $email);

        return $this->resolveHeaderContact($custom['phone'], $custom['email'], $company, $branch);
    }

    /**
     * @return array{phone: string|null, email: string|null}
     */
    private function resolveHeaderContact(?string $customPhone, ?string $customEmail, Company $company, ?Branch $branch): array
    {
        return [
            'phone' => $this->firstFilled($customPhone, $branch?->contact_number, $company->mobile),
            'email' => $this->firstFilled($customEmail, $company->email),
        ];
    }

    private function firstFilled(mixed ...$values): ?string
    {
        foreach ($values as $value) {
            if (! is_string($value) && ! is_int($value)) {
                continue;
            }

            $trimmed = trim((string) $value);
            if ($trimmed !== '') {
                return $trimmed;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>|null  $supplierSnapshot
     */
    public function textForSubscriptionSnapshot(?array $supplierSnapshot): ?string
    {
        if ($supplierSnapshot === null) {
            return null;
        }

        if (! array_key_exists('print_invoice_terms', $supplierSnapshot)) {
            return null;
        }

        if (! (bool) $supplierSnapshot['print_invoice_terms']) {
            return null;
        }

        return $this->normalize($supplierSnapshot['notes_terms'] ?? null);
    }

    public function textForSubscriptionInvoice(SubscriptionInvoice $invoice): ?string
    {
        $snapshot = is_array($invoice->supplier_snapshot) ? $invoice->supplier_snapshot : null;

        return $this->textForSubscriptionSnapshot($snapshot);
    }

    public function normalize(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $normalized = str_replace(["\r\n", "\r"], "\n", $value);
        $normalized = trim($normalized);

        return $normalized === '' ? null : $normalized;
    }

    public function normalizePhone(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $trimmed = trim((string) $value);
        if ($trimmed === '') {
            return null;
        }

        $digits = IndianMobileNumber::normalizeExternal($trimmed);

        return IndianMobileNumber::isValid($digits) ? $digits : null;
    }

    public function normalizeEmail(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
