<?php

namespace App\Domains\Partload\Enums;

enum PartloadChallanStatus: string
{
    case Created = 'created';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Created => 'Created',
            self::InProgress => 'In Progress',
            self::Completed => 'Completed',
            self::Cancelled => 'Cancelled',
        };
    }

    /**
     * Challans that still occupy their Bilty lines.
     *
     * @return list<string>
     */
    public static function occupyingValues(): array
    {
        return [
            self::Created->value,
            self::InProgress->value,
            self::Completed->value,
        ];
    }

    /**
     * Saved challans that have not yet been received (Created, or In Progress on a Main Challan).
     *
     * @return list<string>
     */
    public static function openLoadingValues(): array
    {
        return [
            self::Created->value,
            self::InProgress->value,
        ];
    }
}
