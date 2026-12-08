<?php

declare(strict_types=1);

namespace App\Models\Support;

use App\Domains\Support\Enums\SupportTicketPriority;
use App\Domains\Support\Enums\SupportTicketSource;
use App\Domains\Support\Enums\SupportTicketStatus;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Crm\Lead;
use App\Models\User;
use Database\Factories\Support\SupportTicketFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $ticket_number
 * @property string|null $company_id
 * @property string|null $branch_id
 * @property string|null $crm_lead_id
 * @property string|null $crm_legacy_ticket_id
 * @property string $category_id
 * @property string $subject
 * @property string $description
 * @property SupportTicketStatus $status
 * @property SupportTicketPriority $priority
 * @property SupportTicketSource $source
 * @property int $requester_user_id
 * @property int|null $assigned_to_user_id
 * @property int $created_by_user_id
 * @property string|null $sla_rule_id
 * @property Carbon|null $first_response_due_at
 * @property Carbon|null $resolution_due_at
 * @property Carbon|null $sla_paused_at
 * @property int $sla_waiting_seconds
 * @property Carbon|null $first_responded_at
 * @property Carbon|null $resolved_at
 * @property Carbon|null $closed_at
 * @property Carbon|null $escalated_at
 * @property Carbon|null $last_activity_at
 * @property Carbon|null $last_customer_reply_at
 * @property Carbon|null $last_support_reply_at
 * @property Carbon|null $internal_last_activity_at
 * @property Carbon|null $customer_unread_since
 * @property Carbon|null $internal_unread_since
 * @property string|null $resolution_summary
 * @property int|null $resolved_by_user_id
 */
class SupportTicket extends Model
{
    /** @use HasFactory<SupportTicketFactory> */
    use HasFactory, HasUuids, SoftDeletes;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ticket_number',
        'company_id',
        'branch_id',
        'crm_lead_id',
        'crm_legacy_ticket_id',
        'category_id',
        'subject',
        'description',
        'status',
        'priority',
        'source',
        'requester_user_id',
        'assigned_to_user_id',
        'created_by_user_id',
        'sla_rule_id',
        'first_response_due_at',
        'resolution_due_at',
        'sla_paused_at',
        'sla_waiting_seconds',
        'first_responded_at',
        'resolved_at',
        'closed_at',
        'escalated_at',
        'last_activity_at',
        'last_customer_reply_at',
        'last_support_reply_at',
        'internal_last_activity_at',
        'customer_unread_since',
        'internal_unread_since',
        'resolution_summary',
        'resolved_by_user_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => SupportTicketStatus::class,
            'priority' => SupportTicketPriority::class,
            'source' => SupportTicketSource::class,
            'first_response_due_at' => 'datetime',
            'resolution_due_at' => 'datetime',
            'sla_paused_at' => 'datetime',
            'sla_waiting_seconds' => 'integer',
            'first_responded_at' => 'datetime',
            'resolved_at' => 'datetime',
            'closed_at' => 'datetime',
            'escalated_at' => 'datetime',
            'last_activity_at' => 'datetime',
            'last_customer_reply_at' => 'datetime',
            'last_support_reply_at' => 'datetime',
            'internal_last_activity_at' => 'datetime',
            'customer_unread_since' => 'datetime',
            'internal_unread_since' => 'datetime',
        ];
    }

    protected static function newFactory(): SupportTicketFactory
    {
        return SupportTicketFactory::new();
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<Lead, $this>
     */
    public function crmLead(): BelongsTo
    {
        return $this->belongsTo(Lead::class, 'crm_lead_id');
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<SupportCategory, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(SupportCategory::class, 'category_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requester_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * @return BelongsTo<SupportSlaRule, $this>
     */
    public function slaRule(): BelongsTo
    {
        return $this->belongsTo(SupportSlaRule::class, 'sla_rule_id');
    }

    /**
     * @return HasMany<SupportTicketMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(SupportTicketMessage::class, 'ticket_id')->orderBy('created_at');
    }

    /**
     * @return HasMany<SupportTicketAttachment, $this>
     */
    public function attachments(): HasMany
    {
        return $this->hasMany(SupportTicketAttachment::class, 'ticket_id');
    }

    /**
     * @return HasMany<SupportTicketAssignmentEvent, $this>
     */
    public function assignmentEvents(): HasMany
    {
        return $this->hasMany(SupportTicketAssignmentEvent::class, 'ticket_id')->orderBy('created_at');
    }

    /**
     * @return HasOne<SupportTicketFeedback, $this>
     */
    public function feedback(): HasOne
    {
        return $this->hasOne(SupportTicketFeedback::class, 'ticket_id');
    }

    /**
     * @return HasMany<SupportTicketResolutionEvent, $this>
     */
    public function resolutionEvents(): HasMany
    {
        return $this->hasMany(SupportTicketResolutionEvent::class, 'ticket_id')->orderBy('resolved_at');
    }

    /**
     * @return HasMany<SupportTicketSlaEvent, $this>
     */
    public function slaEvents(): HasMany
    {
        return $this->hasMany(SupportTicketSlaEvent::class, 'ticket_id')->orderBy('occurred_at');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by_user_id');
    }
}
