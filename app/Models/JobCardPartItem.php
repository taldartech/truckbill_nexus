<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * @property string $id
 * @property string $company_id
 * @property string $branch_id
 * @property string $job_card_id
 * @property string $store_id
 * @property string $spare_part_id
 * @property string|null $stock_reservation_id
 * @property string $requested_qty
 * @property string $reserved_qty
 * @property string $issued_qty
 * @property string $returned_qty
 * @property string $consumed_qty
 * @property string $unit_cost
 * @property string $total_cost
 * @property string|null $issue_movement_id
 * @property string|null $return_movement_id
 * @property string|null $remarks
 */
class JobCardPartItem extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'branch_id',
        'job_card_id',
        'store_id',
        'spare_part_id',
        'stock_reservation_id',
        'requested_qty',
        'reserved_qty',
        'issued_qty',
        'returned_qty',
        'consumed_qty',
        'unit_cost',
        'total_cost',
        'issue_movement_id',
        'return_movement_id',
        'remarks',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'requested_qty' => 'decimal:3',
            'reserved_qty' => 'decimal:3',
            'issued_qty' => 'decimal:3',
            'returned_qty' => 'decimal:3',
            'consumed_qty' => 'decimal:3',
            'unit_cost' => 'decimal:6',
            'total_cost' => 'decimal:2',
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

    /** @return BelongsTo<JobCard, $this> */
    public function jobCard(): BelongsTo
    {
        return $this->belongsTo(JobCard::class);
    }

    /** @return BelongsTo<FleetStore, $this> */
    public function store(): BelongsTo
    {
        return $this->belongsTo(FleetStore::class, 'store_id');
    }

    /** @return BelongsTo<SparePart, $this> */
    public function sparePart(): BelongsTo
    {
        return $this->belongsTo(SparePart::class, 'spare_part_id');
    }

    /** @return BelongsTo<StockReservation, $this> */
    public function stockReservation(): BelongsTo
    {
        return $this->belongsTo(StockReservation::class, 'stock_reservation_id');
    }

    /** @return BelongsTo<StockMovement, $this> */
    public function issueMovement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class, 'issue_movement_id');
    }

    /** @return BelongsTo<StockMovement, $this> */
    public function returnMovement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class, 'return_movement_id');
    }
}
