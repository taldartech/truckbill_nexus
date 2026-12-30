<?php

namespace App\Models;

use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\OwnFleetAssets\Enums\VehicleOperationalStatus;
use App\Domains\Ulip\Enums\TollCategory;
use Database\Factories\VehicleFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property VehicleOwnership|null $ownership
 * @property VehicleOperationalStatus $operational_status
 * @property Carbon|null $registration_date
 * @property Carbon|null $odometer_updated_at
 * @property TollCategory|null $toll_category
 */
class Vehicle extends Model
{
    /** @use HasFactory<VehicleFactory> */
    use HasFactory, SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'branch_id',
        'registration_number',
        'registration_date',
        'vehicle_type',
        'make',
        'model',
        'manufacture_year',
        'chassis_number',
        'engine_number',
        'capacity_mt',
        'default_mileage_km_per_liter',
        'fuel_tank_capacity_ltr',
        'is_active',
        'operational_status',
        'current_odometer_km',
        'odometer_updated_at',
        'battery_slot_count',
        'ownership',
        'truck_type_id',
        'tyre_layout_id',
        'owner_party_id',
        'primary_driver_party_id',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'registration_date' => 'date',
            'manufacture_year' => 'integer',
            'capacity_mt' => 'decimal:3',
            'default_mileage_km_per_liter' => 'decimal:2',
            'fuel_tank_capacity_ltr' => 'decimal:2',
            'ownership' => VehicleOwnership::class,
            'operational_status' => VehicleOperationalStatus::class,
            'current_odometer_km' => 'decimal:1',
            'odometer_updated_at' => 'datetime',
            'battery_slot_count' => 'integer',
            'toll_category' => TollCategory::class,
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if (! filled($model->getAttribute('id'))) {
                $model->setAttribute('id', (string) Str::uuid());
            }
            if (! filled($model->getAttribute('operational_status'))) {
                $model->setAttribute('operational_status', VehicleOperationalStatus::Available->value);
            }
        });
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<Party, $this>
     */
    public function primaryDriver(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'primary_driver_party_id');
    }

    /**
     * Market vehicle owner (Transporter party role).
     *
     * @return BelongsTo<Party, $this>
     */
    public function ownerParty(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'owner_party_id');
    }

    /**
     * @return BelongsTo<OwnerCatalogueItem, $this>
     */
    public function truckType(): BelongsTo
    {
        return $this->belongsTo(OwnerCatalogueItem::class, 'truck_type_id');
    }

    /**
     * @return BelongsTo<OwnerTyreLayout, $this>
     */
    public function tyreLayout(): BelongsTo
    {
        return $this->belongsTo(OwnerTyreLayout::class, 'tyre_layout_id');
    }

    /**
     * @return HasMany<VehicleDriverAssignment, $this>
     */
    public function driverAssignments(): HasMany
    {
        return $this->hasMany(VehicleDriverAssignment::class, 'vehicle_id');
    }

    /**
     * @return HasMany<VehicleOdometerLog, $this>
     */
    public function odometerLogs(): HasMany
    {
        return $this->hasMany(VehicleOdometerLog::class, 'vehicle_id');
    }

    /**
     * @return HasMany<VehicleEchallan, $this>
     */
    public function echallans(): HasMany
    {
        return $this->hasMany(VehicleEchallan::class, 'vehicle_id');
    }

    public function isBlockingMaintenance(): bool
    {
        return $this->operational_status->blocksNewTripAllocation();
    }

    /**
     * @param  Builder<Vehicle>  $query
     * @return Builder<Vehicle>
     */
    public function scopeVisibleInBranch(Builder $query, string $companyId, string $branchId): Builder
    {
        return $query->where('company_id', $companyId)
            ->where(function (Builder $inner) use ($branchId): void {
                $inner->whereNull('branch_id')->orWhere('branch_id', $branchId);
            });
    }
}
