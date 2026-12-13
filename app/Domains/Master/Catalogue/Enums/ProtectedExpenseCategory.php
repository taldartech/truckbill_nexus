<?php

declare(strict_types=1);

namespace App\Domains\Master\Catalogue\Enums;

/**
 * Expense categories whose identity is stable even if a display name is later edited in data.
 * Fuel and RTO may be deactivated. They cannot be renamed or deleted.
 */
enum ProtectedExpenseCategory: string
{
    case Fuel = 'fuel';
    case Rto = 'rto';

    public function displayName(): string
    {
        return match ($this) {
            self::Fuel => 'Fuel',
            self::Rto => 'RTO',
        };
    }

    public static function fromDisplayName(string $name): ?self
    {
        $normalized = mb_strtolower(trim($name));

        foreach (self::cases() as $case) {
            if (mb_strtolower($case->displayName()) === $normalized) {
                return $case;
            }
        }

        return null;
    }
}
