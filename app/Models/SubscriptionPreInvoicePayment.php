<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $pre_invoice_id
 * @property string $payment_mode
 * @property Carbon $payment_date
 * @property string $amount
 * @property string $platform_billing_profile_id
 * @property string|null $transaction_reference
 * @property string|null $cheque_number
 * @property Carbon|null $cheque_cleared_on
 * @property string|null $proof_stored_file_id
 * @property string|null $remarks
 * @property string $verification_status
 * @property int $recorded_by_user_id
 * @property int|null $verified_by_user_id
 * @property Carbon|null $verified_at
 * @property string|null $rejection_reason
 */
class SubscriptionPreInvoicePayment extends Model
{
    public const STATUS_PENDING_VERIFICATION = 'pending_verification';

    public const STATUS_VERIFIED = 'verified';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'pre_invoice_id',
        'payment_mode',
        'payment_date',
        'amount',
        'platform_billing_profile_id',
        'transaction_reference',
        'cheque_number',
        'cheque_cleared_on',
        'proof_stored_file_id',
        'remarks',
        'verification_status',
        'recorded_by_user_id',
        'verified_by_user_id',
        'verified_at',
        'rejection_reason',
    ];

    protected function casts(): array
    {
        return [
            'payment_date' => 'date',
            'cheque_cleared_on' => 'date',
            'verified_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<SubscriptionPreInvoice, $this>
     */
    public function preInvoice(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPreInvoice::class, 'pre_invoice_id');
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

    public function isVerifiedFunds(): bool
    {
        return $this->verification_status === self::STATUS_VERIFIED;
    }
}
