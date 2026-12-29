<?php

namespace App\Models;

use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\OwnFleet\Enums\TripTimingPerformance;
use Carbon\CarbonImmutable;
use Database\Factories\TripFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property TripStatus $status
 * @property TripTimingPerformance|null $timing_performance
 * @property Carbon|null $start_at
 * @property Carbon|null $departure_at
 * @property Carbon|null $actual_arrival_at
 * @property Carbon|null $expected_end_at
 * @property Carbon|null $cancelled_at
 * @property CarbonImmutable|null $toll_last_fetched_at
 * @property bool $toll_history_incomplete
 * @property-read LorryReceipt|null $lorryReceipt
 * @property-read Vehicle|null $vehicle
 * @property-read Party|null $driver
 * @property-read Party|null $primaryDriver
 * @property-read Party|null $substituteDriver
 */
class Trip extends Model
{
    /** @use HasFactory<TripFactory> */
    use HasFactory, SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'branch_id',
        'lorry_receipt_id',
        'status',
        'trip_type',
        'vehicle_id',
        'driver_party_id',
        'primary_driver_party_id',
        'substitute_driver_party_id',
        'starting_odometer',
        'planned_starting_odometer',
        'departure_at',
        'start_at',
        'ending_odometer',
        'actual_arrival_at',
        'trip_distance',
        'expected_distance',
        'planned_diesel_liters',
        'diesel_rate_per_liter',
        'diesel_budget',
        'planned_mileage_km_per_liter',
        'planned_driver_advance',
        'expected_end_at',
        'timing_performance',
        'cancelled_at',
        'cancellation_remark',
        'planning_notes',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'status' => TripStatus::class,
            'timing_performance' => TripTimingPerformance::class,
            'starting_odometer' => 'decimal:1',
            'planned_starting_odometer' => 'decimal:1',
            'ending_odometer' => 'decimal:1',
            'trip_distance' => 'decimal:1',
            'expected_distance' => 'decimal:1',
            'planned_diesel_liters' => 'decimal:2',
            'diesel_rate_per_liter' => 'decimal:2',
            'diesel_budget' => 'decimal:2',
            'planned_mileage_km_per_liter' => 'decimal:2',
            'planned_driver_advance' => 'decimal:2',
            'start_at' => 'immutable_datetime',
            'departure_at' => 'immutable_datetime',
            'actual_arrival_at' => 'immutable_datetime',
            'expected_end_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'toll_last_fetched_at' => 'immutable_datetime',
            'toll_history_incomplete' => 'boolean',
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

    /** @return BelongsTo<LorryReceipt, $this> */
    public function lorryReceipt(): BelongsTo
    {
        return $this->belongsTo(LorryReceipt::class);
    }

    /** @return BelongsTo<Vehicle, $this> */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    /** @return BelongsTo<Party, $this> */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'driver_party_id');
    }

    /** @return BelongsTo<Party, $this> */
    public function primaryDriver(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'primary_driver_party_id');
    }

    /** @return BelongsTo<Party, $this> */
    public function substituteDriver(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'substitute_driver_party_id');
    }

    /** @return HasMany<LorryReceipt, $this> */
    public function lorryReceipts(): HasMany
    {
        return $this->hasMany(LorryReceipt::class, 'trip_id')->orderBy('trip_sequence_no')->orderBy('lr_number');
    }

    /** @return HasMany<TripRouteLeg, $this> */
    public function routeLegs(): HasMany
    {
        return $this->hasMany(TripRouteLeg::class)->orderBy('sequence_no');
    }

    /** @return HasMany<TripPickup, $this> */
    public function pickups(): HasMany
    {
        return $this->hasMany(TripPickup::class)->orderBy('position');
    }

    /** @return HasMany<TripDrop, $this> */
    public function drops(): HasMany
    {
        return $this->hasMany(TripDrop::class)->orderBy('position');
    }

    /** @return HasMany<TripDropPickupAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(TripDropPickupAllocation::class);
    }

    /** @return HasMany<TripExpense, $this> */
    public function expenses(): HasMany
    {
        return $this->hasMany(TripExpense::class)->orderByDesc('expense_date');
    }
}
