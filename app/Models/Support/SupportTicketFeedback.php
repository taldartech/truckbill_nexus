<?php

declare(strict_types=1);

namespace App\Models\Support;

use App\Models\User;
use Database\Factories\Support\SupportTicketFeedbackFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $ticket_id
 * @property int $rating
 * @property string|null $comment
 * @property int $submitted_by_user_id
 */
class SupportTicketFeedback extends Model
{
    /** @use HasFactory<SupportTicketFeedbackFactory> */
    use HasFactory, HasUuids;

    protected $table = 'support_ticket_feedback';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ticket_id',
        'rating',
        'comment',
        'submitted_by_user_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rating' => 'integer',
        ];
    }

    protected static function newFactory(): SupportTicketFeedbackFactory
    {
        return SupportTicketFeedbackFactory::new();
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
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_user_id');
    }
}
