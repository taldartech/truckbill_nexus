<?php

namespace App\Domains\Subscription\Payments\Gateway;

use App\Models\PaymentIntent;
use Illuminate\Support\Str;

/**
 * Offline / bank-transfer payment origin for Internal CRM recording.
 * Not Razorpay, not FakePaymentGateway, and not sandbox simulation.
 */
final class DirectPaymentGateway implements PaymentGateway
{
    public function name(): string
    {
        return 'direct_payment';
    }

    public function createOrder(PaymentIntent $intent, array $attributes = []): array
    {
        $orderId = 'order_direct_'.strtolower(str_replace('-', '', (string) Str::uuid()));

        return [
            'order_id' => $orderId,
            'amount' => (string) $intent->amount,
            'currency' => strtoupper($intent->currency),
            'meta' => [
                'simulated' => false,
                'mode' => 'direct',
                'source' => 'direct_payment',
                'payment_intent_id' => $intent->id,
            ],
        ];
    }

    public function verifyCheckoutSignature(array $payload, string $signature): bool
    {
        // Owner checkout signatures are not used for direct payments.
        return false;
    }

    public function verifyWebhookSignature(string $rawBody, string $signature, string $secret): bool
    {
        return false;
    }
}
