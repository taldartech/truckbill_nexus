<?php

declare(strict_types=1);

namespace App\Models\Support;

use App\Domains\Support\Enums\SupportSlaEventType;
use Database\Factories\Support\SupportTicketSlaEventFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $ticket_id
 * @property SupportSlaEventType $event_type
 * @property Carbon $occurred_at
 * @property array<string, mixed>|null $payload
 * @property string|null $idempotency_key
 */
class SupportTicketSlaEvent extends Model
{
    /** @use HasFactory<SupportTicketSlaEventFactory> */
    use HasFactory, HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ticket_id',
        'event_type',
        'occurred_at',
        'payload',
        'idempotency_key',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'event_type' => SupportSlaEventType::class,
            'occurred_at' => 'datetime',
            'payload' => 'array',
        ];
    }

    protected static function newFactory(): SupportTicketSlaEventFactory
    {
        return SupportTicketSlaEventFactory::new();
    }

    /**
     * @return BelongsTo<SupportTicket, $this>
     */
    public function ticket(): BelongsTo
    {
        return $this->belongsTo(SupportTicket::class, 'ticket_id');
    }
}
