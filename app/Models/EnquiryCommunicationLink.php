<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Links Enquiry quotation requests and pending booking detail requests
 * to Phase 9 communication delivery requests.
 *
 * @property list<string>|null $requested_fields
 * @property CarbonImmutable $requested_at
 */
class EnquiryCommunicationLink extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    public const KIND_QUOTATION_REQUEST = 'quotation_request';

    public const KIND_PENDING_DETAILS_REQUEST = 'pending_details_request';

    protected $fillable = [
        'id',
        'company_id',
        'enquiry_id',
        'request_kind',
        'broadcast_request_id',
        'transporter_party_id',
        'channel',
        'communication_delivery_request_id',
        'requested_fields',
        'message_preview',
        'parent_link_id',
        'actor_user_id',
        'requested_at',
    ];

    protected function casts(): array
    {
        return [
            'requested_fields' => 'array',
            'requested_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if (! filled($model->getAttribute('id'))) {
                $model->setAttribute('id', (string) Str::uuid());
            }
        });
    }

    /** @return BelongsTo<Enquiry, $this> */
    public function enquiry(): BelongsTo
    {
        return $this->belongsTo(Enquiry::class);
    }

    /** @return BelongsTo<Party, $this> */
    public function transporter(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'transporter_party_id');
    }

    /** @return BelongsTo<CommunicationDeliveryRequest, $this> */
    public function deliveryRequest(): BelongsTo
    {
        return $this->belongsTo(CommunicationDeliveryRequest::class, 'communication_delivery_request_id');
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
