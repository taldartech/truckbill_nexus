<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Enums;

enum UlipConsumerType: string
{
    case InternalAdmin = 'internal_admin';
    case Crm = 'crm';
    case System = 'system';
    case Workspace = 'workspace';
}
