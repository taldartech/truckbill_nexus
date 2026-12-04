<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $company_id
 * @property string $event_code
 * @property string $channel
 * @property string|null $template_id
 * @property string $status
 * @property string|null $dedupe_key
 * @property array<string, mixed>|null $payload
 * @property array<string, mixed>|null $recipient_snapshot
 * @property Carbon|null $queued_at
 * @property Carbon|null $completed_at
 */
class CommunicationDeliveryRequest extends Model
{
    use HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'event_code',
        'channel',
        'provider_key',
        'provider_account_ref',
        'template_id',
        'status',
        'dedupe_key',
        'payload',
        'recipient_snapshot',
        'queued_at',
        'completed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'recipient_snapshot' => 'array',
            'queued_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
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
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return HasMany<CommunicationDeliveryAttempt, $this>
     */
    public function attempts(): HasMany
    {
        return $this->hasMany(CommunicationDeliveryAttempt::class, 'delivery_request_id');
    }
}
