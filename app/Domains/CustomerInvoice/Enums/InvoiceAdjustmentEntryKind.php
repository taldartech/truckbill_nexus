<?php

namespace App\Domains\CustomerInvoice\Enums;

enum InvoiceAdjustmentEntryKind: string
{
    case Charge = 'charge';
    case Deduction = 'deduction';
}
