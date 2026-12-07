<?php

namespace App\Domains\Subscription\Payments\Gateway;

use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Payments\RazorpayCredentialStore;
use Illuminate\Contracts\Foundation\Application;

/**
 * Authorizes genuine payment providers only:
 * - verified Direct Payment (all environments)
 * - Razorpay when Administration enables it and complete credentials are configured
 *
 * Razorpay's own API credentials determine the provider environment.
 * Application code does not classify or reject credentials by rzp_test_/rzp_live_ prefix.
 */
final class PaymentGatewayAuthorization
{
    public function __construct(
        private readonly Application $app,
        private readonly ?RazorpayCredentialStore $credentials = null,
    ) {}

    private function store(): RazorpayCredentialStore
    {
        return $this->credentials ?? $this->app->make(RazorpayCredentialStore::class);
    }

    public function keyId(): string
    {
        return $this->store()->keyId();
    }

    public function keySecret(): string
    {
        return $this->store()->keySecret();
    }

    public function webhookSecret(): string
    {
        return $this->store()->webhookSecret();
    }

    public function isEnabled(): bool
    {
        return $this->store()->isEnabled();
    }

    public function hasCompleteCredentials(): bool
    {
        return $this->store()->hasCompleteCredentials();
    }

    /**
     * Stable fingerprint of the Key ID used when an order was created.
     * Used to refuse verification against unrelated replacement credentials.
     */
    public function credentialFingerprint(): string
    {
        return $this->store()->credentialFingerprint();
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
        if (! $this->isEnabled()) {
            return 'Online subscription payments are currently unavailable. Contact support to complete payment via verified Direct Payment.';
        }

        if (! $this->hasCompleteCredentials()) {
            return 'Online subscription payments are misconfigured. Razorpay credentials are incomplete. Contact support to complete payment via verified Direct Payment.';
        }

        return 'Online subscription payments are currently unavailable. Contact support to complete payment via verified Direct Payment.';
    }

    public function configurationStatus(): string
    {
        if (! $this->isEnabled()) {
            return 'disabled';
        }

        if (! $this->hasCompleteCredentials()) {
            return 'incomplete_credentials';
        }

        return 'ready';
    }

    public function selectedGateway(): string
    {
        if ($this->isEnabled() && $this->hasCompleteCredentials()) {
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
                'Simulated payment gateways are not available outside automated tests. Use verified Direct Payment or configured Razorpay.'
            );
        }

        if (in_array($gatewayName, ['fake', 'razorpay_test'], true)) {
            throw new SubscriptionDomainException(
                'Simulated payment gateways have been removed. Use verified Direct Payment or configured Razorpay.'
            );
        }

        if ($gatewayName === 'disabled') {
            throw new SubscriptionDomainException($this->unavailableReason());
        }

        if ($gatewayName !== 'razorpay') {
            throw new SubscriptionDomainException('Unsupported payment gateway: '.$gatewayName);
        }

        if (! $this->isEnabled()) {
            throw new SubscriptionDomainException(
                'Razorpay is disabled. Enable it in Administration payment gateway settings when credentials are ready.'
            );
        }

        if (! $this->hasCompleteCredentials()) {
            throw new SubscriptionDomainException(
                'Razorpay credentials are incomplete (Key ID, Key Secret, and Webhook Secret are required).'
            );
        }
    }

    public function assertCredentialFingerprintMatches(?string $fingerprint): void
    {
        if ($fingerprint === null || $fingerprint === '') {
            return;
        }

        $current = $this->credentialFingerprint();
        if ($current === '' || ! hash_equals($current, $fingerprint)) {
            throw new SubscriptionDomainException(
                'Payment credentials were rotated after this order was created. The pending payment cannot be verified against the replacement credentials. Create a new checkout order.'
            );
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
