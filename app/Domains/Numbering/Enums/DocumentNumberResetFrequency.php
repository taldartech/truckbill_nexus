<?php

namespace App\Domains\Numbering\Enums;

enum DocumentNumberResetFrequency: string
{
    case Never = 'never';
    case FinancialYear = 'financial_year';
}
