<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * @property CarbonInterface|null $effective_from
 * @property CarbonInterface|null $effective_until
 * @property array<int, string>|null $target_modules
 */
class SubscriptionDiscountRule extends Model
{
    public const TYPE_BUNDLE_TIER = 'bundle_tier';

    public const TYPE_BILLING_PERIOD = 'billing_period';

    public const TYPE_RENEWAL = 'renewal';

    public const TYPE_CAPACITY_TIER = 'capacity_tier';

    public const TYPE_MID_TERM_MODULE = 'mid_term_module';

    public const TYPE_CUSTOM_PROMOTIONAL = 'custom_promotional';

    public const METHOD_PERCENTAGE = 'percentage';

    public const METHOD_FIXED_AMOUNT = 'fixed_amount';

    public const METHOD_EXTRA_MONTHS = 'extra_months';

    public const STACK_COMBINE = 'combine';

    public const STACK_MUTUALLY_EXCLUSIVE = 'mutually_exclusive';

    public const STACK_HIGHEST_ONLY = 'highest_only';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'catalogue_version_id',
        'code',
        'name',
        'rule_type',
        'discount_method',
        'discount_value',
        'extra_months',
        'stacking_policy',
        'priority',
        'is_enabled',
        'allow_initial',
        'allow_upgrade',
        'allow_renewal',
        'min_modules',
        'max_modules',
        'billing_period_code',
        'min_capacity_units',
        'target_scope',
        'target_modules',
        'effective_from',
        'effective_until',
    ];

    protected function casts(): array
    {
        return [
            'discount_value' => 'decimal:2',
            'extra_months' => 'integer',
            'priority' => 'integer',
            'is_enabled' => 'boolean',
            'allow_initial' => 'boolean',
            'allow_upgrade' => 'boolean',
            'allow_renewal' => 'boolean',
            'min_modules' => 'integer',
            'max_modules' => 'integer',
            'min_capacity_units' => 'integer',
            'target_modules' => 'array',
            'effective_from' => 'datetime',
            'effective_until' => 'datetime',
        ];
    }

    public function formattedValue(): string
    {
        $raw = (string) $this->discount_value;
        if (! str_contains($raw, '.')) {
            return $raw;
        }

        $trimmed = rtrim(rtrim($raw, '0'), '.');

        return $trimmed !== '' ? $trimmed : '0';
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
