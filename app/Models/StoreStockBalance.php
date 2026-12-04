<?php

declare(strict_types=1);

namespace App\Models;

use App\Domains\OwnFleetAssets\Support\FleetDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Row-locked authoritative store stock summary reconciled by StockLedgerService.
 *
 * @property string $id
 * @property string $company_id
 * @property string $store_id
 * @property string $spare_part_id
 * @property string $physical_qty
 * @property string $reserved_qty
 * @property string $total_value
 * @property string $weighted_avg_cost
 * @property CarbonImmutable|null $last_transaction_date
 * @property CarbonImmutable|null $last_movement_at
 */
class StoreStockBalance extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'store_id',
        'spare_part_id',
        'physical_qty',
        'reserved_qty',
        'total_value',
        'weighted_avg_cost',
        'last_transaction_date',
        'last_movement_at',
    ];

    protected function casts(): array
    {
        return [
            'physical_qty' => 'decimal:3',
            'reserved_qty' => 'decimal:3',
            'total_value' => 'decimal:4',
            'weighted_avg_cost' => 'decimal:6',
            'last_transaction_date' => 'immutable_date',
            'last_movement_at' => 'immutable_datetime',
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
     * @return BelongsTo<SparePart, $this>
     */
    public function sparePart(): BelongsTo
    {
        return $this->belongsTo(SparePart::class, 'spare_part_id');
    }

    /**
     * @return numeric-string
     */
    public function availableQty(): string
    {
        $avail = bcsub(
            FleetDecimal::scale($this->physical_qty, 3),
            FleetDecimal::scale($this->reserved_qty, 3),
            3,
        );

        return bccomp($avail, '0.000', 3) === -1 ? '0.000' : $avail;
    }
}
