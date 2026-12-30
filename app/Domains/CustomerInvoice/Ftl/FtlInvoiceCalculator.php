<?php

declare(strict_types=1);

namespace App\Domains\CustomerInvoice\Ftl;

use App\Domains\Broker\Enums\BrokerAdjustmentType;
use App\Domains\Company\Enums\GstRegistrationType;
use App\Domains\Company\Enums\TaxLiability;
use App\Domains\CustomerInvoice\Enums\InvoiceAdjustmentTaxTreatment;
use App\Domains\OwnFleet\Invoice\Enums\TripInvoiceChargeType;
use App\Domains\Tax\EffectiveGstConfigurationResolver;
use App\Models\Branch;
use App\Models\BrokerAdjustment;
use App\Models\Company;
use App\Models\GstRate;
use App\Models\LorryReceipt;
use App\Models\Party;
use App\Models\State;
use App\Models\TripRouteLeg;
use App\Support\Presentation\PostalAddressFormatter;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Authoritative customer billing amounts for FTL (Broker + OwnFleet) invoices (Rules §10 / §11).
 *
 * Line: Bilty freight + LR additional charges − customer shortage / damage deductions (Broker hires),
 * floored at zero. Invoice: GST on the summed taxable amount under the effective Branch/Company GST
 * configuration; RCM shows GST without collecting it. Round Off stays 0.00 with no rounding
 * (PO-FTL-ROUNDOFF Accepted). Invoice-level custom charges (PO-FTL-OWNFLEET-EXTRAS) and invoice
 * deductions both adjust the taxable value before GST. The invoice total must be greater than zero.
 * TDS basis remains base freight only (Rules §10).
 */
final class FtlInvoiceCalculator
{
    public const ROUND_OFF = '0.00';

    public const NON_POSITIVE_TOTAL = 'Invoice total must be greater than zero.';

    public const DEDUCTIONS_EXCEED_TAXABLE = 'Taxable deductions cannot exceed the invoice taxable amount.';

    public function __construct(
        private readonly EffectiveGstConfigurationResolver $gstResolver = new EffectiveGstConfigurationResolver,
    ) {}

    /**
     * @param  iterable<LorryReceipt>  $receipts  Receipts with `lorryHire` loaded.
     * @return array<string, array{freight_amount: numeric-string, charges_amount: numeric-string, shortage_damage_amount: numeric-string, line_total: numeric-string}>
     */
    public function lineAmounts(iterable $receipts): array
    {
        $receipts = Collection::make($receipts);
        $deductionsByHire = $this->shortageDamageByHire(
            $receipts->map(fn (LorryReceipt $receipt): ?string => $receipt->lorryHire?->id)->filter()->unique()->values()->all(),
        );

        $lines = [];
        foreach ($receipts as $receipt) {
            $freight = $this->decimal($receipt->freight_total);
            $charges = $this->decimal($receipt->additional_charges_total);
            $deduction = $deductionsByHire[(string) $receipt->lorryHire?->id] ?? '0.00';
            $lineTotal = bcsub(bcadd($freight, $charges, 2), $deduction, 2);

            $lines[(string) $receipt->id] = [
                'freight_amount' => $freight,
                'charges_amount' => $charges,
                'shortage_damage_amount' => $deduction,
                'line_total' => bccomp($lineTotal, '0', 2) === -1 ? '0.00' : $lineTotal,
            ];
        }

        return $lines;
    }

    /**
     * @param  iterable<TripRouteLeg>  $legs
     * @return array<string, array{freight_amount: numeric-string, charges_amount: numeric-string, shortage_damage_amount: numeric-string, line_total: numeric-string}>
     */
    public function legLineAmounts(iterable $legs): array
    {
        $out = [];
        foreach ($legs as $leg) {
            $freight = $this->decimal($leg->freight_amount);
            $out[(string) $leg->id] = [
                'freight_amount' => $freight,
                'charges_amount' => '0.00',
                'shortage_damage_amount' => '0.00',
                'line_total' => $freight,
            ];
        }

        return $out;
    }

    /**
     * @param  iterable<int, LorryReceipt>  $receipts
     * @param  iterable<int, TripRouteLeg>  $legs
     * @param  list<array{charge_type: TripInvoiceChargeType, description: string, amount: numeric-string, tax_treatment: InvoiceAdjustmentTaxTreatment}>|numeric-string  $invoiceCharges
     * @param  list<array{description: string, amount: numeric-string, tax_treatment: InvoiceAdjustmentTaxTreatment}>  $invoiceDeductions
     * @return array<string, mixed>
     */
    public function invoiceTotalsForItems(
        Company $company,
        Branch $branch,
        iterable $receipts,
        iterable $legs,
        ?Party $billingCustomer,
        array|string $invoiceCharges = [],
        array $invoiceDeductions = [],
    ): array {
        $receipts = Collection::make($receipts);
        $legs = Collection::make($legs);
        $lines = $this->lineAmounts($receipts);
        $legLines = $this->legLineAmounts($legs);

        $freight = '0.00';
        $charges = '0.00';
        $deductions = '0.00';
        $taxableBase = '0.00';
        foreach ([$lines, $legLines] as $group) {
            foreach ($group as $line) {
                $freight = bcadd($freight, $line['freight_amount'], 2);
                $charges = bcadd($charges, $line['charges_amount'], 2);
                $deductions = bcadd($deductions, $line['shortage_damage_amount'], 2);
                $taxableBase = bcadd($taxableBase, $line['line_total'], 2);
            }
        }

        $normalizer = new FtlInvoiceChargeNormalizer;
        $invoiceChargesTotal = is_string($invoiceCharges)
            ? $this->decimal($invoiceCharges)
            : $normalizer->total($invoiceCharges);
        $invoiceDeductionsTotal = $normalizer->total($invoiceDeductions);

        $taxableBase = bcadd($taxableBase, $invoiceChargesTotal, 2);
        $taxableAfterDeduction = bcsub($taxableBase, $invoiceDeductionsTotal, 2);
        if (bccomp($taxableAfterDeduction, '0', 2) === -1) {
            throw ValidationException::withMessages([
                'deductions' => self::DEDUCTIONS_EXCEED_TAXABLE,
            ]);
        }

        $chargedWeight = '0.000';
        foreach ($receipts as $receipt) {
            foreach ($receipt->goodsRows as $row) {
                $chargedWeight = bcadd($chargedWeight, number_format((float) $row->charged_weight, 3, '.', ''), 3);
            }
        }
        foreach ($legs as $leg) {
            $chargedWeight = bcadd($chargedWeight, number_format((float) $leg->charged_weight, 3, '.', ''), 3);
        }

        $tax = $this->taxTotals($company, $branch, $taxableAfterDeduction, $billingCustomer);
        if (bccomp($tax['invoice_total'], '0', 2) !== 1) {
            throw ValidationException::withMessages([
                'invoice_total' => self::NON_POSITIVE_TOTAL,
            ]);
        }

        $uniqueBiltyCount = $receipts->pluck('id')
            ->merge($legs->pluck('lorry_receipt_id')->filter())
            ->unique()
            ->count();

        return [
            'lines' => $lines,
            'leg_lines' => $legLines,
            'bilty_count' => $uniqueBiltyCount,
            'charged_weight_kg' => $chargedWeight,
            'freight_total' => $freight,
            'charges_total' => $charges,
            'invoice_charges_total' => $invoiceChargesTotal,
            'invoice_deductions_total' => $invoiceDeductionsTotal,
            'taxable_deductions_total' => $invoiceDeductionsTotal,
            'deduction_total' => $deductions,
            'taxable_total' => $tax['taxable_total'],
            'gst_amount' => $tax['gst_amount'],
            'round_off' => self::ROUND_OFF,
            'invoice_total' => $tax['invoice_total'],
            'gst_rate_snapshot' => $tax['gst_rate_snapshot'],
        ];
    }

    /**
     * @param  iterable<int, LorryReceipt>  $receipts
     * @param  list<array{charge_type: TripInvoiceChargeType, description: string, amount: numeric-string, tax_treatment: InvoiceAdjustmentTaxTreatment}>|numeric-string  $invoiceCharges
     * @param  list<array{description: string, amount: numeric-string, tax_treatment: InvoiceAdjustmentTaxTreatment}>  $invoiceDeductions
     * @return array<string, mixed>
     */
    public function invoiceTotals(
        Company $company,
        Branch $branch,
        iterable $receipts,
        ?Party $billingCustomer,
        array|string $invoiceCharges = [],
        array $invoiceDeductions = [],
    ): array {
        return $this->invoiceTotalsForItems($company, $branch, $receipts, [], $billingCustomer, $invoiceCharges, $invoiceDeductions);
    }

    /**
     * @return array{taxable_total: numeric-string, gst_amount: numeric-string, invoice_total: numeric-string, gst_rate_snapshot: array<string, mixed>}
     */
    public function taxTotals(Company $company, Branch $branch, string $taxableBase, ?Party $billingCustomer): array
    {
        $taxable = $this->decimal($taxableBase);
        $effective = $this->gstResolver->resolve($company, $branch);
        $snapshot = is_array($effective->gstRateSnapshot) ? $effective->gstRateSnapshot : [];
        $ratePercent = '0';

        if (filled($snapshot['rate_percent'] ?? null)) {
            $ratePercent = (string) $snapshot['rate_percent'];
        } elseif (filled($effective->gstRateId)) {
            $rate = GstRate::query()->find($effective->gstRateId);
            if ($rate !== null) {
                $snapshot = $rate->toSnapshot();
                $ratePercent = (string) $rate->rate_percent;
            }
        }

        $registration = $effective->registrationType;
        $taxLiability = $effective->taxLiability ?? TaxLiability::Fcm;

        $cgst = '0.00';
        $sgst = '0.00';
        $igst = '0.00';
        $gstAmount = '0.00';
        $supplyType = null;
        $cgstRate = null;
        $sgstRate = null;
        $igstRate = null;

        $taxableForGst = $registration !== GstRegistrationType::Unregistered
            && $registration !== GstRegistrationType::Composition
            && bccomp(number_format((float) $ratePercent, 4, '.', ''), '0.0000', 4) > 0;

        if ($taxableForGst) {
            $supplierState = strtoupper(trim((string) ($effective->supplierState ?? '')));
            $supplierGstCode = trim((string) ($effective->supplierStateGstCode ?? ''));
            $customerStateModel = $billingCustomer !== null && filled($billingCustomer->state_id)
                ? State::query()->whereKey($billingCustomer->state_id)->first()
                : null;
            $customerState = strtoupper(trim((string) ($customerStateModel !== null ? $customerStateModel->name : ($billingCustomer->state ?? ''))));
            $customerGstCode = trim((string) ($customerStateModel !== null ? $customerStateModel->gst_code : ''));
            $intraState = ($supplierGstCode !== '' && $customerGstCode !== '' && $supplierGstCode === $customerGstCode)
                || ($supplierState !== '' && $customerState !== '' && $supplierState === $customerState);

            $supplyType = $intraState ? 'intra_state' : 'inter_state';
            $halfRate = bcdiv($ratePercent, '2', 4);

            if ($intraState) {
                $cgstRate = $halfRate;
                $sgstRate = $halfRate;
                $cgst = bcmul($taxable, bcdiv($halfRate, '100', 6), 2);
                $sgst = bcmul($taxable, bcdiv($halfRate, '100', 6), 2);
                $gstAmount = bcadd($cgst, $sgst, 2);
            } else {
                $igstRate = $ratePercent;
                $igst = bcmul($taxable, bcdiv($ratePercent, '100', 6), 2);
                $gstAmount = $igst;
            }
        }

        $invoiceTotal = $taxLiability === TaxLiability::Rcm
            ? $taxable
            : bcadd($taxable, $gstAmount, 2);

        $snapshot = array_merge($snapshot, [
            'rate_percent' => $ratePercent,
            'tax_liability' => $taxLiability->value,
            'gst_registration_type' => $registration?->value,
            'supplier_name' => $company->name,
            'supplier_gstin' => $effective->gstin,
            'supplier_pan' => $company->pan,
            'supplier_address' => PostalAddressFormatter::line(
                $company->registered_address,
                $company->city,
                $company->state,
                $company->pin,
            ),
            'supplier_state' => $effective->supplierState,
            'supplier_state_gst_code' => $effective->supplierStateGstCode,
            'gst_mode' => $effective->mode->value,
            'supply_type' => $supplyType,
            'cgst_rate' => $cgstRate,
            'sgst_rate' => $sgstRate,
            'igst_rate' => $igstRate,
            'cgst_amount' => $cgst,
            'sgst_amount' => $sgst,
            'igst_amount' => $igst,
            'gst_amount' => $gstAmount,
        ]);

        return [
            'taxable_total' => $taxable,
            'gst_amount' => $gstAmount,
            'invoice_total' => $invoiceTotal,
            'gst_rate_snapshot' => $snapshot,
        ];
    }

    /**
     * Customer-side shortage / damage recorded against each Broker Lorry Hire.
     *
     * @param  array<int, string>  $hireIds
     * @return array<string, numeric-string>
     */
    private function shortageDamageByHire(array $hireIds): array
    {
        if ($hireIds === []) {
            return [];
        }

        return BrokerAdjustment::query()
            ->whereIn('lorry_hire_id', $hireIds)
            ->whereNull('deleted_at')
            ->whereIn('type', [BrokerAdjustmentType::Shortage->value, BrokerAdjustmentType::Damage->value])
            ->groupBy('lorry_hire_id')
            ->selectRaw('lorry_hire_id, SUM(amount) as total')
            ->pluck('total', 'lorry_hire_id')
            ->map(fn (mixed $total): string => $this->decimal($total))
            ->all();
    }

    /**
     * @return numeric-string
     */
    private function decimal(mixed $value): string
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return '0.00';
        }

        return number_format((float) $value, 2, '.', '');
    }
}
