<?php

namespace App\Domains\Partload\Enums;

enum PartloadInwardLineStatus: string
{
    case Pending = 'pending';
    case Challaned = 'challaned';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::Challaned => 'Challaned',
        };
    }
}
