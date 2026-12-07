<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property string $id
 * @property string $payment_intent_id
 * @property string $company_id
 * @property string|null $lead_id
 * @property string $platform_billing_profile_id
 * @property string $payment_mode
 * @property Carbon $payment_date
 * @property string $amount_received
 * @property string $allocated_amount
 * @property string $unallocated_amount
 * @property string|null $transaction_reference
 * @property string|null $cheque_number
 * @property Carbon|null $cheque_cleared_on
 * @property string|null $payer_name
 * @property string|null $proof_stored_file_id
 * @property string $remark
 * @property string $verification_status
 * @property int $recorded_by_user_id
 * @property int|null $verified_by_user_id
 * @property Carbon|null $verified_at
 * @property Carbon|null $applied_at
 * @property string|null $rejection_reason
 * @property array<string, mixed>|null $meta
 */
class DirectPaymentReceipt extends Model
{
    public const STATUS_RECORDED = 'recorded';

    public const STATUS_PENDING_VERIFICATION = 'pending_verification';

    public const STATUS_VERIFIED = 'verified';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_APPLIED = 'applied';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'payment_intent_id',
        'company_id',
        'lead_id',
        'platform_billing_profile_id',
        'payment_mode',
        'payment_date',
        'amount_received',
        'allocated_amount',
        'unallocated_amount',
        'transaction_reference',
        'cheque_number',
        'cheque_cleared_on',
        'payer_name',
        'proof_stored_file_id',
        'remark',
        'verification_status',
        'recorded_by_user_id',
        'verified_by_user_id',
        'verified_at',
        'applied_at',
        'rejection_reason',
        'meta',
    ];

    protected function casts(): array
    {
        return [
            'payment_date' => 'date',
            'cheque_cleared_on' => 'date',
            'amount_received' => 'decimal:2',
            'allocated_amount' => 'decimal:2',
            'unallocated_amount' => 'decimal:2',
            'verified_at' => 'datetime',
            'applied_at' => 'datetime',
            'meta' => 'array',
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

    /**
     * @return BelongsTo<PaymentIntent, $this>
     */
    public function paymentIntent(): BelongsTo
    {
        return $this->belongsTo(PaymentIntent::class);
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<PlatformBillingProfile, $this>
     */
    public function receivingAccount(): BelongsTo
    {
        return $this->belongsTo(PlatformBillingProfile::class, 'platform_billing_profile_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by_user_id');
    }
}
