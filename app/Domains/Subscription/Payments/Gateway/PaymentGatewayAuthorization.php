<?php

namespace App\Domains\Subscription\Payments\Gateway;

use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use Illuminate\Contracts\Foundation\Application;

/**
 * PO-P3-PAY-TEST: Razorpay Test Mode via official SDK.
 * PO-P3-PAY-PROD remains Pending — production Razorpay and fake fallback are blocked.
 */
final class PaymentGatewayAuthorization
{
    public function __construct(
        private readonly Application $app,
    ) {}

    public function keyId(): string
    {
        return trim((string) config('subscription.payments.razorpay.key_id', ''));
    }

    public function keySecret(): string
    {
        return trim((string) config('subscription.payments.razorpay.key_secret', ''));
    }

    public function webhookSecret(): string
    {
        return trim((string) config('subscription.payments.razorpay.webhook_secret', ''));
    }

    public function hasCompleteCredentials(): bool
    {
        return $this->keyId() !== ''
            && $this->keySecret() !== ''
            && $this->webhookSecret() !== '';
    }

    public function isLiveKeyId(): bool
    {
        return str_starts_with($this->keyId(), 'rzp_live_');
    }

    public function isTestKeyId(): bool
    {
        return str_starts_with($this->keyId(), 'rzp_test_');
    }

    public function isFakeGatewayAllowed(): bool
    {
        if ($this->app->isProduction()) {
            return false;
        }

        if ($this->app->environment('testing')) {
            return true;
        }

        if ($this->app->environment('local')) {
            return (bool) config('subscription.payments.allow_fake_gateway', false);
        }

        return false;
    }

    /**
     * True when non-production APP_ENV has complete rzp_test_* credentials.
     */
    public function isRazorpayTestModeAvailable(): bool
    {
        if ($this->app->isProduction()) {
            return false;
        }

        if (! $this->hasCompleteCredentials()) {
            return false;
        }

        if ($this->isLiveKeyId()) {
            return false;
        }

        return $this->isTestKeyId();
    }

    public function isLiveProductionAuthorized(): bool
    {
        // PO-P3-PAY-PROD remains Pending; never enable live charges implicitly from env alone.
        return false;
    }

    public function isOnlineCheckoutAvailable(): bool
    {
        return in_array($this->selectedGateway(), ['fake', 'razorpay_test'], true);
    }

    public function isWebhookEndpointEnabled(): bool
    {
        if ($this->app->isProduction()) {
            return false;
        }

        return $this->isRazorpayTestModeAvailable();
    }

    public function unavailableReason(): string
    {
        if ($this->app->isProduction()) {
            return 'Online subscription payments are currently unavailable in production. Contact support for verified invoice activation.';
        }

        return 'Online subscription checkout is not configured for this environment. Configure Razorpay Test Mode credentials or contact support.';
    }

    public function selectedGateway(): string
    {
        if ($this->app->isProduction()) {
            return 'disabled';
        }

        if ($this->app->environment('testing')) {
            return 'fake';
        }

        if ($this->isRazorpayTestModeAvailable()) {
            return 'razorpay_test';
        }

        if ($this->isFakeGatewayAllowed()) {
            return 'fake';
        }

        return 'disabled';
    }

    public function assertGatewayAllowed(string $gatewayName): void
    {
        if ($gatewayName === 'direct_payment') {
            // Offline bank-transfer receipts verified by Internal Team — allowed in all environments
            // including production without enabling FakePaymentGateway or Razorpay.
            return;
        }

        if ($gatewayName === 'fake') {
            if (! $this->isFakeGatewayAllowed()) {
                throw new SubscriptionDomainException(
                    'Simulated fake payment gateway is not allowed in the current environment.'
                );
            }

            return;
        }

        if ($gatewayName === 'disabled') {
            throw new SubscriptionDomainException($this->unavailableReason());
        }

        if ($gatewayName === 'razorpay_live') {
            throw new SubscriptionDomainException(
                'Production Razorpay (PO-P3-PAY-PROD) is not authorized.'
            );
        }

        if ($gatewayName !== 'razorpay_test') {
            throw new SubscriptionDomainException('Unsupported payment gateway: '.$gatewayName);
        }

        if ($this->app->isProduction()) {
            throw new SubscriptionDomainException(
                'Razorpay payments are disabled in the production application environment until PO-P3-PAY-PROD.'
            );
        }

        if (! $this->hasCompleteCredentials()) {
            throw new SubscriptionDomainException(
                'Razorpay Test Mode credentials are incomplete (RAZORPAY_KEY_ID, RAZORPAY_KEY_SECRET, RAZORPAY_WEBHOOK_SECRET).'
            );
        }

        if ($this->isLiveKeyId()) {
            throw new SubscriptionDomainException('Live Razorpay key id is not permitted (PO-P3-PAY-PROD Pending).');
        }

        if (! $this->isTestKeyId()) {
            throw new SubscriptionDomainException('Razorpay Key ID must start with rzp_test_ for Test Mode.');
        }
    }

    public function resolveBindingClass(): string
    {
        return match ($this->selectedGateway()) {
            'fake' => FakePaymentGateway::class,
            'razorpay_test' => RazorpayTestPaymentGateway::class,
            default => DisabledPaymentGateway::class,
        };
    }
}
