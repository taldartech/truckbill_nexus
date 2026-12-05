<?php

declare(strict_types=1);

namespace App\Models;

use App\Domains\OwnFleetAssets\Enums\PurchaseReturnSettlementType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * @property string $id
 * @property string $company_id
 * @property string|null $branch_id
 * @property string $inventory_purchase_id
 * @property string $store_id
 * @property string $supplier_party_id
 * @property string $return_number
 * @property CarbonImmutable $return_date
 * @property string $subtotal_amount
 * @property string $inventory_value_amount
 * @property string $valuation_difference_amount
 * @property string $cgst_amount
 * @property string $sgst_amount
 * @property string $igst_amount
 * @property string $gst_amount
 * @property string $total_amount
 * @property PurchaseReturnSettlementType $settlement_type
 * @property string|null $bank_cash_account_id
 * @property string $status
 * @property string $reason
 * @property string|null $remarks
 * @property int|null $created_by_user_id
 */
class InventoryPurchaseReturn extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'branch_id',
        'inventory_purchase_id',
        'store_id',
        'supplier_party_id',
        'return_number',
        'return_date',
        'subtotal_amount',
        'inventory_value_amount',
        'valuation_difference_amount',
        'cgst_amount',
        'sgst_amount',
        'igst_amount',
        'gst_amount',
        'total_amount',
        'settlement_type',
        'bank_cash_account_id',
        'status',
        'reason',
        'remarks',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'return_date' => 'date',
            'settlement_type' => PurchaseReturnSettlementType::class,
            'subtotal_amount' => 'decimal:2',
            'inventory_value_amount' => 'decimal:4',
            'valuation_difference_amount' => 'decimal:4',
            'cgst_amount' => 'decimal:2',
            'sgst_amount' => 'decimal:2',
            'igst_amount' => 'decimal:2',
            'gst_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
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

    /** @return BelongsTo<FleetStore, $this> */
    public function store(): BelongsTo
    {
        return $this->belongsTo(FleetStore::class, 'store_id');
    }

    /** @return BelongsTo<Party, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'supplier_party_id');
    }

    /** @return HasMany<InventoryPurchaseReturnItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(InventoryPurchaseReturnItem::class);
    }
}
