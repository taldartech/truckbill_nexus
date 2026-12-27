<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * @property array<string, string>|null $ledger_mappings
 * @property array<string, string>|null $group_mappings
 * @property array<string, string>|null $voucher_type_mappings
 * @property array<string, string>|null $cost_centre_mappings
 */
class CompanyTallyExportSetting extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'target_tally_version',
        'tally_company_name',
        'include_opening_balances',
        'ledger_mappings',
        'group_mappings',
        'voucher_type_mappings',
        'cost_centre_mappings',
    ];

    protected function casts(): array
    {
        return [
            'include_opening_balances' => 'boolean',
            'ledger_mappings' => 'array',
            'group_mappings' => 'array',
            'voucher_type_mappings' => 'array',
            'cost_centre_mappings' => 'array',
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

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
