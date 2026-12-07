<?php

use App\Domains\Subscription\Payments\CheckoutVerificationService;
use App\Domains\Subscription\Payments\Gateway\PaymentGateway;
use App\Models\Company;
use App\Models\PaymentIntent;
use App\Models\User;
use Illuminate\Support\Str;
use Tests\Support\Payments\HarnessPaymentGateway;

/**
 * Rebind the application PaymentGateway to the test-only harness.
 * Never available as a selectable production provider.
 */
function bindHarnessPaymentGateway(?HarnessPaymentGateway $gateway = null): HarnessPaymentGateway
{
    $instance = $gateway ?? new HarnessPaymentGateway;
    test()->app->instance(PaymentGateway::class, $instance);

    return $instance;
}

/**
 * Fulfill a subscription checkout using the test-scoped harness (HMAC + CheckoutVerificationService).
 */
function fulfillHarnessOwnerCheckout(User $owner, Company $company, PaymentIntent $intent, ?string $paymentId = null): void
{
    $paymentId ??= 'pay_harness_'.Str::lower(Str::random(8));
    $orderId = (string) $intent->gateway_order_id;
    $secret = app(HarnessPaymentGateway::class)->secret();
    $sig = hash_hmac('sha256', $orderId.'|'.$paymentId, $secret);
    app(CheckoutVerificationService::class)->verifyOwnerCallback($owner, $company, $intent->fresh(), [
        'order_id' => $orderId,
        'payment_id' => $paymentId,
        'signature' => $sig,
    ]);
}
