<?php

declare(strict_types=1);

namespace App\Domains\Support\Enums;

enum SupportSlaEventType: string
{
    case Paused = 'paused';
    case Resumed = 'resumed';
    case DeadlineExtended = 'deadline_extended';
    case Approaching = 'approaching';
    case FirstResponseOverdue = 'first_response_overdue';
    case ResolutionOverdue = 'resolution_overdue';
    case Escalated = 'escalated';
}
