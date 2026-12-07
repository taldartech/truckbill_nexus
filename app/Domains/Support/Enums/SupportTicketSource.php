<?php

declare(strict_types=1);

namespace App\Domains\Support\Enums;

enum SupportTicketSource: string
{
    case Owner = 'owner';
    case Branch = 'branch';
    case Internal = 'internal';
    case CrmCompat = 'crm_compat';
}
