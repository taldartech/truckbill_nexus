<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Enums;

enum SparePartClassification: string
{
    case Consumable = 'consumable';
    case NonConsumable = 'non_consumable';
    case SerializedAsset = 'serialized_asset';
    case Tyre = 'tyre';
    case Battery = 'battery';

    public function label(): string
    {
        return match ($this) {
            self::Consumable => 'Ordinary Consumable',
            self::NonConsumable => 'Non-Consumable Spare Part',
            self::SerializedAsset => 'Individually Serialized Asset',
            self::Tyre => 'Tyre',
            self::Battery => 'Battery',
        };
    }

    public function isSerialized(): bool
    {
        return in_array($this, [self::SerializedAsset, self::Tyre, self::Battery], true);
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
