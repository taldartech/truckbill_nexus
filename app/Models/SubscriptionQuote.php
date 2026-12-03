<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * @property CarbonInterface|null $pricing_date
 * @property CarbonInterface|null $expires_at
 * @property CarbonInterface|null $consumed_at
 * @property array<string, mixed> $quote_payload
 */
class SubscriptionQuote extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'quote_token',
        'company_id',
        'catalogue_version_id',
        'mode',
        'billing_period_code',
        'pricing_date',
        'fingerprint_hash',
        'subtotal_amount',
        'discount_amount',
        'taxable_amount',
        'total_tax_amount',
        'grand_total',
        'quote_payload',
        'expires_at',
        'consumed_at',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'pricing_date' => 'date',
            'subtotal_amount' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'taxable_amount' => 'decimal:2',
            'total_tax_amount' => 'decimal:2',
            'grand_total' => 'decimal:2',
            'quote_payload' => 'array',
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if (! filled($model->getAttribute('id'))) {
                $model->setAttribute('id', (string) Str::uuid());
            }
            if (! filled($model->getAttribute('quote_token'))) {
                $model->setAttribute('quote_token', 'qt_'.Str::random(36));
            }
        });
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    /**
     * @return BelongsTo<SubscriptionCatalogueVersion, $this>
     */
    public function catalogueVersion(): BelongsTo
    {
        return $this->belongsTo(SubscriptionCatalogueVersion::class, 'catalogue_version_id');
    }
}
