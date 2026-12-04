<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\SubscriptionCatalogueVersionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * @property CarbonInterface|null $effective_from
 * @property CarbonInterface|null $published_at
 * @property array<string, mixed>|null $commercial_snapshot
 */
class SubscriptionCatalogueVersion extends Model
{
    /** @use HasFactory<SubscriptionCatalogueVersionFactory> */
    use HasFactory;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_ARCHIVED = 'archived';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'code',
        'name',
        'effective_from',
        'is_active',
        'status',
        'draft_lock_slot',
        'parent_version_id',
        'published_at',
        'published_by_user_id',
        'publish_remark',
        'commercial_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'effective_from' => 'datetime',
            'is_active' => 'boolean',
            'published_at' => 'datetime',
            'commercial_snapshot' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if (! filled($model->getAttribute('id'))) {
                $model->setAttribute('id', (string) Str::uuid());
            }
        });

        static::saving(function (self $model): void {
            if ($model->status === self::STATUS_DRAFT) {
                if (! filled($model->getAttribute('draft_lock_slot'))) {
                    $model->setAttribute('draft_lock_slot', 'active_draft');
                }
            } else {
                $model->setAttribute('draft_lock_slot', null);
            }
        });
    }

    /**
     * @return HasMany<SubscriptionPlan, $this>
     */
    public function plans(): HasMany
    {
        return $this->hasMany(SubscriptionPlan::class, 'catalogue_version_id');
    }

    /**
     * @return HasMany<SubscriptionAddon, $this>
     */
    public function addons(): HasMany
    {
        return $this->hasMany(SubscriptionAddon::class, 'catalogue_version_id');
    }

    /**
     * @return HasMany<SubscriptionIncludedCapacityRule, $this>
     */
    public function includedCapacityRules(): HasMany
    {
        return $this->hasMany(SubscriptionIncludedCapacityRule::class, 'catalogue_version_id');
    }

    /**
     * @return HasMany<SubscriptionDiscountRule, $this>
     */
    public function discountRules(): HasMany
    {
        return $this->hasMany(SubscriptionDiscountRule::class, 'catalogue_version_id');
    }
}
