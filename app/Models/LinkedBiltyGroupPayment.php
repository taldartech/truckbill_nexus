<?php

namespace App\Models;

use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Broker\Enums\VoucherPaymentType;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * One operator Combined Payment across a Linked Bilty group. Cash/bank/adjustment movement lives on the
 * linked transporter vouchers; signed sibling offsets live on paired book-balance entries.
 *
 * @property string $id
 * @property string $linked_bilty_group_id
 * @property Carbon $payment_date
 * @property VoucherPaymentType $payment_type
 * @property VoucherPaymentMode $payment_mode
 * @property string $amount
 * @property string $offset_amount
 * @property list<array{lorry_hire_id: string, lorry_receipt_id: string, lr_number: string|null, hire_number: string|null, balance: string, allocation: string, cash: string, offset: string, transporter_voucher_id: string|null}> $allocation_lines
 * @property-read LinkedBiltyGroup|null $group
 * @property-read BankCashAccount|null $bankCashAccount
 */
class LinkedBiltyGroupPayment extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'company_id', 'branch_id', 'linked_bilty_group_id', 'payment_date', 'payment_type', 'payment_mode',
        'bank_cash_account_id', 'pump_reference', 'amount', 'offset_amount', 'allocation_lines', 'remark',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'payment_date' => 'date',
            'payment_type' => VoucherPaymentType::class,
            'payment_mode' => VoucherPaymentMode::class,
            'amount' => 'decimal:2',
            'offset_amount' => 'decimal:2',
            'allocation_lines' => 'array',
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

    /** @return BelongsTo<LinkedBiltyGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(LinkedBiltyGroup::class, 'linked_bilty_group_id');
    }

    /** @return HasMany<TransporterVoucher, $this> */
    public function vouchers(): HasMany
    {
        return $this->hasMany(TransporterVoucher::class, 'linked_bilty_group_payment_id');
    }

    /** @return BelongsTo<BankCashAccount, $this> */
    public function bankCashAccount(): BelongsTo
    {
        return $this->belongsTo(BankCashAccount::class, 'bank_cash_account_id');
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
