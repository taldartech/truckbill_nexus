<?php

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Subscription\Catalogue\SubscriptionCatalogueAdminService;
use App\Domains\Subscription\Contract\CompanySubscriptionContractService;
use App\Domains\Subscription\Enums\SubscriptionTenure;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Payments\CheckoutVerificationService;
use App\Domains\Subscription\Payments\Gateway\DisabledPaymentGateway;
use App\Domains\Subscription\Payments\Gateway\PaymentGateway;
use App\Domains\Subscription\Payments\Gateway\PaymentGatewayAuthorization;
use App\Domains\Subscription\Payments\PaymentIntentService;
use App\Domains\Subscription\Payments\RazorpayCredentialStore;
use App\Domains\Subscription\Purchase\SubscriptionPurchaseService;
use App\Models\Company;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\Support\Payments\HarnessPaymentGateway;

function makeProductionApp(): Application
{
    $app = Mockery::mock(Application::class);
    $app->shouldReceive('isProduction')->andReturn(true);
    $app->shouldReceive('environment')->with('testing')->andReturn(false);
    $app->shouldReceive('environment')->with('local')->andReturn(false);
    $app->shouldReceive('make')->with(RazorpayCredentialStore::class)->andReturn(new RazorpayCredentialStore);

    return $app;
}

function makeStagingApp(): Application
{
    $app = Mockery::mock(Application::class);
    $app->shouldReceive('isProduction')->andReturn(false);
    $app->shouldReceive('environment')->with('testing')->andReturn(false);
    $app->shouldReceive('environment')->with('local')->andReturn(false);
    $app->shouldReceive('make')->with(RazorpayCredentialStore::class)->andReturn(new RazorpayCredentialStore);

    return $app;
}

/**
 * @return array{owner: User, company: Company, plan: SubscriptionPlan}
 */
function setupPaySafetyCompany(): array
{
    (new SubscriptionCatalogueSeeder)->run();
    $owner = User::factory()->customer()->create(['password' => Hash::make('owner-secret')]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Safety Logistics');
    $catalogue = app(SubscriptionCatalogueAdminService::class)->activeCatalogue();
    $plan = SubscriptionPlan::query()
        ->where('catalogue_version_id', $catalogue->id)
        ->where('module', 'broker')
        ->firstOrFail();

    app(CompanySubscriptionContractService::class)->createDraftContract(
        actor: $owner,
        company: $company,
        catalogue: $catalogue,
        planIds: [$plan->id],
        addonIds: [],
        tenure: SubscriptionTenure::Yearly,
        commonRenewalDate: CarbonImmutable::now()->addYear(),
    );

    return compact('owner', 'company', 'plan');
}

test('disabled razorpay rejects simulated gateways and keeps checkout unavailable', function () {
    config([
        'subscription.payments.razorpay.enabled' => false,
        'subscription.payments.razorpay.key_id' => 'rzp_test_123456',
        'subscription.payments.razorpay.key_secret' => 'sec_123',
        'subscription.payments.razorpay.webhook_secret' => 'wh_123',
    ]);
    app(RazorpayCredentialStore::class)->forgetCache();

    $auth = new PaymentGatewayAuthorization(makeProductionApp());

    expect($auth->selectedGateway())->toBe('disabled')
        ->and($auth->isOnlineCheckoutAvailable())->toBeFalse()
        ->and($auth->isWebhookEndpointEnabled())->toBeFalse()
        ->and($auth->resolveBindingClass())->toBe(DisabledPaymentGateway::class)
        ->and(fn () => $auth->assertGatewayAllowed('fake'))->toThrow(SubscriptionDomainException::class)
        ->and(fn () => $auth->assertGatewayAllowed('razorpay_test'))->toThrow(SubscriptionDomainException::class)
        ->and(fn () => $auth->assertGatewayAllowed('razorpay'))->toThrow(SubscriptionDomainException::class)
        ->and(fn () => $auth->assertGatewayAllowed('direct_payment'))->not->toThrow(Throwable::class);
});

test('enabled razorpay accepts configured credentials without test or live prefix restrictions', function () {
    config([
        'subscription.payments.razorpay.enabled' => true,
        'subscription.payments.razorpay.key_id' => 'rzp_test_ci_key',
        'subscription.payments.razorpay.key_secret' => 'test_secret',
        'subscription.payments.razorpay.webhook_secret' => 'wh_secret',
    ]);
    app(RazorpayCredentialStore::class)->forgetCache();

    $auth = new PaymentGatewayAuthorization(makeStagingApp());

    expect($auth->selectedGateway())->toBe('razorpay')
        ->and($auth->isOnlineCheckoutAvailable())->toBeTrue()
        ->and(fn () => $auth->assertGatewayAllowed('razorpay_test'))->toThrow(SubscriptionDomainException::class)
        ->and(fn () => $auth->assertGatewayAllowed('razorpay'))->not->toThrow(Throwable::class);

    config([
        'subscription.payments.razorpay.key_id' => 'rzp_live_ci_key',
    ]);
    app(RazorpayCredentialStore::class)->forgetCache();

    $liveAuth = new PaymentGatewayAuthorization(makeProductionApp());
    expect($liveAuth->selectedGateway())->toBe('razorpay')
        ->and(fn () => $liveAuth->assertGatewayAllowed('razorpay'))->not->toThrow(Throwable::class);
});

test('harness gateway is rejected outside testing but allowed when APP_ENV is testing', function () {
    $prod = new PaymentGatewayAuthorization(makeProductionApp());
    expect(fn () => $prod->assertGatewayAllowed('harness'))->toThrow(SubscriptionDomainException::class);

    $testingApp = Mockery::mock(Application::class);
    $testingApp->shouldReceive('isProduction')->andReturn(false);
    $testingApp->shouldReceive('environment')->with('testing')->andReturn(true);
    $testingApp->shouldReceive('environment')->with('local')->andReturn(false);
    $testingApp->shouldReceive('make')->with(RazorpayCredentialStore::class)->andReturn(new RazorpayCredentialStore);

    $testing = new PaymentGatewayAuthorization($testingApp);
    expect(fn () => $testing->assertGatewayAllowed('harness'))->not->toThrow(Throwable::class);
});

test('simulate checkout routes are removed from the application', function () {
    expect(Route::has('owner.companies.subscription.checkout.simulate'))->toBeFalse()
        ->and(Route::has('owner.subscription.checkout.simulate'))->toBeFalse();
});

test('owner checkout intent route fails closed when online checkout is unavailable', function () {
    ['owner' => $owner, 'company' => $company, 'plan' => $plan] = setupPaySafetyCompany();
    $this->actingAs($owner);

    $checkout = app(SubscriptionPurchaseService::class)->initiateCheckout(
        $owner,
        $company,
        [
            'plan_ids' => [$plan->id],
            'addon_ids' => [],
            'tenure' => 'yearly',
        ],
        app(PaymentIntentService::class),
    );

    $this->get(route('owner.companies.subscription.checkout', [
        'company' => $company,
        'intent' => $checkout['intent'],
    ]))
        ->assertRedirect(route('owner.companies.subscription.purchase', $company))
        ->assertSessionHasErrors(['purchase']);
});

test('test-scoped harness can fulfill a checkout callback without application fake gateway', function () {
    ['owner' => $owner, 'company' => $company, 'plan' => $plan] = setupPaySafetyCompany();
    expect(app(PaymentGateway::class))->toBeInstanceOf(HarnessPaymentGateway::class);

    $intents = app(PaymentIntentService::class);
    $purchase = app(SubscriptionPurchaseService::class);
    $checkout = $purchase->initiateCheckout($owner, $company, [
        'plan_ids' => [$plan->id],
        'addon_ids' => [],
        'tenure' => 'yearly',
    ], $intents);

    $intent = $checkout['intent'];
    expect($intent->gateway)->toBe('harness')
        ->and($intent->gateway_order_id)->toStartWith('order_harness_');

    $paymentId = 'pay_harness_safety_1';
    $sig = hash_hmac('sha256', $intent->gateway_order_id.'|'.$paymentId, app(HarnessPaymentGateway::class)->secret());
    app(CheckoutVerificationService::class)->verifyOwnerCallback($owner, $company, $intent, [
        'order_id' => $intent->gateway_order_id,
        'payment_id' => $paymentId,
        'signature' => $sig,
    ]);

    expect($intent->fresh()->status)->toBe('paid');
});
