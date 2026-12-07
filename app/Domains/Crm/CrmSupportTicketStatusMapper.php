<?php

declare(strict_types=1);

namespace App\Domains\Crm;

use App\Domains\Crm\Enums\SupportTicketStatus as CrmStatus;
use App\Domains\Support\Enums\SupportTicketStatus as PlatformStatus;

/**
 * Bidirectional status mapping between CRM compatibility surface and platform support.
 */
final class CrmSupportTicketStatusMapper
{
    public function toPlatform(CrmStatus $status): PlatformStatus
    {
        return match ($status) {
            CrmStatus::Open => PlatformStatus::Open,
            CrmStatus::InProgress => PlatformStatus::InProgress,
            CrmStatus::OnHold => PlatformStatus::WaitingForCustomer,
            CrmStatus::Resolved => PlatformStatus::Resolved,
            CrmStatus::Closed => PlatformStatus::Closed,
        };
    }

    public function toCrm(PlatformStatus $status): CrmStatus
    {
        return match ($status) {
            PlatformStatus::Open => CrmStatus::Open,
            PlatformStatus::InProgress => CrmStatus::InProgress,
            PlatformStatus::WaitingForCustomer => CrmStatus::OnHold,
            PlatformStatus::Resolved => CrmStatus::Resolved,
            PlatformStatus::Closed => CrmStatus::Closed,
            PlatformStatus::Reopened => CrmStatus::InProgress,
        };
    }

    /**
     * @return list<CrmStatus>
     */
    public function allowedCrmTransitions(PlatformStatus $current): array
    {
        $crmCurrent = $this->toCrm($current);
        $allowed = [];
        foreach ($crmCurrent->allowedTransitions() as $crmStatus) {
            $allowed[] = $crmStatus;
        }

        return $allowed;
    }
}
