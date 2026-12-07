<?php

namespace App\Domains\Subscription\Payments\Gateway;

use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use Illuminate\Contracts\Foundation\Application;

/**
 * Authorizes genuine payment providers only:
 * - verified Direct Payment (all environments)
 * - live Razorpay when PO-P3-PAY-PROD is authorized and live credentials are configured
 *
 * Application-level FakePaymentGateway and Razorpay Test Mode are removed.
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

    public function isLiveProductionAuthorized(): bool
    {
        // PO-P3-PAY-PROD remains Pending; never enable live charges implicitly from env alone.
        return false;
    }

    public function isOnlineCheckoutAvailable(): bool
    {
        return $this->selectedGateway() === 'razorpay';
    }

    public function isWebhookEndpointEnabled(): bool
    {
        return $this->selectedGateway() === 'razorpay';
    }

    public function unavailableReason(): string
    {
        return 'Online subscription payments are currently unavailable. Contact support to complete payment via verified Direct Payment, or wait until live Razorpay is authorized and configured.';
    }

    public function selectedGateway(): string
    {
        if ($this->isLiveProductionAuthorized()
            && $this->hasCompleteCredentials()
            && $this->isLiveKeyId()
        ) {
            return 'razorpay';
        }

        return 'disabled';
    }

    public function assertGatewayAllowed(string $gatewayName): void
    {
        if ($gatewayName === 'direct_payment') {
            return;
        }

        // Test-scoped harness may be rebound only inside PHPUnit/Pest (never a selectable app provider).
        if ($gatewayName === 'harness') {
            if ($this->app->environment('testing')) {
                return;
            }

            throw new SubscriptionDomainException(
                'Simulated payment gateways are not available outside automated tests. Use verified Direct Payment or authorized live Razorpay.'
            );
        }

        if (in_array($gatewayName, ['fake', 'razorpay_test'], true)) {
            throw new SubscriptionDomainException(
                'Simulated or Razorpay Test Mode gateways have been removed. Use verified Direct Payment or authorized live Razorpay.'
            );
        }

        if ($gatewayName === 'disabled') {
            throw new SubscriptionDomainException($this->unavailableReason());
        }

        if ($gatewayName !== 'razorpay') {
            throw new SubscriptionDomainException('Unsupported payment gateway: '.$gatewayName);
        }

        if (! $this->isLiveProductionAuthorized()) {
            throw new SubscriptionDomainException(
                'Production Razorpay (PO-P3-PAY-PROD) is not authorized.'
            );
        }

        if (! $this->hasCompleteCredentials()) {
            throw new SubscriptionDomainException(
                'Razorpay live credentials are incomplete (RAZORPAY_KEY_ID, RAZORPAY_KEY_SECRET, RAZORPAY_WEBHOOK_SECRET).'
            );
        }

        if ($this->isTestKeyId()) {
            throw new SubscriptionDomainException('Razorpay test keys (rzp_test_*) are not permitted. Use live credentials when authorized.');
        }

        if (! $this->isLiveKeyId()) {
            throw new SubscriptionDomainException('Razorpay Key ID must start with rzp_live_ when live payments are authorized.');
        }
    }

    public function resolveBindingClass(): string
    {
        return match ($this->selectedGateway()) {
            'razorpay' => RazorpayPaymentGateway::class,
            default => DisabledPaymentGateway::class,
        };
    }
}
