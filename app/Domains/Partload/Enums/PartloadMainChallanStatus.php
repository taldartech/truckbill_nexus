<?php

namespace App\Domains\Partload\Enums;

enum PartloadMainChallanStatus: string
{
    case Created = 'created';
    case Dispatched = 'dispatched';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Created => 'Created',
            self::Dispatched => 'Dispatched',
            self::Cancelled => 'Cancelled',
        };
    }
}
