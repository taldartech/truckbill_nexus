<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Enums;

enum PurchaseGstType: string
{
    case IntraState = 'intra_state';
    case InterState = 'inter_state';
    case None = 'none';

    public function label(): string
    {
        return match ($this) {
            self::IntraState => 'Intra-State (CGST + SGST)',
            self::InterState => 'Inter-State (IGST)',
            self::None => 'No GST / Exempt',
        };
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
