<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property string|null $voucher_date
 * @property string|null $voucher_type
 * @property string|null $voucher_number
 * @property string|null $voucher_narration
 * @property numeric-string $debit_amount
 * @property numeric-string $credit_amount
 * @property Carbon|null $reconciliation_date
 */
class AccountingVoucherLine extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'accounting_voucher_id',
        'gl_ledger_id',
        'broker_invoice_id',
        'branch_id',
        'cost_centre_id',
        'line_no',
        'debit_amount',
        'credit_amount',
        'narration',
        'reconciliation_date',
    ];

    protected function casts(): array
    {
        return [
            'line_no' => 'integer',
            'debit_amount' => 'decimal:2',
            'credit_amount' => 'decimal:2',
            'reconciliation_date' => 'date',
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

    /** @return BelongsTo<AccountingVoucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(AccountingVoucher::class, 'accounting_voucher_id');
    }

    /** @return BelongsTo<GlLedger, $this> */
    public function ledger(): BelongsTo
    {
        return $this->belongsTo(GlLedger::class, 'gl_ledger_id');
    }

    /** @return BelongsTo<BrokerInvoice, $this> */
    public function brokerInvoice(): BelongsTo
    {
        return $this->belongsTo(BrokerInvoice::class, 'broker_invoice_id');
    }

    /** @return BelongsTo<CostCentre, $this> */
    public function costCentre(): BelongsTo
    {
        return $this->belongsTo(CostCentre::class);
    }
}
