<?php

declare(strict_types=1);

namespace App\Models;

use App\Domains\OwnFleet\ExpenseImport\Enums\ExpenseImportBatchStatus;
use App\Domains\OwnFleet\ExpenseImport\Enums\ExpenseImportKind;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * @property ExpenseImportKind $kind
 * @property ExpenseImportBatchStatus $status
 * @property array<string, mixed>|null $column_map
 * @property array<string, mixed>|null $defaults
 */
class ExpenseImportBatch extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'branch_id',
        'kind',
        'status',
        'original_filename',
        'stored_path',
        'content_hash',
        'header_row',
        'column_map',
        'date_format',
        'defaults',
        'total_records',
        'valid_records',
        'invalid_records',
        'duplicate_records',
        'unmatched_records',
        'imported_records',
        'failed_records',
        'skipped_records',
        'total_amount',
        'imported_amount',
        'created_by_user_id',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'kind' => ExpenseImportKind::class,
            'status' => ExpenseImportBatchStatus::class,
            'column_map' => 'array',
            'defaults' => 'array',
            'total_amount' => 'decimal:2',
            'imported_amount' => 'decimal:2',
            'processed_at' => 'datetime',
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

    /** @return HasMany<ExpenseImportRow, $this> */
    public function rows(): HasMany
    {
        return $this->hasMany(ExpenseImportRow::class);
    }

    public function resolveRouteBinding($value, $field = null): ?self
    {
        $kind = self::query()->where($field ?? $this->getRouteKeyName(), $value)->toBase()->value('kind');
        if (! is_string($kind) || ExpenseImportKind::tryFrom($kind) === null) {
            return null;
        }

        $batch = parent::resolveRouteBinding($value, $field);

        return $batch instanceof self ? $batch : null;
    }
}
