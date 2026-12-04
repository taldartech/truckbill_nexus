<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Enums;

enum DocumentCompliancePolicy: string
{
    case Ignore = 'ignore';
    case Warn = 'warn';
    case Block = 'block';

    public function label(): string
    {
        return match ($this) {
            self::Ignore => 'No Alert (Track Only)',
            self::Warn => 'Warn on Allocation',
            self::Block => 'Block on Expiry',
        };
    }
}
