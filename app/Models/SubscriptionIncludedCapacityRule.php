<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * @property CarbonInterface|null $effective_from
 * @property CarbonInterface|null $effective_until
 */
class SubscriptionIncludedCapacityRule extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'catalogue_version_id',
        'code',
        'name',
        'resource_type',
        'scope_type',
        'module',
        'plan_id',
        'aggregation_strategy',
        'is_enabled',
        'is_unlimited',
        'included_quantity',
        'effective_from',
        'effective_until',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'is_unlimited' => 'boolean',
            'included_quantity' => 'integer',
            'effective_from' => 'datetime',
            'effective_until' => 'datetime',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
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
     * @return BelongsTo<SubscriptionCatalogueVersion, $this>
     */
    public function catalogueVersion(): BelongsTo
    {
        return $this->belongsTo(SubscriptionCatalogueVersion::class, 'catalogue_version_id');
    }
}
