<?php

declare(strict_types=1);

namespace App\Domains\Support;

use App\Domains\Communications\OperationalNotificationBridge;
use App\Models\Support\SupportTicket;
use App\Models\User;
use App\Support\Outbox\OutboxWriter;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonInterface;

/**
 * Support ticket lifecycle notifications (in-app + outbox).
 */
final class SupportNotificationDispatcher
{
    public function __construct(
        private readonly OperationalNotificationBridge $notifications = new OperationalNotificationBridge,
        private readonly OutboxWriter $outbox = new OutboxWriter,
    ) {}

    public function ticketCreated(SupportTicket $ticket, User $actor): void
    {
        $this->withCompanyTenant($ticket, function () use ($ticket, $actor): void {
            $this->outbox->enqueue('support.ticket.created', [
                'ticket_id' => $ticket->id,
                'ticket_number' => $ticket->ticket_number,
                'company_id' => $ticket->company_id,
                'branch_id' => $ticket->branch_id,
                'requester_user_id' => $ticket->requester_user_id,
                'created_by_user_id' => $actor->id,
            ]);

            $ticket->loadMissing(['company', 'branch']);
            $this->notifications->supportTicketCreated(
                company: $ticket->company,
                branch: $ticket->branch,
                ticket: $ticket,
                actor: $actor,
            );
        });
    }

    public function customerReply(SupportTicket $ticket, User $actor): void
    {
        $this->withCompanyTenant($ticket, function () use ($ticket, $actor): void {
            $this->outbox->enqueue('support.ticket.customer_reply', [
                'ticket_id' => $ticket->id,
                'author_user_id' => $actor->id,
            ]);
        });
    }

    public function assigned(SupportTicket $ticket, User $actor, ?User $assignee): void
    {
        $this->withCompanyTenant($ticket, function () use ($ticket, $actor, $assignee): void {
            $this->outbox->enqueue('support.ticket.assigned', [
                'ticket_id' => $ticket->id,
                'assigned_to_user_id' => $assignee?->id,
                'assigned_by_user_id' => $actor->id,
            ]);
        });
    }

    public function supportReply(SupportTicket $ticket, User $actor): void
    {
        $this->withCompanyTenant($ticket, function () use ($ticket, $actor): void {
            $this->outbox->enqueue('support.ticket.support_reply', [
                'ticket_id' => $ticket->id,
                'ticket_number' => $ticket->ticket_number,
                'author_user_id' => $actor->id,
            ]);
            $this->notifyCompany($ticket, 'answered by TruckBill support');
        });
    }

    public function resolved(SupportTicket $ticket, User $actor): void
    {
        $this->withCompanyTenant($ticket, function () use ($ticket, $actor): void {
            $this->outbox->enqueue('support.ticket.resolved', [
                'ticket_id' => $ticket->id,
                'ticket_number' => $ticket->ticket_number,
                'resolved_by_user_id' => $actor->id,
            ]);
            $this->notifyCompany($ticket, 'resolved');
        });
    }

    public function reopened(SupportTicket $ticket, User $actor): void
    {
        $this->withCompanyTenant($ticket, function () use ($ticket, $actor): void {
            $this->outbox->enqueue('support.ticket.reopened', [
                'ticket_id' => $ticket->id,
                'ticket_number' => $ticket->ticket_number,
                'reopened_by_user_id' => $actor->id,
            ]);
        });
    }

    public function closed(SupportTicket $ticket, User $actor): void
    {
        $this->withCompanyTenant($ticket, function () use ($ticket, $actor): void {
            $this->outbox->enqueue('support.ticket.closed', [
                'ticket_id' => $ticket->id,
                'ticket_number' => $ticket->ticket_number,
                'closed_by_user_id' => $actor->id,
            ]);
            if ($actor->isInternal()) {
                $this->notifyCompany($ticket, 'closed');
            }
        });
    }

    public function slaApproaching(SupportTicket $ticket, string $kind, \DateTimeInterface $dueAt): void
    {
        $this->withCompanyTenant($ticket, function () use ($ticket, $kind, $dueAt): void {
            $this->outbox->enqueue('support.ticket.sla_approaching', [
                'ticket_id' => $ticket->id,
                'ticket_number' => $ticket->ticket_number,
                'kind' => $kind,
                'due_at' => $dueAt instanceof CarbonInterface
                    ? $dueAt->toIso8601String()
                    : $dueAt->format(\DateTimeInterface::ATOM),
                'assigned_to_user_id' => $ticket->assigned_to_user_id,
            ]);
        });
    }

    public function slaFirstResponseOverdue(SupportTicket $ticket): void
    {
        $this->withCompanyTenant($ticket, function () use ($ticket): void {
            $this->outbox->enqueue('support.ticket.sla_first_response_overdue', [
                'ticket_id' => $ticket->id,
                'ticket_number' => $ticket->ticket_number,
                'due_at' => $ticket->first_response_due_at?->toIso8601String(),
                'assigned_to_user_id' => $ticket->assigned_to_user_id,
            ]);
        });
    }

    public function slaResolutionOverdue(SupportTicket $ticket): void
    {
        $this->withCompanyTenant($ticket, function () use ($ticket): void {
            $this->outbox->enqueue('support.ticket.sla_resolution_overdue', [
                'ticket_id' => $ticket->id,
                'ticket_number' => $ticket->ticket_number,
                'due_at' => $ticket->resolution_due_at?->toIso8601String(),
                'assigned_to_user_id' => $ticket->assigned_to_user_id,
            ]);
        });
    }

    public function slaEscalated(SupportTicket $ticket): void
    {
        $this->withCompanyTenant($ticket, function () use ($ticket): void {
            $this->outbox->enqueue('support.ticket.sla_escalated', [
                'ticket_id' => $ticket->id,
                'ticket_number' => $ticket->ticket_number,
                'escalated_at' => $ticket->escalated_at?->toIso8601String(),
                'assigned_to_user_id' => $ticket->assigned_to_user_id,
            ]);
        });
    }

    private function notifyCompany(SupportTicket $ticket, string $status): void
    {
        $ticket->loadMissing('company');
        if ($ticket->company !== null) {
            $this->notifications->supportTicketUpdated(
                $ticket->company,
                $ticket,
                $status,
                $ticket->id.':'.$status.':'.now()->getTimestamp(),
            );
        }
    }

    private function withCompanyTenant(SupportTicket $ticket, callable $callback): void
    {
        if ($ticket->company_id === null || $ticket->company_id === '') {
            return;
        }

        $previous = TenantContextHolder::get();
        TenantContextHolder::set(new TenantContext(
            companyId: $ticket->company_id,
            branchId: $ticket->branch_id,
            isInternal: true,
        ));

        try {
            $callback();
        } finally {
            if ($previous === null) {
                TenantContextHolder::clear();
            } else {
                TenantContextHolder::set($previous);
            }
        }
    }
}
