<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Enums;

enum MaintenanceStatus: string
{
    case Reported = 'reported';
    case InProgress = 'in_progress';
    case AwaitingParts = 'awaiting_parts';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Reported => 'Reported / Open',
            self::InProgress => 'In Progress',
            self::AwaitingParts => 'Awaiting Spare Parts',
            self::Completed => 'Completed',
            self::Cancelled => 'Cancelled',
        };
    }

    public function isBlocking(): bool
    {
        return in_array($this, [self::Reported, self::InProgress, self::AwaitingParts], true);
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(
            static fn (self $c): array => ['value' => $c->value, 'label' => $c->label()],
            self::cases(),
        );
    }
}
