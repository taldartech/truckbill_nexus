<?php

declare(strict_types=1);

namespace App\Domains\CustomerInvoice\Ftl;

use App\Domains\CustomerInvoice\Enums\InvoiceAdjustmentTaxTreatment;
use App\Domains\OwnFleet\Invoice\Enums\TripInvoiceChargeType;
use Illuminate\Validation\ValidationException;

/**
 * Shared OwnFleet-style invoice charge rows for trip invoices and unified FTL invoices (Rules §10).
 *
 * Charges are included in GST. Invoice deductions reduce the taxable value before GST.
 * After-GST rebates are not accepted on these lines.
 */
final class FtlInvoiceChargeNormalizer
{
    public const CHARGE_AFTER_GST_MESSAGE = 'Additional charges are included in GST and cannot be applied after GST.';

    public const DEDUCTION_AFTER_GST_MESSAGE = 'Deductions reduce the taxable value before GST. After-GST rebates are not allowed on the invoice.';

    /**
     * @param  array<mixed>  $raw
     * @return list<array{charge_type: TripInvoiceChargeType, description: string, amount: numeric-string, tax_treatment: InvoiceAdjustmentTaxTreatment}>
     */
    public function normalize(array $raw): array
    {
        $normalized = [];
        foreach ($raw as $index => $row) {
            if (! is_array($row)) {
                continue;
            }

            $type = TripInvoiceChargeType::tryFrom((string) ($row['charge_type'] ?? ''));
            if ($type === null) {
                throw ValidationException::withMessages([
                    "charges.{$index}.charge_type" => 'Invalid additional charge type.',
                ]);
            }

            $description = trim((string) ($row['description'] ?? ''));
            if ($description === '') {
                throw ValidationException::withMessages([
                    "charges.{$index}.description" => 'Description is required.',
                ]);
            }

            $amount = $this->money($row['amount'] ?? null, "charges.{$index}.amount");
            if (bccomp($amount, '0', 2) !== 1) {
                throw ValidationException::withMessages([
                    "charges.{$index}.amount" => 'Additional charge amount must be positive.',
                ]);
            }

            $normalized[] = [
                'charge_type' => $type,
                'description' => $description,
                'amount' => $amount,
                'tax_treatment' => $this->beforeGst(
                    $row['tax_treatment'] ?? null,
                    "charges.{$index}.tax_treatment",
                    self::CHARGE_AFTER_GST_MESSAGE,
                ),
            ];
        }

        return $normalized;
    }

    /**
     * @param  array<mixed>  $raw
     * @return list<array{description: string, amount: numeric-string, tax_treatment: InvoiceAdjustmentTaxTreatment}>
     */
    public function normalizeDeductions(array $raw): array
    {
        $normalized = [];
        foreach ($raw as $index => $row) {
            if (! is_array($row)) {
                continue;
            }

            $description = trim((string) ($row['description'] ?? ''));
            if ($description === '') {
                throw ValidationException::withMessages([
                    "deductions.{$index}.description" => 'Deduction description is required.',
                ]);
            }

            $amount = $this->money($row['amount'] ?? null, "deductions.{$index}.amount");
            if (bccomp($amount, '0', 2) !== 1) {
                throw ValidationException::withMessages([
                    "deductions.{$index}.amount" => 'Deduction amount must be positive.',
                ]);
            }

            $normalized[] = [
                'description' => $description,
                'amount' => $amount,
                'tax_treatment' => $this->beforeGst(
                    $row['tax_treatment'] ?? null,
                    "deductions.{$index}.tax_treatment",
                    self::DEDUCTION_AFTER_GST_MESSAGE,
                ),
            ];
        }

        return $normalized;
    }

    /**
     * @param  list<array{amount: numeric-string}>  $rows
     * @return numeric-string
     */
    public function total(array $rows): string
    {
        $sum = '0.00';
        foreach ($rows as $row) {
            $sum = bcadd($sum, $row['amount'], 2);
        }

        return $sum;
    }

    private function beforeGst(mixed $value, string $field, string $message): InvoiceAdjustmentTaxTreatment
    {
        if ($value === null || $value === '') {
            return InvoiceAdjustmentTaxTreatment::BeforeGst;
        }

        $treatment = InvoiceAdjustmentTaxTreatment::tryFrom((string) $value);
        if ($treatment !== InvoiceAdjustmentTaxTreatment::BeforeGst) {
            throw ValidationException::withMessages([$field => $message]);
        }

        return $treatment;
    }

    /**
     * @return numeric-string
     */
    private function money(mixed $value, string $field): string
    {
        if (! is_numeric($value)) {
            throw ValidationException::withMessages([$field => 'A valid amount is required.']);
        }

        return number_format((float) $value, 2, '.', '');
    }
}
