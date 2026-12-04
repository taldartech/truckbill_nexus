<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * @property string $id
 * @property string $company_id
 * @property string|null $branch_id
 * @property string $battery_id
 * @property string $repair_type
 * @property CarbonImmutable $repair_date
 * @property string|null $vendor_party_id
 * @property string $cost
 * @property string|null $return_store_id
 * @property string $status
 * @property string $description
 * @property string|null $remarks
 * @property int|null $created_by_user_id
 * @property-read Battery $battery
 */
class BatteryRepair extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'branch_id',
        'battery_id',
        'repair_type',
        'repair_date',
        'vendor_party_id',
        'cost',
        'return_store_id',
        'status',
        'description',
        'remarks',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'repair_date' => 'immutable_date',
            'cost' => 'decimal:2',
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
     * @return BelongsTo<Battery, $this>
     */
    public function battery(): BelongsTo
    {
        return $this->belongsTo(Battery::class, 'battery_id');
    }
}
