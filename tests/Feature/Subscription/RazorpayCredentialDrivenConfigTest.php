<?php

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Payments\Gateway\PaymentGatewayAuthorization;
use App\Domains\Subscription\Payments\Gateway\RazorpayClient;
use App\Domains\Subscription\Payments\Gateway\RazorpayPaymentGateway;
use App\Domains\Subscription\Payments\RazorpayAdminConfigService;
use App\Domains\Subscription\Payments\RazorpayCredentialStore;
use App\Models\PaymentGatewayConfig;
use App\Models\PaymentIntent;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    (new RbacSeeder)->run();
    config([
        'subscription.payments.razorpay.enabled' => false,
        'subscription.payments.razorpay.key_id' => '',
        'subscription.payments.razorpay.key_secret' => '',
        'subscription.payments.razorpay.webhook_secret' => '',
    ]);
    app(RazorpayCredentialStore::class)->forgetCache();
});

test('administration can enable razorpay with complete credentials without prefix validation', function () {
    $admin = User::factory()->superAdmin()->create();
    $this->actingAs($admin);

    $this->put(route('admin.payment-gateway.razorpay.update'), [
        'is_enabled' => true,
        'key_id' => 'rzp_test_admin_key',
        'key_secret' => 'secret_value',
        'webhook_secret' => 'whsec_value',
    ])->assertRedirect(route('admin.payment-gateway.razorpay.edit'));

    $row = PaymentGatewayConfig::query()->where('provider_key', 'razorpay')->firstOrFail();
    $summary = $row->sanitizedSummary();

    expect($row->is_enabled)->toBeTrue()
        ->and($summary['key_secret_configured'])->toBeTrue()
        ->and($summary['webhook_secret_configured'])->toBeTrue()
        ->and($summary)->not->toHaveKey('key_secret')
        ->and(json_encode($summary))->not->toContain('secret_value')
        ->and(json_encode($summary))->not->toContain('whsec_value');

    app(RazorpayCredentialStore::class)->forgetCache();
    $auth = app(PaymentGatewayAuthorization::class);
    expect($auth->selectedGateway())->toBe('razorpay')
        ->and($auth->keyId())->toBe('rzp_test_admin_key')
        ->and(fn () => $auth->assertGatewayAllowed('razorpay'))->not->toThrow(Throwable::class);
});

test('enabling razorpay without secrets is rejected', function () {
    $admin = User::factory()->superAdmin()->create();
    $this->actingAs($admin);

    $this->put(route('admin.payment-gateway.razorpay.update'), [
        'is_enabled' => true,
        'key_id' => 'rzp_test_only_id',
        'key_secret' => '',
        'webhook_secret' => '',
    ])->assertSessionHasErrors('is_enabled');
});

test('unauthorized users cannot change razorpay configuration', function () {
    $owner = User::factory()->customer()->create();
    $this->actingAs($owner);

    $this->put(route('admin.payment-gateway.razorpay.update'), [
        'is_enabled' => true,
        'key_id' => 'rzp_test_x',
        'key_secret' => 'sec',
        'webhook_secret' => 'wh',
    ])->assertForbidden();
});

test('credential rotation fingerprint blocks verification against replacement keys', function () {
    config([
        'subscription.payments.razorpay.enabled' => true,
        'subscription.payments.razorpay.key_id' => 'rzp_test_original',
        'subscription.payments.razorpay.key_secret' => 'secret_a',
        'subscription.payments.razorpay.webhook_secret' => 'wh_a',
    ]);
    app(RazorpayCredentialStore::class)->forgetCache();

    $auth = app(PaymentGatewayAuthorization::class);
    $original = $auth->credentialFingerprint();
    expect($original)->not->toBe('');

    config(['subscription.payments.razorpay.key_id' => 'rzp_test_replacement']);
    app(RazorpayCredentialStore::class)->forgetCache();

    expect(fn () => app(PaymentGatewayAuthorization::class)->assertCredentialFingerprintMatches($original))
        ->toThrow(SubscriptionDomainException::class);
});

test('connection check records health without exposing secrets', function () {
    Http::fake([
        'api.razorpay.com/v1/orders*' => Http::response(['items' => []], 200),
    ]);

    $admin = User::factory()->superAdmin()->create();
    $service = app(RazorpayAdminConfigService::class);
    $service->update($admin, [
        'is_enabled' => true,
        'key_id' => 'rzp_test_health',
        'key_secret' => 'health_secret',
        'webhook_secret' => 'health_wh',
    ]);

    $row = $service->checkConnection($admin);
    $summary = $row->sanitizedSummary();

    expect($row->health_status)->toBe('healthy')
        ->and($summary['last_health_message'])->toContain('accepted')
        ->and(json_encode($summary))->not->toContain('health_secret');
});

test('edit page does not leak secrets in inertia props', function () {
    $admin = User::factory()->superAdmin()->create();
    app(RazorpayAdminConfigService::class)->update($admin, [
        'is_enabled' => false,
        'key_id' => 'rzp_test_props',
        'key_secret' => 'never_in_props',
        'webhook_secret' => 'never_in_props_wh',
    ]);

    $this->actingAs($admin)
        ->get(route('admin.payment-gateway.razorpay.edit'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/payment-gateway/razorpay')
            ->where('gateway.key_secret_configured', true)
            ->where('gateway.webhook_secret_configured', true)
            ->missing('gateway.key_secret')
            ->missing('gateway.webhook_secret')
            ->missing('gateway.credentials_encrypted'));
});

test('internal settings permission is required for razorpay page', function () {
    $user = User::factory()->internal()->create();
    $this->actingAs($user)
        ->get(route('admin.payment-gateway.razorpay.edit'))
        ->assertForbidden();

    expect(PermissionCodes::INTERNAL_SETTINGS_VIEW)->toBeString();
});

test('razorpay order creation validates provider currency amount and status', function () {
    config([
        'subscription.payments.razorpay.enabled' => true,
        'subscription.payments.razorpay.key_id' => 'rzp_test_order_val',
        'subscription.payments.razorpay.key_secret' => 'order_secret',
        'subscription.payments.razorpay.webhook_secret' => 'order_wh',
    ]);
    app(RazorpayCredentialStore::class)->forgetCache();

    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'RZP Order Co');

    $intent = PaymentIntent::query()->create([
        'company_id' => $company->id,
        'purpose' => 'subscription_activation',
        'currency' => 'INR',
        'amount' => '100.00',
        'status' => 'pending',
        'verification_status' => 'unverified',
        'idempotency_key' => 'rzp-order-currency-'.uniqid(),
        'gateway' => 'razorpay',
    ]);

    $client = Mockery::mock(RazorpayClient::class);
    $client->shouldReceive('createOrder')->once()->andReturn([
        'id' => 'order_currency_mismatch',
        'amount' => 10000,
        'currency' => 'USD',
        'status' => 'created',
    ]);

    $gateway = new RazorpayPaymentGateway(
        app(PaymentGatewayAuthorization::class),
        $client,
    );

    expect(fn () => $gateway->createOrder($intent))
        ->toThrow(SubscriptionDomainException::class, 'currency mismatch');

    $clientOk = Mockery::mock(RazorpayClient::class);
    $clientOk->shouldReceive('createOrder')->once()->andReturn([
        'id' => 'order_ok_inr',
        'amount' => 10000,
        'currency' => 'INR',
        'status' => 'created',
    ]);
    $gatewayOk = new RazorpayPaymentGateway(
        app(PaymentGatewayAuthorization::class),
        $clientOk,
    );
    $order = $gatewayOk->createOrder($intent);
    expect($order['order_id'])->toBe('order_ok_inr')
        ->and($order['currency'])->toBe('INR');
});
