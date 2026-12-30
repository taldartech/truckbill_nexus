<?php

declare(strict_types=1);

namespace App\Domains\Subscription\Billing;

use App\Domains\Accounting\Exceptions\AccountingDomainException;
use App\Domains\Accounting\OperationalAccountingPoster;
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
use App\Models\SubscriptionInvoicePayment;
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
 * Records and verifies payments against an existing subscription tax invoice.
 * Partial or unverified funds never activate a subscription.
 */
final class SubscriptionInvoiceCollectionService
{
    public function __construct(
        private readonly DirectSubscriptionPaymentService $directPayments = new DirectSubscriptionPaymentService,
        private readonly SubscriptionPurchaseService $purchase = new SubscriptionPurchaseService,
        private readonly PaymentEventProcessor $processor = new PaymentEventProcessor(
            gateway: new DirectPaymentGateway,
        ),
        private readonly AuditedTransaction $tx = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly ?PrivateFileService $files = null,
        private readonly ?LeadLifecycleService $leadLifecycle = null,
        private readonly ?OperationalAccountingPoster $accounting = null,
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
        SubscriptionInvoice $invoice,
        array $input,
        ?UploadedFile $proof = null,
    ): SubscriptionInvoicePayment {
        $this->assertInternal($actor);

        return $this->withPlatformTenant(fn (): SubscriptionInvoicePayment => $this->tx->run(function () use ($actor, $invoice, $input, $proof): SubscriptionInvoicePayment {
            /** @var SubscriptionInvoice $locked */
            $locked = SubscriptionInvoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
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
            $remaining = DecimalMath::sub((string) $locked->amount, $pendingAndVerified, 2);
            if (DecimalMath::compare($amount, $remaining, 2) > 0) {
                throw new SubscriptionDomainException('Amount received cannot exceed the remaining invoice balance.');
            }

            $profile = PlatformBillingProfile::query()
                ->whereKey((string) ($input['platform_billing_profile_id'] ?? $locked->billing_profile_id))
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

            $payment = SubscriptionInvoicePayment::query()->create([
                'id' => (string) Str::uuid(),
                'subscription_invoice_id' => $locked->id,
                'payment_mode' => $mode,
                'payment_date' => $paymentDate->toDateString(),
                'amount' => $amount,
                'platform_billing_profile_id' => $profile->id,
                'transaction_reference' => $reference !== '' ? $reference : null,
                'cheque_number' => $chequeNumber !== '' ? $chequeNumber : null,
                'cheque_cleared_on' => $chequeCleared,
                'proof_stored_file_id' => $proofId,
                'remarks' => filled($input['remarks'] ?? null) ? trim((string) $input['remarks']) : null,
                'verification_status' => SubscriptionInvoicePayment::STATUS_PENDING_VERIFICATION,
                'recorded_by_user_id' => $actor->id,
            ]);

            $this->audit->write(
                action: AuditAction::Created,
                subjectType: 'subscription_invoice_payment',
                subjectId: $payment->id,
                remark: 'Invoice payment recorded pending verification',
                before: null,
                after: $payment->toArray(),
            );

            return $payment;
        }));
    }

    public function verify(
        User $actor,
        SubscriptionInvoicePayment $payment,
        bool $confirmFundsReceived,
        ?string $chequeClearedOn = null,
    ): SubscriptionInvoice {
        $this->assertInternal($actor);
        if (! $confirmFundsReceived) {
            throw new SubscriptionDomainException('Explicit funds-received confirmation is required.');
        }

        $invoice = $this->withPlatformTenant(fn (): SubscriptionInvoice => $this->tx->run(function () use ($actor, $payment, $chequeClearedOn): SubscriptionInvoice {
            /** @var SubscriptionInvoicePayment $lockedPayment */
            $lockedPayment = SubscriptionInvoicePayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            /** @var SubscriptionInvoice $locked */
            $locked = SubscriptionInvoice::query()->whereKey($lockedPayment->subscription_invoice_id)->lockForUpdate()->firstOrFail();
            $this->assertCollectable($locked);

            if ($lockedPayment->verification_status === SubscriptionInvoicePayment::STATUS_VERIFIED) {
                return $this->refreshBalances($locked);
            }
            if (in_array($lockedPayment->verification_status, [
                SubscriptionInvoicePayment::STATUS_REJECTED,
                SubscriptionInvoicePayment::STATUS_CANCELLED,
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
                'verification_status' => SubscriptionInvoicePayment::STATUS_VERIFIED,
                'verified_by_user_id' => $actor->id,
                'verified_at' => now(),
            ])->save();

            $this->audit->write(
                action: AuditAction::Updated,
                subjectType: 'subscription_invoice_payment',
                subjectId: $lockedPayment->id,
                remark: 'Invoice payment verified',
                before: null,
                after: $lockedPayment->fresh()?->toArray(),
            );

            $freshPayment = $lockedPayment->fresh() ?? $lockedPayment;
            $this->postReceipt($actor, $locked, $freshPayment);

            return $this->refreshBalances($locked);
        }));

        return $this->activateIfReady($actor, $invoice);
    }

    public function reject(User $actor, SubscriptionInvoicePayment $payment, string $reason): SubscriptionInvoice
    {
        $this->assertInternal($actor);
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new SubscriptionDomainException('A rejection reason is required.');
        }

        return $this->withPlatformTenant(fn (): SubscriptionInvoice => $this->tx->run(function () use ($actor, $payment, $reason): SubscriptionInvoice {
            /** @var SubscriptionInvoicePayment $lockedPayment */
            $lockedPayment = SubscriptionInvoicePayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            /** @var SubscriptionInvoice $locked */
            $locked = SubscriptionInvoice::query()->whereKey($lockedPayment->subscription_invoice_id)->lockForUpdate()->firstOrFail();

            if ($lockedPayment->verification_status === SubscriptionInvoicePayment::STATUS_VERIFIED && $locked->isActivated()) {
                throw new SubscriptionDomainException('Verified payments on an activated invoice cannot be rejected.');
            }
            if (in_array($lockedPayment->verification_status, [
                SubscriptionInvoicePayment::STATUS_REJECTED,
                SubscriptionInvoicePayment::STATUS_CANCELLED,
            ], true)) {
                throw new SubscriptionDomainException('This payment has already been rejected.');
            }

            $lockedPayment->forceFill([
                'verification_status' => SubscriptionInvoicePayment::STATUS_REJECTED,
                'rejection_reason' => $reason,
                'verified_by_user_id' => $actor->id,
                'verified_at' => now(),
            ])->save();

            $this->audit->write(
                action: AuditAction::Updated,
                subjectType: 'subscription_invoice_payment',
                subjectId: $lockedPayment->id,
                remark: 'Invoice payment rejected: '.$reason,
                before: null,
                after: $lockedPayment->fresh()?->toArray(),
            );

            return $this->refreshBalances($locked);
        }));
    }

    public function activateIfReady(User $actor, SubscriptionInvoice $invoice): SubscriptionInvoice
    {
        $this->assertInternal($actor);

        return $this->withPlatformTenant(fn (): SubscriptionInvoice => $this->tx->run(function () use ($actor, $invoice): SubscriptionInvoice {
            /** @var SubscriptionInvoice $locked */
            $locked = SubscriptionInvoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $locked = $this->refreshBalances($locked);

            if ($locked->isActivated()) {
                return $locked;
            }
            if (! $locked->isApprovedForCustomer()) {
                return $locked;
            }
            if ($locked->payment_status !== SubscriptionInvoice::PAYMENT_PAID) {
                return $locked;
            }

            $company = $this->resolveCompany($locked);
            if ($company === null) {
                return $locked;
            }
            if ($locked->company_id !== $company->id) {
                $locked->forceFill(['company_id' => $company->id])->save();
            }

            $completingPayment = SubscriptionInvoicePayment::query()
                ->where('subscription_invoice_id', $locked->id)
                ->where('verification_status', SubscriptionInvoicePayment::STATUS_VERIFIED)
                ->orderByDesc('payment_date')
                ->orderByDesc('verified_at')
                ->first();
            if ($completingPayment === null && ! $locked->isInvoiceFirst()) {
                return $locked;
            }

            $today = CarbonImmutable::now('Asia/Kolkata')->startOfDay();
            $periodEnd = $locked->service_period_end !== null
                ? CarbonImmutable::parse($locked->service_period_end->toDateString(), 'Asia/Kolkata')->startOfDay()
                : null;
            if ($periodEnd !== null && $today->greaterThan($periodEnd)) {
                $this->audit->write(
                    action: AuditAction::Updated,
                    subjectType: 'subscription_invoice',
                    subjectId: $locked->id,
                    remark: 'Payment verified after the invoiced subscription period expired; paid access was not granted',
                    before: null,
                    after: $locked->toArray(),
                );

                return $locked->fresh() ?? $locked;
            }

            $startDate = $locked->service_period_start !== null
                ? CarbonImmutable::parse($locked->service_period_start->toDateString(), 'Asia/Kolkata')->startOfDay()
                : ($locked->invoice_date !== null
                    ? CarbonImmutable::parse($locked->invoice_date->toDateString(), 'Asia/Kolkata')->startOfDay()
                    : $today);

            $quoteInput = [
                ...(array) $locked->quote_input,
                'as_of_date' => $startDate->toDateString(),
                'historical_as_of' => $startDate->lt($today),
                'skip_quote_persist' => true,
            ];
            $liveQuote = $this->purchase->quote($company, $quoteInput);
            $snapshot = is_array($locked->pricing_snapshot) ? $locked->pricing_snapshot : [];
            if (($liveQuote['mode'] ?? 'initial') !== ($snapshot['mode'] ?? $liveQuote['mode'] ?? 'initial')
                && in_array((string) ($snapshot['mode'] ?? ''), ['renewal', 'upgrade'], true)
            ) {
                throw new SubscriptionDomainException('The live subscription contract no longer matches this invoice. Correct the invoice through the existing cancellation or credit note workflow.');
            }

            $gateway = new DirectPaymentGateway;
            $auth = app(PaymentGatewayAuthorization::class);
            $auth->assertGatewayAllowed($gateway->name());
            $intents = new PaymentIntentService($gateway, $auth);
            $checkout = $this->purchase->initiateCheckout($actor, $company, $quoteInput, $intents);
            /** @var PaymentIntent $intent */
            $intent = $checkout['intent'];
            $activationQuote = $this->activationQuoteFromSnapshot($liveQuote, $snapshot, $locked);

            $meta = is_array($intent->meta) ? $intent->meta : [];
            $meta['mode'] = 'direct';
            $meta['simulated'] = false;
            $meta['source'] = 'invoice_first';
            $meta['subscription_invoice_id'] = $locked->id;
            $meta['quote'] = $activationQuote;
            $meta['invoice_date'] = $locked->invoice_date?->toDateString() ?? $startDate->toDateString();
            $meta['payment_mode'] = $completingPayment?->payment_mode;
            $meta['transaction_reference'] = $completingPayment?->transaction_reference;
            $intent->forceFill([
                'amount' => DecimalMath::of((string) $locked->amount, 2),
                'gateway' => 'direct_payment',
                'meta' => $meta,
                'status' => 'paid',
                'verification_status' => 'verified',
                'gateway_payment_id' => $intent->gateway_payment_id
                    ?? 'pay_invinv_'.strtolower(str_replace('-', '', (string) Str::uuid())),
            ])->save();

            $this->processor->fulfillPaidIntent($intent->fresh() ?? $intent, 'invoice:'.$locked->id);

            $subscriptionId = $intent->fresh()?->company_subscription_id;
            $locked->forceFill([
                'company_id' => $company->id,
                'company_subscription_id' => $subscriptionId,
                'payment_intent_id' => $intent->id,
                'payment_at' => $completingPayment !== null
                    ? CarbonImmutable::parse($completingPayment->payment_date->toDateString(), 'Asia/Kolkata')->startOfDay()->utc()
                    : now(),
                'payment_reference' => $completingPayment !== null
                    ? ($completingPayment->transaction_reference ?? $locked->invoice_number)
                    : $locked->invoice_number,
                'activated_at' => now(),
            ])->save();

            $owner = $company->owner;
            if ($owner instanceof User) {
                ($this->leadLifecycle ?? app(LeadLifecycleService::class))
                    ->syncSubscriptionActivated($owner, $company);
                $this->postInvoiceAccounting($owner, $locked->fresh() ?? $locked, $company);
            }

            $this->audit->write(
                action: AuditAction::Updated,
                subjectType: 'subscription_invoice',
                subjectId: $locked->id,
                remark: 'Subscription activated after full verified payment against invoice '.($locked->invoice_number ?? $locked->id),
                before: null,
                after: $locked->fresh()?->toArray(),
            );

            return $locked->fresh() ?? $locked;
        }));
    }

    public function downloadProof(SubscriptionInvoicePayment $payment): StreamedResponse
    {
        if ($payment->proof_stored_file_id === null) {
            abort(404);
        }

        $file = StoredFile::query()->whereKey($payment->proof_stored_file_id)->firstOrFail();

        return $this->withPlatformTenant(
            fn (): StreamedResponse => ($this->files ?? app(PrivateFileService::class))->downloadPlatformFile($file),
        );
    }

    public function refreshBalances(SubscriptionInvoice $invoice): SubscriptionInvoice
    {
        if ($invoice->isCancelled()) {
            return $invoice;
        }

        $verified = DecimalMath::of((string) SubscriptionInvoicePayment::query()
            ->where('subscription_invoice_id', $invoice->id)
            ->where('verification_status', SubscriptionInvoicePayment::STATUS_VERIFIED)
            ->sum('amount'), 2);
        $total = DecimalMath::of((string) $invoice->amount, 2);
        $outstanding = DecimalMath::sub($total, $verified, 2);
        if (DecimalMath::compare($outstanding, '0', 2) < 0) {
            $outstanding = '0.00';
        }

        $status = SubscriptionInvoice::PAYMENT_UNPAID;
        if (DecimalMath::compare($verified, '0', 2) <= 0) {
            $status = SubscriptionInvoice::PAYMENT_UNPAID;
        } elseif (DecimalMath::compare($verified, $total, 2) < 0) {
            $status = SubscriptionInvoice::PAYMENT_PARTIALLY_PAID;
        } else {
            $status = SubscriptionInvoice::PAYMENT_PAID;
        }

        $invoice->forceFill([
            'received_amount' => $verified,
            'outstanding_amount' => $outstanding,
            'payment_status' => $status,
        ])->save();

        return $invoice->fresh() ?? $invoice;
    }

    private function postInvoiceAccounting(User $actor, SubscriptionInvoice $invoice, Company $company): void
    {
        if (! $invoice->isApprovedForCustomer()) {
            return;
        }

        try {
            $poster = $this->accounting ?? app(OperationalAccountingPoster::class);
            $poster->postSubscriptionExpenseForCustomer($invoice, $company, $actor);
            $invoice->loadMissing('payments');
            foreach ($invoice->payments as $payment) {
                if ($payment->isVerifiedFunds()) {
                    $poster->postSubscriptionReceiptForCustomer($invoice, $payment, $company, $actor);
                }
            }
        } catch (AccountingDomainException $e) {
            throw new SubscriptionDomainException($e->getMessage());
        }
    }

    private function postReceipt(User $actor, SubscriptionInvoice $invoice, SubscriptionInvoicePayment $payment): void
    {
        if (! $invoice->isApprovedForCustomer() || $invoice->company_id === null) {
            return;
        }

        $company = Company::query()->whereKey($invoice->company_id)->first();
        $owner = $company !== null ? User::query()->whereKey($company->owner_user_id)->first() : null;
        if ($company === null || $owner === null) {
            return;
        }

        try {
            ($this->accounting ?? app(OperationalAccountingPoster::class))
                ->postSubscriptionReceiptForCustomer($invoice, $payment, $company, $owner);
        } catch (AccountingDomainException $e) {
            throw new SubscriptionDomainException($e->getMessage());
        }
    }

    private function unrejectedTotal(SubscriptionInvoice $invoice): string
    {
        return DecimalMath::of((string) SubscriptionInvoicePayment::query()
            ->where('subscription_invoice_id', $invoice->id)
            ->whereNotIn('verification_status', [
                SubscriptionInvoicePayment::STATUS_REJECTED,
                SubscriptionInvoicePayment::STATUS_CANCELLED,
            ])
            ->sum('amount'), 2);
    }

    private function assertCollectable(SubscriptionInvoice $invoice): void
    {
        if ($invoice->document_type !== 'tax_invoice') {
            throw new SubscriptionDomainException('Payments can only be recorded against a tax invoice.');
        }
        if ($invoice->isCancelled()) {
            throw new SubscriptionDomainException('Cancelled invoices cannot receive payments.');
        }
        if ($invoice->payment_status === SubscriptionInvoice::PAYMENT_PAID) {
            throw new SubscriptionDomainException('This invoice is already fully paid.');
        }
        if (! $invoice->isInvoiceFirst() && $invoice->collection_mode !== SubscriptionInvoice::COLLECTION_INVOICE_FIRST) {
            throw new SubscriptionDomainException('Payment-first invoices are collected through the existing verified payment flow.');
        }
    }

    private function assertUniqueReference(string $profileId, string $mode, string $reference): void
    {
        $invoiceDuplicate = SubscriptionInvoicePayment::query()
            ->where('platform_billing_profile_id', $profileId)
            ->where('payment_mode', $mode)
            ->where('transaction_reference', $reference)
            ->whereNotIn('verification_status', [
                SubscriptionInvoicePayment::STATUS_REJECTED,
                SubscriptionInvoicePayment::STATUS_CANCELLED,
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
        if ($invoiceDuplicate || $directDuplicate) {
            throw new SubscriptionDomainException('A payment with this transaction reference already exists for the selected receiving account.');
        }
    }

    private function resolveCompany(SubscriptionInvoice $invoice): ?Company
    {
        if ($invoice->company_id !== null) {
            return Company::query()->with('owner')->whereKey($invoice->company_id)->first();
        }
        $invoice->loadMissing('lead');
        $lead = $invoice->lead;
        if ($lead !== null && filled($lead->converted_company_id)) {
            return Company::query()->with('owner')->whereKey($lead->converted_company_id)->first();
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $liveQuote
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    private function activationQuoteFromSnapshot(
        array $liveQuote,
        array $snapshot,
        SubscriptionInvoice $locked,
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
        $quote['service_period_start'] = $locked->service_period_start?->toDateString()
            ?? ($snapshot['service_period_start'] ?? $liveQuote['service_period_start'] ?? null);
        $quote['service_period_end'] = $locked->service_period_end?->toDateString()
            ?? ($snapshot['service_period_end'] ?? $liveQuote['service_period_end'] ?? null);
        $quote['customer_snapshot'] = $locked->customer_snapshot ?? ($liveQuote['customer_snapshot'] ?? null);
        $quote['total_payable'] = DecimalMath::of((string) $locked->amount, 2);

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
            throw new SubscriptionDomainException('Only Internal Team members may manage invoice payments.');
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
