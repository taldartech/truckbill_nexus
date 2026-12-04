<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Authoritative bridge recording Tyre/Battery lifecycle operations performed from inside a Job Card (§65).
 *
 * @property string $id
 * @property string $company_id
 * @property string $job_card_id
 * @property string $asset_domain
 * @property string $operation_type
 * @property string $asset_id
 * @property string|null $secondary_asset_id
 * @property string $vehicle_id
 * @property string $position_key
 * @property string|null $lifecycle_event_id
 * @property string $odometer_km
 * @property string $summary
 */
class JobCardAssetOperation extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'job_card_id',
        'asset_domain',
        'operation_type',
        'asset_id',
        'secondary_asset_id',
        'vehicle_id',
        'position_key',
        'lifecycle_event_id',
        'odometer_km',
        'summary',
        'performed_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'odometer_km' => 'decimal:1',
            'performed_by_user_id' => 'integer',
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

    /** @return BelongsTo<JobCard, $this> */
    public function jobCard(): BelongsTo
    {
        return $this->belongsTo(JobCard::class);
    }

    /** @return BelongsTo<Vehicle, $this> */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }
}
