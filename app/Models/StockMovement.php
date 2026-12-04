<?php

declare(strict_types=1);

namespace App\Models;

use App\Domains\OwnFleetAssets\Enums\StockTransactionType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Append-only stock movement ledger (§75).
 *
 * @property string $id
 * @property string $company_id
 * @property string|null $branch_id
 * @property string $store_id
 * @property string $spare_part_id
 * @property StockTransactionType $transaction_type
 * @property CarbonImmutable $transaction_date
 * @property string $qty_in
 * @property string $qty_out
 * @property string $unit_cost
 * @property string $total_value
 * @property string $running_qty
 * @property string $running_value
 * @property string $running_avg_cost
 * @property string $source_type
 * @property string $source_id
 * @property string|null $source_document_number
 * @property string|null $reversed_movement_id
 * @property int|null $created_by_user_id
 * @property string|null $remarks
 */
class StockMovement extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'branch_id',
        'store_id',
        'spare_part_id',
        'transaction_type',
        'transaction_date',
        'qty_in',
        'qty_out',
        'unit_cost',
        'total_value',
        'running_qty',
        'running_value',
        'running_avg_cost',
        'source_type',
        'source_id',
        'source_document_number',
        'reversed_movement_id',
        'created_by_user_id',
        'remarks',
    ];

    protected function casts(): array
    {
        return [
            'transaction_type' => StockTransactionType::class,
            'transaction_date' => 'immutable_date',
            'qty_in' => 'decimal:3',
            'qty_out' => 'decimal:3',
            'unit_cost' => 'decimal:6',
            'total_value' => 'decimal:4',
            'running_qty' => 'decimal:3',
            'running_value' => 'decimal:4',
            'running_avg_cost' => 'decimal:6',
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
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
