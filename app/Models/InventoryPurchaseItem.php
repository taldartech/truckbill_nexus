<?php

declare(strict_types=1);

namespace App\Models;

use App\Domains\OwnFleetAssets\Support\FleetDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * @property string $id
 * @property string $inventory_purchase_id
 * @property string $spare_part_id
 * @property string|null $item_name_snapshot
 * @property string|null $brand_snapshot
 * @property string|null $model_snapshot
 * @property string|null $hsn_code_snapshot
 * @property string|null $unit_snapshot
 * @property string|null $classification_snapshot
 * @property string $quantity
 * @property string $returned_quantity
 * @property string $unit_rate
 * @property string $discount_amount
 * @property string $taxable_amount
 * @property string $gst_rate_percent
 * @property string $gst_amount
 * @property string $apportioned_charge_amount
 * @property string $effective_unit_cost
 * @property string $line_total
 * @property int|null $warranty_months
 * @property CarbonImmutable|null $warranty_expiry_date
 * @property string|null $stock_movement_id
 * @property array<string, mixed>|null $serialized_specs
 * @property string|null $remarks
 */
class InventoryPurchaseItem extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'inventory_purchase_id',
        'spare_part_id',
        'item_name_snapshot',
        'brand_snapshot',
        'model_snapshot',
        'hsn_code_snapshot',
        'unit_snapshot',
        'classification_snapshot',
        'quantity',
        'returned_quantity',
        'unit_rate',
        'discount_amount',
        'taxable_amount',
        'gst_rate_percent',
        'gst_amount',
        'apportioned_charge_amount',
        'effective_unit_cost',
        'line_total',
        'warranty_months',
        'warranty_expiry_date',
        'stock_movement_id',
        'serialized_specs',
        'remarks',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'returned_quantity' => 'decimal:3',
            'unit_rate' => 'decimal:4',
            'discount_amount' => 'decimal:2',
            'taxable_amount' => 'decimal:2',
            'gst_rate_percent' => 'decimal:3',
            'gst_amount' => 'decimal:2',
            'apportioned_charge_amount' => 'decimal:4',
            'effective_unit_cost' => 'decimal:6',
            'line_total' => 'decimal:2',
            'warranty_months' => 'integer',
            'warranty_expiry_date' => 'date',
            'serialized_specs' => 'array',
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

    /** @return BelongsTo<InventoryPurchase, $this> */
    public function purchase(): BelongsTo
    {
        return $this->belongsTo(InventoryPurchase::class, 'inventory_purchase_id');
    }

    /** @return BelongsTo<SparePart, $this> */
    public function sparePart(): BelongsTo
    {
        return $this->belongsTo(SparePart::class, 'spare_part_id');
    }

    /** @return BelongsTo<StockMovement, $this> */
    public function stockMovement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class, 'stock_movement_id');
    }

    /**
     * @return numeric-string
     */
    public function returnableQuantity(): string
    {
        return bcsub(FleetDecimal::scale((string) $this->quantity, 3), FleetDecimal::scale((string) $this->returned_quantity, 3), 3);
    }
}
