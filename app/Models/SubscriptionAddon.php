<?php

namespace App\Models;

use Database\Factories\SubscriptionAddonFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * @property list<string>|null $required_parent_modules
 * @property list<string>|null $required_parent_addon_codes
 * @property array<string, mixed>|null $metadata
 */
class SubscriptionAddon extends Model
{
    /** @use HasFactory<SubscriptionAddonFactory> */
    use HasFactory;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'catalogue_version_id',
        'code',
        'addon_type',
        'parent_mode',
        'required_parent_modules',
        'required_parent_addon_codes',
        'name',
        'description',
        'annual_price',
        'billing_period',
        'charge_type',
        'unit_label',
        'is_quantifiable',
        'min_quantity',
        'max_quantity',
        'quantity_increment',
        'available_on_new_purchase',
        'available_on_renewal',
        'storage_bytes_per_unit',
        'credit_units_per_unit',
        'sort_order',
        'is_active',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'annual_price' => 'decimal:2',
            'required_parent_modules' => 'array',
            'required_parent_addon_codes' => 'array',
            'is_quantifiable' => 'boolean',
            'min_quantity' => 'integer',
            'max_quantity' => 'integer',
            'quantity_increment' => 'integer',
            'available_on_new_purchase' => 'boolean',
            'available_on_renewal' => 'boolean',
            'storage_bytes_per_unit' => 'integer',
            'credit_units_per_unit' => 'integer',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if (! filled($model->getAttribute('id'))) {
                $model->setAttribute('id', (string) Str::uuid());
            }
            if (! filled($model->getAttribute('addon_type'))) {
                $model->setAttribute('addon_type', 'feature');
            }
            if (! filled($model->getAttribute('parent_mode'))) {
                $model->setAttribute('parent_mode', 'none');
            }
            if (! filled($model->getAttribute('charge_type'))) {
                $model->setAttribute('charge_type', 'recurring');
            }
            if ($model->getAttribute('min_quantity') === null) {
                $model->setAttribute('min_quantity', 1);
            }
            if ($model->getAttribute('quantity_increment') === null) {
                $model->setAttribute('quantity_increment', 1);
            }
            if ($model->getAttribute('available_on_new_purchase') === null) {
                $model->setAttribute('available_on_new_purchase', true);
            }
            if ($model->getAttribute('available_on_renewal') === null) {
                $model->setAttribute('available_on_renewal', true);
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

    /**
     * @return HasMany<SubscriptionAddonPeriodPrice, $this>
     */
    public function periodPrices(): HasMany
    {
        return $this->hasMany(SubscriptionAddonPeriodPrice::class, 'subscription_addon_id');
    }

    /**
     * @return list<string>
     */
    public function requiredModules(): array
    {
        $raw = $this->required_parent_modules;
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map('strval', $raw))));
    }

    /**
     * @return list<string>
     */
    public function requiredAddonCodes(): array
    {
        $raw = $this->required_parent_addon_codes;
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map('strval', $raw))));
    }

    public function parentMode(): string
    {
        $mode = (string) ($this->parent_mode ?? 'none');

        return in_array($mode, ['none', 'single', 'any', 'all'], true) ? $mode : 'none';
    }
}
