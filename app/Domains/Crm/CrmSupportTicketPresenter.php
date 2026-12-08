<?php

declare(strict_types=1);

namespace App\Domains\Crm;

use App\Domains\Crm\Enums\SupportTicketPriority as CrmPriority;
use App\Domains\Crm\Enums\SupportTicketStatus as CrmStatus;
use App\Domains\Support\Enums\SupportMessageVisibility;
use App\Domains\Support\Enums\SupportTicketPriority as PlatformPriority;
use App\Models\Support\SupportTicket;
use Illuminate\Support\Collection;

/**
 * Presents platform support tickets on legacy CRM Inertia surfaces.
 */
final class CrmSupportTicketPresenter
{
    public function __construct(
        private readonly CrmSupportTicketCategoryMapper $categories = new CrmSupportTicketCategoryMapper,
        private readonly CrmSupportTicketStatusMapper $statuses = new CrmSupportTicketStatusMapper,
    ) {}

    /**
     * @return array{
     *     id: string,
     *     subject: string,
     *     category: string,
     *     priority: string,
     *     status: string,
     *     assignee: string|null,
     *     due_at: string|null,
     *     is_overdue: bool,
     *     show_url: string
     * }
     */
    public function listRow(SupportTicket $ticket): array
    {
        $crmStatus = $this->statuses->toCrm($ticket->status);
        $dueAt = $ticket->resolution_due_at;

        return [
            'id' => $ticket->id,
            'subject' => $ticket->subject,
            'category' => $this->categoryLabel($ticket),
            'priority' => $this->mapPriorityToCrm($ticket->priority)->value,
            'status' => $crmStatus->value,
            'assignee' => $ticket->assignee?->email,
            'due_at' => $dueAt?->toIso8601String(),
            'is_overdue' => $dueAt !== null
                && $dueAt->isPast()
                && ! in_array($crmStatus, [CrmStatus::Resolved, CrmStatus::Closed], true),
            'show_url' => route('admin.crm.tickets.show', $ticket),
        ];
    }

    /**
     * @return array{
     *     id: string,
     *     subject: string,
     *     description: string,
     *     category: string,
     *     priority: string,
     *     status: string,
     *     assignee: string|null,
     *     due_at: string|null,
     *     allowed_transitions: list<string>,
     *     can_assign: bool
     * }
     */
    public function detail(SupportTicket $ticket): array
    {
        $crmStatus = $this->statuses->toCrm($ticket->status);

        return [
            'id' => $ticket->id,
            'subject' => $ticket->subject,
            'description' => $ticket->description,
            'category' => $this->categoryLabel($ticket),
            'priority' => $this->mapPriorityToCrm($ticket->priority)->value,
            'status' => $crmStatus->value,
            'assignee' => $ticket->assignee?->email,
            'due_at' => $ticket->resolution_due_at?->timezone('Asia/Kolkata')->format('d-m-Y H:i'),
            'allowed_transitions' => array_map(
                fn (CrmStatus $status): string => $status->value,
                $this->statuses->allowedCrmTransitions($ticket->status),
            ),
            'can_assign' => $crmStatus !== CrmStatus::Closed,
        ];
    }

    /**
     * @return list<array{id: string, activity_type: string, body: string|null, created_at: string|null}>
     */
    public function activities(SupportTicket $ticket): array
    {
        $ticket->loadMissing([
            'messages' => fn ($query) => $query->orderByDesc('created_at')->limit(50),
            'assignmentEvents' => fn ($query) => $query->orderByDesc('created_at')->limit(50),
        ]);

        /** @var Collection<int, array{id: string, activity_type: string, body: string|null, created_at: string|null, sort: string}> $rows */
        $rows = collect();

        foreach ($ticket->messages as $message) {
            if ($message->visibility === SupportMessageVisibility::Customer && $message->body === $ticket->description) {
                continue;
            }

            $rows->push([
                'id' => $message->id,
                'activity_type' => $message->visibility === SupportMessageVisibility::Internal ? 'note' : 'reply',
                'body' => $message->body,
                'created_at' => $message->created_at?->toIso8601String(),
                'sort' => ($message->created_at?->format('Y-m-d H:i:s.u') ?? '').$message->id,
            ]);
        }

        foreach ($ticket->assignmentEvents as $event) {
            $rows->push([
                'id' => $event->id,
                'activity_type' => 'assigned',
                'body' => $event->remark ?? 'Assignment updated',
                'created_at' => $event->created_at?->toIso8601String(),
                'sort' => ($event->created_at?->format('Y-m-d H:i:s.u') ?? '').$event->id,
            ]);
        }

        return array_values($rows
            ->sortByDesc('sort')
            ->values()
            ->map(fn (array $row): array => [
                'id' => $row['id'],
                'activity_type' => $row['activity_type'],
                'body' => $row['body'],
                'created_at' => $row['created_at'],
            ])
            ->take(50)
            ->all());
    }

    public function mapPriorityToPlatform(CrmPriority|string $priority): PlatformPriority
    {
        if ($priority instanceof CrmPriority) {
            $value = $priority->value;
        } else {
            $value = strtolower(trim($priority));
        }

        return match ($value) {
            CrmPriority::Low->value => PlatformPriority::Low,
            CrmPriority::High->value => PlatformPriority::High,
            CrmPriority::Urgent->value => PlatformPriority::Urgent,
            default => PlatformPriority::Normal,
        };
    }

    private function mapPriorityToCrm(PlatformPriority $priority): CrmPriority
    {
        return match ($priority) {
            PlatformPriority::Low => CrmPriority::Low,
            PlatformPriority::High => CrmPriority::High,
            PlatformPriority::Urgent => CrmPriority::Urgent,
            default => CrmPriority::Medium,
        };
    }

    private function categoryLabel(SupportTicket $ticket): string
    {
        if ($ticket->relationLoaded('category') && $ticket->category !== null) {
            return $ticket->category->slug;
        }

        return $this->categories->labelForCategoryId($ticket->category_id);
    }
}
