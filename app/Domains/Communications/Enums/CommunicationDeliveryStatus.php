<?php

declare(strict_types=1);

namespace App\Domains\Communications\Enums;

enum CommunicationDeliveryStatus: string
{
    case Pending = 'pending';
    case Queued = 'queued';
    case Processing = 'processing';
    case Accepted = 'accepted';
    case Sent = 'sent';
    case Delivered = 'delivered';
    case Read = 'read';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    case ReconciliationRequired = 'reconciliation_required';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::Queued => 'Queued',
            self::Processing => 'Processing',
            self::Accepted => 'Accepted',
            self::Sent => 'Sent',
            self::Delivered => 'Delivered',
            self::Read => 'Read',
            self::Failed => 'Failed',
            self::Cancelled => 'Cancelled',
            self::ReconciliationRequired => 'Reconciliation Required',
        };
    }

    public function isTerminal(): bool
    {
        return match ($this) {
            self::Delivered, self::Read, self::Failed, self::Cancelled => true,
            default => false,
        };
    }
}
