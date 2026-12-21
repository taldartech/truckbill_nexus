<?php

declare(strict_types=1);

namespace App\Domains\CustomerInvoice;

use App\Domains\CustomerInvoice\Enums\InvoiceAdjustmentEntryKind;
use App\Models\BrokerInvoice;
use App\Models\BrokerInvoiceCharge;
use App\Support\Money\DecimalMoney;

/**
 * One tax footing for customer invoice print and show.
 *
 * Each charge and deduction is emitted once, before GST. Grand total is
 * taxable value + collected GST + round-off, which stays 0.00.
 */
final class CustomerInvoiceTaxFooting
{
    /**
     * @param  iterable<int, BrokerInvoiceCharge>  $adjustments
     * @return array{
     *     rows: list<array{key: string, kind: string, label: string, amount: string, rate: string|null, section: string}>,
     *     reconciles: bool,
     *     grand_total: string
     * }
     */
    public function build(BrokerInvoice $invoice, iterable $adjustments, bool $hideGstDetails = false): array
    {
        $chargeLines = [];
        $deductionLines = [];
        foreach ($adjustments as $adjustment) {
            if ($adjustment->entry_kind === InvoiceAdjustmentEntryKind::Deduction) {
                $deductionLines[] = $adjustment;
            } else {
                $chargeLines[] = $adjustment;
            }
        }

        $rows = [];
        foreach ($chargeLines as $charge) {
            $rows[] = $this->row(
                'charge:'.$charge->id,
                'charge',
                'Add: '.$charge->description.($hideGstDetails ? '' : ' (Before GST)'),
                $this->money($charge->amount),
                'before_gst',
            );
        }
        if ($chargeLines === [] && bccomp($this->money($invoice->additional_charges_total), '0', 2) === 1) {
            $rows[] = $this->row(
                'charges-total',
                'charge',
                'Additional Charges',
                $this->money($invoice->additional_charges_total),
                'before_gst',
            );
        }

        foreach ($deductionLines as $deduction) {
            $rows[] = $this->row(
                'deduction:'.$deduction->id,
                'deduction',
                'Less: '.$deduction->description.($hideGstDetails ? '' : ' (Before GST)'),
                $this->negate($this->money($deduction->amount)),
                'before_gst',
            );
        }
        if ($deductionLines === [] && bccomp($this->money($invoice->invoice_deductions_total), '0', 2) === 1) {
            $rows[] = $this->row(
                'deductions-total',
                'deduction',
                'Deductions',
                $this->negate($this->money($invoice->invoice_deductions_total)),
                'before_gst',
            );
        }

        $snapshot = is_array($invoice->gst_rate_snapshot) ? $invoice->gst_rate_snapshot : [];
        $taxable = $this->money($invoice->taxable_total);
        $gst = $this->money($invoice->gst_amount);
        $roundOff = $this->money($snapshot['round_off'] ?? '0');
        $grand = $this->money($invoice->invoice_total);

        $rows[] = $this->row('taxable', 'taxable', 'Taxable Value', $taxable, 'tax');

        if (! $hideGstDetails) {
            foreach ([
                'cgst' => ['CGST', 'cgst_amount', 'cgst_rate'],
                'sgst' => ['SGST', 'sgst_amount', 'sgst_rate'],
                'igst' => ['IGST', 'igst_amount', 'igst_rate'],
            ] as $kind => [$label, $amountKey, $rateKey]) {
                $amount = $this->money($snapshot[$amountKey] ?? '0');
                if (bccomp($amount, '0', 2) !== 1) {
                    continue;
                }

                $rate = isset($snapshot[$rateKey]) && $snapshot[$rateKey] !== ''
                    ? (string) $snapshot[$rateKey]
                    : null;
                $rows[] = $this->row($kind, $kind, $label, $amount, 'tax', $rate);
            }

            $rows[] = $this->row('gst', 'gst', 'Total GST', $gst, 'tax');
        }

        if (bccomp($roundOff, '0', 2) !== 0) {
            $rows[] = $this->row('round_off', 'round_off', 'Round Off', $roundOff, 'after_gst');
        }

        $rows[] = $this->row('grand_total', 'grand_total', 'Grand Total', $grand, 'total');

        $collectedGst = ($snapshot['tax_liability'] ?? null) === 'rcm' ? '0.00' : $gst;
        $expected = bcadd(bcadd($taxable, $collectedGst, 2), $roundOff, 2);

        return [
            'rows' => $rows,
            'reconciles' => bccomp($expected, $grand, 2) === 0,
            'grand_total' => $grand,
        ];
    }

    /**
     * @return array{key: string, kind: string, label: string, amount: string, rate: string|null, section: string}
     */
    private function row(string $key, string $kind, string $label, string $amount, string $section, ?string $rate = null): array
    {
        return [
            'key' => $key,
            'kind' => $kind,
            'label' => $label,
            'amount' => $amount,
            'rate' => $rate,
            'section' => $section,
        ];
    }

    /**
     * @return numeric-string
     */
    private function money(mixed $value): string
    {
        return DecimalMoney::normalize($value, 2);
    }

    /**
     * @param  numeric-string  $amount
     * @return numeric-string
     */
    private function negate(string $amount): string
    {
        if (bccomp($amount, '0', 2) === 0) {
            return '0.00';
        }

        return bcmul($amount, '-1', 2);
    }
}
