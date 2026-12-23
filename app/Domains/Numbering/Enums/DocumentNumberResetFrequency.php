<?php

namespace App\Domains\Numbering\Enums;

enum DocumentNumberResetFrequency: string
{
    case Never = 'never';
    case CalendarYear = 'calendar_year';
    case FinancialYear = 'financial_year';
}
