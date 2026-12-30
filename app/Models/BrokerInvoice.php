<?php

namespace App\Models;

use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\Invoice\Enums\BrokerInvoicePaymentStatus;
use App\Domains\Print\InvoicePrintTerms;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property BrokerInvoiceStatus $status
 * @property BrokerInvoicePaymentStatus $payment_status
 * @property Carbon|null $invoice_date
 * @property Carbon|null $due_date
 * @property string|null $manual_invoice_number
 * @property string|null $custom_invoice_type
 * @property array<string, mixed>|null $custom_invoice_details
 * @property string|null $remark
 * @property array<string, mixed>|null $gst_rate_snapshot
 * @property array{enabled?: bool, terms?: string|null, phone?: string|null, email?: string|null}|null $print_terms_snapshot
 * @property string|null $lorry_hire_id
 * @property-read Party|null $billingCustomer
 * @property-read Branch|null $branch
 * @property-read LorryHire|null $lorryHire
 * @property-read Collection<int, BrokerInvoiceLine> $lines
 * @property-read Collection<int, BrokerInvoicePayment> $payments
 * @property-read Collection<int, BrokerInvoiceCharge> $charges
 */
class BrokerInvoice extends Model
{
    use SoftDeletes;

    public const DEFAULT_CREDIT_DAYS = 30;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'company_id', 'branch_id', 'lorry_receipt_id', 'lorry_hire_id',
        'billing_customer_party_id', 'invoice_number', 'manual_invoice_number',
        'status', 'payment_status', 'custom_invoice_type',
        'custom_invoice_details', 'remark', 'particulars_mode',
        'invoice_date', 'due_date', 'taxable_total', 'additional_charges_total', 'invoice_deductions_total', 'gst_amount', 'invoice_total',
        'amount_received', 'customer_tds_amount', 'invoice_tds_rate_percent', 'tds_basis_freight',
        'charges_locked_at', 'balance_due', 'gst_rate_snapshot', 'print_terms_snapshot',
        'cancelled_at', 'cancellation_remark', 'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'status' => BrokerInvoiceStatus::class,
            'payment_status' => BrokerInvoicePaymentStatus::class,
            'invoice_date' => 'date',
            'due_date' => 'date',
            'taxable_total' => 'decimal:2',
            'additional_charges_total' => 'decimal:2',
            'invoice_deductions_total' => 'decimal:2',
            'gst_amount' => 'decimal:2',
            'invoice_total' => 'decimal:2',
            'amount_received' => 'decimal:2',
            'customer_tds_amount' => 'decimal:2',
            'invoice_tds_rate_percent' => 'decimal:2',
            'tds_basis_freight' => 'decimal:2',
            'balance_due' => 'decimal:2',
            'custom_invoice_details' => 'array',
            'gst_rate_snapshot' => 'array',
            'print_terms_snapshot' => 'array',
            'charges_locked_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if (! filled($model->getAttribute('id'))) {
                $model->setAttribute('id', (string) Str::uuid());
            }

            if ($model->getAttribute('print_terms_snapshot') === null && filled($model->getAttribute('company_id'))) {
                $model->setAttribute(
                    'print_terms_snapshot',
                    app(InvoicePrintTerms::class)->snapshotForCompany((string) $model->getAttribute('company_id')),
                );
            }
        });
    }

    public function effectiveDueDate(): ?CarbonInterface
    {
        if ($this->due_date !== null) {
            return $this->due_date->copy()->startOfDay();
        }

        $baseDate = $this->invoice_date ?? $this->created_at;

        return $baseDate?->copy()->startOfDay()->addDays(self::DEFAULT_CREDIT_DAYS);
    }

    /**
     * @return numeric-string
     */
    public function settledTotal(): string
    {
        $total = $this->relationLoaded('payments')
            ? $this->payments
                ->whereNull('deleted_at')
                ->reduce(
                    fn (string $carry, BrokerInvoicePayment $p): string => bcadd(
                        $carry,
                        bcadd(
                            number_format((float) $p->amount_received, 2, '.', ''),
                            bcadd(
                                number_format((float) $p->tds_amount, 2, '.', ''),
                                number_format((float) $p->deduction_amount, 2, '.', ''),
                                2,
                            ),
                            2,
                        ),
                        2,
                    ),
                    '0.00',
                )
            : number_format(
                (float) ($this->payments()
                    ->whereNull('deleted_at')
                    ->selectRaw('COALESCE(SUM(amount_received + COALESCE(tds_amount, 0) + COALESCE(deduction_amount, 0)), 0) as total')
                    ->value('total') ?? 0),
                2,
                '.',
                '',
            );

        /** @var numeric-string $total */
        return $total;
    }

    /** @return BelongsTo<Party, $this> */
    public function billingCustomer(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'billing_customer_party_id');
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<LorryHire, $this> */
    public function lorryHire(): BelongsTo
    {
        return $this->belongsTo(LorryHire::class);
    }

    /** @return HasMany<BrokerInvoiceCharge, $this> */
    public function charges(): HasMany
    {
        return $this->hasMany(BrokerInvoiceCharge::class);
    }

    /** @return HasMany<BrokerInvoiceLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(BrokerInvoiceLine::class);
    }

    /** @return HasMany<BrokerInvoicePayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(BrokerInvoicePayment::class);
    }
}
