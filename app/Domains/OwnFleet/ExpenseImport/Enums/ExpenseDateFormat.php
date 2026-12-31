<?php

declare(strict_types=1);

namespace App\Domains\OwnFleet\ExpenseImport\Enums;

enum ExpenseDateFormat: string
{
    case Auto = 'auto';
    case Dmy = 'dmy';
    case Mdy = 'mdy';
}
