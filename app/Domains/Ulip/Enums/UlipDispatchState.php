<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Enums;

/**
 * Auditable gateway lifecycle markers for a single business attempt.
 */
enum UlipDispatchState: string
{
    case Prepared = 'prepared';
    /** @deprecated Historical value from quota-era attempts; no longer written. */
    case QuotaReserved = 'quota_reserved';
    case DispatchInitiated = 'dispatch_initiated';
    case DispatchConfirmed = 'dispatch_confirmed';
    case ResponseReceived = 'response_received';
    case DispatchUncertain = 'dispatch_uncertain';
    case NotDispatched = 'not_dispatched';
    case Completed = 'completed';

    public function countsAsDispatchedAttempt(): bool
    {
        return match ($this) {
            self::DispatchConfirmed,
            self::ResponseReceived,
            self::DispatchUncertain,
            self::Completed => true,
            default => false,
        };
    }
}
