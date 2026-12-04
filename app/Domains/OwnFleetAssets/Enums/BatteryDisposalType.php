<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Enums;

enum BatteryDisposalType: string
{
    case Scrap = 'scrap';
    case Sale = 'sale';
    case Exchange = 'exchange';
    case Disposal = 'disposal';
    case WriteOff = 'write_off';

    public function label(): string
    {
        return match ($this) {
            self::Scrap => 'Scrap',
            self::Sale => 'Sale',
            self::Exchange => 'Old Battery Exchange',
            self::Disposal => 'Disposal',
            self::WriteOff => 'Damage Write-Off',
        };
    }
}
