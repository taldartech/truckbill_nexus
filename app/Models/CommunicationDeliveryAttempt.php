<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $delivery_request_id
 * @property int $attempt_number
 * @property string $status
 * @property string|null $provider_key
 * @property string|null $provider_account_ref
 * @property string|null $provider_reference
 * @property string|null $provider_response
 * @property string|null $error_code
 * @property bool $is_transient
 * @property string|null $idempotency_key
 * @property Carbon $attempted_at
 */
class CommunicationDeliveryAttempt extends Model
{
    use HasUuids;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'delivery_request_id',
        'attempt_number',
        'status',
        'provider_key',
        'provider_account_ref',
        'provider_reference',
        'provider_response',
        'error_code',
        'is_transient',
        'idempotency_key',
        'attempted_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attempt_number' => 'int',
            'is_transient' => 'bool',
            'attempted_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<CommunicationDeliveryRequest, $this>
     */
    public function deliveryRequest(): BelongsTo
    {
        return $this->belongsTo(CommunicationDeliveryRequest::class, 'delivery_request_id');
    }
}
