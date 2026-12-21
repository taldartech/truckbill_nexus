<?php

declare(strict_types=1);

namespace App\Domains\Consignment\Enums;

enum GstPayableBySelection: string
{
    case Automatic = 'automatic';
    case Consignor = 'consignor';
    case Consignee = 'consignee';
    case TransportAgency = 'transport_agency';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Automatic => 'Automatic (Default)',
            self::Consignor => 'Consignor',
            self::Consignee => 'Consignee',
            self::TransportAgency => 'Transport Agency',
            self::Other => 'Other',
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function formOptions(): array
    {
        return array_map(
            fn (self $case): array => ['value' => $case->value, 'label' => $case->label()],
            self::cases(),
        );
    }
}
