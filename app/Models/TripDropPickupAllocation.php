<?php

namespace App\Models;

use Database\Factories\TripDropPickupAllocationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class TripDropPickupAllocation extends Model
{
    /** @use HasFactory<TripDropPickupAllocationFactory> */
    use HasFactory, SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'trip_id',
        'trip_drop_id',
        'trip_pickup_id',
        'lorry_receipt_id',
        'billing_customer_party_id',
        'pickup_code',
        'drop_code',
        'drop_sequence_no',
        'goods_type_id',
        'package_type_id',
        'goods_description',
        'allocation_weight',
        'actual_weight',
        'charged_weight',
        'freight_rate_type',
        'rate_semantics',
        'rate',
        'freight',
        'distance',
        'package_count',
        'ewb_number',
        'ewb_expiry',
        'goods_value',
        'lock_version',
    ];

    protected function casts(): array
    {
        return [
            'drop_sequence_no' => 'integer',
            'allocation_weight' => 'decimal:3',
            'actual_weight' => 'decimal:3',
            'charged_weight' => 'decimal:3',
            'rate' => 'decimal:4',
            'freight' => 'decimal:2',
            'distance' => 'decimal:1',
            'package_count' => 'decimal:3',
            'ewb_expiry' => 'date',
            'goods_value' => 'decimal:2',
            'lock_version' => 'integer',
        ];
    }

    /** @return BelongsTo<LorryReceipt, $this> */
    public function lorryReceipt(): BelongsTo
    {
        return $this->belongsTo(LorryReceipt::class, 'lorry_receipt_id');
    }

    /** @return BelongsTo<Party, $this> */
    public function billingCustomer(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'billing_customer_party_id');
    }

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<BrokerInvoiceLine, $this> */
    public function brokerInvoiceLines(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(BrokerInvoiceLine::class, 'trip_drop_pickup_allocation_id');
    }

    /** @return BelongsTo<OwnerCatalogueItem, $this> */
    public function goodsType(): BelongsTo
    {
        return $this->belongsTo(OwnerCatalogueItem::class, 'goods_type_id');
    }

    /** @return BelongsTo<OwnerCatalogueItem, $this> */
    public function packageType(): BelongsTo
    {
        return $this->belongsTo(OwnerCatalogueItem::class, 'package_type_id');
    }

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if (! filled($model->getAttribute('id'))) {
                $model->setAttribute('id', (string) Str::uuid());
            }
        });
    }

    /** @return BelongsTo<Trip, $this> */
    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    /** @return BelongsTo<TripDrop, $this> */
    public function drop(): BelongsTo
    {
        return $this->belongsTo(TripDrop::class, 'trip_drop_id');
    }

    /** @return BelongsTo<TripPickup, $this> */
    public function pickup(): BelongsTo
    {
        return $this->belongsTo(TripPickup::class, 'trip_pickup_id');
    }
}
