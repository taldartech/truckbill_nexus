<?php

namespace App\Models;

use App\Domains\Consignment\Enums\FreightRateSemantics;
use App\Domains\Consignment\Enums\FreightRateType;
use Database\Factories\LrGoodsRowFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * @property FreightRateType $freight_rate_type
 * @property FreightRateSemantics|null $rate_semantics
 * @property float|string|null $package_count
 * @property float|string|null $actual_weight
 * @property float|string|null $charged_weight
 * @property float|string $freight_rate
 * @property float|string $freight_amount
 * @property-read OwnerCatalogueItem|null $goodsType
 * @property-read OwnerCatalogueItem|null $packageType
 */
class LrGoodsRow extends Model
{
    /** @use HasFactory<LrGoodsRowFactory> */
    use HasFactory, SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'company_id', 'lorry_receipt_id', 'position', 'goods_type_id', 'package_type_id',
        'goods_description', 'hsn_code', 'package_count', 'actual_weight', 'charged_weight',
        'freight_rate_type', 'rate_semantics', 'freight_rate', 'freight_amount', 'goods_value',
    ];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'package_count' => 'decimal:0',
            'actual_weight' => 'decimal:3',
            'charged_weight' => 'decimal:3',
            'freight_rate_type' => FreightRateType::class,
            'rate_semantics' => FreightRateSemantics::class,
            'freight_rate' => 'decimal:4',
            'freight_amount' => 'decimal:2',
            'goods_value' => 'decimal:2',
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

    /** @return BelongsTo<LorryReceipt, $this> */
    public function lorryReceipt(): BelongsTo
    {
        return $this->belongsTo(LorryReceipt::class);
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
