<?php

namespace App\Domains\Subscription\Payments;

use App\Domains\Communications\OperationalNotificationBridge;
use App\Domains\Subscription\Billing\SubscriptionInvoiceService;
use App\Domains\Subscription\Catalogue\BillingPeriodService;
use App\Domains\Subscription\Catalogue\SubscriptionPromoCodeService;
use App\Domains\Subscription\Contract\CompanySubscriptionContractService;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Lifecycle\SubscriptionLifecycleService;
use App\Domains\Subscription\Payments\Gateway\PaymentGateway;
use App\Domains\Subscription\Payments\Gateway\PaymentGatewayAuthorization;
use App\Domains\Subscription\Purchase\SubscriptionPurchaseService;
use App\Domains\Subscription\Support\DecimalMath;
use App\Domains\Subscription\Support\SubscriptionClock;
use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\PaymentGatewayEvent;
use App\Models\PaymentIntent;
use App\Models\PaymentReconciliation;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Outbox\OutboxWriter;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use JsonException;
use Throwable;

/**
 * Processes verified webhook raw bodies. Payload is always parsed from the signed bytes.
 */
final class PaymentEventProcessor
{
    public function __construct(
        private readonly PaymentGateway $gateway,
        private readonly SubscriptionLifecycleService $lifecycle = new SubscriptionLifecycleService,
        private readonly AuditedTransaction $tx = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly OutboxWriter $outbox = new OutboxWriter,
        private readonly RazorpayWebhookNormalizer $normalizer = new RazorpayWebhookNormalizer,
        private readonly CompanySubscriptionContractService $contracts = new CompanySubscriptionContractService,
        private readonly SubscriptionInvoiceService $invoices = new SubscriptionInvoiceService,
        private readonly ?PaymentGatewayAuthorization $authorization = null,
    ) {}

    /**
     * Preferred entry: verify signature then parse the same raw body.
     */
    public function processRawWebhook(
        string $rawBody,
        string $signature,
        ?string $deliveryEventId = null,
        ?string $secret = null,
    ): PaymentGatewayEvent {
        $auth = $this->authorization ?? app(PaymentGatewayAuthorization::class);
        $auth->assertGatewayAllowed($this->gateway->name());

        $secret ??= $this->resolveWebhookSecret();

        if (! $this->gateway->verifyWebhookSignature($rawBody, $signature, $secret)) {
            return $this->recordRejected([
                'event_id' => $deliveryEventId ?? 'unknown',
                'event_type' => 'webhook',
            ], 'invalid', 'Invalid webhook signature.');
        }

        try {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new SubscriptionDomainException('Webhook body is not valid JSON.', 0, $e);
        }

        $payload = $this->normalizeDecoded($decoded, $deliveryEventId);

        return $this->processNormalizedPayload($payload);
    }

    /**
     * @param  array<string, mixed>  $payload  Ignored for business data — kept for API compatibility with Batch E tests.
     *
     * @deprecated Prefer processRawWebhook(); $payload is not trusted independently of $rawBody.
     */
    public function processVerifiedEvent(
        string $rawBody,
        string $signature,
        array $payload,
        string $secret,
    ): PaymentGatewayEvent {
        return $this->processRawWebhook($rawBody, $signature, null, $secret);
    }

    /**
     * @param  array<string, mixed>  $decoded
     * @return array<string, mixed>
     */
    private function normalizeDecoded(array $decoded, ?string $deliveryEventId): array
    {
        if (isset($decoded['event']) && isset($decoded['payload'])) {
            return $this->normalizer->normalize($decoded, $deliveryEventId);
        }

        // Fake / domain-shaped events used in CI.
        if ($deliveryEventId !== null && $deliveryEventId !== '') {
            $decoded['event_id'] = $deliveryEventId;
        }

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function processNormalizedPayload(array $payload): PaymentGatewayEvent
    {
        $eventId = (string) ($payload['event_id'] ?? '');
        if ($eventId === '') {
            throw new SubscriptionDomainException('gateway event_id is required.');
        }

        return $this->tx->run(function () use ($payload, $eventId): PaymentGatewayEvent {
            $existing = PaymentGatewayEvent::query()
                ->where('gateway_event_id', $eventId)
                ->where('signature_status', 'verified')
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                $existing->processing_status = 'duplicate';
                $existing->save();

                return $existing;
            }

            $orderId = trim((string) ($payload['order_id'] ?? ''));
            $paymentId = trim((string) ($payload['payment_id'] ?? ''));
            $status = (string) ($payload['status'] ?? '');
            $amount = (string) ($payload['amount'] ?? '');
            $currency = (string) ($payload['currency'] ?? 'INR');

            /** @var PaymentIntent|null $intent */
            $intent = $orderId !== ''
                ? PaymentIntent::query()
                    ->where('gateway_order_id', $orderId)
                    ->lockForUpdate()
                    ->first()
                : null;

            $event = PaymentGatewayEvent::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $intent?->company_id,
                'payment_intent_id' => $intent?->id,
                'gateway' => $this->gateway->name(),
                'gateway_event_id' => $eventId,
                'event_type' => (string) ($payload['event_type'] ?? 'payment'),
                'processing_status' => 'received',
                'signature_status' => 'verified',
                'payload' => $payload,
                'received_at' => now(),
            ]);

            if ($intent === null) {
                return $this->quarantine($event, 'Unknown gateway order.');
            }

            if ($intent->gateway !== $this->gateway->name()) {
                return $this->quarantine($event, 'Payment gateway mismatch for intent.');
            }

            if (in_array($intent->status, ['cancelled', 'quarantined'], true)) {
                return $this->quarantine($event, 'Payment intent is '.$intent->status.' and cannot be fulfilled automatically.');
            }

            $meta = is_array($intent->meta) ? $intent->meta : [];
            $fingerprint = isset($meta['credential_fingerprint']) && is_string($meta['credential_fingerprint'])
                ? $meta['credential_fingerprint']
                : null;
            try {
                $auth = $this->authorization ?? app(PaymentGatewayAuthorization::class);
                $auth->assertCredentialFingerprintMatches($fingerprint);
            } catch (SubscriptionDomainException $e) {
                return $this->quarantine($event, $e->getMessage());
            }

            $quote = is_array($meta['quote'] ?? null) ? $meta['quote'] : null;
            if ($quote !== null) {
                if (! empty($quote['company_id']) && (string) $quote['company_id'] !== (string) $intent->company_id) {
                    return $this->quarantine($event, 'Stored quote company differs from payment intent company.');
                }
                if (isset($quote['total_payable']) && DecimalMath::compare((string) $quote['total_payable'], (string) $intent->amount, 2) !== 0) {
                    return $this->quarantine($event, 'Stored intent amount differs from quoted payable.');
                }
            }

            if (DecimalMath::compare($amount, (string) $intent->amount, 2) !== 0 || strtoupper($currency) !== strtoupper($intent->currency)) {
                $this->reconcile($intent, $event, 'mismatch', [
                    'expected_amount' => (string) $intent->amount,
                    'actual_amount' => $amount,
                    'expected_currency' => $intent->currency,
                    'actual_currency' => $currency,
                ]);

                return $this->quarantine($event, 'Amount/currency mismatch.');
            }

            if ($intent->status === 'paid' && $intent->gateway_payment_id === $paymentId) {
                $event->processing_status = 'duplicate';
                $event->processed_at = now();
                $event->save();

                return $event;
            }

            // Do not downgrade an already-captured payment with a delayed failure event.
            if ($intent->status === 'paid' && $status !== 'captured' && $status !== 'paid') {
                $event->processing_status = 'ignored';
                $event->rejection_reason = 'Delayed non-success event after verified capture.';
                $event->processed_at = now();
                $event->save();

                return $event;
            }

            if ($status !== 'captured' && $status !== 'paid') {
                $intent->status = 'failed';
                $intent->verification_status = 'verified';
                $intent->save();
                $event->processing_status = 'processed';
                $event->processed_at = now();
                $event->save();

                if (in_array($status, ['failed', 'cancelled'], true)) {
                    $company = $intent->company()->first();
                    if ($company instanceof Company) {
                        app(OperationalNotificationBridge::class)->subscriptionPaymentFailed($company, $intent);
                    }
                }

                return $event;
            }

            $previous = TenantContextHolder::get();
            TenantContextHolder::set(new TenantContext(
                companyId: $intent->company_id,
                branchId: null,
                ownerId: null,
                isInternal: true,
                isOwnerScope: false,
            ));

            try {
                $intent->gateway_payment_id = $paymentId !== '' ? $paymentId : $intent->gateway_payment_id;
                $intent->status = 'paid';
                $intent->verification_status = 'verified';
                $intent->save();

                $this->fulfillPaidIntent($intent, $eventId);

                $this->outbox->enqueue('subscription.payment.verified', [
                    'payment_intent_id' => $intent->id,
                    'gateway_event_id' => $eventId,
                    'company_id' => $intent->company_id,
                ]);

                $this->audit->write(
                    action: AuditAction::Updated,
                    subjectType: 'payment_intent',
                    subjectId: $intent->id,
                    remark: 'Verified payment event processed',
                    before: null,
                    after: $intent->fresh()?->toArray(),
                );

                $this->reconcile($intent, $event, 'matched', ['payment_id' => $paymentId]);

                $event->processing_status = 'processed';
                $event->processed_at = now();
                $event->save();

                return $event->fresh() ?? $event;
            } finally {
                if ($previous === null) {
                    TenantContextHolder::clear();
                } else {
                    TenantContextHolder::set($previous);
                }
            }
        });
    }

    public function fulfillPaidIntent(PaymentIntent $intent, string $reference): void
    {
        $purchaseService = app(SubscriptionPurchaseService::class);
        $company = $intent->company()->firstOrFail();

        if ($intent->company_subscription_id !== null) {
            $subscription = CompanySubscription::query()->whereKey($intent->company_subscription_id)->first();
            if ($subscription !== null && $subscription->company_id !== $intent->company_id) {
                throw new SubscriptionDomainException('Subscription contract does not belong to payment company.');
            }
            if ($subscription !== null) {
                if (in_array($subscription->status, ['draft', 'pending_payment'], true)) {
                    $clock = app(SubscriptionClock::class);
                    $paidThrough = CarbonImmutable::parse(
                        $subscription->common_renewal_date?->toDateString() ?? $clock->now()->addYear()->toDateString()
                    );
                    $intentMeta = is_array($intent->meta) ? $intent->meta : [];
                    $startDate = trim((string) ($intentMeta['subscription_start_date'] ?? ''));
                    $today = $clock->now()->toDateString();
                    $activatedAt = $startDate !== '' && $startDate < $today
                        ? CarbonImmutable::parse($startDate, 'Asia/Kolkata')->startOfDay()
                        : null;
                    $this->lifecycle->activateAfterVerifiedPayment(
                        $subscription,
                        $paidThrough,
                        remark: 'Activate from verified payment '.$reference,
                        activatedAt: $activatedAt,
                    );
                    $purchaseService->applyVerifiedPaymentModifications($intent, $subscription->fresh() ?? $subscription);
                } elseif ($subscription->status === 'active' && in_array($intent->purpose, ['upgrade', 'addon_add'], true)) {
                    $purchaseService->applyVerifiedPaymentModifications($intent, $subscription);
                } elseif ($subscription->status === 'active' && $intent->purpose === 'renewal') {
                    $purchaseService->applyVerifiedPaymentModifications($intent, $subscription);
                    $meta = is_array($intent->meta) ? $intent->meta : [];
                    $quote = is_array($meta['quote'] ?? null) ? $meta['quote'] : [];
                    $tenureValue = (string) ($quote['tenure'] ?? $subscription->tenure);
                    $current = $subscription->paid_through_date
                        ? CarbonImmutable::parse($subscription->paid_through_date->toDateString())
                        : CarbonImmutable::parse($subscription->common_renewal_date?->toDateString() ?? app(SubscriptionClock::class)->now()->toDateString());

                    if (filled($quote['service_period_end'] ?? null)) {
                        $newPaidThrough = CarbonImmutable::parse((string) $quote['service_period_end']);
                    } else {
                        $period = app(BillingPeriodService::class)
                            ->resolveOrFail($tenureValue, 'renewal', allowInactiveFallback: true);
                        $newPaidThrough = app(BillingPeriodService::class)
                            ->addPeriodEnd($current->addDay(), $period);
                    }

                    $this->lifecycle->extendAfterVerifiedRenewal(
                        $subscription,
                        $newPaidThrough,
                        remark: 'Renew from verified payment '.$reference,
                    );
                    if ($tenureValue !== '' && $subscription->tenure !== $tenureValue) {
                        $subscription->forceFill(['tenure' => $tenureValue])->save();
                    }
                }
            }
        }

        if (in_array($intent->purpose, ['credit_topup_broker', 'credit_topup_partload'], true)) {
            $ledgerType = $intent->purpose === 'credit_topup_broker' ? 'broker' : 'partload';
            $meta = $intent->meta ?? [];
            $units = (string) ($meta['credit_units'] ?? $intent->amount);
            $ledger = $this->contracts->ensureCreditLedger($company, $ledgerType);
            $this->contracts->appendCreditEntry(
                $ledger,
                $units,
                'grant',
                'Verified '.$intent->purpose,
                'pay:'.$intent->id,
            );
        }

        CompanyCapabilityResolver::invalidate($company);

        $intentMeta = is_array($intent->meta) ? $intent->meta : [];
        if (
            isset($intentMeta['promo_code_id'])
            && is_string($intentMeta['promo_code_id'])
            && $intentMeta['promo_code_id'] !== ''
            && empty($intentMeta['promo_consumed_at'])
        ) {
            (new SubscriptionPromoCodeService)->consumeRedemption($intentMeta['promo_code_id']);
            $intentMeta['promo_consumed_at'] = now()->toIso8601String();
            $intent->forceFill(['meta' => $intentMeta])->save();
        }

        app(OperationalNotificationBridge::class)->subscriptionPaymentConfirmed(
            $company,
            $intent,
            (string) ($intentMeta['transaction_reference'] ?? $intent->gateway_payment_id ?? $intent->gateway_order_id ?? ''),
        );

        $existingInvoiceId = trim((string) ($intentMeta['subscription_invoice_id'] ?? ''));
        if ($existingInvoiceId !== '') {
            return;
        }

        // Queue Pending Approval subscription invoice record without issuing an approved invoice.
        try {
            $this->invoices->createPendingApprovalFromPayment($intent);
        } catch (Throwable $e) {
            Log::warning('subscription.invoice_after_payment_failed', [
                'payment_intent_id' => $intent->id,
                'message' => $e->getMessage(),
            ]);
            PaymentReconciliation::query()->create([
                'id' => (string) Str::uuid(),
                'payment_intent_id' => $intent->id,
                'gateway_event_id' => null,
                'outcome' => 'invoice_pending_error',
                'details' => [
                    'source' => 'fulfill_paid_intent',
                    'message' => $e->getMessage(),
                ],
                'created_at' => now(),
            ]);
        }
    }

    private function resolveWebhookSecret(): string
    {
        if (method_exists($this->gateway, 'webhookSecret')) {
            return (string) $this->gateway->webhookSecret();
        }

        if (method_exists($this->gateway, 'secret')) {
            return (string) $this->gateway->secret();
        }

        throw new SubscriptionDomainException('Webhook secret unavailable for gateway '.$this->gateway->name());
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function recordRejected(array $payload, string $signatureStatus, string $reason): PaymentGatewayEvent
    {
        $claimedId = (string) ($payload['event_id'] ?? '');

        return PaymentGatewayEvent::query()->create([
            'id' => (string) Str::uuid(),
            'company_id' => null,
            'payment_intent_id' => null,
            'gateway' => $this->gateway->name(),
            'gateway_event_id' => 'invalid:'.($claimedId !== '' ? $claimedId : 'unknown').':'.Str::uuid(),
            'event_type' => (string) ($payload['event_type'] ?? 'payment'),
            'processing_status' => 'rejected',
            'signature_status' => $signatureStatus,
            'payload' => $payload,
            'rejection_reason' => $reason,
            'received_at' => now(),
            'processed_at' => now(),
        ]);
    }

    private function quarantine(PaymentGatewayEvent $event, string $reason): PaymentGatewayEvent
    {
        $event->processing_status = 'quarantined';
        $event->rejection_reason = $reason;
        $event->processed_at = now();
        $event->save();

        PaymentReconciliation::query()->create([
            'id' => (string) Str::uuid(),
            'payment_intent_id' => $event->payment_intent_id,
            'gateway_event_id' => $event->id,
            'outcome' => 'unmatched',
            'details' => ['reason' => $reason],
            'created_at' => now(),
        ]);

        return $event;
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function reconcile(PaymentIntent $intent, PaymentGatewayEvent $event, string $outcome, array $details): void
    {
        PaymentReconciliation::query()->create([
            'id' => (string) Str::uuid(),
            'payment_intent_id' => $intent->id,
            'gateway_event_id' => $event->id,
            'outcome' => $outcome,
            'details' => $details,
            'created_at' => now(),
        ]);
    }
}
