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
 * @property string $job_card_id
 * @property string $charge_type
 * @property string $description
 * @property string|null $technician_or_vendor_name
 * @property string|null $vendor_party_id
 * @property string|null $hours
 * @property string $rate
 * @property string $estimated_amount
 * @property string $actual_amount
 * @property bool $is_estimated_only
 */
class JobCardLabourCharge extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'job_card_id',
        'charge_type',
        'description',
        'technician_or_vendor_name',
        'vendor_party_id',
        'hours',
        'rate',
        'estimated_amount',
        'actual_amount',
        'is_estimated_only',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'hours' => 'decimal:2',
            'rate' => 'decimal:2',
            'estimated_amount' => 'decimal:2',
            'actual_amount' => 'decimal:2',
            'is_estimated_only' => 'boolean',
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

    /** @return BelongsTo<Party, $this> */
    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'vendor_party_id');
    }
}
