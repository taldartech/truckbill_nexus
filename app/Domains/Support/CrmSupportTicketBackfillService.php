<?php

declare(strict_types=1);

namespace App\Domains\Support;

use App\Domains\Crm\CrmSupportTicketCategoryMapper;
use App\Domains\Crm\CrmSupportTicketStatusMapper;
use App\Domains\Crm\Enums\SupportTicketPriority as CrmPriority;
use App\Domains\Support\Enums\SupportMessageVisibility;
use App\Domains\Support\Enums\SupportTicketPriority;
use App\Domains\Support\Enums\SupportTicketSource;
use App\Models\Crm\SupportTicket as LegacySupportTicket;
use App\Models\Crm\SupportTicketActivity;
use App\Models\Support\SupportTicket;
use App\Models\Support\SupportTicketAssignmentEvent;
use App\Models\Support\SupportTicketMessage;
use Database\Seeders\SupportCategorySeeder;

/**
 * Idempotent backfill of legacy CRM support tickets into platform support_tickets.
 */
final class CrmSupportTicketBackfillService
{
    public function __construct(
        private readonly CrmSupportTicketCategoryMapper $categories = new CrmSupportTicketCategoryMapper,
        private readonly CrmSupportTicketStatusMapper $statuses = new CrmSupportTicketStatusMapper,
        private readonly SupportTicketNumberingService $numbering = new SupportTicketNumberingService,
    ) {}

    public function run(): void
    {
        (new SupportCategorySeeder)->run();

        LegacySupportTicket::query()
            ->withTrashed()
            ->orderBy('created_at')
            ->chunkById(100, function ($legacyTickets): void {
                foreach ($legacyTickets as $legacy) {
                    $this->migrateOne($legacy);
                }
            });
    }

    private function migrateOne(LegacySupportTicket $legacy): void
    {
        if ($legacy->platform_ticket_id !== null) {
            $existing = SupportTicket::query()->withTrashed()->find($legacy->platform_ticket_id);
            if ($existing !== null) {
                $legacy->forceFill(['consolidated_at' => $legacy->consolidated_at ?? now()])->save();

                return;
            }
        }

        $existingByLegacy = SupportTicket::query()
            ->withTrashed()
            ->where('crm_legacy_ticket_id', $legacy->id)
            ->first();
        if ($existingByLegacy !== null) {
            $legacy->forceFill([
                'platform_ticket_id' => $existingByLegacy->id,
                'consolidated_at' => $legacy->consolidated_at ?? now(),
            ])->save();

            return;
        }

        $existingSameId = SupportTicket::query()->withTrashed()->find($legacy->id);
        if ($existingSameId !== null) {
            $existingSameId->forceFill(['crm_legacy_ticket_id' => $legacy->id])->save();
            $legacy->forceFill([
                'platform_ticket_id' => $existingSameId->id,
                'consolidated_at' => $legacy->consolidated_at ?? now(),
            ])->save();

            return;
        }

        $platformStatus = $this->statuses->toPlatform($legacy->status);
        $requesterId = $legacy->requester_user_id ?? $legacy->created_by_user_id;
        $categoryId = $this->categories->resolveCategoryId($legacy->category);

        $ticket = new SupportTicket([
            'ticket_number' => $this->numbering->allocateNext(),
            'company_id' => $legacy->related_company_id,
            'branch_id' => null,
            'crm_lead_id' => null,
            'crm_legacy_ticket_id' => $legacy->id,
            'category_id' => $categoryId,
            'subject' => $legacy->subject,
            'description' => $legacy->description,
            'status' => $platformStatus,
            'priority' => $this->mapPriority($legacy->priority)->value,
            'source' => SupportTicketSource::CrmCompat,
            'requester_user_id' => (int) $requesterId,
            'assigned_to_user_id' => $legacy->assigned_to_user_id,
            'created_by_user_id' => $legacy->created_by_user_id,
            'resolution_due_at' => $legacy->due_at,
            'resolved_at' => $legacy->resolved_at,
            'closed_at' => $legacy->closed_at,
            'created_at' => $legacy->created_at,
            'updated_at' => $legacy->updated_at,
            'deleted_at' => $legacy->deleted_at,
        ]);
        $ticket->id = $legacy->id;
        $ticket->save();

        SupportTicketMessage::query()->create([
            'ticket_id' => $ticket->id,
            'author_user_id' => $legacy->created_by_user_id,
            'body' => $legacy->description,
            'visibility' => SupportMessageVisibility::Customer,
            'created_at' => $legacy->created_at,
            'updated_at' => $legacy->created_at,
        ]);

        if ($legacy->resolution_notes !== null && trim($legacy->resolution_notes) !== '') {
            SupportTicketMessage::query()->create([
                'ticket_id' => $ticket->id,
                'author_user_id' => $legacy->created_by_user_id,
                'body' => trim($legacy->resolution_notes),
                'visibility' => SupportMessageVisibility::Internal,
                'created_at' => $legacy->updated_at ?? $legacy->created_at,
                'updated_at' => $legacy->updated_at ?? $legacy->created_at,
            ]);
        }

        if ($legacy->assigned_to_user_id !== null) {
            SupportTicketAssignmentEvent::query()->create([
                'ticket_id' => $ticket->id,
                'from_user_id' => null,
                'to_user_id' => $legacy->assigned_to_user_id,
                'assigned_by_user_id' => $legacy->created_by_user_id,
                'remark' => 'Migrated from CRM support ticket',
                'created_at' => $legacy->created_at,
                'updated_at' => $legacy->created_at,
            ]);
        }

        SupportTicketActivity::query()
            ->where('ticket_id', $legacy->id)
            ->orderBy('created_at')
            ->each(function (SupportTicketActivity $activity) use ($legacy): void {
                $visibility = $activity->activity_type === 'assigned' || $activity->activity_type === 'status_changed'
                    ? SupportMessageVisibility::Internal
                    : SupportMessageVisibility::Customer;
                if ($activity->activity_type === 'assigned') {
                    return;
                }

                SupportTicketMessage::query()->create([
                    'ticket_id' => $activity->ticket_id,
                    'author_user_id' => $activity->actor_user_id ?? $legacy->created_by_user_id,
                    'body' => $activity->body ?? ucfirst(str_replace('_', ' ', $activity->activity_type)),
                    'visibility' => $visibility,
                    'created_at' => $activity->created_at ?? now(),
                    'updated_at' => $activity->updated_at ?? $activity->created_at ?? now(),
                ]);
            });

        $legacy->forceFill([
            'platform_ticket_id' => $ticket->id,
            'consolidated_at' => now(),
        ])->save();
    }

    private function mapPriority(CrmPriority $priority): SupportTicketPriority
    {
        return match ($priority) {
            CrmPriority::Low => SupportTicketPriority::Low,
            CrmPriority::High => SupportTicketPriority::High,
            CrmPriority::Urgent => SupportTicketPriority::Urgent,
            default => SupportTicketPriority::Normal,
        };
    }
}
