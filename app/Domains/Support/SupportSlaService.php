<?php

declare(strict_types=1);

namespace App\Domains\Support;

use App\Domains\Support\Enums\SupportSlaEventType;
use App\Domains\Support\Enums\SupportTicketPriority;
use App\Domains\Support\Enums\SupportTicketStatus;
use App\Models\Support\SupportSetting;
use App\Models\Support\SupportSlaRule;
use App\Models\Support\SupportTicket;
use App\Models\Support\SupportTicketSlaEvent;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;

/**
 * Optional SLA due-date calculation and waiting-for-customer pause/resume.
 */
final class SupportSlaService
{
    public const APPROACHING_MINUTES = 60;

    public function resolveRuleForTicket(SupportTicket $ticket): ?SupportSlaRule
    {
        if (! $this->slaTrackingEnabled()) {
            return null;
        }

        if ($ticket->sla_rule_id !== null) {
            return $ticket->slaRule;
        }

        return SupportSlaRule::query()
            ->where('is_active', true)
            ->where('priority', $ticket->priority->value)
            ->orderByDesc('created_at')
            ->first();
    }

    /**
     * @return array{first_response_due_at: Carbon|null, resolution_due_at: Carbon|null, sla_rule_id: string|null}
     */
    public function dueDatesFor(SupportTicketPriority $priority, ?CarbonInterface $anchor = null): array
    {
        $anchor = Carbon::parse($anchor ?? now());

        if (! $this->slaTrackingEnabled()) {
            return [
                'first_response_due_at' => null,
                'resolution_due_at' => null,
                'sla_rule_id' => null,
            ];
        }

        $rule = SupportSlaRule::query()
            ->where('is_active', true)
            ->where('priority', $priority->value)
            ->orderByDesc('created_at')
            ->first();

        if ($rule === null) {
            return [
                'first_response_due_at' => null,
                'resolution_due_at' => null,
                'sla_rule_id' => null,
            ];
        }

        return [
            'first_response_due_at' => $rule->first_response_minutes !== null
                ? $anchor->copy()->addMinutes((int) $rule->first_response_minutes)
                : null,
            'resolution_due_at' => $rule->resolution_minutes !== null
                ? $anchor->copy()->addMinutes((int) $rule->resolution_minutes)
                : null,
            'sla_rule_id' => $rule->id,
        ];
    }

    /**
     * Start the waiting-for-customer pause clock when entering that status.
     *
     * @return array<string, mixed>
     */
    public function pauseUpdatesForTransition(SupportTicket $ticket, SupportTicketStatus $to, CarbonInterface $now): array
    {
        $now = Carbon::parse($now);
        if (! $this->slaTrackingEnabled()) {
            return [];
        }

        if ($to !== SupportTicketStatus::WaitingForCustomer) {
            return [];
        }

        if ($ticket->sla_paused_at !== null) {
            return [];
        }

        if ($ticket->resolution_due_at === null && $ticket->first_response_due_at === null) {
            return [];
        }

        $this->recordEvent(
            $ticket,
            SupportSlaEventType::Paused,
            $now,
            [
                'resolution_due_at' => $ticket->resolution_due_at?->toIso8601String(),
                'first_response_due_at' => $ticket->first_response_due_at?->toIso8601String(),
            ],
            'sla:paused:'.$ticket->id.':'.$now->getTimestamp(),
        );

        return ['sla_paused_at' => $now];
    }

    /**
     * Resume the SLA clock after leaving waiting-for-customer (status change or customer reply).
     *
     * Extends deadlines by the elapsed waiting duration once per pause interval.
     *
     * @return array<string, mixed>
     */
    public function resumeUpdatesForTicket(SupportTicket $ticket, CarbonInterface $now): array
    {
        if (! $this->slaTrackingEnabled()) {
            return [];
        }

        if ($ticket->sla_paused_at === null) {
            return [];
        }

        $now = Carbon::parse($now);
        $pausedAt = Carbon::parse($ticket->sla_paused_at);
        // Carbon 3 may return fractional seconds; the column is an integer.
        $elapsedSeconds = (int) max(0, (int) round((float) $pausedAt->diffInSeconds($now)));
        $extensionKey = 'sla:deadline_extended:'.$ticket->id.':'.$pausedAt->getTimestamp();

        $updates = [
            'sla_paused_at' => null,
            'sla_waiting_seconds' => (int) $ticket->sla_waiting_seconds + $elapsedSeconds,
        ];

        $extended = false;
        $beforeResolution = $ticket->resolution_due_at;
        $beforeFirstResponse = $ticket->first_response_due_at;

        if ($elapsedSeconds > 0) {
            if ($ticket->resolution_due_at !== null) {
                $updates['resolution_due_at'] = Carbon::parse($ticket->resolution_due_at)->addSeconds($elapsedSeconds);
                $extended = true;
            }

            if ($ticket->first_responded_at === null && $ticket->first_response_due_at !== null) {
                $updates['first_response_due_at'] = Carbon::parse($ticket->first_response_due_at)->addSeconds($elapsedSeconds);
                $extended = true;
            }
        }

        $this->recordEvent(
            $ticket,
            SupportSlaEventType::Resumed,
            $now,
            [
                'elapsed_seconds' => $elapsedSeconds,
                'paused_at' => $pausedAt->toIso8601String(),
            ],
            'sla:resumed:'.$ticket->id.':'.$pausedAt->getTimestamp(),
        );

        if ($extended) {
            $this->recordEvent(
                $ticket,
                SupportSlaEventType::DeadlineExtended,
                $now,
                [
                    'elapsed_seconds' => $elapsedSeconds,
                    'before_resolution_due_at' => $beforeResolution?->toIso8601String(),
                    'after_resolution_due_at' => isset($updates['resolution_due_at'])
                        ? Carbon::parse($updates['resolution_due_at'])->toIso8601String()
                        : $beforeResolution?->toIso8601String(),
                    'before_first_response_due_at' => $beforeFirstResponse?->toIso8601String(),
                    'after_first_response_due_at' => isset($updates['first_response_due_at'])
                        ? Carbon::parse($updates['first_response_due_at'])->toIso8601String()
                        : $beforeFirstResponse?->toIso8601String(),
                ],
                $extensionKey,
            );
        }

        return $updates;
    }

    public function slaTrackingEnabled(): bool
    {
        $settings = SupportSetting::query()->first();

        return $settings !== null && $settings->sla_enabled;
    }

    /**
     * @param  array<string, mixed>|null  $payload
     */
    public function recordEvent(
        SupportTicket $ticket,
        SupportSlaEventType $type,
        CarbonInterface $occurredAt,
        ?array $payload = null,
        ?string $idempotencyKey = null,
    ): ?SupportTicketSlaEvent {
        $occurredAt = Carbon::parse($occurredAt);
        if ($idempotencyKey !== null) {
            $existing = SupportTicketSlaEvent::query()
                ->where('idempotency_key', $idempotencyKey)
                ->first();
            if ($existing !== null) {
                return $existing;
            }
        }

        try {
            return SupportTicketSlaEvent::query()->create([
                'ticket_id' => $ticket->id,
                'event_type' => $type,
                'occurred_at' => $occurredAt,
                'payload' => $payload,
                'idempotency_key' => $idempotencyKey,
            ]);
        } catch (UniqueConstraintViolationException $e) {
            if ($idempotencyKey === null) {
                throw $e;
            }

            return SupportTicketSlaEvent::query()
                ->where('idempotency_key', $idempotencyKey)
                ->first();
        }
    }
}
