<?php

declare(strict_types=1);

namespace App\Models;

use App\Domains\OwnFleetAssets\Enums\ServiceScheduleStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * @property string $id
 * @property string $company_id
 * @property string|null $branch_id
 * @property string $vehicle_id
 * @property string|null $maintenance_category_id
 * @property string|null $maintenance_task_id
 * @property string $schedule_title
 * @property string $schedule_basis
 * @property int|null $interval_days
 * @property string|null $interval_km
 * @property int $lead_days
 * @property string $lead_km
 * @property CarbonImmutable|null $last_service_date
 * @property string|null $last_service_odometer_km
 * @property CarbonImmutable|null $next_due_date
 * @property string|null $next_due_odometer_km
 * @property string|null $service_instructions
 * @property array<string, bool>|null $reminder_preferences
 * @property ServiceScheduleStatus $status
 * @property CarbonImmutable|null $completed_at
 * @property string|null $completed_by_maintenance_id
 * @property string|null $cancelled_reason
 * @property-read Vehicle $vehicle
 * @property-read MaintenanceCategory|null $category
 * @property-read MaintenanceTaskMaster|null $task
 */
class VehicleServiceSchedule extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'branch_id',
        'vehicle_id',
        'maintenance_category_id',
        'maintenance_task_id',
        'schedule_title',
        'schedule_basis',
        'interval_days',
        'interval_km',
        'lead_days',
        'lead_km',
        'last_service_date',
        'last_service_odometer_km',
        'next_due_date',
        'next_due_odometer_km',
        'service_instructions',
        'reminder_preferences',
        'status',
        'completed_at',
        'completed_by_maintenance_id',
        'cancelled_reason',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'interval_days' => 'integer',
            'interval_km' => 'decimal:1',
            'lead_days' => 'integer',
            'lead_km' => 'decimal:1',
            'last_service_date' => 'immutable_date',
            'last_service_odometer_km' => 'decimal:1',
            'next_due_date' => 'immutable_date',
            'next_due_odometer_km' => 'decimal:1',
            'reminder_preferences' => 'array',
            'status' => ServiceScheduleStatus::class,
            'completed_at' => 'immutable_date',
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

    /** @return BelongsTo<Vehicle, $this> */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    /** @return BelongsTo<MaintenanceCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(MaintenanceCategory::class, 'maintenance_category_id');
    }

    /** @return BelongsTo<MaintenanceTaskMaster, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(MaintenanceTaskMaster::class, 'maintenance_task_id');
    }
}
