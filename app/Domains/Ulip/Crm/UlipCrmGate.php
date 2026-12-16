<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Crm;

use App\Domains\Crm\Exceptions\CrmDomainException;

final class UlipCrmGate
{
    public function productionCrmBlocked(): bool
    {
        return config('ulip.environment') === 'production'
            && ! (bool) config('ulip.mca_crm_purpose_enabled', false);
    }

    public function assertProductionCrmAllowed(): void
    {
        if ($this->productionCrmBlocked()) {
            throw new CrmDomainException(
                'MCA CRM actions are disabled in production until ULIP MCA CRM purpose is explicitly enabled by configuration.'
            );
        }
    }
}
