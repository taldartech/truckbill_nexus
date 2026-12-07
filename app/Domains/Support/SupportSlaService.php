<?php

declare(strict_types=1);

namespace App\Domains\Support;

use App\Domains\Support\Enums\SupportTicketPriority;
use App\Models\Support\SupportSetting;
use App\Models\Support\SupportSlaRule;
use App\Models\Support\SupportTicket;
use Illuminate\Support\Carbon;

/**
 * Optional SLA due-date calculation for platform support tickets.
 */
final class SupportSlaService
{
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
    public function dueDatesFor(SupportTicketPriority $priority, ?Carbon $anchor = null): array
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

    private function slaTrackingEnabled(): bool
    {
        $settings = SupportSetting::query()->first();

        return $settings !== null && $settings->sla_enabled;
    }
}
