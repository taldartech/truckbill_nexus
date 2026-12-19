<?php

declare(strict_types=1);

namespace App\Domains\Consignment\QuickBilty\Enums;

enum LifecycleStageStatus: string
{
    case Completed = 'completed';
    case InProgress = 'in_progress';
    case Pending = 'pending';
    case Partial = 'partial';
    case Cancelled = 'cancelled';
    case NotApplicable = 'not_applicable';

    public function label(): string
    {
        return match ($this) {
            self::Completed => 'Completed',
            self::InProgress => 'In Progress',
            self::Pending => 'Pending',
            self::Partial => 'Partially Completed',
            self::Cancelled => 'Cancelled',
            self::NotApplicable => 'Not Applicable',
        };
    }
}
