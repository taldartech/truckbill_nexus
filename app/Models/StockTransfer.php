<?php

declare(strict_types=1);

namespace App\Models;

use App\Domains\OwnFleetAssets\Enums\StockTransferStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * @property string $id
 * @property string $company_id
 * @property string $transfer_number
 * @property string $source_store_id
 * @property string $destination_store_id
 * @property CarbonImmutable $transfer_date
 * @property StockTransferStatus $status
 * @property CarbonImmutable|null $dispatched_at
 * @property CarbonImmutable|null $received_at
 * @property int|null $dispatched_by_user_id
 * @property int|null $received_by_user_id
 * @property string|null $dispatch_remarks
 * @property string|null $receipt_remarks
 */
class StockTransfer extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'transfer_number',
        'source_store_id',
        'destination_store_id',
        'transfer_date',
        'status',
        'dispatched_at',
        'received_at',
        'dispatched_by_user_id',
        'received_by_user_id',
        'dispatch_remarks',
        'receipt_remarks',
    ];

    protected function casts(): array
    {
        return [
            'transfer_date' => 'immutable_date',
            'status' => StockTransferStatus::class,
            'dispatched_at' => 'immutable_datetime',
            'received_at' => 'immutable_datetime',
            'dispatched_by_user_id' => 'integer',
            'received_by_user_id' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if (! filled($model->getAttribute('id'))) {
                $model->setAttribute('id', (string) Str::uuid());
            }
            if (! filled($model->getAttribute('status'))) {
                $model->setAttribute('status', StockTransferStatus::Dispatched->value);
            }
        });
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<FleetStore, $this>
     */
    public function sourceStore(): BelongsTo
    {
        return $this->belongsTo(FleetStore::class, 'source_store_id');
    }

    /**
     * @return BelongsTo<FleetStore, $this>
     */
    public function destinationStore(): BelongsTo
    {
        return $this->belongsTo(FleetStore::class, 'destination_store_id');
    }

    /**
     * @return HasMany<StockTransferItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(StockTransferItem::class, 'stock_transfer_id');
    }
}
