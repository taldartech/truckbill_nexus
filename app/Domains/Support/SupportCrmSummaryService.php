<?php

declare(strict_types=1);

namespace App\Domains\Support;

use App\Domains\Support\Enums\SupportTicketStatus;
use App\Models\Support\SupportTicket;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * CRM Lead/Company workspace support summaries from platform tickets (authorized company scope).
 */
final class SupportCrmSummaryService
{
    /**
     * @param  list<string>  $companyIds
     * @return array{
     *     open_ticket_count: int,
     *     waiting_for_customer_count: int,
     *     latest_activity_at: string|null,
     *     recent_tickets: list<array{
     *         id: string,
     *         ticket_number: string,
     *         subject: string,
     *         status: string,
     *         company_id: string,
     *         company_name: string|null,
     *         last_activity_at: string|null,
     *         show_url: string
     *     }>,
     *     create_url: string|null
     * }
     */
    public function forCompanies(array $companyIds): array
    {
        $companyIds = array_values(array_filter(array_map('strval', $companyIds)));
        if ($companyIds === []) {
            return [
                'open_ticket_count' => 0,
                'waiting_for_customer_count' => 0,
                'latest_activity_at' => null,
                'recent_tickets' => [],
                'create_url' => route('admin.support.tickets.index'),
            ];
        }

        $openStatuses = [
            SupportTicketStatus::Open->value,
            SupportTicketStatus::InProgress->value,
            SupportTicketStatus::WaitingForCustomer->value,
            SupportTicketStatus::Reopened->value,
        ];

        $base = SupportTicket::query()->whereIn('company_id', $companyIds);

        $openCount = (clone $base)->whereIn('status', $openStatuses)->count();
        $waitingCount = (clone $base)
            ->where('status', SupportTicketStatus::WaitingForCustomer->value)
            ->count();

        /** @var Collection<int, SupportTicket> $recent */
        $recent = (clone $base)
            ->with(['company:id,name'])
            ->orderByDesc(DB::raw('COALESCE(last_activity_at, updated_at)'))
            ->limit(8)
            ->get();

        $latestTicket = $recent->first();
        $latest = null;
        if ($latestTicket !== null) {
            $latest = ($latestTicket->last_activity_at ?? $latestTicket->updated_at)?->toIso8601String();
        }

        return [
            'open_ticket_count' => $openCount,
            'waiting_for_customer_count' => $waitingCount,
            'latest_activity_at' => $latest,
            'recent_tickets' => array_values($recent->map(static fn (SupportTicket $ticket): array => [
                'id' => $ticket->id,
                'ticket_number' => $ticket->ticket_number,
                'subject' => $ticket->subject,
                'status' => $ticket->status->value,
                'company_id' => $ticket->company_id,
                'company_name' => $ticket->company?->name,
                'last_activity_at' => ($ticket->last_activity_at ?? $ticket->updated_at)?->toIso8601String(),
                'show_url' => route('admin.support.tickets.show', $ticket),
            ])->all()),
            'create_url' => route('admin.support.tickets.create'),
        ];
    }
}
