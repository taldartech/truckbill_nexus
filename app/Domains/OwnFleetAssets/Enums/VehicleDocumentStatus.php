<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Enums;

enum VehicleDocumentStatus: string
{
    case Valid = 'valid';
    case ExpiringSoon = 'expiring_soon';
    case Expired = 'expired';
    case RenewalPending = 'renewal_pending';
    case Superseded = 'superseded';

    public function label(): string
    {
        return match ($this) {
            self::Valid => 'Valid',
            self::ExpiringSoon => 'Expiring Soon',
            self::Expired => 'Expired',
            self::RenewalPending => 'Renewal Pending',
            self::Superseded => 'Superseded',
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Valid => 'success',
            self::ExpiringSoon, self::RenewalPending => 'warning',
            self::Expired => 'danger',
            self::Superseded => 'muted',
        };
    }
}
