<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * @property string $id
 * @property string $company_id
 * @property string $vehicle_document_id
 * @property int $lead_days
 * @property CarbonImmutable $scheduled_for_date
 * @property string $channel
 * @property string $recipient_key
 * @property CarbonImmutable $sent_at
 */
class VehicleDocumentReminderLog extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'vehicle_document_id',
        'lead_days',
        'scheduled_for_date',
        'channel',
        'recipient_key',
        'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'lead_days' => 'integer',
            'scheduled_for_date' => 'immutable_date',
            'sent_at' => 'immutable_datetime',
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

    /**
     * @return BelongsTo<VehicleDocument, $this>
     */
    public function vehicleDocument(): BelongsTo
    {
        return $this->belongsTo(VehicleDocument::class, 'vehicle_document_id');
    }
}
