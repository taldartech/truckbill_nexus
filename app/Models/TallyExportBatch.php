<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property Carbon|null $from_date
 * @property Carbon|null $to_date
 * @property array<string, int> $master_counts
 * @property array<string, int> $voucher_counts
 * @property array<int, mixed> $voucher_identities
 * @property array<string, mixed> $configuration
 * @property Carbon|null $import_confirmed_at
 * @property int|null $import_confirmed_by_user_id
 */
class TallyExportBatch extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'branch_id',
        'export_reference',
        'exported_by_user_id',
        'from_date',
        'to_date',
        'export_mode',
        'branch_scope',
        'master_counts',
        'voucher_counts',
        'voucher_identities',
        'configuration',
        'file_checksum',
        'storage_path',
        'import_confirmed_at',
        'import_confirmed_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'from_date' => 'date',
            'to_date' => 'date',
            'master_counts' => 'array',
            'voucher_counts' => 'array',
            'voucher_identities' => 'array',
            'configuration' => 'array',
            'import_confirmed_at' => 'datetime',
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

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<User, $this> */
    public function exportedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'exported_by_user_id');
    }
}
