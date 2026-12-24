<?php

declare(strict_types=1);

namespace App\Domains\Subscription\Billing;

use App\Domains\Crm\LeadLifecycleService;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Payments\DirectSubscriptionPaymentService;
use App\Domains\Subscription\Payments\Gateway\DirectPaymentGateway;
use App\Domains\Subscription\Payments\Gateway\PaymentGatewayAuthorization;
use App\Domains\Subscription\Payments\PaymentEventProcessor;
use App\Domains\Subscription\Payments\PaymentIntentService;
use App\Domains\Subscription\Purchase\SubscriptionPurchaseService;
use App\Domains\Subscription\Support\DecimalMath;
use App\Models\Company;
use App\Models\DirectPaymentReceipt;
use App\Models\PaymentIntent;
use App\Models\PlatformBillingProfile;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPreInvoice;
use App\Models\SubscriptionPreInvoicePayment;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Files\PrivateFileService;
use App\Support\Files\StoredFile;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Records and verifies pre-invoice collections. Partial or unverified funds never activate a subscription.
 */
final class SubscriptionPreInvoicePaymentService
{
    public function __construct(
        private readonly SubscriptionPreInvoiceService $preInvoices = new SubscriptionPreInvoiceService,
        private readonly DirectSubscriptionPaymentService $directPayments = new DirectSubscriptionPaymentService,
        private readonly SubscriptionPurchaseService $purchase = new SubscriptionPurchaseService,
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
        $modes = $this->directPayments->enabledModes();
        $modes['razorpay'] = [
            'label' => 'Razorpay',
            'requires_reference' => true,
            'requires_cheque' => false,
            'enabled' => true,
        ];

        return $modes;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function record(
        User $actor,
        SubscriptionPreInvoice $preInvoice,
        array $input,
        ?UploadedFile $proof = null,
    ): SubscriptionPreInvoicePayment {
        $this->assertInternal($actor);

        return $this->withPlatformTenant(fn (): SubscriptionPreInvoicePayment => $this->tx->run(function () use ($actor, $preInvoice, $input, $proof): SubscriptionPreInvoicePayment {
            /** @var SubscriptionPreInvoice $locked */
            $locked = SubscriptionPreInvoice::query()->whereKey($preInvoice->id)->lockForUpdate()->firstOrFail();
            $this->assertCollectable($locked);

            $modes = $this->enabledModes();
            $mode = (string) ($input['payment_mode'] ?? '');
            if ($mode === '' || ! isset($modes[$mode])) {
                throw new SubscriptionDomainException('Selected payment mode is not enabled.');
            }

            $amount = DecimalMath::of((string) ($input['amount'] ?? '0'), 2);
            if (DecimalMath::compare($amount, '0', 2) <= 0) {
                throw new SubscriptionDomainException('Amount received must be greater than zero.');
            }
            $pendingAndVerified = $this->unrejectedTotal($locked);
            $remaining = DecimalMath::sub((string) $locked->total_amount, $pendingAndVerified, 2);
            if (DecimalMath::compare($amount, $remaining, 2) > 0) {
                throw new SubscriptionDomainException('Amount received cannot exceed the remaining pre-invoice balance.');
            }

            $profile = PlatformBillingProfile::query()
                ->whereKey((string) ($input['platform_billing_profile_id'] ?? $locked->platform_billing_profile_id))
                ->first();
            if ($profile === null || ! $profile->is_active) {
                throw new SubscriptionDomainException('Select an active TruckBill receiving bank account.');
            }

            $paymentDate = $this->businessDate((string) ($input['payment_date'] ?? ''), 'Payment date');
            $reference = trim((string) ($input['transaction_reference'] ?? ''));
            if ($modes[$mode]['requires_reference'] && $reference === '') {
                throw new SubscriptionDomainException('Transaction reference is required for this payment mode.');
            }
            $chequeNumber = trim((string) ($input['cheque_number'] ?? ''));
            if ($modes[$mode]['requires_cheque'] && $chequeNumber === '') {
                throw new SubscriptionDomainException('Cheque number is required for cheque payments.');
            }
            $chequeCleared = filled($input['cheque_cleared_on'] ?? null)
                ? $this->businessDate((string) $input['cheque_cleared_on'], 'Cheque clearance date')->toDateString()
                : null;

            if ($reference !== '') {
                $this->assertUniqueReference($profile->id, $mode, $reference);
            }

            $proofId = null;
            if ($proof !== null) {
                $stored = $this->withPlatformTenant(
                    fn (): StoredFile => ($this->files ?? app(PrivateFileService::class))->storePlatformEvidence($proof),
                );
                $proofId = $stored->id;
            }

            $payment = SubscriptionPreInvoicePayment::query()->create([
                'id' => (string) Str::uuid(),
                'pre_invoice_id' => $locked->id,
                'payment_mode' => $mode,
                'payment_date' => $paymentDate->toDateString(),
                'amount' => $amount,
                'platform_billing_profile_id' => $profile->id,
                'transaction_reference' => $reference !== '' ? $reference : null,
                'cheque_number' => $chequeNumber !== '' ? $chequeNumber : null,
                'cheque_cleared_on' => $chequeCleared,
                'proof_stored_file_id' => $proofId,
                'remarks' => filled($input['remarks'] ?? null) ? trim((string) $input['remarks']) : null,
                'verification_status' => SubscriptionPreInvoicePayment::STATUS_PENDING_VERIFICATION,
                'recorded_by_user_id' => $actor->id,
            ]);

            $this->audit->write(
                action: AuditAction::Created,
                subjectType: 'subscription_pre_invoice_payment',
                subjectId: $payment->id,
                remark: 'Pre-invoice payment recorded pending verification',
                before: null,
                after: $payment->toArray(),
            );

            return $payment;
        }));
    }

    public function verify(
        User $actor,
        SubscriptionPreInvoicePayment $payment,
        bool $confirmFundsReceived,
        ?string $chequeClearedOn = null,
        ?string $subscriptionStartDate = null,
        ?string $activationRemark = null,
    ): SubscriptionPreInvoice {
        $this->assertInternal($actor);
        if (! $confirmFundsReceived) {
            throw new SubscriptionDomainException('Explicit funds-received confirmation is required.');
        }

        $preInvoice = $this->withPlatformTenant(fn (): SubscriptionPreInvoice => $this->tx->run(function () use ($actor, $payment, $chequeClearedOn): SubscriptionPreInvoice {
            /** @var SubscriptionPreInvoicePayment $lockedPayment */
            $lockedPayment = SubscriptionPreInvoicePayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            /** @var SubscriptionPreInvoice $locked */
            $locked = SubscriptionPreInvoice::query()->whereKey($lockedPayment->pre_invoice_id)->lockForUpdate()->firstOrFail();
            $this->assertCollectable($locked);

            if ($lockedPayment->verification_status === SubscriptionPreInvoicePayment::STATUS_VERIFIED) {
                return $this->refreshBalances($locked);
            }
            if (in_array($lockedPayment->verification_status, [
                SubscriptionPreInvoicePayment::STATUS_REJECTED,
                SubscriptionPreInvoicePayment::STATUS_CANCELLED,
            ], true)) {
                throw new SubscriptionDomainException('This payment can no longer be verified.');
            }

            if ($lockedPayment->payment_mode === 'cheque') {
                $cleared = $chequeClearedOn ?: $lockedPayment->cheque_cleared_on?->toDateString();
                if ($cleared === null || $cleared === '') {
                    throw new SubscriptionDomainException('Confirm cheque clearance before treating the payment as verified funds.');
                }
                $lockedPayment->forceFill([
                    'cheque_cleared_on' => $this->businessDate($cleared, 'Cheque clearance date')->toDateString(),
                ]);
            }

            $lockedPayment->forceFill([
                'verification_status' => SubscriptionPreInvoicePayment::STATUS_VERIFIED,
                'verified_by_user_id' => $actor->id,
                'verified_at' => now(),
            ])->save();

            $this->audit->write(
                action: AuditAction::Updated,
                subjectType: 'subscription_pre_invoice_payment',
                subjectId: $lockedPayment->id,
                remark: 'Pre-invoice payment verified',
                before: null,
                after: $lockedPayment->fresh()?->toArray(),
            );

            return $this->refreshBalances($locked);
        }));

        return $this->activateIfReady($actor, $preInvoice, $subscriptionStartDate, $activationRemark);
    }

    public function reject(User $actor, SubscriptionPreInvoicePayment $payment, string $reason): SubscriptionPreInvoice
    {
        $this->assertInternal($actor);
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new SubscriptionDomainException('A rejection reason is required.');
        }

        return $this->withPlatformTenant(fn (): SubscriptionPreInvoice => $this->tx->run(function () use ($actor, $payment, $reason): SubscriptionPreInvoice {
            /** @var SubscriptionPreInvoicePayment $lockedPayment */
            $lockedPayment = SubscriptionPreInvoicePayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            /** @var SubscriptionPreInvoice $locked */
            $locked = SubscriptionPreInvoice::query()->whereKey($lockedPayment->pre_invoice_id)->lockForUpdate()->firstOrFail();

            if ($lockedPayment->verification_status === SubscriptionPreInvoicePayment::STATUS_VERIFIED && $locked->isActivated()) {
                throw new SubscriptionDomainException('Verified payments on an activated pre-invoice cannot be rejected.');
            }
            if (in_array($lockedPayment->verification_status, [
                SubscriptionPreInvoicePayment::STATUS_REJECTED,
                SubscriptionPreInvoicePayment::STATUS_CANCELLED,
            ], true)) {
                throw new SubscriptionDomainException('This payment has already been rejected.');
            }

            $lockedPayment->forceFill([
                'verification_status' => SubscriptionPreInvoicePayment::STATUS_REJECTED,
                'rejection_reason' => $reason,
                'verified_by_user_id' => $actor->id,
                'verified_at' => now(),
            ])->save();

            $this->audit->write(
                action: AuditAction::Updated,
                subjectType: 'subscription_pre_invoice_payment',
                subjectId: $lockedPayment->id,
                remark: 'Pre-invoice payment rejected: '.$reason,
                before: null,
                after: $lockedPayment->fresh()?->toArray(),
            );

            return $this->refreshBalances($locked);
        }));
    }

    public function activateIfReady(
        User $actor,
        SubscriptionPreInvoice $preInvoice,
        ?string $subscriptionStartDate = null,
        ?string $activationRemark = null,
    ): SubscriptionPreInvoice {
        $this->assertInternal($actor);

        return $this->withPlatformTenant(fn (): SubscriptionPreInvoice => $this->tx->run(function () use ($actor, $preInvoice, $subscriptionStartDate, $activationRemark): SubscriptionPreInvoice {
            /** @var SubscriptionPreInvoice $locked */
            $locked = SubscriptionPreInvoice::query()->whereKey($preInvoice->id)->lockForUpdate()->firstOrFail();
            $locked = $this->refreshBalances($locked);

            if ($locked->isActivated()) {
                return $locked;
            }
            if ($locked->status !== SubscriptionPreInvoice::STATUS_PAID) {
                return $locked;
            }

            $company = $this->resolveCompany($locked);
            if ($company === null) {
                return $locked;
            }
            if ($locked->company_id !== $company->id) {
                $locked->forceFill(['company_id' => $company->id])->save();
            }

            $completingPayment = SubscriptionPreInvoicePayment::query()
                ->where('pre_invoice_id', $locked->id)
                ->where('verification_status', SubscriptionPreInvoicePayment::STATUS_VERIFIED)
                ->orderByDesc('payment_date')
                ->orderByDesc('verified_at')
                ->first();
            if ($completingPayment === null) {
                return $locked;
            }

            $today = CarbonImmutable::now('Asia/Kolkata')->startOfDay();
            $paymentDate = CarbonImmutable::parse($completingPayment->payment_date->toDateString(), 'Asia/Kolkata')->startOfDay();
            $startDate = filled($subscriptionStartDate)
                ? $this->businessDate((string) $subscriptionStartDate, 'Subscription start date')
                : $paymentDate;
            if ($startDate->greaterThan($today)) {
                throw new SubscriptionDomainException('Subscription start date cannot be in the future.');
            }
            $remark = trim((string) $activationRemark);
            if ($startDate->lt($today) && mb_strlen($remark) < 5) {
                throw new SubscriptionDomainException('A remark is required for authorized backdated subscription activation.');
            }

            $quoteInput = [
                ...(array) $locked->quote_input,
                'as_of_date' => $startDate->toDateString(),
                'historical_as_of' => $startDate->lt($today),
                'skip_quote_persist' => true,
            ];
            $liveQuote = $this->purchase->quote($company, $quoteInput);
            $adjustedLive = $this->preInvoices->applyAuthorizedDiscount(
                $liveQuote,
                ['authorized_discount_amount' => $locked->authorized_discount_amount],
                $company,
                $locked->state_id,
            );
            $snapshot = is_array($locked->pricing_snapshot) ? $locked->pricing_snapshot : [];
            if (($adjustedLive['mode'] ?? 'initial') !== 'initial' && $startDate->lt($today) && $startDate->toDateString() !== $paymentDate->toDateString()) {
                throw new SubscriptionDomainException('Backdated subscription start dates apply to a new subscription period. Renewals and upgrades keep the existing contract dates.');
            }

            $gateway = new DirectPaymentGateway;
            $auth = app(PaymentGatewayAuthorization::class);
            $auth->assertGatewayAllowed($gateway->name());
            $intents = new PaymentIntentService($gateway, $auth);
            $checkout = $this->purchase->initiateCheckout($actor, $company, $quoteInput, $intents);
            /** @var PaymentIntent $intent */
            $intent = $checkout['intent'];
            $activationQuote = $this->activationQuoteFromSnapshot($adjustedLive, $snapshot, $locked, $liveQuote);

            $meta = is_array($intent->meta) ? $intent->meta : [];
            $meta['mode'] = 'direct';
            $meta['simulated'] = false;
            $meta['source'] = 'pre_invoice';
            $meta['pre_invoice_id'] = $locked->id;
            $meta['pre_invoice_number'] = $locked->pre_invoice_number;
            $meta['quote'] = $activationQuote;
            $meta['subscription_start_date'] = $startDate->toDateString();
            $meta['invoice_date'] = $paymentDate->toDateString();
            $meta['payment_mode'] = $completingPayment->payment_mode;
            $meta['transaction_reference'] = $completingPayment->transaction_reference;
            $intent->forceFill([
                'amount' => DecimalMath::of((string) $locked->total_amount, 2),
                'gateway' => 'direct_payment',
                'meta' => $meta,
                'status' => 'paid',
                'verification_status' => 'verified',
                'gateway_payment_id' => $intent->gateway_payment_id
                    ?? 'pay_preinv_'.strtolower(str_replace('-', '', (string) Str::uuid())),
            ])->save();

            $this->processor->fulfillPaidIntent($intent->fresh() ?? $intent, 'pre_invoice:'.$locked->id);

            $invoice = SubscriptionInvoice::query()
                ->where('payment_intent_id', $intent->id)
                ->where('document_type', 'tax_invoice')
                ->first();
            if ($invoice === null) {
                throw new SubscriptionDomainException('The final subscription invoice could not be generated for this pre-invoice.');
            }
            $pricing = is_array($invoice->pricing_snapshot) ? $invoice->pricing_snapshot : [];
            $pricing['pre_invoice_id'] = $locked->id;
            $pricing['pre_invoice_number'] = $locked->pre_invoice_number;
            $pricing['verified_payment_ids'] = SubscriptionPreInvoicePayment::query()
                ->where('pre_invoice_id', $locked->id)
                ->where('verification_status', SubscriptionPreInvoicePayment::STATUS_VERIFIED)
                ->pluck('id')
                ->all();
            $invoice->forceFill([
                'pricing_snapshot' => $pricing,
                'payment_reference' => $locked->pre_invoice_number,
            ])->save();

            $subscriptionId = $intent->fresh()?->company_subscription_id;
            $locked->forceFill([
                'company_id' => $company->id,
                'company_subscription_id' => $subscriptionId,
                'payment_intent_id' => $intent->id,
                'final_invoice_id' => $invoice->id,
                'activated_at' => now(),
                'updated_by_user_id' => $actor->id,
            ])->save();

            $owner = $company->owner;
            if ($owner instanceof User) {
                ($this->leadLifecycle ?? app(LeadLifecycleService::class))
                    ->syncSubscriptionActivated($owner, $company);
            }

            $this->audit->write(
                action: AuditAction::Updated,
                subjectType: 'subscription_pre_invoice',
                subjectId: $locked->id,
                remark: $startDate->lt($today)
                    ? 'Subscription activated from verified pre-invoice payment: '.$remark
                    : 'Subscription activated after full verified pre-invoice payment',
                before: null,
                after: $locked->fresh()?->toArray(),
            );

            return $locked->fresh() ?? $locked;
        }));
    }

    public function downloadProof(SubscriptionPreInvoicePayment $payment): StreamedResponse
    {
        if ($payment->proof_stored_file_id === null) {
            abort(404);
        }

        $file = StoredFile::query()->whereKey($payment->proof_stored_file_id)->firstOrFail();

        return $this->withPlatformTenant(
            fn (): StreamedResponse => ($this->files ?? app(PrivateFileService::class))->downloadPlatformFile($file),
        );
    }

    public function refreshBalances(SubscriptionPreInvoice $preInvoice): SubscriptionPreInvoice
    {
        if ($preInvoice->isCancelled() || $preInvoice->isDraft()) {
            return $preInvoice;
        }

        $verified = DecimalMath::of((string) SubscriptionPreInvoicePayment::query()
            ->where('pre_invoice_id', $preInvoice->id)
            ->where('verification_status', SubscriptionPreInvoicePayment::STATUS_VERIFIED)
            ->sum('amount'), 2);
        $total = DecimalMath::of((string) $preInvoice->total_amount, 2);
        $outstanding = DecimalMath::sub($total, $verified, 2);
        if (DecimalMath::compare($outstanding, '0', 2) < 0) {
            $outstanding = '0.00';
        }

        $status = $preInvoice->status;
        if (DecimalMath::compare($verified, '0', 2) <= 0) {
            $status = SubscriptionPreInvoice::STATUS_AWAITING_PAYMENT;
        } elseif (DecimalMath::compare($verified, $total, 2) < 0) {
            $status = SubscriptionPreInvoice::STATUS_PARTIALLY_PAID;
        } else {
            $status = SubscriptionPreInvoice::STATUS_PAID;
        }

        $preInvoice->forceFill([
            'received_amount' => $verified,
            'outstanding_amount' => $outstanding,
            'status' => $status,
            'paid_at' => $status === SubscriptionPreInvoice::STATUS_PAID ? ($preInvoice->paid_at ?? now()) : null,
        ])->save();

        return $preInvoice->fresh() ?? $preInvoice;
    }

    private function unrejectedTotal(SubscriptionPreInvoice $preInvoice): string
    {
        return DecimalMath::of((string) SubscriptionPreInvoicePayment::query()
            ->where('pre_invoice_id', $preInvoice->id)
            ->whereNotIn('verification_status', [
                SubscriptionPreInvoicePayment::STATUS_REJECTED,
                SubscriptionPreInvoicePayment::STATUS_CANCELLED,
            ])
            ->sum('amount'), 2);
    }

    private function assertCollectable(SubscriptionPreInvoice $preInvoice): void
    {
        if ($preInvoice->isDraft()) {
            throw new SubscriptionDomainException('Finalize the pre-invoice before recording payment.');
        }
        if ($preInvoice->isCancelled()) {
            throw new SubscriptionDomainException('Cancelled pre-invoices cannot receive payments.');
        }
        if ($preInvoice->status === SubscriptionPreInvoice::STATUS_PAID && $preInvoice->isActivated()) {
            throw new SubscriptionDomainException('This pre-invoice is already fully paid.');
        }
        if ($preInvoice->status === SubscriptionPreInvoice::STATUS_PAID) {
            throw new SubscriptionDomainException('This pre-invoice is already fully paid.');
        }
    }

    private function assertUniqueReference(string $profileId, string $mode, string $reference): void
    {
        $preInvoiceDuplicate = SubscriptionPreInvoicePayment::query()
            ->where('platform_billing_profile_id', $profileId)
            ->where('payment_mode', $mode)
            ->where('transaction_reference', $reference)
            ->whereNotIn('verification_status', [
                SubscriptionPreInvoicePayment::STATUS_REJECTED,
                SubscriptionPreInvoicePayment::STATUS_CANCELLED,
            ])
            ->exists();
        $directDuplicate = DirectPaymentReceipt::query()
            ->where('platform_billing_profile_id', $profileId)
            ->where('payment_mode', $mode)
            ->where('transaction_reference', $reference)
            ->whereNotIn('verification_status', [
                DirectPaymentReceipt::STATUS_REJECTED,
                DirectPaymentReceipt::STATUS_CANCELLED,
            ])
            ->exists();
        if ($preInvoiceDuplicate || $directDuplicate) {
            throw new SubscriptionDomainException('A payment with this transaction reference already exists for the selected receiving account.');
        }
    }

    private function resolveCompany(SubscriptionPreInvoice $preInvoice): ?Company
    {
        if ($preInvoice->company_id !== null) {
            return Company::query()->with('owner')->whereKey($preInvoice->company_id)->first();
        }
        $preInvoice->loadMissing('lead');
        $lead = $preInvoice->lead;
        if ($lead !== null && filled($lead->converted_company_id)) {
            return Company::query()->with('owner')->whereKey($lead->converted_company_id)->first();
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $liveQuote
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $rawLiveQuote
     * @return array<string, mixed>
     */
    private function activationQuoteFromSnapshot(
        array $liveQuote,
        array $snapshot,
        SubscriptionPreInvoice $locked,
        array $rawLiveQuote,
    ): array {
        $quote = $liveQuote;
        foreach ([
            'line_items',
            'subtotal_amount',
            'discount_amount',
            'authorized_discount_amount',
            'taxable_amount',
            'gst',
            'total_payable',
            'tenure',
        ] as $key) {
            if (array_key_exists($key, $snapshot)) {
                $quote[$key] = $snapshot[$key];
            }
        }
        $quote['service_period_start'] = $rawLiveQuote['service_period_start'] ?? $liveQuote['service_period_start'] ?? null;
        $quote['service_period_end'] = $rawLiveQuote['service_period_end'] ?? $liveQuote['service_period_end'] ?? null;
        $quote['customer_snapshot'] = $locked->customer_snapshot ?? ($liveQuote['customer_snapshot'] ?? null);
        $quote['total_payable'] = DecimalMath::of((string) $locked->total_amount, 2);

        return $quote;
    }

    private function businessDate(string $value, string $label): CarbonImmutable
    {
        $raw = trim($value);
        if ($raw === '' || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
            throw new SubscriptionDomainException($label.' must be a valid YYYY-MM-DD date.');
        }
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $raw, 'Asia/Kolkata');
        if (! $date instanceof CarbonImmutable || $date->toDateString() !== $raw) {
            throw new SubscriptionDomainException($label.' must be a valid YYYY-MM-DD date.');
        }
        $date = $date->startOfDay();
        $today = CarbonImmutable::now('Asia/Kolkata')->startOfDay();
        if ($date->greaterThan($today)) {
            throw new SubscriptionDomainException($label.' cannot be in the future.');
        }

        return $date;
    }

    private function assertInternal(User $actor): void
    {
        if (! $actor->isInternal() && ! $actor->isSuperAdmin()) {
            throw new SubscriptionDomainException('Only Internal Team members may manage pre-invoice payments.');
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withPlatformTenant(callable $callback): mixed
    {
        $previous = TenantContextHolder::get();
        TenantContextHolder::set(new TenantContext(
            companyId: null,
            branchId: null,
            ownerId: null,
            isInternal: true,
            isOwnerScope: false,
        ));

        try {
            return $callback();
        } finally {
            if ($previous === null) {
                TenantContextHolder::clear();
            } else {
                TenantContextHolder::set($previous);
            }
        }
    }
}
