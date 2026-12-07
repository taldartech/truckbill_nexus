<?php

namespace App\Domains\Subscription\Payments;

use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Payments\Gateway\PaymentGateway;
use App\Domains\Subscription\Payments\Gateway\PaymentGatewayAuthorization;
use App\Domains\Subscription\Payments\Gateway\RazorpayPaymentGateway;
use App\Domains\Subscription\Payments\Support\RazorpayMoney;
use App\Domains\Subscription\Support\DecimalMath;
use App\Models\Company;
use App\Models\PaymentGatewayEvent;
use App\Models\PaymentIntent;
use App\Models\PaymentReconciliation;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Illuminate\Support\Str;

/**
 * Verifies Owner checkout callbacks independently of webhook delivery.
 */
final class CheckoutVerificationService
{
    public function __construct(
        private readonly PaymentGateway $gateway,
        private readonly PaymentEventProcessor $processor,
        private readonly AuditedTransaction $tx = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly ?PaymentGatewayAuthorization $authorization = null,
    ) {}

    /**
     * @param  array<string, mixed>  $callback
     */
    public function verifyOwnerCallback(User $owner, Company $company, PaymentIntent $intent, array $callback): PaymentIntent
    {
        $auth = $this->authorization ?? app(PaymentGatewayAuthorization::class);
        $auth->assertGatewayAllowed($this->gateway->name());

        if ($intent->company_id !== $company->id) {
            throw new SubscriptionDomainException('Payment intent does not belong to this company.');
        }
        if (! $company->isOwnedBy($owner) && ! $owner->isSuperAdmin()) {
            throw new SubscriptionDomainException('Not authorized to verify this payment.');
        }
        if ($intent->gateway !== $this->gateway->name()) {
            throw new SubscriptionDomainException('Payment intent gateway does not match the active checkout gateway.');
        }

        $orderId = (string) ($callback['razorpay_order_id'] ?? $callback['order_id'] ?? '');
        $paymentId = (string) ($callback['razorpay_payment_id'] ?? $callback['payment_id'] ?? '');
        $signature = (string) ($callback['razorpay_signature'] ?? $callback['signature'] ?? '');

        if ($orderId === '' || $paymentId === '' || $signature === '') {
            throw new SubscriptionDomainException('Checkout verification payload is incomplete.');
        }

        if ($intent->gateway_order_id !== $orderId) {
            throw new SubscriptionDomainException('Checkout order id does not match the stored payment intent.');
        }

        $intentMeta = is_array($intent->meta) ? $intent->meta : [];
        $fingerprint = isset($intentMeta['credential_fingerprint']) && is_string($intentMeta['credential_fingerprint'])
            ? $intentMeta['credential_fingerprint']
            : null;
        $auth->assertCredentialFingerprintMatches($fingerprint);

        $ok = $this->gateway->verifyCheckoutSignature([
            'razorpay_order_id' => $orderId,
            'razorpay_payment_id' => $paymentId,
            'order_id' => $orderId,
            'payment_id' => $paymentId,
        ], $signature);

        if (! $ok) {
            throw new SubscriptionDomainException('Invalid checkout signature.');
        }

        if ($this->gateway instanceof RazorpayPaymentGateway) {
            $this->assertRemoteCapturedPayment($intent, $orderId, $paymentId);
        }

        return $this->tx->run(function () use ($intent, $paymentId, $orderId): PaymentIntent {
            /** @var PaymentIntent $locked */
            $locked = PaymentIntent::query()->whereKey($intent->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === 'paid' && $locked->gateway_payment_id === $paymentId) {
                return $locked;
            }

            if ($locked->status === 'paid' && $locked->gateway_payment_id !== null && $locked->gateway_payment_id !== $paymentId) {
                throw new SubscriptionDomainException('Payment intent was already fulfilled with a different payment id.');
            }

            if (in_array($locked->status, ['cancelled', 'failed', 'quarantined'], true)) {
                throw new SubscriptionDomainException('Payment intent is '.$locked->status.' and cannot be verified.');
            }

            $meta = is_array($locked->meta) ? $locked->meta : [];
            $quote = is_array($meta['quote'] ?? null) ? $meta['quote'] : null;
            if ($quote !== null) {
                if (! empty($quote['company_id']) && (string) $quote['company_id'] !== (string) $locked->company_id) {
                    throw new SubscriptionDomainException('Payment quote company mismatch.');
                }
                if (isset($quote['total_payable']) && DecimalMath::compare((string) $quote['total_payable'], (string) $locked->amount, 2) !== 0) {
                    throw new SubscriptionDomainException('Payment intent amount no longer matches the quoted payable.');
                }
                if (isset($quote['currency']) && strtoupper((string) $quote['currency']) !== strtoupper($locked->currency)) {
                    throw new SubscriptionDomainException('Payment intent currency does not match the quoted currency.');
                }
            }

            $previous = TenantContextHolder::get();
            TenantContextHolder::set(new TenantContext(
                companyId: $locked->company_id,
                branchId: null,
                ownerId: null,
                isInternal: true,
                isOwnerScope: false,
            ));

            try {
                $locked->gateway_payment_id = $paymentId;
                $locked->status = 'paid';
                $locked->verification_status = 'verified';
                $locked->save();

                $this->processor->fulfillPaidIntent($locked, 'checkout:'.$paymentId);
                $this->recordCheckoutEvent($locked, $orderId, $paymentId);

                $this->audit->write(
                    action: AuditAction::Updated,
                    subjectType: 'payment_intent',
                    subjectId: $locked->id,
                    remark: 'Checkout callback verified',
                    before: null,
                    after: $locked->fresh()?->toArray(),
                );

                return $locked->fresh() ?? $locked;
            } finally {
                if ($previous === null) {
                    TenantContextHolder::clear();
                } else {
                    TenantContextHolder::set($previous);
                }
            }
        });
    }

    private function assertRemoteCapturedPayment(PaymentIntent $intent, string $orderId, string $paymentId): void
    {
        /** @var RazorpayPaymentGateway $gateway */
        $gateway = $this->gateway;
        $remote = $gateway->fetchPayment($paymentId);
        $remoteStatus = strtolower((string) ($remote['status'] ?? ''));
        $remoteOrder = (string) ($remote['order_id'] ?? '');

        if ($remoteOrder !== $orderId) {
            throw new SubscriptionDomainException('Remote payment order mismatch.');
        }

        $remoteAmountPaise = (int) ($remote['amount'] ?? -1);
        $expectedPaise = RazorpayMoney::toPaise((string) $intent->amount);
        $remoteCurrency = strtoupper((string) ($remote['currency'] ?? ''));

        if ($remoteAmountPaise !== $expectedPaise || $remoteCurrency !== strtoupper($intent->currency)) {
            PaymentReconciliation::query()->create([
                'id' => (string) Str::uuid(),
                'payment_intent_id' => $intent->id,
                'gateway_event_id' => null,
                'outcome' => 'mismatch',
                'details' => [
                    'source' => 'checkout_verify',
                    'expected_amount' => (string) $intent->amount,
                    'expected_paise' => $expectedPaise,
                    'actual_paise' => $remoteAmountPaise,
                    'expected_currency' => $intent->currency,
                    'actual_currency' => $remoteCurrency,
                    'payment_id' => $paymentId,
                ],
                'created_at' => now(),
            ]);

            throw new SubscriptionDomainException('Remote payment amount or currency does not match the payable.');
        }

        if ($remoteStatus === 'authorized') {
            PaymentReconciliation::query()->create([
                'id' => (string) Str::uuid(),
                'payment_intent_id' => $intent->id,
                'gateway_event_id' => null,
                'outcome' => 'delayed',
                'details' => [
                    'source' => 'checkout_verify',
                    'status' => 'authorized',
                    'payment_id' => $paymentId,
                    'order_id' => $orderId,
                    'note' => 'Authorized but uncaptured — awaiting capture before fulfillment.',
                ],
                'created_at' => now(),
            ]);

            throw new SubscriptionDomainException(
                'Payment is authorized but not captured. Fulfillment waits for capture confirmation.'
            );
        }

        if ($remoteStatus !== 'captured') {
            throw new SubscriptionDomainException('Remote payment is not captured.');
        }

        // Defensive: decimal form must also match stored payable.
        if (DecimalMath::compare(RazorpayMoney::fromPaise($remoteAmountPaise), (string) $intent->amount, 2) !== 0) {
            throw new SubscriptionDomainException('Remote payment amount does not match the payable.');
        }
    }

    private function recordCheckoutEvent(PaymentIntent $intent, string $orderId, string $paymentId): void
    {
        $eventId = 'checkout:'.$paymentId;
        if (PaymentGatewayEvent::query()->where('gateway_event_id', $eventId)->exists()) {
            return;
        }

        PaymentGatewayEvent::query()->create([
            'id' => (string) Str::uuid(),
            'company_id' => $intent->company_id,
            'payment_intent_id' => $intent->id,
            'gateway' => $this->gateway->name(),
            'gateway_event_id' => $eventId,
            'event_type' => 'checkout.verified',
            'processing_status' => 'processed',
            'signature_status' => 'verified',
            'payload' => [
                'event_id' => $eventId,
                'order_id' => $orderId,
                'payment_id' => $paymentId,
                'status' => 'captured',
                'amount' => (string) $intent->amount,
                'currency' => $intent->currency,
            ],
            'received_at' => now(),
            'processed_at' => now(),
        ]);
    }
}
