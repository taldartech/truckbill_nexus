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
 * @property string $repair_type
 * @property CarbonImmutable $repair_date
 * @property string|null $vendor_party_id
 * @property string $cost
 * @property string|null $return_store_id
 * @property string $status
 * @property string $description
 * @property string|null $remarks
 */
class TyreRepair extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'branch_id',
        'tyre_id',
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
            'repair_date' => 'date',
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
}
