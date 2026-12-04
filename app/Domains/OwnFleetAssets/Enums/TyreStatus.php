<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Enums;

enum TyreStatus: string
{
    case InStock = 'in_stock';
    case Installed = 'installed';
    case UnderRepair = 'under_repair';
    case Retreading = 'retreading';
    case WarrantyClaim = 'warranty_claim';
    case Scrapped = 'scrapped';
    case Disposed = 'disposed';

    public function label(): string
    {
        return match ($this) {
            self::InStock => 'In Stock',
            self::Installed => 'Installed on Vehicle',
            self::UnderRepair => 'Under Repair',
            self::Retreading => 'Under Retreading',
            self::WarrantyClaim => 'Warranty Claim',
            self::Scrapped => 'Scrapped',
            self::Disposed => 'Disposed / Sold',
        };
    }

    public function isTerminal(): bool
    {
        return $this === self::Scrapped || $this === self::Disposed;
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(
            static fn (self $case): array => ['value' => $case->value, 'label' => $case->label()],
            self::cases(),
        );
    }
}
