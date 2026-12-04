<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * @property string $id
 * @property string $company_id
 * @property string|null $branch_id
 * @property string $battery_id
 * @property string $vehicle_id
 * @property string $position_key
 * @property string $position_label
 * @property CarbonImmutable $installed_at
 * @property string $install_odometer_km
 * @property string $install_condition
 * @property string|null $install_job_card_id
 * @property string|null $install_remarks
 * @property CarbonImmutable|null $removed_at
 * @property string|null $removal_odometer_km
 * @property string|null $removal_reason
 * @property string|null $removal_condition
 * @property string|null $next_destination
 * @property string|null $removal_job_card_id
 * @property string|null $replaced_by_battery_id
 * @property string $distance_run_km
 * @property int $installed_days
 * @property string|null $removal_remarks
 * @property int|null $installed_by_user_id
 * @property int|null $removed_by_user_id
 * @property-read Battery $battery
 * @property-read Vehicle $vehicle
 */
class BatteryFitment extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'branch_id',
        'battery_id',
        'vehicle_id',
        'position_key',
        'position_label',
        'installed_at',
        'install_odometer_km',
        'install_condition',
        'install_job_card_id',
        'install_remarks',
        'removed_at',
        'removal_odometer_km',
        'removal_reason',
        'removal_condition',
        'next_destination',
        'removal_job_card_id',
        'replaced_by_battery_id',
        'distance_run_km',
        'installed_days',
        'removal_remarks',
        'installed_by_user_id',
        'removed_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'installed_at' => 'immutable_date',
            'removed_at' => 'immutable_date',
            'install_odometer_km' => 'decimal:1',
            'removal_odometer_km' => 'decimal:1',
            'distance_run_km' => 'decimal:1',
            'installed_days' => 'integer',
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
     * @return BelongsTo<Battery, $this>
     */
    public function battery(): BelongsTo
    {
        return $this->belongsTo(Battery::class, 'battery_id');
    }

    /**
     * @return BelongsTo<Vehicle, $this>
     */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_id');
    }
}
