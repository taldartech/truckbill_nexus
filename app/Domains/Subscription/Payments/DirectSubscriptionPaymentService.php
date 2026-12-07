<?php

namespace App\Domains\Subscription\Payments;

use App\Domains\Crm\LeadLifecycleService;
use App\Domains\Subscription\Billing\PlatformBillingProfileService;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Payments\Gateway\DirectPaymentGateway;
use App\Domains\Subscription\Payments\Gateway\PaymentGatewayAuthorization;
use App\Domains\Subscription\Purchase\SubscriptionPurchaseService;
use App\Domains\Subscription\Support\DecimalMath;
use App\Models\Company;
use App\Models\Crm\Lead;
use App\Models\DirectPaymentReceipt;
use App\Models\PaymentIntent;
use App\Models\PlatformBillingProfile;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Files\PrivateFileService;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * Records and verifies offline bank-transfer subscription payments for Internal CRM.
 * Reuses SubscriptionPurchaseService + PaymentEventProcessor fulfillment — not Fake/Razorpay.
 */
final class DirectSubscriptionPaymentService
{
    public function __construct(
        private readonly SubscriptionPurchaseService $purchase = new SubscriptionPurchaseService,
        private readonly PlatformBillingProfileService $billingProfiles = new PlatformBillingProfileService,
        private readonly PaymentEventProcessor $processor = new PaymentEventProcessor(
            gateway: new DirectPaymentGateway,
        ),
        private readonly AuditedTransaction $tx = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly ?PrivateFileService $files = null,
        private readonly ?LeadLifecycleService $leadLifecycle = null,
    ) {}

    /**
     * @return array<string, array{label: string, requires_reference: bool, requires_cheque: bool, enabled: bool}>
     */
    public function enabledModes(): array
    {
        /** @var array<string, array{label?: string, requires_reference?: bool, requires_cheque?: bool, enabled?: bool}> $modes */
        $modes = config('subscription.payments.direct_payment.modes', []);
        $enabled = [];
        foreach ($modes as $code => $mode) {
            if (! ($mode['enabled'] ?? true)) {
                continue;
            }
            $enabled[(string) $code] = [
                'label' => (string) ($mode['label'] ?? strtoupper((string) $code)),
                'requires_reference' => (bool) ($mode['requires_reference'] ?? true),
                'requires_cheque' => (bool) ($mode['requires_cheque'] ?? false),
                'enabled' => true,
            ];
        }

        return $enabled;
    }

    /**
     * @param  array{
     *     plan_ids?: list<string>,
     *     addon_ids?: list<string>,
     *     addon_quantities?: array<string, int>,
     *     tenure?: string|null,
     *     billing_period?: string|null,
     *     mode?: string|null,
     *     promo_code?: string|null,
     *     quote_token?: string|null
     * }  $quoteInput
     * @param  array{
     *     payment_mode: string,
     *     platform_billing_profile_id: string,
     *     payment_date: string,
     *     amount_received: string|float|int,
     *     transaction_reference?: string|null,
     *     cheque_number?: string|null,
     *     cheque_cleared_on?: string|null,
     *     payer_name?: string|null,
     *     remark: string,
     *     lead_id?: string|null,
     *     activate_immediately?: bool,
     *     confirm_funds_received?: bool
     * }  $paymentInput
     * @return array{receipt: DirectPaymentReceipt, intent: PaymentIntent, activated: bool}
     */
    public function record(
        User $actor,
        Company $company,
        array $quoteInput,
        array $paymentInput,
        ?UploadedFile $proof = null,
    ): array {
        if (! $actor->isInternal() && ! $actor->isSuperAdmin()) {
            throw new SubscriptionDomainException('Only Internal Team members may record direct subscription payments.');
        }

        $modes = $this->enabledModes();
        $mode = (string) ($paymentInput['payment_mode'] ?? '');
        if ($mode === '' || ! isset($modes[$mode])) {
            throw new SubscriptionDomainException('Selected payment mode is not enabled for direct payments.');
        }

        $remark = trim((string) ($paymentInput['remark'] ?? ''));
        if (mb_strlen($remark) < 5) {
            throw new SubscriptionDomainException('A meaningful remark is required when recording a direct payment.');
        }

        $profile = PlatformBillingProfile::query()
            ->whereKey((string) $paymentInput['platform_billing_profile_id'])
            ->first();
        if ($profile === null || ! $profile->is_active) {
            throw new SubscriptionDomainException('Select an active TruckBill receiving bank account.');
        }

        $amountReceived = DecimalMath::of((string) $paymentInput['amount_received'], 2);
        if (DecimalMath::compare($amountReceived, '0', 2) <= 0) {
            throw new SubscriptionDomainException('Amount received must be positive.');
        }

        $reference = trim((string) ($paymentInput['transaction_reference'] ?? ''));
        if (($modes[$mode]['requires_reference'] ?? false) && $reference === '') {
            throw new SubscriptionDomainException('Transaction reference is required for this payment mode.');
        }

        $chequeNumber = trim((string) ($paymentInput['cheque_number'] ?? ''));
        $chequeCleared = filled($paymentInput['cheque_cleared_on'] ?? null)
            ? CarbonImmutable::parse((string) $paymentInput['cheque_cleared_on'])->toDateString()
            : null;
        if (($modes[$mode]['requires_cheque'] ?? false) && $chequeNumber === '') {
            throw new SubscriptionDomainException('Cheque number is required for cheque payments.');
        }

        $leadId = filled($paymentInput['lead_id'] ?? null) ? (string) $paymentInput['lead_id'] : null;
        if ($leadId !== null) {
            $lead = Lead::query()->whereKey($leadId)->first();
            if ($lead === null) {
                throw new SubscriptionDomainException('CRM lead was not found.');
            }
        }

        if ($reference !== '') {
            $duplicate = DirectPaymentReceipt::query()
                ->where('platform_billing_profile_id', $profile->id)
                ->where('payment_mode', $mode)
                ->where('transaction_reference', $reference)
                ->whereNotIn('verification_status', [
                    DirectPaymentReceipt::STATUS_REJECTED,
                    DirectPaymentReceipt::STATUS_CANCELLED,
                ])
                ->exists();
            if ($duplicate) {
                throw new SubscriptionDomainException('A direct payment with this transaction reference already exists for the selected receiving account.');
            }
        }

        $gateway = new DirectPaymentGateway;
        $auth = app(PaymentGatewayAuthorization::class);
        $auth->assertGatewayAllowed($gateway->name());
        $intents = new PaymentIntentService($gateway, $auth);

        $checkout = $this->purchase->initiateCheckout($actor, $company, $quoteInput, $intents);
        /** @var PaymentIntent $intent */
        $intent = $checkout['intent'];
        $quote = is_array($checkout['quote'] ?? null) ? $checkout['quote'] : [];
        $payable = DecimalMath::of((string) ($quote['total_payable'] ?? $intent->amount), 2);

        $proofId = null;
        if ($proof !== null) {
            $stored = ($this->files ?? app(PrivateFileService::class))->storePlatformEvidence($proof);
            $proofId = $stored->id;
        }

        $activateImmediately = (bool) ($paymentInput['activate_immediately'] ?? false);
        $confirmFunds = (bool) ($paymentInput['confirm_funds_received'] ?? false);

        $chequePending = $mode === 'cheque' && $chequeCleared === null;

        $receipt = $this->tx->run(function () use (
            $intent,
            $company,
            $leadId,
            $profile,
            $mode,
            $paymentInput,
            $amountReceived,
            $reference,
            $chequeNumber,
            $chequeCleared,
            $remark,
            $actor,
            $proofId,
            $payable,
        ): DirectPaymentReceipt {
            $previous = TenantContextHolder::get();
            TenantContextHolder::set(new TenantContext(
                companyId: $company->id,
                branchId: null,
                ownerId: (string) $company->owner_user_id,
                isInternal: true,
            ));

            try {
                $meta = is_array($intent->meta) ? $intent->meta : [];
                $meta['mode'] = 'direct';
                $meta['simulated'] = false;
                $meta['source'] = 'direct_payment';
                $meta['payment_mode'] = $mode;
                $meta['transaction_reference'] = $reference !== '' ? $reference : null;
                $meta['recorded_by_user_id'] = $actor->id;
                $intent->forceFill([
                    'gateway' => 'direct_payment',
                    'meta' => $meta,
                    'status' => 'order_created',
                    'verification_status' => 'unverified',
                ])->save();

                $receipt = DirectPaymentReceipt::query()->create([
                    'id' => (string) Str::uuid(),
                    'payment_intent_id' => $intent->id,
                    'company_id' => $company->id,
                    'lead_id' => $leadId,
                    'platform_billing_profile_id' => $profile->id,
                    'payment_mode' => $mode,
                    'payment_date' => CarbonImmutable::parse((string) $paymentInput['payment_date'])->toDateString(),
                    'amount_received' => $amountReceived,
                    'allocated_amount' => '0.00',
                    'unallocated_amount' => $amountReceived,
                    'transaction_reference' => $reference !== '' ? $reference : null,
                    'cheque_number' => $chequeNumber !== '' ? $chequeNumber : null,
                    'cheque_cleared_on' => $chequeCleared,
                    'payer_name' => filled($paymentInput['payer_name'] ?? null) ? trim((string) $paymentInput['payer_name']) : null,
                    'proof_stored_file_id' => $proofId,
                    'remark' => $remark,
                    'verification_status' => DirectPaymentReceipt::STATUS_PENDING_VERIFICATION,
                    'recorded_by_user_id' => $actor->id,
                    'meta' => [
                        'quoted_payable' => $payable,
                        'purpose' => $intent->purpose,
                    ],
                ]);

                $this->audit->write(
                    action: AuditAction::Created,
                    subjectType: 'direct_payment_receipt',
                    subjectId: $receipt->id,
                    remark: 'Direct subscription payment recorded',
                    before: null,
                    after: $receipt->toArray(),
                );

                return $receipt;
            } finally {
                if ($previous !== null) {
                    TenantContextHolder::set($previous);
                } else {
                    TenantContextHolder::clear();
                }
            }
        });

        $activated = false;
        if ($activateImmediately) {
            if (! $confirmFunds) {
                throw new SubscriptionDomainException('Confirm that funds were received before verifying and activating.');
            }
            if ($chequePending) {
                throw new SubscriptionDomainException('Cheque payments cannot activate a subscription until clearance is confirmed.');
            }
            $result = $this->verifyAndActivate($actor, $receipt->fresh() ?? $receipt, confirmFundsReceived: true);
            $receipt = $result['receipt'];
            $activated = $result['activated'];
        }

        return [
            'receipt' => $receipt,
            'intent' => $intent->fresh() ?? $intent,
            'activated' => $activated,
        ];
    }

    /**
     * @return array{receipt: DirectPaymentReceipt, intent: PaymentIntent, activated: bool}
     */
    public function verifyAndActivate(
        User $actor,
        DirectPaymentReceipt $receipt,
        bool $confirmFundsReceived = true,
    ): array {
        if (! $actor->isInternal() && ! $actor->isSuperAdmin()) {
            throw new SubscriptionDomainException('Only Internal Team members may verify direct subscription payments.');
        }
        if (! $confirmFundsReceived) {
            throw new SubscriptionDomainException('Explicit funds-received confirmation is required.');
        }

        return $this->tx->run(function () use ($actor, $receipt): array {
            /** @var DirectPaymentReceipt $locked */
            $locked = DirectPaymentReceipt::query()->whereKey($receipt->id)->lockForUpdate()->firstOrFail();
            $previous = TenantContextHolder::get();
            TenantContextHolder::set(new TenantContext(
                companyId: $locked->company_id,
                branchId: null,
                ownerId: (string) (Company::query()->whereKey($locked->company_id)->value('owner_user_id') ?? ''),
                isInternal: true,
            ));

            try {
                if (in_array($locked->verification_status, [
                    DirectPaymentReceipt::STATUS_APPLIED,
                    DirectPaymentReceipt::STATUS_REJECTED,
                    DirectPaymentReceipt::STATUS_CANCELLED,
                ], true)) {
                    throw new SubscriptionDomainException('This direct payment can no longer be verified.');
                }

                if ($locked->payment_mode === 'cheque' && $locked->cheque_cleared_on === null) {
                    throw new SubscriptionDomainException('Confirm cheque clearance before verifying and activating.');
                }

                /** @var PaymentIntent $intent */
                $intent = PaymentIntent::query()->whereKey($locked->payment_intent_id)->lockForUpdate()->firstOrFail();
                if ($intent->gateway !== 'direct_payment') {
                    throw new SubscriptionDomainException('Payment intent is not a direct payment.');
                }
                if ($intent->status === 'paid' && $intent->verification_status === 'verified') {
                    return [
                        'receipt' => $locked->fresh() ?? $locked,
                        'intent' => $intent,
                        'activated' => $locked->verification_status === DirectPaymentReceipt::STATUS_APPLIED,
                    ];
                }

                $payable = DecimalMath::of((string) $intent->amount, 2);
                $received = DecimalMath::of((string) $locked->amount_received, 2);
                $cmp = DecimalMath::compare($received, $payable, 2);

                if ($cmp < 0) {
                    $locked->forceFill([
                        'verification_status' => DirectPaymentReceipt::STATUS_VERIFIED,
                        'verified_by_user_id' => $actor->id,
                        'verified_at' => now(),
                        'allocated_amount' => '0.00',
                        'unallocated_amount' => $received,
                        'meta' => array_merge(is_array($locked->meta) ? $locked->meta : [], [
                            'underpayment' => true,
                            'outstanding' => DecimalMath::sub($payable, $received, 2),
                        ]),
                    ])->save();

                    $this->audit->write(
                        action: AuditAction::Updated,
                        subjectType: 'direct_payment_receipt',
                        subjectId: $locked->id,
                        remark: 'Direct payment verified underpaid — subscription not activated',
                        before: null,
                        after: $locked->fresh()?->toArray(),
                    );

                    return [
                        'receipt' => $locked->fresh() ?? $locked,
                        'intent' => $intent,
                        'activated' => false,
                    ];
                }

                $allocated = $payable;
                $unallocated = $cmp > 0
                    ? DecimalMath::sub($received, $payable, 2)
                    : '0.00';

                $intent->forceFill([
                    'status' => 'paid',
                    'verification_status' => 'verified',
                    'gateway_payment_id' => $intent->gateway_payment_id
                        ?? 'pay_direct_'.strtolower(str_replace('-', '', (string) Str::uuid())),
                ])->save();

                $this->processor->fulfillPaidIntent($intent->fresh() ?? $intent, 'direct:'.$locked->id);

                $locked->forceFill([
                    'verification_status' => DirectPaymentReceipt::STATUS_APPLIED,
                    'verified_by_user_id' => $actor->id,
                    'verified_at' => now(),
                    'applied_at' => now(),
                    'allocated_amount' => $allocated,
                    'unallocated_amount' => $unallocated,
                    'meta' => array_merge(is_array($locked->meta) ? $locked->meta : [], [
                        'excess' => $cmp > 0,
                        'unapplied_balance' => $unallocated,
                    ]),
                ])->save();

                $company = Company::query()->with('owner')->whereKey($locked->company_id)->first();
                $owner = $company?->owner;
                if ($company !== null && $owner instanceof User) {
                    ($this->leadLifecycle ?? app(LeadLifecycleService::class))
                        ->syncSubscriptionActivated($owner, $company);
                }

                $this->audit->write(
                    action: AuditAction::Updated,
                    subjectType: 'direct_payment_receipt',
                    subjectId: $locked->id,
                    remark: 'Direct payment verified and subscription activated',
                    before: null,
                    after: $locked->fresh()?->toArray(),
                );

                return [
                    'receipt' => $locked->fresh() ?? $locked,
                    'intent' => $intent->fresh() ?? $intent,
                    'activated' => true,
                ];
            } finally {
                if ($previous !== null) {
                    TenantContextHolder::set($previous);
                } else {
                    TenantContextHolder::clear();
                }
            }
        });
    }

    public function reject(User $actor, DirectPaymentReceipt $receipt, string $reason): DirectPaymentReceipt
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new SubscriptionDomainException('A rejection reason is required.');
        }

        return $this->tx->run(function () use ($actor, $receipt, $reason): DirectPaymentReceipt {
            /** @var DirectPaymentReceipt $locked */
            $locked = DirectPaymentReceipt::query()->whereKey($receipt->id)->lockForUpdate()->firstOrFail();
            $previous = TenantContextHolder::get();
            TenantContextHolder::set(new TenantContext(
                companyId: $locked->company_id,
                branchId: null,
                ownerId: (string) (Company::query()->whereKey($locked->company_id)->value('owner_user_id') ?? ''),
                isInternal: true,
            ));

            try {
                if (in_array($locked->verification_status, [
                    DirectPaymentReceipt::STATUS_APPLIED,
                    DirectPaymentReceipt::STATUS_CANCELLED,
                ], true)) {
                    throw new SubscriptionDomainException('Applied or cancelled payments cannot be rejected.');
                }

                $locked->forceFill([
                    'verification_status' => DirectPaymentReceipt::STATUS_REJECTED,
                    'rejection_reason' => $reason,
                    'verified_by_user_id' => $actor->id,
                    'verified_at' => now(),
                ])->save();

                PaymentIntent::query()->whereKey($locked->payment_intent_id)->update([
                    'status' => 'cancelled',
                    'verification_status' => 'rejected',
                ]);

                $this->audit->write(
                    action: AuditAction::Updated,
                    subjectType: 'direct_payment_receipt',
                    subjectId: $locked->id,
                    remark: 'Direct payment rejected: '.$reason,
                    before: null,
                    after: $locked->fresh()?->toArray(),
                );

                return $locked->fresh() ?? $locked;
            } finally {
                if ($previous !== null) {
                    TenantContextHolder::set($previous);
                } else {
                    TenantContextHolder::clear();
                }
            }
        });
    }
}
