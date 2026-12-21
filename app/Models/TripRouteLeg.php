<?php

namespace App\Models;

use App\Domains\Consignment\Enums\FreightRateSemantics;
use App\Domains\Consignment\Enums\FreightRateType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Sequential leg for Round Trip OwnFleet journeys (outward, intermediate, return-to-source).
 *
 * @property string $id
 * @property string $company_id
 * @property string $trip_id
 * @property string|null $lorry_receipt_id Bilty billing this leg (null for empty legs)
 * @property int $sequence_no
 * @property string $from_station_id
 * @property string $to_station_id
 * @property string|null $consignor_party_id
 * @property string|null $consignee_party_id
 * @property string|null $billing_customer_party_id
 * @property Carbon|null $pickup_date
 * @property bool $is_return_leg
 * @property bool $is_empty_leg
 * @property string|null $goods_type_id
 * @property string|null $package_type_id
 * @property string|null $goods_description
 * @property float|string|null $package_count
 * @property float|string $actual_weight
 * @property float|string $charged_weight
 * @property FreightRateType|null $freight_rate_type
 * @property FreightRateSemantics|null $rate_semantics
 * @property float|string $freight_rate
 * @property float|string $freight_amount
 * @property float|string|null $goods_value
 * @property string|null $ewaybill_no
 * @property Carbon|null $ewaybill_expiry
 * @property float|string|null $distance_km
 * @property float|string|null $expected_mileage_km_per_liter
 * @property-read LorryReceipt|null $lorryReceipt
 * @property-read Station $fromStation
 * @property-read Station $toStation
 * @property-read Party|null $billingCustomer
 * @property-read Party|null $consignor
 * @property-read Party|null $consignee
 */
class TripRouteLeg extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'trip_id',
        'lorry_receipt_id',
        'sequence_no',
        'from_station_id',
        'to_station_id',
        'consignor_party_id',
        'consignee_party_id',
        'billing_customer_party_id',
        'pickup_date',
        'is_return_leg',
        'is_empty_leg',
        'goods_type_id',
        'package_type_id',
        'goods_description',
        'package_count',
        'actual_weight',
        'charged_weight',
        'freight_rate_type',
        'rate_semantics',
        'freight_rate',
        'freight_amount',
        'goods_value',
        'ewaybill_no',
        'ewaybill_expiry',
        'distance_km',
        'expected_mileage_km_per_liter',
    ];

    protected function casts(): array
    {
        return [
            'sequence_no' => 'integer',
            'pickup_date' => 'date',
            'is_return_leg' => 'boolean',
            'is_empty_leg' => 'boolean',
            'package_count' => 'decimal:3',
            'actual_weight' => 'decimal:3',
            'charged_weight' => 'decimal:3',
            'freight_rate_type' => FreightRateType::class,
            'rate_semantics' => FreightRateSemantics::class,
            'freight_rate' => 'decimal:4',
            'freight_amount' => 'decimal:2',
            'goods_value' => 'decimal:2',
            'ewaybill_expiry' => 'date',
            'distance_km' => 'decimal:1',
            'expected_mileage_km_per_liter' => 'decimal:2',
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

    /** @return BelongsTo<Trip, $this> */
    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    /** @return BelongsTo<LorryReceipt, $this> */
    public function lorryReceipt(): BelongsTo
    {
        return $this->belongsTo(LorryReceipt::class);
    }

    /** @return BelongsTo<Station, $this> */
    public function fromStation(): BelongsTo
    {
        return $this->belongsTo(Station::class, 'from_station_id');
    }

    /** @return BelongsTo<Station, $this> */
    public function toStation(): BelongsTo
    {
        return $this->belongsTo(Station::class, 'to_station_id');
    }

    /** @return BelongsTo<Party, $this> */
    public function consignor(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'consignor_party_id');
    }

    /** @return BelongsTo<Party, $this> */
    public function consignee(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'consignee_party_id');
    }

    /** @return BelongsTo<Party, $this> */
    public function billingCustomer(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'billing_customer_party_id');
    }

    /** @return HasMany<BrokerInvoiceLine, $this> */
    public function brokerInvoiceLines(): HasMany
    {
        return $this->hasMany(BrokerInvoiceLine::class, 'trip_route_leg_id');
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
}
