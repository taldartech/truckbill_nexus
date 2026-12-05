<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * @property string $id
 * @property string $company_id
 * @property string|null $branch_id
 * @property string $tyre_id
 * @property string $vendor_party_id
 * @property string $retread_type
 * @property CarbonImmutable $dispatch_date
 * @property CarbonImmutable|null $expected_return_date
 * @property CarbonImmutable|null $received_date
 * @property string $dispatch_condition
 * @property bool $store_stock_deducted_on_dispatch
 * @property string|null $received_condition
 * @property string $retread_cost
 * @property int|null $warranty_months
 * @property string|null $warranty_km
 * @property string|null $return_store_id
 * @property string $status
 * @property string|null $remarks
 */
class TyreRetread extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'branch_id',
        'tyre_id',
        'vendor_party_id',
        'retread_type',
        'dispatch_date',
        'expected_return_date',
        'received_date',
        'dispatch_condition',
        'store_stock_deducted_on_dispatch',
        'received_condition',
        'retread_cost',
        'warranty_months',
        'warranty_km',
        'return_store_id',
        'status',
        'remarks',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'dispatch_date' => 'date',
            'expected_return_date' => 'date',
            'received_date' => 'date',
            'retread_cost' => 'decimal:2',
            'store_stock_deducted_on_dispatch' => 'boolean',
            'warranty_months' => 'integer',
            'warranty_km' => 'decimal:1',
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

    /** @return BelongsTo<Tyre, $this> */
    public function tyre(): BelongsTo
    {
        return $this->belongsTo(Tyre::class);
    }

    /** @return BelongsTo<Party, $this> */
    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'vendor_party_id');
    }

    /** @return BelongsTo<FleetStore, $this> */
    public function returnStore(): BelongsTo
    {
        return $this->belongsTo(FleetStore::class, 'return_store_id');
    }
}
