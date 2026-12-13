<?php

namespace App\Domains\CustomerInvoice\Enums;

/**
 * Invoice charges and deductions reduce or increase the value of supply before GST.
 * The stored value stays `taxable` so existing rows remain valid. After-GST rebates
 * are not an invoice-line treatment; invoice TDS posts on the receipt and round-off
 * stays a separate component (Rules §10, PO-FTL-ROUNDOFF).
 */
enum InvoiceAdjustmentTaxTreatment: string
{
    case BeforeGst = 'taxable';
}
