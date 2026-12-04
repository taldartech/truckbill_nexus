<?php

declare(strict_types=1);

namespace App\Models;

use App\Domains\OwnFleetAssets\Support\FleetDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * @property string $id
 * @property string $company_id
 * @property string $store_id
 * @property string $spare_part_id
 * @property string $source_type
 * @property string $source_id
 * @property string $reserved_qty
 * @property string $consumed_qty
 * @property string $released_qty
 * @property string $status
 * @property string|null $remarks
 */
class StockReservation extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'store_id',
        'spare_part_id',
        'source_type',
        'source_id',
        'reserved_qty',
        'consumed_qty',
        'released_qty',
        'status',
        'remarks',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'reserved_qty' => 'decimal:3',
            'consumed_qty' => 'decimal:3',
            'released_qty' => 'decimal:3',
            'created_by_user_id' => 'integer',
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
    public function remainingQty(): string
    {
        $used = bcadd(
            FleetDecimal::scale($this->consumed_qty, 3),
            FleetDecimal::scale($this->released_qty, 3),
            3,
        );
        $rem = bcsub(FleetDecimal::scale($this->reserved_qty, 3), $used, 3);

        return bccomp($rem, '0.000', 3) === -1 ? '0.000' : $rem;
    }
}
