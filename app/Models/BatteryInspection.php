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
 * @property string $battery_id
 * @property string|null $vehicle_id
 * @property CarbonImmutable $inspection_date
 * @property string|null $odometer_km
 * @property string|null $voltage_reading
 * @property string $battery_condition
 * @property string|null $charging_condition
 * @property string|null $observed_issues
 * @property string|null $recommended_action
 * @property CarbonImmutable|null $next_inspection_date
 * @property int|null $inspected_by_user_id
 * @property-read Battery $battery
 */
class BatteryInspection extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'branch_id',
        'battery_id',
        'vehicle_id',
        'inspection_date',
        'odometer_km',
        'voltage_reading',
        'battery_condition',
        'charging_condition',
        'observed_issues',
        'recommended_action',
        'next_inspection_date',
        'inspected_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'inspection_date' => 'immutable_date',
            'next_inspection_date' => 'immutable_date',
            'odometer_km' => 'decimal:1',
            'voltage_reading' => 'decimal:2',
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
}
