<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Enums;

enum MaintenanceWorkflowMode: string
{
    case Quick = 'quick';
    case Preventive = 'preventive';
    case Corrective = 'corrective';
    case Breakdown = 'breakdown';
    case JobCard = 'job_card';

    public function label(): string
    {
        return match ($this) {
            self::Quick => 'Quick Maintenance',
            self::Preventive => 'Preventive Service',
            self::Corrective => 'Corrective Maintenance',
            self::Breakdown => 'Breakdown Repair',
            self::JobCard => 'Workshop Job Card',
        };
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(
            static fn (self $c): array => ['value' => $c->value, 'label' => $c->label()],
            self::cases(),
        );
    }
}
