<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $meta_message_id
 * @property string $phone_number_id
 * @property string|null $company_id
 * @property string|null $delivery_request_id
 * @property string|null $phone_hash
 * @property string|null $sender_encrypted
 * @property string $message_type
 * @property string|null $body_encrypted
 * @property string|null $action
 * @property CarbonImmutable|null $received_at
 */
class WhatsAppInboundMessage extends Model
{
    use HasUuids;

    protected $table = 'whatsapp_inbound_messages';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'meta_message_id',
        'phone_number_id',
        'company_id',
        'delivery_request_id',
        'phone_hash',
        'sender_encrypted',
        'message_type',
        'body_encrypted',
        'action',
        'received_at',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'sender_encrypted',
        'body_encrypted',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sender_encrypted' => 'encrypted',
            'body_encrypted' => 'encrypted',
            'received_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
