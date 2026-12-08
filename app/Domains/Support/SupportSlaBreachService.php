<?php

declare(strict_types=1);

namespace App\Domains\Support;

use App\Domains\Support\Enums\SupportSlaEventType;
use App\Domains\Support\Enums\SupportTicketStatus;
use App\Models\Support\SupportTicket;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Scheduled SLA approaching / overdue detection with idempotent event recording.
 */
final class SupportSlaBreachService
{
    private const LOCK_KEY = 'support:sla-breach-check';

    private const LOCK_SECONDS = 300;

    public function __construct(
        private readonly SupportSlaService $sla = new SupportSlaService,
        private readonly SupportNotificationDispatcher $notifications = new SupportNotificationDispatcher,
    ) {}

    /**
     * @return array{approaching: int, first_response_overdue: int, resolution_overdue: int, escalated: int, skipped: bool}
     */
    public function run(?CarbonInterface $now = null): array
    {
        $now = Carbon::parse($now ?? now());

        $lock = Cache::lock(self::LOCK_KEY, self::LOCK_SECONDS);
        if (! $lock->get()) {
            return [
                'approaching' => 0,
                'first_response_overdue' => 0,
                'resolution_overdue' => 0,
                'escalated' => 0,
                'skipped' => true,
            ];
        }

        try {
            if (! $this->sla->slaTrackingEnabled()) {
                return [
                    'approaching' => 0,
                    'first_response_overdue' => 0,
                    'resolution_overdue' => 0,
                    'escalated' => 0,
                    'skipped' => false,
                ];
            }

            $totals = [
                'approaching' => 0,
                'first_response_overdue' => 0,
                'resolution_overdue' => 0,
                'escalated' => 0,
                'skipped' => false,
            ];

            SupportTicket::query()
                ->whereNotIn('status', [
                    SupportTicketStatus::Resolved->value,
                    SupportTicketStatus::Closed->value,
                ])
                ->where(function ($query): void {
                    $query->whereNotNull('first_response_due_at')
                        ->orWhereNotNull('resolution_due_at');
                })
                ->orderBy('id')
                ->chunkById(100, function ($tickets) use ($now, &$totals): void {
                    foreach ($tickets as $ticket) {
                        /** @var SupportTicket $ticket */
                        if ($ticket->sla_paused_at !== null) {
                            continue;
                        }

                        $totals['approaching'] += $this->maybeApproaching($ticket, $now) ? 1 : 0;
                        $totals['first_response_overdue'] += $this->maybeFirstResponseOverdue($ticket, $now) ? 1 : 0;
                        $totals['resolution_overdue'] += $this->maybeResolutionOverdue($ticket, $now) ? 1 : 0;
                        $totals['escalated'] += $this->maybeEscalate($ticket, $now) ? 1 : 0;
                    }
                });

            return $totals;
        } finally {
            $lock->release();
        }
    }

    private function maybeApproaching(SupportTicket $ticket, CarbonInterface $now): bool
    {
        $now = Carbon::parse($now);
        $windowEnd = $now->copy()->addMinutes(SupportSlaService::APPROACHING_MINUTES);

        $due = null;
        $kind = null;
        if ($ticket->first_responded_at === null
            && $ticket->first_response_due_at !== null
            && $ticket->first_response_due_at->greaterThan($now)
            && $ticket->first_response_due_at->lessThanOrEqualTo($windowEnd)
        ) {
            $due = $ticket->first_response_due_at;
            $kind = 'first_response';
        } elseif (
            $ticket->resolution_due_at !== null
            && $ticket->resolution_due_at->greaterThan($now)
            && $ticket->resolution_due_at->lessThanOrEqualTo($windowEnd)
        ) {
            $due = $ticket->resolution_due_at;
            $kind = 'resolution';
        }

        if ($due === null || $kind === null) {
            return false;
        }

        $key = sprintf(
            'sla:approaching:%s:%s:%s',
            $ticket->id,
            $kind,
            $due->getTimestamp(),
        );

        $event = $this->sla->recordEvent(
            $ticket,
            SupportSlaEventType::Approaching,
            $now,
            [
                'kind' => $kind,
                'due_at' => $due->toIso8601String(),
            ],
            $key,
        );

        if ($event === null || ! $event->wasRecentlyCreated) {
            return false;
        }

        $this->notifications->slaApproaching($ticket->fresh(), $kind, $due);

        return true;
    }

    private function maybeFirstResponseOverdue(SupportTicket $ticket, CarbonInterface $now): bool
    {
        $now = Carbon::parse($now);
        if ($ticket->first_responded_at !== null || $ticket->first_response_due_at === null) {
            return false;
        }

        if ($ticket->first_response_due_at->greaterThan($now)) {
            return false;
        }

        $key = 'sla:first_response_overdue:'.$ticket->id.':'.$ticket->first_response_due_at->getTimestamp();
        $event = $this->sla->recordEvent(
            $ticket,
            SupportSlaEventType::FirstResponseOverdue,
            $now,
            ['due_at' => $ticket->first_response_due_at->toIso8601String()],
            $key,
        );

        if ($event === null || ! $event->wasRecentlyCreated) {
            return false;
        }

        $this->notifications->slaFirstResponseOverdue($ticket->fresh());

        return true;
    }

    private function maybeResolutionOverdue(SupportTicket $ticket, CarbonInterface $now): bool
    {
        $now = Carbon::parse($now);
        if ($ticket->resolution_due_at === null || $ticket->resolution_due_at->greaterThan($now)) {
            return false;
        }

        $key = 'sla:resolution_overdue:'.$ticket->id.':'.$ticket->resolution_due_at->getTimestamp();
        $event = $this->sla->recordEvent(
            $ticket,
            SupportSlaEventType::ResolutionOverdue,
            $now,
            ['due_at' => $ticket->resolution_due_at->toIso8601String()],
            $key,
        );

        if ($event === null || ! $event->wasRecentlyCreated) {
            return false;
        }

        $this->notifications->slaResolutionOverdue($ticket->fresh());

        return true;
    }

    private function maybeEscalate(SupportTicket $ticket, CarbonInterface $now): bool
    {
        $now = Carbon::parse($now);
        $resolutionOverdue = $ticket->resolution_due_at !== null
            && $ticket->resolution_due_at->lessThanOrEqualTo($now);
        $firstOverdue = $ticket->first_responded_at === null
            && $ticket->first_response_due_at !== null
            && $ticket->first_response_due_at->lessThanOrEqualTo($now);

        if (! $resolutionOverdue && ! $firstOverdue) {
            return false;
        }

        if ($ticket->escalated_at !== null) {
            return false;
        }

        $dueStamp = $resolutionOverdue
            ? $ticket->resolution_due_at?->getTimestamp()
            : $ticket->first_response_due_at?->getTimestamp();
        $key = 'sla:escalated:'.$ticket->id.':'.(string) $dueStamp;

        $event = $this->sla->recordEvent(
            $ticket,
            SupportSlaEventType::Escalated,
            $now,
            [
                'resolution_overdue' => $resolutionOverdue,
                'first_response_overdue' => $firstOverdue,
            ],
            $key,
        );

        if ($event === null || ! $event->wasRecentlyCreated) {
            return false;
        }

        $ticket->forceFill(['escalated_at' => $now])->save();
        $this->notifications->slaEscalated($ticket->fresh());

        return true;
    }
}
