<?php

declare(strict_types=1);

namespace App\Domains\Support\Enums;

enum SupportMessageVisibility: string
{
    case Customer = 'customer';
    case Internal = 'internal';
}
