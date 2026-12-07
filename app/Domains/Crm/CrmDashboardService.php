<?php

namespace App\Domains\Crm;

use App\Domains\Crm\Enums\InterestedProduct;
use App\Domains\Crm\Enums\LeadSource;
use App\Domains\Crm\Enums\LeadStatus;
use App\Domains\Rbac\InternalAuthorization;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Support\Enums\SupportTicketStatus as PlatformSupportTicketStatus;
use App\Models\Crm\Lead;
use App\Models\Crm\LeadFollowUp;
use App\Models\InternalRoleAssignment;
use App\Models\Support\SupportTicket as PlatformSupportTicket;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Role-scoped CRM metrics from live tables (no fabricated KPIs).
 */
final class CrmDashboardService
{
    /**
     * @return array{
     *     scope: string,
     *     leads_total: int,
     *     leads_by_status: array<string, int>,
     *     by_product: array<string, int>,
     *     by_source: array<string, int>,
     *     by_source_channel: array<string, int>,
     *     follow_up: array{overdue: int, due_today: int, upcoming: int},
     *     pending_follow_ups: int,
     *     overdue_follow_ups: int,
     *     tickets_open: int,
     *     tickets_overdue: int,
     *     recent_leads: list<array{id: string, contact_name: string, status: string, created_at: string|null}>,
     *     recent_tickets: list<array{id: string, subject: string, status: string, created_at: string|null}>
     * }
     */
    public function metrics(User $actor): array
    {
        $isAdmin = $actor->isSuperAdmin()
            || $this->isInternalAdmin($actor)
            || app(InternalAuthorization::class)->allows($actor, PermissionCodes::INTERNAL_CRM_MANAGE);

        $leadQuery = Lead::query();
        $followUpQuery = LeadFollowUp::query()->whereNull('completed_at');
        $ticketQuery = PlatformSupportTicket::query();
        $canViewSupportTicketMetrics = $actor->isSuperAdmin()
            || app(InternalAuthorization::class)->allows($actor, PermissionCodes::INTERNAL_SUPPORT_VIEW);

        if (! $isAdmin) {
            $leadQuery->where('assigned_to_user_id', $actor->id);
            $followUpQuery->where('assigned_to_user_id', $actor->id);
            $ticketQuery->where('assigned_to_user_id', $actor->id);
        }

        $statusCounts = (clone $leadQuery)
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');
        $leadsByStatus = [];
        foreach (LeadStatus::cases() as $status) {
            $leadsByStatus[$status->value] = (int) ($statusCounts[$status->value] ?? 0);
        }

        $productCounts = (clone $leadQuery)
            ->selectRaw('interested_product, count(*) as aggregate')
            ->groupBy('interested_product')
            ->pluck('aggregate', 'interested_product');
        $byProduct = [];
        foreach (InterestedProduct::cases() as $product) {
            $byProduct[$product->value] = (int) ($productCounts[$product->value] ?? 0);
        }

        $sourceCounts = (clone $leadQuery)
            ->selectRaw('source, count(*) as aggregate')
            ->groupBy('source')
            ->pluck('aggregate', 'source');
        $bySource = [];
        foreach (LeadSource::cases() as $source) {
            $bySource[$source->value] = (int) ($sourceCounts[$source->value] ?? 0);
        }

        $channelCounts = (clone $leadQuery)
            ->whereNotNull('source_channel')
            ->where('source_channel', '!=', '')
            ->selectRaw('source_channel, count(*) as aggregate')
            ->groupBy('source_channel')
            ->pluck('aggregate', 'source_channel');
        $bySourceChannel = [];
        foreach ($channelCounts as $channel => $count) {
            $bySourceChannel[(string) $channel] = (int) $count;
        }

        $now = Carbon::now();
        $todayStart = $now->copy()->startOfDay();
        $todayEnd = $now->copy()->endOfDay();

        $pendingFollowUps = (clone $followUpQuery)->count();
        $overdueFollowUps = (clone $followUpQuery)->where('due_at', '<', $now)->count();

        $actorFollowUps = LeadFollowUp::query()
            ->whereNull('completed_at')
            ->where('assigned_to_user_id', $actor->id);
        $followUpBreakdown = [
            'overdue' => (clone $actorFollowUps)->where('due_at', '<', $todayStart)->count(),
            'due_today' => (clone $actorFollowUps)->whereBetween('due_at', [$todayStart, $todayEnd])->count(),
            'upcoming' => (clone $actorFollowUps)->where('due_at', '>', $todayEnd)->count(),
        ];

        $openStatuses = [
            PlatformSupportTicketStatus::Open->value,
            PlatformSupportTicketStatus::InProgress->value,
            PlatformSupportTicketStatus::WaitingForCustomer->value,
            PlatformSupportTicketStatus::Reopened->value,
        ];
        $ticketsOpen = $canViewSupportTicketMetrics
            ? (clone $ticketQuery)->whereIn('status', $openStatuses)->count()
            : 0;
        $ticketsOverdue = $canViewSupportTicketMetrics
            ? (clone $ticketQuery)
                ->whereIn('status', $openStatuses)
                ->where(function ($query) use ($now): void {
                    $query->where(function ($inner) use ($now): void {
                        $inner->whereNotNull('first_response_due_at')
                            ->whereNull('first_responded_at')
                            ->where('first_response_due_at', '<', $now);
                    })->orWhere(function ($inner) use ($now): void {
                        $inner->whereNotNull('resolution_due_at')
                            ->whereNull('resolved_at')
                            ->where('resolution_due_at', '<', $now);
                    });
                })
                ->count()
            : 0;

        $recentLeads = (clone $leadQuery)
            ->orderByDesc('created_at')
            ->limit(8)
            ->get(['id', 'contact_name', 'status', 'created_at'])
            ->map(fn (Lead $lead): array => [
                'id' => $lead->id,
                'contact_name' => $lead->contact_name,
                'status' => $lead->status->value,
                'created_at' => $lead->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();
        $recentLeads = array_values($recentLeads);

        $recentTickets = $canViewSupportTicketMetrics
            ? (clone $ticketQuery)
                ->orderByDesc('created_at')
                ->limit(8)
                ->get(['id', 'ticket_number', 'subject', 'status', 'created_at'])
                ->map(fn (PlatformSupportTicket $ticket): array => [
                    'id' => $ticket->id,
                    'ticket_number' => $ticket->ticket_number,
                    'subject' => $ticket->subject,
                    'status' => $ticket->status->value,
                    'created_at' => $ticket->created_at?->toIso8601String(),
                ])
                ->values()
                ->all()
            : [];
        $recentTickets = array_values($recentTickets);

        return [
            'scope' => $isAdmin ? 'team' : 'assigned',
            'leads_total' => array_sum($leadsByStatus),
            'leads_by_status' => $leadsByStatus,
            'by_product' => $byProduct,
            'by_source' => $bySource,
            'by_source_channel' => $bySourceChannel,
            'follow_up' => $followUpBreakdown,
            'pending_follow_ups' => $pendingFollowUps,
            'overdue_follow_ups' => $overdueFollowUps,
            'tickets_open' => $ticketsOpen,
            'tickets_overdue' => $ticketsOverdue,
            'recent_leads' => $recentLeads,
            'recent_tickets' => $recentTickets,
        ];
    }

    private function isInternalAdmin(User $actor): bool
    {
        return InternalRoleAssignment::query()
            ->where('user_id', $actor->id)
            ->whereNull('deactivated_at')
            ->whereHas('role', fn ($q) => $q->where('slug', 'internal.admin'))
            ->exists();
    }
}
