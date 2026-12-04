<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Enums;

enum PurchasePaymentStatus: string
{
    case Credit = 'credit';
    case Partial = 'partial';
    case Paid = 'paid';

    public function label(): string
    {
        return match ($this) {
            self::Credit => 'Credit (Payable)',
            self::Partial => 'Partially Paid',
            self::Paid => 'Paid',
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
