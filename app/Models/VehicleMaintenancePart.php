<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * @property string $id
 * @property string $company_id
 * @property string $branch_id
 * @property string $maintenance_record_id
 * @property string $store_id
 * @property string $spare_part_id
 * @property string $quantity
 * @property string $returned_qty
 * @property string $unit_cost
 * @property string $total_cost
 * @property string|null $stock_movement_id
 * @property string|null $remarks
 * @property-read SparePart $sparePart
 * @property-read FleetStore $store
 */
class VehicleMaintenancePart extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'branch_id',
        'maintenance_record_id',
        'store_id',
        'spare_part_id',
        'quantity',
        'returned_qty',
        'unit_cost',
        'total_cost',
        'stock_movement_id',
        'remarks',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'returned_qty' => 'decimal:3',
            'unit_cost' => 'decimal:6',
            'total_cost' => 'decimal:2',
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

    /** @return BelongsTo<SparePart, $this> */
    public function sparePart(): BelongsTo
    {
        return $this->belongsTo(SparePart::class, 'spare_part_id');
    }

    /** @return BelongsTo<FleetStore, $this> */
    public function store(): BelongsTo
    {
        return $this->belongsTo(FleetStore::class, 'store_id');
    }
}
