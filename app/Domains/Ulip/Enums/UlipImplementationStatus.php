<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Enums;

enum UlipImplementationStatus: string
{
    case PendingImplementation = 'pending_implementation';
    case Implemented = 'implemented';
}
