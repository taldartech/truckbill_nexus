<?php

declare(strict_types=1);

namespace App\Models;

use App\Domains\OwnFleetAssets\Enums\JobCardStatus;
use Carbon\CarbonImmutable;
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
 * @property string $workshop_id
 * @property string $job_card_number
 * @property string $workflow_type
 * @property JobCardStatus $status
 * @property string $priority
 * @property string|null $maintenance_category_id
 * @property string|null $service_schedule_id
 * @property string|null $next_service_schedule_id
 * @property string|null $source_maintenance_record_id
 * @property string|null $trip_id
 * @property string|null $driver_party_id
 * @property string|null $assigned_to_name
 * @property string $reported_issues
 * @property string $opening_odometer_km
 * @property string|null $closing_odometer_km
 * @property CarbonImmutable $start_date
 * @property CarbonImmutable|null $expected_completion_date
 * @property CarbonImmutable|null $completed_date
 * @property int|null $warranty_months
 * @property string|null $warranty_notes
 * @property string|null $vendor_invoice_number
 * @property CarbonImmutable|null $vendor_invoice_date
 * @property string $estimated_parts_cost
 * @property string $estimated_labour_cost
 * @property string $estimated_external_cost
 * @property string $actual_parts_cost
 * @property string $actual_internal_labour_cost
 * @property string $actual_external_service_cost
 * @property string $actual_other_cost
 * @property string $actual_total_cost
 * @property string $expense_attribution
 * @property string $payment_status
 * @property string $paid_amount
 * @property string|null $driver_advance_entry_id
 * @property bool $is_financially_finalized
 * @property string|null $completion_remarks
 * @property string|null $remarks
 * @property string|null $cancelled_reason
 * @property CarbonImmutable|null $cancelled_at
 */
class JobCard extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'branch_id',
        'vehicle_id',
        'workshop_id',
        'job_card_number',
        'workflow_type',
        'status',
        'priority',
        'maintenance_category_id',
        'service_schedule_id',
        'next_service_schedule_id',
        'source_maintenance_record_id',
        'trip_id',
        'driver_party_id',
        'assigned_to_name',
        'reported_issues',
        'opening_odometer_km',
        'closing_odometer_km',
        'start_date',
        'expected_completion_date',
        'completed_date',
        'warranty_months',
        'warranty_notes',
        'vendor_invoice_number',
        'vendor_invoice_date',
        'estimated_parts_cost',
        'estimated_labour_cost',
        'estimated_external_cost',
        'actual_parts_cost',
        'actual_internal_labour_cost',
        'actual_external_service_cost',
        'actual_other_cost',
        'actual_total_cost',
        'expense_attribution',
        'payment_status',
        'paid_amount',
        'driver_advance_entry_id',
        'is_financially_finalized',
        'completion_remarks',
        'remarks',
        'cancelled_reason',
        'cancelled_at',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'status' => JobCardStatus::class,
            'opening_odometer_km' => 'decimal:1',
            'closing_odometer_km' => 'decimal:1',
            'start_date' => 'immutable_date',
            'expected_completion_date' => 'immutable_date',
            'completed_date' => 'immutable_date',
            'warranty_months' => 'integer',
            'vendor_invoice_date' => 'immutable_date',
            'estimated_parts_cost' => 'decimal:2',
            'estimated_labour_cost' => 'decimal:2',
            'estimated_external_cost' => 'decimal:2',
            'actual_parts_cost' => 'decimal:2',
            'actual_internal_labour_cost' => 'decimal:2',
            'actual_external_service_cost' => 'decimal:2',
            'actual_other_cost' => 'decimal:2',
            'actual_total_cost' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'is_financially_finalized' => 'boolean',
            'cancelled_at' => 'immutable_datetime',
            'created_by_user_id' => 'integer',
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

    /** @return BelongsTo<Workshop, $this> */
    public function workshop(): BelongsTo
    {
        return $this->belongsTo(Workshop::class);
    }

    /** @return BelongsTo<MaintenanceCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(MaintenanceCategory::class, 'maintenance_category_id');
    }

    /** @return BelongsTo<VehicleServiceSchedule, $this> */
    public function serviceSchedule(): BelongsTo
    {
        return $this->belongsTo(VehicleServiceSchedule::class, 'service_schedule_id');
    }

    /** @return BelongsTo<VehicleServiceSchedule, $this> */
    public function nextServiceSchedule(): BelongsTo
    {
        return $this->belongsTo(VehicleServiceSchedule::class, 'next_service_schedule_id');
    }

    /** @return BelongsTo<VehicleMaintenanceRecord, $this> */
    public function sourceMaintenanceRecord(): BelongsTo
    {
        return $this->belongsTo(VehicleMaintenanceRecord::class, 'source_maintenance_record_id');
    }

    /** @return BelongsTo<Trip, $this> */
    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    /** @return BelongsTo<Party, $this> */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'driver_party_id');
    }

    /** @return HasMany<JobCardTask, $this> */
    public function tasks(): HasMany
    {
        return $this->hasMany(JobCardTask::class, 'job_card_id')->orderBy('sequence_no');
    }

    /** @return HasMany<JobCardPartItem, $this> */
    public function partItems(): HasMany
    {
        return $this->hasMany(JobCardPartItem::class, 'job_card_id')->orderBy('created_at');
    }

    /** @return HasMany<JobCardLabourCharge, $this> */
    public function labourCharges(): HasMany
    {
        return $this->hasMany(JobCardLabourCharge::class, 'job_card_id')->orderBy('created_at');
    }

    /** @return HasMany<JobCardAssetOperation, $this> */
    public function assetOperations(): HasMany
    {
        return $this->hasMany(JobCardAssetOperation::class, 'job_card_id')->orderBy('created_at');
    }

    /** @return HasMany<VendorExpensePayment, $this> */
    public function vendorPayments(): HasMany
    {
        return $this->hasMany(VendorExpensePayment::class, 'job_card_id');
    }
}
