<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Enums;

enum TyreDisposalType: string
{
    case Scrap = 'scrap';
    case Sale = 'sale';
    case Disposal = 'disposal';
    case WriteOff = 'write_off';

    public function label(): string
    {
        return match ($this) {
            self::Scrap => 'Scrap',
            self::Sale => 'Sale / Recovery',
            self::Disposal => 'Authorized Disposal',
            self::WriteOff => 'Irrecoverable Write-Off',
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
