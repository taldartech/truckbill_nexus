<?php

declare(strict_types=1);

namespace App\Models;

use App\Domains\OwnFleetAssets\Enums\BatteryDisposalType;
use App\Domains\OwnFleetAssets\Enums\BatteryStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * @property string $id
 * @property string $company_id
 * @property string|null $branch_id
 * @property string $internal_number
 * @property string $serial_number
 * @property string $serial_normalized
 * @property string|null $barcode_qr_code
 * @property string|null $spare_part_id
 * @property string|null $store_id
 * @property string|null $current_vehicle_id
 * @property string|null $current_position_key
 * @property string $brand
 * @property string|null $model
 * @property string $battery_type
 * @property string $voltage
 * @property string $capacity_ah
 * @property CarbonImmutable|null $manufacturing_date
 * @property CarbonImmutable|null $purchase_date
 * @property string|null $supplier_party_id
 * @property string|null $inventory_purchase_id
 * @property string $purchase_cost
 * @property bool $initial_cost_recognized
 * @property string $repair_cost_total
 * @property string $disposal_recovery
 * @property CarbonImmutable|null $warranty_start_date
 * @property CarbonImmutable|null $warranty_expiry_date
 * @property int|null $expected_life_months
 * @property string|null $expected_life_km
 * @property string $initial_condition
 * @property string $current_condition
 * @property BatteryStatus $status
 * @property string $cumulative_km
 * @property int $cumulative_installed_days
 * @property CarbonImmutable|null $last_inspection_date
 * @property CarbonImmutable|null $next_inspection_date
 * @property string|null $replaced_from_battery_id
 * @property CarbonImmutable|null $disposed_at
 * @property BatteryDisposalType|null $disposal_type
 * @property string|null $disposal_reason
 * @property string|null $disposal_buyer_party_id
 * @property string|null $disposal_notes
 * @property string|null $remarks
 * @property int|null $created_by_user_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property CarbonImmutable|null $deleted_at
 * @property-read FleetStore|null $store
 * @property-read Vehicle|null $currentVehicle
 * @property-read Party|null $supplier
 * @property-read BatteryFitment|null $activeFitment
 * @property-read Collection<int, BatteryFitment> $fitments
 * @property-read Collection<int, BatteryInspection> $inspections
 * @property-read Collection<int, BatteryRepair> $repairs
 * @property-read Collection<int, BatteryWarrantyClaim> $warrantyClaims
 * @property-read Collection<int, BatteryLifecycleEvent> $events
 */
class Battery extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'branch_id',
        'internal_number',
        'serial_number',
        'serial_normalized',
        'barcode_qr_code',
        'spare_part_id',
        'store_id',
        'current_vehicle_id',
        'current_position_key',
        'brand',
        'model',
        'battery_type',
        'voltage',
        'capacity_ah',
        'manufacturing_date',
        'purchase_date',
        'supplier_party_id',
        'inventory_purchase_id',
        'purchase_cost',
        'initial_cost_recognized',
        'repair_cost_total',
        'disposal_recovery',
        'warranty_start_date',
        'warranty_expiry_date',
        'expected_life_months',
        'expected_life_km',
        'initial_condition',
        'current_condition',
        'status',
        'cumulative_km',
        'cumulative_installed_days',
        'last_inspection_date',
        'next_inspection_date',
        'replaced_from_battery_id',
        'disposed_at',
        'disposal_type',
        'disposal_reason',
        'disposal_buyer_party_id',
        'disposal_notes',
        'remarks',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'status' => BatteryStatus::class,
            'disposal_type' => BatteryDisposalType::class,
            'manufacturing_date' => 'immutable_date',
            'purchase_date' => 'immutable_date',
            'warranty_start_date' => 'immutable_date',
            'warranty_expiry_date' => 'immutable_date',
            'last_inspection_date' => 'immutable_date',
            'next_inspection_date' => 'immutable_date',
            'disposed_at' => 'immutable_date',
            'purchase_cost' => 'decimal:2',
            'initial_cost_recognized' => 'boolean',
            'repair_cost_total' => 'decimal:2',
            'disposal_recovery' => 'decimal:2',
            'cumulative_km' => 'decimal:1',
            'expected_life_km' => 'decimal:1',
            'expected_life_months' => 'integer',
            'cumulative_installed_days' => 'integer',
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
     * @return BelongsTo<FleetStore, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(FleetStore::class, 'store_id');
    }

    /**
     * @return BelongsTo<Vehicle, $this>
     */
    public function currentVehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'current_vehicle_id');
    }

    /**
     * @return BelongsTo<Party, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'supplier_party_id');
    }

    /**
     * @return BelongsTo<InventoryPurchase, $this>
     */
    public function purchase(): BelongsTo
    {
        return $this->belongsTo(InventoryPurchase::class, 'inventory_purchase_id');
    }

    /**
     * @return HasOne<BatteryFitment, $this>
     */
    public function activeFitment(): HasOne
    {
        return $this->hasOne(BatteryFitment::class, 'battery_id')->whereNull('removed_at');
    }

    /**
     * @return HasMany<BatteryFitment, $this>
     */
    public function fitments(): HasMany
    {
        return $this->hasMany(BatteryFitment::class, 'battery_id')->orderByDesc('installed_at');
    }

    /**
     * @return HasMany<BatteryInspection, $this>
     */
    public function inspections(): HasMany
    {
        return $this->hasMany(BatteryInspection::class, 'battery_id')->orderByDesc('inspection_date');
    }

    /**
     * @return HasMany<BatteryRepair, $this>
     */
    public function repairs(): HasMany
    {
        return $this->hasMany(BatteryRepair::class, 'battery_id')->orderByDesc('repair_date');
    }

    /**
     * @return HasMany<BatteryWarrantyClaim, $this>
     */
    public function warrantyClaims(): HasMany
    {
        return $this->hasMany(BatteryWarrantyClaim::class, 'battery_id')->orderByDesc('claim_date');
    }

    /**
     * @return HasMany<BatteryLifecycleEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(BatteryLifecycleEvent::class, 'battery_id')->orderByDesc('event_date');
    }
}
