<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Enums;

enum UlipScopeType: string
{
    case Global = 'global';
    case Company = 'company';
    case User = 'user';
}
