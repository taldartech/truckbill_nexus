<?php

declare(strict_types=1);

namespace App\Models\Support;

use App\Models\User;
use Database\Factories\Support\SupportTicketAssignmentEventFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $ticket_id
 * @property int|null $from_user_id
 * @property int|null $to_user_id
 * @property int $assigned_by_user_id
 * @property string|null $remark
 */
class SupportTicketAssignmentEvent extends Model
{
    /** @use HasFactory<SupportTicketAssignmentEventFactory> */
    use HasFactory, HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ticket_id',
        'from_user_id',
        'to_user_id',
        'assigned_by_user_id',
        'remark',
    ];

    protected static function newFactory(): SupportTicketAssignmentEventFactory
    {
        return SupportTicketAssignmentEventFactory::new();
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
    public function fromUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'from_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function toUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'to_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by_user_id');
    }
}
