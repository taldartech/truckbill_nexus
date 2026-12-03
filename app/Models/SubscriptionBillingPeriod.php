<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class SubscriptionBillingPeriod extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'code',
        'name',
        'duration_value',
        'duration_unit',
        'billing_months',
        'duration_days',
        'instalment_count',
        'discount_percent',
        'is_active',
        'allow_new_purchase',
        'allow_renewal',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'duration_value' => 'integer',
            'billing_months' => 'integer',
            'duration_days' => 'integer',
            'instalment_count' => 'integer',
            'discount_percent' => 'decimal:2',
            'is_active' => 'boolean',
            'allow_new_purchase' => 'boolean',
            'allow_renewal' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function formattedDiscountPercent(): string
    {
        $raw = (string) $this->discount_percent;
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
}
