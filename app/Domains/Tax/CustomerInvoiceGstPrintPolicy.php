<?php

declare(strict_types=1);

namespace App\Domains\Tax;

use App\Domains\Company\Enums\GstRegistrationType;

/**
 * Invoice print GST visibility from the stored invoice snapshot only.
 *
 * Current company or branch GST settings must not rewrite historical prints.
 * A registered issuer with a 0% rate still shows GST details.
 */
final class CustomerInvoiceGstPrintPolicy
{
    /**
     * @param  array<string, mixed>|null  $snapshot
     */
    public function hidesGstDetails(?array $snapshot): bool
    {
        $snapshot = is_array($snapshot) ? $snapshot : [];
        $registration = strtolower(trim((string) ($snapshot['gst_registration_type'] ?? '')));

        if ($registration === GstRegistrationType::Unregistered->value) {
            return true;
        }

        if (in_array($registration, [
            GstRegistrationType::Regular->value,
            GstRegistrationType::Composition->value,
        ], true)) {
            return false;
        }

        if (filled($snapshot['supplier_gstin'] ?? null)) {
            return false;
        }

        $gstAmount = (string) ($snapshot['gst_amount'] ?? '0');

        return ! is_numeric($gstAmount) || bccomp($gstAmount, '0', 2) !== 1;
    }

    public function documentHeading(bool $hideGstDetails, bool $compact = false): string
    {
        if ($hideGstDetails) {
            return $compact ? 'INVOICE (COMPACT)' : 'INVOICE';
        }

        return $compact ? 'TAX INVOICE (COMPACT)' : 'TAX INVOICE';
    }

    /**
     * @param  array<string, mixed>|null  $snapshot
     */
    public function snapshotSupplierGstin(?array $snapshot): ?string
    {
        $gstin = is_array($snapshot) ? ($snapshot['supplier_gstin'] ?? null) : null;

        return filled($gstin) ? (string) $gstin : null;
    }
}
