<?php

namespace App\Domains\Crm;

use App\Domains\Crm\Enums\SupportTicketPriority;
use App\Domains\Crm\Enums\SupportTicketStatus;
use App\Domains\Crm\Exceptions\CrmDomainException;
use App\Domains\Support\Exceptions\SupportDomainException;
use App\Domains\Support\SupportTicketService as PlatformSupportTicketService;
use App\Models\Support\SupportTicket;
use App\Models\User;

/**
 * CRM compatibility façade over authoritative platform Support tickets.
 */
final class SupportTicketService
{
    public function __construct(
        private readonly PlatformSupportTicketService $platform = new PlatformSupportTicketService,
    ) {}

    /**
     * @param  array{
     *     subject: string,
     *     description: string,
     *     category: string,
     *     priority?: string|SupportTicketPriority,
     *     assigned_to_user_id?: int|null,
     *     related_company_id?: string|null,
     *     crm_lead_id?: string|null,
     *     due_at?: string|null
     * }  $attributes
     */
    public function create(User $actor, array $attributes): SupportTicket
    {
        $this->assertInternalActor($actor);

        try {
            return $this->platform->createFromCrmCompat($actor, $attributes);
        } catch (SupportDomainException $exception) {
            throw new CrmDomainException($exception->getMessage());
        }
    }

    public function transition(User $actor, SupportTicket $ticket, SupportTicketStatus $to, string $remark = ''): SupportTicket
    {
        $this->assertInternalActor($actor);

        try {
            return $this->platform->transitionFromCrmCompat($actor, $ticket, $to, $remark);
        } catch (SupportDomainException $exception) {
            throw new CrmDomainException($exception->getMessage());
        }
    }

    public function assign(User $actor, SupportTicket $ticket, User $assignee, string $remark): SupportTicket
    {
        $this->assertInternalActor($actor);

        try {
            return $this->platform->assignFromCrmCompat($actor, $ticket, $assignee, $remark);
        } catch (SupportDomainException $exception) {
            throw new CrmDomainException($exception->getMessage());
        }
    }

    private function assertInternalActor(User $actor): void
    {
        if (! $actor->isInternal() || ! $actor->isActive()) {
            throw new CrmDomainException('Only active Internal users may manage support tickets.');
        }
    }
}
