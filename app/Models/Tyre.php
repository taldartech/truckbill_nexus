<?php

declare(strict_types=1);

namespace App\Models;

use App\Domains\OwnFleetAssets\Enums\TyreDisposalType;
use App\Domains\OwnFleetAssets\Enums\TyreStatus;
use Carbon\CarbonImmutable;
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
 * @property string|null $current_position_id
 * @property string|null $current_position_key
 * @property string $brand
 * @property string|null $model
 * @property string $size
 * @property string $tyre_type
 * @property CarbonImmutable|null $manufacturing_date
 * @property CarbonImmutable|null $purchase_date
 * @property string|null $supplier_party_id
 * @property string|null $inventory_purchase_id
 * @property string $purchase_cost
 * @property bool $initial_cost_recognized
 * @property string $retread_cost_total
 * @property string $repair_cost_total
 * @property string $disposal_recovery
 * @property CarbonImmutable|null $warranty_expiry_date
 * @property string|null $warranty_km
 * @property string|null $expected_life_km
 * @property string|null $initial_tread_depth_mm
 * @property string|null $current_tread_depth_mm
 * @property string $initial_condition
 * @property string $current_condition
 * @property TyreStatus $status
 * @property string $cumulative_km
 * @property int $retread_count
 * @property CarbonImmutable|null $disposed_at
 * @property TyreDisposalType|null $disposal_type
 * @property string|null $disposal_reason
 * @property string|null $disposal_buyer_party_id
 * @property string|null $disposal_notes
 * @property string|null $remarks
 * @property int|null $created_by_user_id
 */
class Tyre extends Model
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
        'current_position_id',
        'current_position_key',
        'brand',
        'model',
        'size',
        'tyre_type',
        'manufacturing_date',
        'purchase_date',
        'supplier_party_id',
        'inventory_purchase_id',
        'purchase_cost',
        'initial_cost_recognized',
        'retread_cost_total',
        'repair_cost_total',
        'disposal_recovery',
        'warranty_expiry_date',
        'warranty_km',
        'expected_life_km',
        'initial_tread_depth_mm',
        'current_tread_depth_mm',
        'initial_condition',
        'current_condition',
        'status',
        'cumulative_km',
        'retread_count',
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
            'manufacturing_date' => 'date',
            'purchase_date' => 'date',
            'warranty_expiry_date' => 'date',
            'disposed_at' => 'date',
            'status' => TyreStatus::class,
            'disposal_type' => TyreDisposalType::class,
            'purchase_cost' => 'decimal:2',
            'initial_cost_recognized' => 'boolean',
            'retread_cost_total' => 'decimal:2',
            'repair_cost_total' => 'decimal:2',
            'disposal_recovery' => 'decimal:2',
            'warranty_km' => 'decimal:1',
            'expected_life_km' => 'decimal:1',
            'initial_tread_depth_mm' => 'decimal:2',
            'current_tread_depth_mm' => 'decimal:2',
            'cumulative_km' => 'decimal:1',
            'retread_count' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if (! filled($model->getAttribute('id'))) {
                $model->setAttribute('id', (string) Str::uuid());
            }
            $serial = strtoupper(trim((string) $model->getAttribute('serial_number')));
            $model->setAttribute('serial_number', $serial);
            $model->setAttribute('serial_normalized', $serial);
        });

        static::updating(function (self $model): void {
            if ($model->isDirty('serial_number')) {
                $serial = strtoupper(trim((string) $model->getAttribute('serial_number')));
                $model->setAttribute('serial_number', $serial);
                $model->setAttribute('serial_normalized', $serial);
            }
        });
    }

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** @return BelongsTo<FleetStore, $this> */
    public function store(): BelongsTo
    {
        return $this->belongsTo(FleetStore::class, 'store_id');
    }

    /** @return BelongsTo<SparePart, $this> */
    public function sparePart(): BelongsTo
    {
        return $this->belongsTo(SparePart::class, 'spare_part_id');
    }

    /** @return BelongsTo<Vehicle, $this> */
    public function currentVehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'current_vehicle_id');
    }

    /** @return BelongsTo<Party, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'supplier_party_id');
    }

    /** @return BelongsTo<InventoryPurchase, $this> */
    public function purchase(): BelongsTo
    {
        return $this->belongsTo(InventoryPurchase::class, 'inventory_purchase_id');
    }

    /** @return HasMany<TyreFitment, $this> */
    public function fitments(): HasMany
    {
        return $this->hasMany(TyreFitment::class)->orderByDesc('installed_at')->orderByDesc('created_at');
    }

    /** @return HasOne<TyreFitment, $this> */
    public function activeFitment(): HasOne
    {
        return $this->hasOne(TyreFitment::class)->whereNull('removed_at');
    }

    /** @return HasMany<TyreLifecycleEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(TyreLifecycleEvent::class)->orderByDesc('event_date')->orderByDesc('created_at');
    }

    /** @return HasMany<TyreRetread, $this> */
    public function retreads(): HasMany
    {
        return $this->hasMany(TyreRetread::class)->orderByDesc('dispatch_date');
    }

    /** @return HasMany<TyreRepair, $this> */
    public function repairs(): HasMany
    {
        return $this->hasMany(TyreRepair::class)->orderByDesc('repair_date');
    }

    /** @return HasMany<TyreWarrantyClaim, $this> */
    public function warrantyClaims(): HasMany
    {
        return $this->hasMany(TyreWarrantyClaim::class)->orderByDesc('claim_date');
    }
}
