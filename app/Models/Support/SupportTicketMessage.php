<?php

declare(strict_types=1);

namespace App\Models\Support;

use App\Domains\Support\Enums\SupportMessageVisibility;
use App\Models\User;
use Database\Factories\Support\SupportTicketMessageFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string $ticket_id
 * @property int $author_user_id
 * @property string $body
 * @property SupportMessageVisibility $visibility
 * @property string|null $idempotency_key
 */
class SupportTicketMessage extends Model
{
    /** @use HasFactory<SupportTicketMessageFactory> */
    use HasFactory, HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ticket_id',
        'author_user_id',
        'body',
        'visibility',
        'idempotency_key',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'visibility' => SupportMessageVisibility::class,
        ];
    }

    protected static function newFactory(): SupportTicketMessageFactory
    {
        return SupportTicketMessageFactory::new();
    }

    /**
     * @return BelongsTo<SupportTicket, $this>
     */
    public function ticket(): BelongsTo
    {
        return $this->belongsTo(SupportTicket::class, 'ticket_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_user_id');
    }

    /**
     * @return HasMany<SupportTicketAttachment, $this>
     */
    public function attachments(): HasMany
    {
        return $this->hasMany(SupportTicketAttachment::class, 'message_id');
    }
}
