<?php

declare(strict_types=1);

namespace App\Domains\OwnFleet\ExpenseImport\Enums;

enum ExpenseImportKind: string
{
    case Fuel = 'fuel';
    case Fastag = 'fastag';

    public function label(): string
    {
        return match ($this) {
            self::Fuel => 'Fuel',
            self::Fastag => 'FASTag',
        };
    }
}
