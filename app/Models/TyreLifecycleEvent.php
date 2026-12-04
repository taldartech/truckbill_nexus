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
 * @property string|null $branch_id
 * @property string $tyre_id
 * @property string|null $vehicle_id
 * @property string $event_type
 * @property CarbonImmutable $event_date
 * @property string|null $odometer_km
 * @property string|null $from_position_key
 * @property string|null $to_position_key
 * @property string|null $amount
 * @property string|null $vendor_party_id
 * @property string|null $source_type
 * @property string|null $source_id
 * @property string|null $remarks
 * @property int|null $created_by_user_id
 */
class TyreLifecycleEvent extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'branch_id',
        'tyre_id',
        'vehicle_id',
        'event_type',
        'event_date',
        'odometer_km',
        'from_position_key',
        'to_position_key',
        'amount',
        'vendor_party_id',
        'source_type',
        'source_id',
        'remarks',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'event_date' => 'date',
            'odometer_km' => 'decimal:1',
            'amount' => 'decimal:2',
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

    /** @return BelongsTo<Tyre, $this> */
    public function tyre(): BelongsTo
    {
        return $this->belongsTo(Tyre::class);
    }

    /** @return BelongsTo<Vehicle, $this> */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    /** @return BelongsTo<Party, $this> */
    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'vendor_party_id');
    }
}
