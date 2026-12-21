<?php

namespace App\Models;

use App\Domains\Partload\Enums\PartloadInwardDisposition;
use App\Domains\Partload\Enums\PartloadInwardLineStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property PartloadInwardDisposition $disposition
 * @property PartloadInwardLineStatus $status
 * @property Carbon|null $gr_date
 * @property-read PartloadInwardRegister|null $inwardRegister
 * @property-read LorryReceipt|null $lorryReceipt
 * @property-read Station|null $fromStation
 * @property-read Station|null $toStation
 * @property-read Party|null $consignor
 * @property-read Party|null $consignee
 * @property-read OwnerCatalogueItem|null $goodsType
 * @property-read Party|null $agent
 * @property-read PartloadDeliveryReceipt|null $deliveryReceipt
 */
class PartloadInwardLine extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'company_id', 'partload_inward_register_id', 'lorry_receipt_id',
        'gr_number', 'gr_date', 'from_station_id', 'to_station_id',
        'consignor_party_id', 'consignee_party_id', 'goods_type_id',
        'position', 'packages', 'weight_kg',
        'shortage_packages', 'shortage_weight_kg', 'is_damaged',
        'freight', 'basis_of_booking', 'home_delivery_charge', 'private_marka',
        'agent_name', 'agent_party_id',
        'disposition', 'status', 'remark',
    ];

    protected function casts(): array
    {
        return [
            'gr_date' => 'date',
            'packages' => 'decimal:3',
            'weight_kg' => 'decimal:3',
            'shortage_packages' => 'decimal:3',
            'shortage_weight_kg' => 'decimal:3',
            'is_damaged' => 'boolean',
            'freight' => 'decimal:2',
            'home_delivery_charge' => 'decimal:2',
            'disposition' => PartloadInwardDisposition::class,
            'status' => PartloadInwardLineStatus::class,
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

    /** @return BelongsTo<PartloadInwardRegister, $this> */
    public function inwardRegister(): BelongsTo
    {
        return $this->belongsTo(PartloadInwardRegister::class, 'partload_inward_register_id');
    }

    /** @return BelongsTo<LorryReceipt, $this> */
    public function lorryReceipt(): BelongsTo
    {
        return $this->belongsTo(LorryReceipt::class, 'lorry_receipt_id');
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

    /** @return BelongsTo<OwnerCatalogueItem, $this> */
    public function goodsType(): BelongsTo
    {
        return $this->belongsTo(OwnerCatalogueItem::class, 'goods_type_id');
    }

    /** @return BelongsTo<Party, $this> */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'agent_party_id');
    }

    /** @return HasOne<PartloadDeliveryReceipt, $this> */
    public function deliveryReceipt(): HasOne
    {
        return $this->hasOne(PartloadDeliveryReceipt::class, 'partload_inward_line_id');
    }

    public function isExternal(): bool
    {
        return ! filled($this->lorry_receipt_id);
    }

    public function displayGrNumber(): string
    {
        if (filled($this->gr_number)) {
            return (string) $this->gr_number;
        }

        return $this->lorryReceipt !== null
            ? (string) $this->lorryReceipt->lr_number
            : '';
    }
}
