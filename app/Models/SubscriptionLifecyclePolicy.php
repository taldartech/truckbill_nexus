<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class SubscriptionLifecyclePolicy extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'code',
        'trial_days',
        'trial_enabled',
        'trial_include_accounting',
        'paid_grace_days',
        'owner_is_billable_seat',
        'storage_alert_percent',
        'storage_block_percent',
        'quota_alert_percent',
        'quota_block_percent',
        'display_list_divisor',
        'updated_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'trial_days' => 'integer',
            'trial_enabled' => 'boolean',
            'trial_include_accounting' => 'boolean',
            'paid_grace_days' => 'integer',
            'owner_is_billable_seat' => 'boolean',
            'storage_alert_percent' => 'integer',
            'storage_block_percent' => 'integer',
            'quota_alert_percent' => 'integer',
            'quota_block_percent' => 'integer',
            'display_list_divisor' => 'decimal:2',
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

    public static function current(): ?self
    {
        return self::query()->where('code', 'default')->first();
    }
}
