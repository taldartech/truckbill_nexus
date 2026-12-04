<?php

declare(strict_types=1);

namespace App\Models;

use App\Domains\OwnFleetAssets\Enums\MaintenanceStatus;
use App\Domains\OwnFleetAssets\Enums\MaintenanceWorkflowMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * @property string $id
 * @property string $company_id
 * @property string $branch_id
 * @property string $vehicle_id
 * @property string $record_number
 * @property MaintenanceWorkflowMode $workflow_mode
 * @property MaintenanceStatus $status
 * @property string $priority
 * @property string|null $maintenance_category_id
 * @property string|null $maintenance_task_id
 * @property string|null $service_schedule_id
 * @property string|null $next_service_schedule_id
 * @property string|null $job_card_id
 * @property string|null $workshop_id
 * @property CarbonImmutable $reported_date
 * @property CarbonImmutable|null $maintenance_date
 * @property CarbonImmutable|null $completed_date
 * @property string $odometer_km
 * @property string|null $closing_odometer_km
 * @property string|null $reported_by_name
 * @property string $work_description
 * @property string|null $fault_description
 * @property string|null $breakdown_location
 * @property string|null $driver_party_id
 * @property string|null $trip_id
 * @property string|null $assistance_required
 * @property string|null $downtime_hours
 * @property string|null $resolution_notes
 * @property string|null $vendor_party_id
 * @property string|null $vendor_invoice_number
 * @property string $parts_cost_total
 * @property string $labour_charges
 * @property string $external_service_charges
 * @property string $other_charges
 * @property string $total_cost
 * @property string $expense_attribution
 * @property string $payment_status
 * @property string $paid_amount
 * @property string|null $payment_mode_id
 * @property string|null $bank_cash_account_id
 * @property string|null $driver_advance_entry_id
 * @property bool $schedule_next_service
 * @property bool $vehicle_returned_to_service
 * @property string|null $remarks
 * @property string|null $cancelled_reason
 * @property int|null $created_by_user_id
 * @property int|null $completed_by_user_id
 * @property-read Vehicle $vehicle
 * @property-read Branch $branch
 * @property-read MaintenanceCategory|null $category
 * @property-read MaintenanceTaskMaster|null $task
 * @property-read Party|null $vendor
 * @property-read Party|null $driver
 * @property-read Trip|null $trip
 * @property-read VehicleServiceSchedule|null $nextServiceSchedule
 * @property-read Collection<int, VehicleMaintenancePart> $parts
 * @property-read Collection<int, VendorExpensePayment> $vendorPayments
 */
class VehicleMaintenanceRecord extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'branch_id',
        'vehicle_id',
        'record_number',
        'workflow_mode',
        'status',
        'priority',
        'maintenance_category_id',
        'maintenance_task_id',
        'service_schedule_id',
        'next_service_schedule_id',
        'job_card_id',
        'workshop_id',
        'reported_date',
        'maintenance_date',
        'completed_date',
        'odometer_km',
        'closing_odometer_km',
        'reported_by_name',
        'work_description',
        'fault_description',
        'breakdown_location',
        'driver_party_id',
        'trip_id',
        'assistance_required',
        'downtime_hours',
        'resolution_notes',
        'vendor_party_id',
        'vendor_invoice_number',
        'parts_cost_total',
        'labour_charges',
        'external_service_charges',
        'other_charges',
        'total_cost',
        'expense_attribution',
        'payment_status',
        'paid_amount',
        'payment_mode_id',
        'bank_cash_account_id',
        'driver_advance_entry_id',
        'schedule_next_service',
        'vehicle_returned_to_service',
        'remarks',
        'cancelled_reason',
        'created_by_user_id',
        'completed_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'workflow_mode' => MaintenanceWorkflowMode::class,
            'status' => MaintenanceStatus::class,
            'reported_date' => 'immutable_date',
            'maintenance_date' => 'immutable_date',
            'completed_date' => 'immutable_date',
            'odometer_km' => 'decimal:1',
            'closing_odometer_km' => 'decimal:1',
            'downtime_hours' => 'decimal:2',
            'parts_cost_total' => 'decimal:2',
            'labour_charges' => 'decimal:2',
            'external_service_charges' => 'decimal:2',
            'other_charges' => 'decimal:2',
            'total_cost' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'schedule_next_service' => 'boolean',
            'vehicle_returned_to_service' => 'boolean',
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

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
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

    /** @return BelongsTo<Party, $this> */
    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'vendor_party_id');
    }

    /** @return BelongsTo<Party, $this> */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'driver_party_id');
    }

    /** @return BelongsTo<Trip, $this> */
    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    /** @return BelongsTo<VehicleServiceSchedule, $this> */
    public function nextServiceSchedule(): BelongsTo
    {
        return $this->belongsTo(VehicleServiceSchedule::class, 'next_service_schedule_id');
    }

    /** @return HasMany<VehicleMaintenancePart, $this> */
    public function parts(): HasMany
    {
        return $this->hasMany(VehicleMaintenancePart::class, 'maintenance_record_id');
    }

    /** @return HasMany<VendorExpensePayment, $this> */
    public function vendorPayments(): HasMany
    {
        return $this->hasMany(VendorExpensePayment::class, 'maintenance_record_id');
    }
}
