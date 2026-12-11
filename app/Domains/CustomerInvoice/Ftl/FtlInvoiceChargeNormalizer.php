<?php

declare(strict_types=1);

namespace App\Domains\CustomerInvoice\Ftl;

use App\Domains\OwnFleet\Invoice\Enums\TripInvoiceChargeType;
use Illuminate\Validation\ValidationException;

/**
 * Shared OwnFleet-style invoice charge rows for trip invoices and unified FTL invoices (Rules §10).
 */
final class FtlInvoiceChargeNormalizer
{
    /**
     * @param  array<mixed>  $raw
     * @return list<array{charge_type: TripInvoiceChargeType, description: string, amount: numeric-string, tax_treatment: 'taxable'|'non_taxable'}>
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

            $treatment = (string) ($row['tax_treatment'] ?? 'taxable');
            if (! in_array($treatment, ['taxable', 'non_taxable'], true)) {
                throw ValidationException::withMessages([
                    "charges.{$index}.tax_treatment" => 'Invalid charge tax treatment.',
                ]);
            }

            $normalized[] = [
                'charge_type' => $type,
                'description' => $description,
                'amount' => $amount,
                'tax_treatment' => $treatment,
            ];
        }

        return $normalized;
    }

    /**
     * @param  array<mixed>  $raw
     * @return list<array{description: string, amount: numeric-string, tax_treatment: 'taxable'|'non_taxable'}>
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

            $treatment = (string) ($row['tax_treatment'] ?? 'taxable');
            if (! in_array($treatment, ['taxable', 'non_taxable'], true)) {
                throw ValidationException::withMessages([
                    "deductions.{$index}.tax_treatment" => 'Invalid deduction tax treatment.',
                ]);
            }

            $normalized[] = [
                'description' => $description,
                'amount' => $amount,
                'tax_treatment' => $treatment,
            ];
        }

        return $normalized;
    }

    /**
     * @param  list<array{charge_type: TripInvoiceChargeType, description: string, amount: numeric-string, tax_treatment?: 'taxable'|'non_taxable'}>  $charges
     * @return numeric-string
     */
    public function total(array $charges): string
    {
        $sum = '0.00';
        foreach ($charges as $charge) {
            $sum = bcadd($sum, $charge['amount'], 2);
        }

        return $sum;
    }

    /**
     * @param  list<array{charge_type: TripInvoiceChargeType, description: string, amount: numeric-string, tax_treatment?: 'taxable'|'non_taxable'}>  $charges
     * @return array{taxable: numeric-string, non_taxable: numeric-string, total: numeric-string}
     */
    public function chargeTotals(array $charges): array
    {
        return $this->splitByTaxTreatment($charges);
    }

    /**
     * @param  list<array{description: string, amount: numeric-string, tax_treatment: 'taxable'|'non_taxable'}>  $deductions
     * @return array{taxable: numeric-string, non_taxable: numeric-string, total: numeric-string}
     */
    public function deductionTotals(array $deductions): array
    {
        return $this->splitByTaxTreatment($deductions);
    }

    /**
     * @param  list<array{amount: numeric-string, tax_treatment?: 'taxable'|'non_taxable'}>  $rows
     * @return array{taxable: numeric-string, non_taxable: numeric-string, total: numeric-string}
     */
    private function splitByTaxTreatment(array $rows): array
    {
        $taxable = '0.00';
        $nonTaxable = '0.00';
        foreach ($rows as $row) {
            if (($row['tax_treatment'] ?? 'taxable') === 'non_taxable') {
                $nonTaxable = bcadd($nonTaxable, $row['amount'], 2);
            } else {
                $taxable = bcadd($taxable, $row['amount'], 2);
            }
        }

        return [
            'taxable' => $taxable,
            'non_taxable' => $nonTaxable,
            'total' => bcadd($taxable, $nonTaxable, 2),
        ];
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
