<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * @property string $id
 * @property string $inventory_purchase_return_id
 * @property string $inventory_purchase_item_id
 * @property string $spare_part_id
 * @property string $quantity
 * @property string $unit_cost
 * @property string $inventory_value_amount
 * @property string $valuation_difference_amount
 * @property string $gst_rate_percent
 * @property string $gst_amount
 * @property string $line_total
 * @property string|null $stock_movement_id
 */
class InventoryPurchaseReturnItem extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'inventory_purchase_return_id',
        'inventory_purchase_item_id',
        'spare_part_id',
        'quantity',
        'unit_cost',
        'inventory_value_amount',
        'valuation_difference_amount',
        'gst_rate_percent',
        'gst_amount',
        'line_total',
        'stock_movement_id',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'unit_cost' => 'decimal:6',
            'inventory_value_amount' => 'decimal:4',
            'valuation_difference_amount' => 'decimal:4',
            'gst_rate_percent' => 'decimal:3',
            'gst_amount' => 'decimal:2',
            'line_total' => 'decimal:2',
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

    /** @return BelongsTo<InventoryPurchaseReturn, $this> */
    public function purchaseReturn(): BelongsTo
    {
        return $this->belongsTo(InventoryPurchaseReturn::class, 'inventory_purchase_return_id');
    }

    /** @return BelongsTo<InventoryPurchaseItem, $this> */
    public function purchaseItem(): BelongsTo
    {
        return $this->belongsTo(InventoryPurchaseItem::class, 'inventory_purchase_item_id');
    }

    /** @return BelongsTo<SparePart, $this> */
    public function sparePart(): BelongsTo
    {
        return $this->belongsTo(SparePart::class, 'spare_part_id');
    }
}
