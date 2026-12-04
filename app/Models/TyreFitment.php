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
 * @property string $tyre_id
 * @property string $vehicle_id
 * @property string|null $tyre_layout_position_id
 * @property string $position_key
 * @property string $position_label
 * @property CarbonImmutable $installed_at
 * @property string $install_odometer_km
 * @property string $install_condition
 * @property string|null $install_tread_depth_mm
 * @property string|null $install_job_card_id
 * @property string|null $install_remarks
 * @property CarbonImmutable|null $removed_at
 * @property string|null $removal_odometer_km
 * @property string|null $removal_reason
 * @property string|null $removal_condition
 * @property string|null $removal_tread_depth_mm
 * @property string|null $next_destination
 * @property string|null $removal_job_card_id
 * @property string $distance_run_km
 * @property string|null $removal_remarks
 */
class TyreFitment extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'branch_id',
        'tyre_id',
        'vehicle_id',
        'tyre_layout_position_id',
        'position_key',
        'position_label',
        'installed_at',
        'install_odometer_km',
        'install_condition',
        'install_tread_depth_mm',
        'install_job_card_id',
        'install_remarks',
        'removed_at',
        'removal_odometer_km',
        'removal_reason',
        'removal_condition',
        'removal_tread_depth_mm',
        'next_destination',
        'removal_job_card_id',
        'distance_run_km',
        'removal_remarks',
        'installed_by_user_id',
        'removed_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'installed_at' => 'date',
            'removed_at' => 'date',
            'install_odometer_km' => 'decimal:1',
            'removal_odometer_km' => 'decimal:1',
            'install_tread_depth_mm' => 'decimal:2',
            'removal_tread_depth_mm' => 'decimal:2',
            'distance_run_km' => 'decimal:1',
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

    /** @return BelongsTo<OwnerTyreLayoutPosition, $this> */
    public function layoutPosition(): BelongsTo
    {
        return $this->belongsTo(OwnerTyreLayoutPosition::class, 'tyre_layout_position_id');
    }
}
