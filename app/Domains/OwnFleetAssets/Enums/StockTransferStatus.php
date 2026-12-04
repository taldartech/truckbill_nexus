<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Enums;

enum StockTransferStatus: string
{
    case Dispatched = 'dispatched';
    case Received = 'received';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Dispatched => 'In Transit (Dispatched)',
            self::Received => 'Received',
            self::Cancelled => 'Cancelled',
        };
    }
}
