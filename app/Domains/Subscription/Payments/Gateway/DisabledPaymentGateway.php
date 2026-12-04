<?php

namespace App\Domains\Subscription\Payments\Gateway;

use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Models\PaymentIntent;

/**
 * Fail-closed payment gateway bound when online payments are unavailable
 * (e.g., production while PO-P3-PAY-PROD is Pending, or unconfigured staging/local).
 */
final class DisabledPaymentGateway implements PaymentGateway
{
    public function __construct(
        private readonly PaymentGatewayAuthorization $authorization,
    ) {}

    public function name(): string
    {
        return 'disabled';
    }

    public function createOrder(PaymentIntent $intent, array $attributes = []): array
    {
        throw new SubscriptionDomainException($this->authorization->unavailableReason());
    }

    public function verifyCheckoutSignature(array $payload, string $signature): bool
    {
        return false;
    }

    public function verifyWebhookSignature(string $rawBody, string $signature, string $secret): bool
    {
        return false;
    }
}
