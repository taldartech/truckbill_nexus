<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $company_id
 * @property string|null $branch_id
 * @property string $event_code
 * @property string $channel
 * @property string|null $provider_key
 * @property string|null $provider_account_ref
 * @property string|null $template_id
 * @property int|null $template_version
 * @property string|null $rendered_subject
 * @property string|null $rendered_body
 * @property string|null $subject_type
 * @property string|null $subject_id
 * @property string $status
 * @property string|null $execution_token
 * @property Carbon|null $processing_started_at
 * @property int $attempt_count
 * @property int $max_attempts
 * @property Carbon|null $next_retry_at
 * @property string|null $last_error_code
 * @property string|null $last_error_message
 * @property bool $is_transient_failure
 * @property int $credit_micros
 * @property string $credit_state
 * @property string|null $dedupe_key
 * @property array<string, mixed>|null $payload
 * @property array<string, mixed>|null $recipient_snapshot
 * @property Carbon|null $queued_at
 * @property Carbon|null $completed_at
 * @property string|null $whatsapp_template_id
 * @property int|null $initiated_by_user_id
 * @property string|null $message_category
 * @property string|null $recipient_hash
 * @property array<string, mixed>|null $provider_pricing
 * @property bool|null $is_billable
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $delivered_at
 * @property CarbonImmutable|null $read_at
 */
class CommunicationDeliveryRequest extends Model
{
    use HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'id',
        'company_id',
        'branch_id',
        'event_code',
        'channel',
        'provider_key',
        'provider_account_ref',
        'template_id',
        'template_version',
        'rendered_subject',
        'rendered_body',
        'subject_type',
        'subject_id',
        'status',
        'execution_token',
        'processing_started_at',
        'attempt_count',
        'max_attempts',
        'next_retry_at',
        'last_error_code',
        'last_error_message',
        'is_transient_failure',
        'credit_micros',
        'credit_state',
        'dedupe_key',
        'payload',
        'recipient_snapshot',
        'queued_at',
        'completed_at',
        'whatsapp_template_id',
        'initiated_by_user_id',
        'message_category',
        'recipient_hash',
        'provider_pricing',
        'is_billable',
        'sent_at',
        'delivered_at',
        'read_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'recipient_snapshot' => 'array',
            'attempt_count' => 'int',
            'max_attempts' => 'int',
            'template_version' => 'int',
            'is_transient_failure' => 'bool',
            'credit_micros' => 'int',
            'queued_at' => 'immutable_datetime',
            'processing_started_at' => 'immutable_datetime',
            'next_retry_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'provider_pricing' => 'array',
            'is_billable' => 'bool',
            'sent_at' => 'immutable_datetime',
            'delivered_at' => 'immutable_datetime',
            'read_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<CommunicationTemplate, $this>
     */
    public function template(): BelongsTo
    {
        return $this->belongsTo(CommunicationTemplate::class, 'template_id');
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<WhatsAppTemplate, $this>
     */
    public function whatsAppTemplate(): BelongsTo
    {
        return $this->belongsTo(WhatsAppTemplate::class, 'whatsapp_template_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function initiatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'initiated_by_user_id');
    }

    /**
     * @return HasMany<CommunicationDeliveryAttempt, $this>
     */
    public function attempts(): HasMany
    {
        return $this->hasMany(CommunicationDeliveryAttempt::class, 'delivery_request_id');
    }
}
