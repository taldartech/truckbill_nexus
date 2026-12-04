<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $provider_key
 * @property string|null $provider_account_ref
 * @property string $provider_event_id
 * @property string|null $provider_reference
 * @property string|null $delivery_request_id
 * @property string|null $company_id
 * @property string $signature_status
 * @property string $processing_status
 * @property string|null $reported_status
 * @property Carbon|null $event_timestamp
 * @property string $payload_hash
 * @property array<string, mixed>|null $payload
 * @property string|null $rejection_reason
 * @property Carbon $received_at
 */
class CommunicationWebhookReceipt extends Model
{
    use HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'provider_key',
        'provider_account_ref',
        'provider_event_id',
        'provider_reference',
        'delivery_request_id',
        'company_id',
        'signature_status',
        'processing_status',
        'reported_status',
        'event_timestamp',
        'payload_hash',
        'payload',
        'rejection_reason',
        'received_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'event_timestamp' => 'immutable_datetime',
            'received_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<CommunicationDeliveryRequest, $this>
     */
    public function deliveryRequest(): BelongsTo
    {
        return $this->belongsTo(CommunicationDeliveryRequest::class, 'delivery_request_id');
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
