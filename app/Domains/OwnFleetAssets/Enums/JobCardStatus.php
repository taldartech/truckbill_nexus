<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Enums;

enum JobCardStatus: string
{
    case Pending = 'pending';
    case InProgress = 'in_progress';
    case AwaitingParts = 'awaiting_parts';
    case OnHold = 'on_hold';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::InProgress => 'In Progress',
            self::AwaitingParts => 'Awaiting Parts',
            self::OnHold => 'On Hold',
            self::Completed => 'Completed',
            self::Cancelled => 'Cancelled',
        };
    }

    public function isBlockingVehicle(): bool
    {
        return in_array($this, [self::Pending, self::InProgress, self::AwaitingParts, self::OnHold], true);
    }

    public function isTerminal(): bool
    {
        return in_array($this, [self::Completed, self::Cancelled], true);
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(
            static fn (self $s): array => ['value' => $s->value, 'label' => $s->label()],
            self::cases(),
        );
    }
}
