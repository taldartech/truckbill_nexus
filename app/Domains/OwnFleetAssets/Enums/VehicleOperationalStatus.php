<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Enums;

enum VehicleOperationalStatus: string
{
    case Available = 'available';
    case UnderMaintenance = 'under_maintenance';
    case UnderBreakdown = 'under_breakdown';
    case AwaitingParts = 'awaiting_parts';
    case ReturnedToService = 'returned_to_service';

    public function label(): string
    {
        return match ($this) {
            self::Available => 'Available',
            self::UnderMaintenance => 'Under Maintenance',
            self::UnderBreakdown => 'Under Breakdown',
            self::AwaitingParts => 'Awaiting Spare Parts',
            self::ReturnedToService => 'Returned to Service',
        };
    }

    public function blocksNewTripAllocation(): bool
    {
        return match ($this) {
            self::UnderMaintenance,
            self::UnderBreakdown,
            self::AwaitingParts => true,
            self::Available,
            self::ReturnedToService => false,
        };
    }
}
