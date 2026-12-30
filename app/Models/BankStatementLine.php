<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property Carbon $txn_date
 * @property Carbon|null $matched_at
 */
class BankStatementLine extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'bank_statement_import_id',
        'gl_ledger_id',
        'txn_date',
        'value_date',
        'narration',
        'reference',
        'debit_amount',
        'credit_amount',
        'balance_amount',
        'matched_voucher_line_id',
        'match_status',
        'matched_at',
    ];

    protected function casts(): array
    {
        return [
            'txn_date' => 'date',
            'debit_amount' => 'decimal:2',
            'credit_amount' => 'decimal:2',
            'balance_amount' => 'decimal:2',
            'matched_at' => 'datetime',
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

    /** @return BelongsTo<BankStatementImport, $this> */
    public function import(): BelongsTo
    {
        return $this->belongsTo(BankStatementImport::class, 'bank_statement_import_id');
    }

    /** @return BelongsTo<AccountingVoucherLine, $this> */
    public function matchedVoucherLine(): BelongsTo
    {
        return $this->belongsTo(AccountingVoucherLine::class, 'matched_voucher_line_id');
    }
}
