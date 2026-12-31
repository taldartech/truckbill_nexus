<?php

declare(strict_types=1);

namespace App\Models;

use App\Domains\OwnFleet\ExpenseImport\Enums\ExpenseImportRowStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * @property ExpenseImportRowStatus $status
 * @property array<string, mixed>|null $source
 * @property array<string, mixed>|null $payload
 * @property array<int, string>|null $errors
 * @property bool $selected
 */
class ExpenseImportRow extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'expense_import_batch_id',
        'row_number',
        'status',
        'selected',
        'source',
        'payload',
        'errors',
        'fingerprint',
        'vehicle_id',
        'trip_id',
        'created_expense_id',
        'created_expense_type',
    ];

    protected function casts(): array
    {
        return [
            'status' => ExpenseImportRowStatus::class,
            'selected' => 'boolean',
            'source' => 'array',
            'payload' => 'array',
            'errors' => 'array',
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

    /** @return BelongsTo<ExpenseImportBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(ExpenseImportBatch::class, 'expense_import_batch_id');
    }
}
