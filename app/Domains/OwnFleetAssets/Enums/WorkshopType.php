<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Enums;

enum WorkshopType: string
{
    case Internal = 'internal';
    case External = 'external';

    public function label(): string
    {
        return match ($this) {
            self::Internal => 'Internal Workshop',
            self::External => 'External Workshop / Vendor',
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(
            static fn (self $t): array => ['value' => $t->value, 'label' => $t->label()],
            self::cases(),
        );
    }
}
