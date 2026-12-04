<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Enums;

enum BatteryStatus: string
{
    case InStock = 'in_stock';
    case Installed = 'installed';
    case UnderCharging = 'under_charging';
    case UnderRepair = 'under_repair';
    case WarrantyClaim = 'warranty_claim';
    case Disposed = 'disposed';
    case Scrapped = 'scrapped';

    public function label(): string
    {
        return match ($this) {
            self::InStock => 'In Store Stock',
            self::Installed => 'Installed on Vehicle',
            self::UnderCharging => 'Under Charging',
            self::UnderRepair => 'Under Repair',
            self::WarrantyClaim => 'Warranty Claim',
            self::Disposed => 'Disposed / Sold',
            self::Scrapped => 'Scrapped',
        };
    }

    public function isTerminal(): bool
    {
        return $this === self::Disposed || $this === self::Scrapped;
    }
}
