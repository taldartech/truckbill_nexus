<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Immutable chronological log of Own Vehicle odometer readings and audited meter replacements.
 *
 * @property Carbon $recorded_at
 */
class VehicleOdometerLog extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'branch_id',
        'vehicle_id',
        'event_type',
        'previous_odometer_km',
        'odometer_km',
        'delta_km',
        'is_meter_correction',
        'source_type',
        'source_id',
        'recorded_at',
        'recorded_by_user_id',
        'remark',
    ];

    protected function casts(): array
    {
        return [
            'previous_odometer_km' => 'decimal:1',
            'odometer_km' => 'decimal:1',
            'delta_km' => 'decimal:1',
            'is_meter_correction' => 'boolean',
            'recorded_at' => 'datetime',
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

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<Vehicle, $this> */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    /** @return BelongsTo<User, $this> */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }
}
