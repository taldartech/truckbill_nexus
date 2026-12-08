<?php

declare(strict_types=1);

namespace Database\Factories\Support;

use App\Domains\Support\Enums\SupportSlaEventType;
use App\Models\Support\SupportTicket;
use App\Models\Support\SupportTicketSlaEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SupportTicketSlaEvent>
 */
class SupportTicketSlaEventFactory extends Factory
{
    protected $model = SupportTicketSlaEvent::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ticket_id' => SupportTicket::factory(),
            'event_type' => SupportSlaEventType::Paused,
            'occurred_at' => now(),
            'payload' => null,
            'idempotency_key' => null,
        ];
    }
}
