<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class SubscriptionPricingPolicy extends Model
{
    public const STACKING_COMPOUND = 'compound';

    public const STACKING_ADDITIVE = 'additive';

    public const STACKING_HIGHEST_ONLY = 'highest_only';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'code',
        'bundle_discount_enabled',
        'period_discount_enabled',
        'renewal_discount_enabled',
        'mid_term_discount_enabled',
        'promo_codes_enabled',
        'proration_enabled',
        'monetary_cap_enabled',
        'monetary_cap_percent',
        'stacking_mode',
        'quote_expiry_minutes',
        'updated_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'bundle_discount_enabled' => 'boolean',
            'period_discount_enabled' => 'boolean',
            'renewal_discount_enabled' => 'boolean',
            'mid_term_discount_enabled' => 'boolean',
            'promo_codes_enabled' => 'boolean',
            'proration_enabled' => 'boolean',
            'monetary_cap_enabled' => 'boolean',
            'monetary_cap_percent' => 'decimal:2',
            'quote_expiry_minutes' => 'integer',
        ];
    }

    public static function current(): ?self
    {
        return self::query()->where('code', 'default')->first();
    }

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if (! filled($model->getAttribute('id'))) {
                $model->setAttribute('id', (string) Str::uuid());
            }
        });
    }
}
