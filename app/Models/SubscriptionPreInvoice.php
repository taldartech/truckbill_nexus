<?php

namespace App\Models;

use App\Models\Crm\Lead;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $pre_invoice_number
 * @property string $financial_year
 * @property Carbon $pre_invoice_date
 * @property Carbon|null $valid_until
 * @property string $status
 * @property string $email_status
 * @property Carbon|null $emailed_at
 * @property string|null $email_failure_reason
 * @property string|null $company_id
 * @property string|null $lead_id
 * @property string $customer_name
 * @property string|null $billing_address
 * @property string|null $gstin
 * @property string|null $email
 * @property string|null $contact_number
 * @property string|null $state_id
 * @property array<string, mixed> $quote_input
 * @property array<string, mixed>|null $pricing_snapshot
 * @property array<string, mixed>|null $customer_snapshot
 * @property array<string, mixed>|null $supplier_snapshot
 * @property string|null $billing_period
 * @property string|null $plan_summary
 * @property string $subtotal_amount
 * @property string $discount_amount
 * @property string $authorized_discount_amount
 * @property string $taxable_amount
 * @property string $gst_rate_percent
 * @property string $cgst_amount
 * @property string $sgst_amount
 * @property string $igst_amount
 * @property string $total_tax_amount
 * @property string $total_amount
 * @property string $received_amount
 * @property string $outstanding_amount
 * @property string|null $platform_billing_profile_id
 * @property string|null $terms
 * @property string|null $remarks
 * @property string|null $company_subscription_id
 * @property string|null $payment_intent_id
 * @property string|null $final_invoice_id
 * @property int $created_by_user_id
 * @property int|null $updated_by_user_id
 * @property int|null $cancelled_by_user_id
 * @property string|null $cancellation_remark
 * @property Carbon|null $finalized_at
 * @property Carbon|null $cancelled_at
 * @property Carbon|null $paid_at
 * @property Carbon|null $activated_at
 */
class SubscriptionPreInvoice extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_AWAITING_PAYMENT = 'awaiting_payment';

    public const STATUS_PARTIALLY_PAID = 'partially_paid';

    public const STATUS_PAID = 'paid';

    public const STATUS_CANCELLED = 'cancelled';

    public const EMAIL_NOT_SENT = 'not_sent';

    public const EMAIL_SENT = 'sent';

    public const EMAIL_FAILED = 'failed';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'pre_invoice_number',
        'financial_year',
        'pre_invoice_date',
        'valid_until',
        'status',
        'email_status',
        'emailed_at',
        'email_failure_reason',
        'company_id',
        'lead_id',
        'customer_name',
        'billing_address',
        'gstin',
        'email',
        'contact_number',
        'state_id',
        'quote_input',
        'pricing_snapshot',
        'customer_snapshot',
        'supplier_snapshot',
        'billing_period',
        'plan_summary',
        'subtotal_amount',
        'discount_amount',
        'authorized_discount_amount',
        'taxable_amount',
        'gst_rate_percent',
        'cgst_amount',
        'sgst_amount',
        'igst_amount',
        'total_tax_amount',
        'total_amount',
        'received_amount',
        'outstanding_amount',
        'platform_billing_profile_id',
        'terms',
        'remarks',
        'company_subscription_id',
        'payment_intent_id',
        'final_invoice_id',
        'created_by_user_id',
        'updated_by_user_id',
        'cancelled_by_user_id',
        'cancellation_remark',
        'finalized_at',
        'cancelled_at',
        'paid_at',
        'activated_at',
    ];

    protected function casts(): array
    {
        return [
            'pre_invoice_date' => 'date',
            'valid_until' => 'date',
            'quote_input' => 'array',
            'pricing_snapshot' => 'array',
            'customer_snapshot' => 'array',
            'supplier_snapshot' => 'array',
            'emailed_at' => 'datetime',
            'finalized_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'paid_at' => 'datetime',
            'activated_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<Lead, $this>
     */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class, 'lead_id');
    }

    /**
     * @return BelongsTo<PlatformBillingProfile, $this>
     */
    public function receivingAccount(): BelongsTo
    {
        return $this->belongsTo(PlatformBillingProfile::class, 'platform_billing_profile_id');
    }

    /**
     * @return HasMany<SubscriptionPreInvoicePayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(SubscriptionPreInvoicePayment::class, 'pre_invoice_id');
    }

    /**
     * @return BelongsTo<SubscriptionInvoice, $this>
     */
    public function finalInvoice(): BelongsTo
    {
        return $this->belongsTo(SubscriptionInvoice::class, 'final_invoice_id');
    }

    /**
     * @return BelongsTo<CompanySubscription, $this>
     */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(CompanySubscription::class, 'company_subscription_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isCancelled(): bool
    {
        return $this->status === self::STATUS_CANCELLED;
    }

    public function isActivated(): bool
    {
        return $this->activated_at !== null;
    }

    public function hasRecordedPayments(): bool
    {
        return $this->payments()
            ->whereNotIn('verification_status', [
                SubscriptionPreInvoicePayment::STATUS_REJECTED,
                SubscriptionPreInvoicePayment::STATUS_CANCELLED,
            ])
            ->exists();
    }

    public function canEditCommercials(): bool
    {
        if ($this->isCancelled() || $this->isActivated() || $this->status === self::STATUS_PAID) {
            return false;
        }

        if ($this->relationLoaded('payments')) {
            $hasRecordedPayments = $this->payments->contains(
                fn (SubscriptionPreInvoicePayment $payment): bool => ! in_array($payment->verification_status, [
                    SubscriptionPreInvoicePayment::STATUS_REJECTED,
                    SubscriptionPreInvoicePayment::STATUS_CANCELLED,
                ], true),
            );
            if ($hasRecordedPayments) {
                return false;
            }
        } elseif ($this->hasRecordedPayments()) {
            return false;
        }

        return in_array($this->status, [self::STATUS_DRAFT, self::STATUS_AWAITING_PAYMENT], true);
    }
}
