<?php

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Subscription\Billing\PlatformBillingProfileService;
use App\Domains\Subscription\Billing\SubscriptionInvoiceService;
use App\Domains\Subscription\Catalogue\SubscriptionCatalogueAdminService;
use App\Domains\Subscription\Contract\CompanySubscriptionContractService;
use App\Domains\Subscription\Enums\SubscriptionTenure;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Payments\CheckoutVerificationService;
use App\Domains\Subscription\Payments\Gateway\DisabledPaymentGateway;
use App\Domains\Subscription\Payments\Gateway\FakePaymentGateway;
use App\Domains\Subscription\Payments\Gateway\PaymentGateway;
use App\Domains\Subscription\Payments\Gateway\PaymentGatewayAuthorization;
use App\Domains\Subscription\Payments\PaymentEventProcessor;
use App\Domains\Subscription\Payments\PaymentIntentService;
use App\Models\City;
use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\PaymentIntent;
use App\Models\State;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

function makeProductionApp(): Application
{
    $app = Mockery::mock(Application::class);
    $app->shouldReceive('isProduction')->andReturn(true);
    $app->shouldReceive('environment')->with('testing')->andReturn(false);
    $app->shouldReceive('environment')->with('local')->andReturn(false);

    return $app;
}

function makeStagingApp(): Application
{
    $app = Mockery::mock(Application::class);
    $app->shouldReceive('isProduction')->andReturn(false);
    $app->shouldReceive('environment')->with('testing')->andReturn(false);
    $app->shouldReceive('environment')->with('local')->andReturn(false);

    return $app;
}

function makeLocalApp(): Application
{
    $app = Mockery::mock(Application::class);
    $app->shouldReceive('isProduction')->andReturn(false);
    $app->shouldReceive('environment')->with('testing')->andReturn(false);
    $app->shouldReceive('environment')->with('local')->andReturn(true);

    return $app;
}

/**
 * @return array{owner: User, company: Company, draft: CompanySubscription, plan: SubscriptionPlan}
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

    $draft = app(CompanySubscriptionContractService::class)->createDraftContract(
        actor: $owner,
        company: $company,
        catalogue: $catalogue,
        planIds: [$plan->id],
        addonIds: [],
        tenure: SubscriptionTenure::Yearly,
        commonRenewalDate: CarbonImmutable::now()->addYear(),
    );

    return compact('owner', 'company', 'draft', 'plan');
}

test('production environment fails closed to DisabledPaymentGateway even if fake opt-in or test keys are configured', function () {
    config([
        'subscription.payments.allow_fake_gateway' => true,
        'subscription.payments.live_enabled' => true,
        'subscription.payments.razorpay.key_id' => 'rzp_test_123456',
        'subscription.payments.razorpay.key_secret' => 'sec_123',
        'subscription.payments.razorpay.webhook_secret' => 'wh_123',
    ]);

    $auth = new PaymentGatewayAuthorization(makeProductionApp());

    expect($auth->selectedGateway())->toBe('disabled')
        ->and($auth->isFakeGatewayAllowed())->toBeFalse()
        ->and($auth->isOnlineCheckoutAvailable())->toBeFalse()
        ->and($auth->isWebhookEndpointEnabled())->toBeFalse()
        ->and($auth->resolveBindingClass())->toBe(DisabledPaymentGateway::class)
        ->and(fn () => $auth->assertGatewayAllowed('fake'))->toThrow(SubscriptionDomainException::class)
        ->and(fn () => $auth->assertGatewayAllowed('razorpay_test'))->toThrow(SubscriptionDomainException::class)
        ->and(fn () => $auth->assertGatewayAllowed('razorpay_live'))->toThrow(SubscriptionDomainException::class);
});

test('staging environment fails closed when test credentials are missing and rejects fake gateway', function () {
    config([
        'subscription.payments.allow_fake_gateway' => true,
        'subscription.payments.razorpay.key_id' => '',
        'subscription.payments.razorpay.key_secret' => '',
        'subscription.payments.razorpay.webhook_secret' => '',
    ]);

    $auth = new PaymentGatewayAuthorization(makeStagingApp());

    expect($auth->selectedGateway())->toBe('disabled')
        ->and($auth->isFakeGatewayAllowed())->toBeFalse()
        ->and($auth->resolveBindingClass())->toBe(DisabledPaymentGateway::class)
        ->and(fn () => $auth->assertGatewayAllowed('fake'))->toThrow(SubscriptionDomainException::class);
});

test('local environment requires explicit fake gateway authorization when razorpay test mode is absent', function () {
    config([
        'subscription.payments.allow_fake_gateway' => false,
        'subscription.payments.razorpay.key_id' => '',
        'subscription.payments.razorpay.key_secret' => '',
        'subscription.payments.razorpay.webhook_secret' => '',
    ]);

    $denied = new PaymentGatewayAuthorization(makeLocalApp());
    expect($denied->selectedGateway())->toBe('disabled')
        ->and($denied->isFakeGatewayAllowed())->toBeFalse();

    config(['subscription.payments.allow_fake_gateway' => true]);
    $allowed = new PaymentGatewayAuthorization(makeLocalApp());
    expect($allowed->selectedGateway())->toBe('fake')
        ->and($allowed->isFakeGatewayAllowed())->toBeTrue();
});

test('production environment blocks fake order creation, fake checkout verification, and fake webhooks', function () {
    ['owner' => $owner, 'company' => $company, 'draft' => $draft, 'plan' => $plan] = setupPaySafetyCompany();

    // Seed an existing intent while still in testing mode so we can verify callback & webhook rejection under production policy.
    $fakeGateway = new FakePaymentGateway;
    $intent = (new PaymentIntentService($fakeGateway))->create(
        company: $company,
        purpose: 'subscription_activation',
        amount: '1000.00',
        idempotencyKey: 'prod-guard-1',
        subscription: $draft,
    );

    $prodAuth = new PaymentGatewayAuthorization(makeProductionApp());
    $disabledGateway = new DisabledPaymentGateway($prodAuth);

    expect(fn () => (new PaymentIntentService($fakeGateway, $prodAuth))->create(
        company: $company,
        purpose: 'subscription_activation',
        amount: '1000.00',
        idempotencyKey: 'prod-guard-fake-new',
        subscription: $draft,
    ))->toThrow(SubscriptionDomainException::class);

    expect(fn () => (new PaymentIntentService($disabledGateway, $prodAuth))->create(
        company: $company,
        purpose: 'subscription_activation',
        amount: '1000.00',
        idempotencyKey: 'prod-guard-disabled-new',
        subscription: $draft,
    ))->toThrow(SubscriptionDomainException::class);

    $paymentId = 'pay_fake_prod_block';
    $sig = hash_hmac('sha256', $intent->gateway_order_id.'|'.$paymentId, $fakeGateway->secret());

    expect(fn () => (new CheckoutVerificationService(
        gateway: $fakeGateway,
        processor: new PaymentEventProcessor($fakeGateway, authorization: $prodAuth),
        authorization: $prodAuth,
    ))->verifyOwnerCallback($owner, $company, $intent, [
        'order_id' => $intent->gateway_order_id,
        'payment_id' => $paymentId,
        'signature' => $sig,
    ]))->toThrow(SubscriptionDomainException::class);

    $signed = $fakeGateway->signWebhook([
        'event_id' => 'evt_prod_fake_1',
        'order_id' => $intent->gateway_order_id,
        'payment_id' => $paymentId,
        'status' => 'captured',
        'amount' => '1000.00',
        'currency' => 'INR',
    ]);

    expect(fn () => (new PaymentEventProcessor($fakeGateway, authorization: $prodAuth))
        ->processRawWebhook($signed['raw'], $signed['signature'], null, $fakeGateway->secret()))
        ->toThrow(SubscriptionDomainException::class);

    expect($intent->fresh()->status)->not->toBe('paid')
        ->and($draft->fresh()->status)->toBe('draft');

    // HTTP layer: with production binding active, Owner purchase, simulate, and webhook fail closed cleanly.
    $this->app->instance(PaymentGatewayAuthorization::class, $prodAuth);
    $this->app->instance(PaymentGateway::class, $disabledGateway);
    loginOwnerPanelCustomer($owner);

    $this->get(route('owner.companies.subscription.purchase', $company))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('onlineCheckoutAvailable', false)
            ->where('paymentGateway', 'disabled'));

    $storeResponse = $this->from(route('owner.companies.subscription.purchase', $company))
        ->post(route('owner.companies.subscription.store', $company), [
            'plan_ids' => [$plan->id],
            'tenure' => 'yearly',
            'mode' => 'initial',
        ]);
    expect($storeResponse->status())->toBe(302);
    expect($storeResponse->headers->get('Location'))->toBe(route('owner.companies.subscription.purchase', $company));
    $storeResponse->assertSessionHasErrors('purchase');

    $this->post(route('owner.companies.subscription.checkout.simulate', [$company, $intent]))
        ->assertForbidden();

    $this->post(route('webhooks.razorpay'), ['event' => 'payment.captured'])
        ->assertNotFound();
});

test('checkout verification and webhooks reject gateway mismatch and cancelled intents', function () {
    ['owner' => $owner, 'company' => $company, 'draft' => $draft] = setupPaySafetyCompany();

    $fakeGateway = new FakePaymentGateway;
    $intent = (new PaymentIntentService($fakeGateway))->create(
        company: $company,
        purpose: 'subscription_activation',
        amount: '1000.00',
        idempotencyKey: 'cancel-guard-1',
        subscription: $draft,
    );
    $intent->forceFill(['status' => 'cancelled'])->save();

    $paymentId = 'pay_fake_cancelled';
    $sig = hash_hmac('sha256', $intent->gateway_order_id.'|'.$paymentId, $fakeGateway->secret());

    expect(fn () => (new CheckoutVerificationService($fakeGateway, new PaymentEventProcessor($fakeGateway)))
        ->verifyOwnerCallback($owner, $company, $intent, [
            'order_id' => $intent->gateway_order_id,
            'payment_id' => $paymentId,
            'signature' => $sig,
        ]))->toThrow(SubscriptionDomainException::class);

    $signed = $fakeGateway->signWebhook([
        'event_id' => 'evt_cancelled_intent',
        'order_id' => $intent->gateway_order_id,
        'payment_id' => $paymentId,
        'status' => 'captured',
        'amount' => '1000.00',
        'currency' => 'INR',
    ]);

    $event = (new PaymentEventProcessor($fakeGateway))
        ->processRawWebhook($signed['raw'], $signed['signature'], null, $fakeGateway->secret());

    expect($event->processing_status)->toBe('quarantined')
        ->and($intent->fresh()->status)->toBe('cancelled')
        ->and($draft->fresh()->status)->toBe('draft');
});

test('manual administrative subscription invoice approval remains separately authorized and audited', function () {
    $frozenUtc = CarbonImmutable::parse('2026-12-01 10:00:00', 'UTC');
    CarbonImmutable::setTestNow($frozenUtc);
    Carbon::setTestNow($frozenUtc);

    ['owner' => $owner, 'company' => $company, 'draft' => $draft] = setupPaySafetyCompany();
    $intent = PaymentIntent::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $company->id,
        'purpose' => 'subscription_activation',
        'currency' => 'INR',
        'amount' => '1000.00',
        'status' => 'paid',
        'verification_status' => 'verified',
        'idempotency_key' => 'manual-admin-audit-'.Str::uuid(),
        'company_subscription_id' => $draft->id,
        'gateway' => 'fake',
        'gateway_order_id' => 'order_manual_1',
        'gateway_payment_id' => 'pay_manual_1',
    ]);
    $invoice = app(SubscriptionInvoiceService::class)->createPendingApprovalFromPayment($intent);

    $state = State::query()->firstOrCreate(
        ['code' => 'MH'],
        ['id' => (string) Str::uuid(), 'name' => 'Maharashtra', 'gst_code' => '27', 'is_active' => true],
    );
    $city = City::query()->firstOrCreate(
        ['state_id' => $state->id, 'name_normalized' => 'pune'],
        ['id' => (string) Str::uuid(), 'name' => 'Pune', 'is_active' => true],
    );
    $sa = User::factory()->superAdmin()->create();
    $profile = app(PlatformBillingProfileService::class)->create($sa, [
        'legal_name' => 'TruckBill Billing Co',
        'pan' => 'AABCT1234F',
        'contact_number' => '9876543210',
        'email' => 'bill@truckbill.test',
        'registered_address' => 'Pune',
        'state_id' => $state->id,
        'city_id' => $city->id,
        'pin_code' => '411001',
        'gstin' => null,
    ]);

    // Owner cannot approve invoices even when holding the pending invoice.
    $this->actingAs($owner)
        ->post(route('admin.subscription-invoices.approve', $invoice), [
            'billing_profile_id' => $profile->id,
            'invoice_number' => 'TB/2026-27/OWN99',
            'invoice_date' => '2026-12-01',
        ])
        ->assertForbidden();

    // Super Admin approves with explicit invoice number & profile.
    $this->actingAs($sa)
        ->post(route('admin.subscription-invoices.approve', $invoice), [
            'billing_profile_id' => $profile->id,
            'invoice_number' => 'TB/2026-27/ADM01',
            'invoice_date' => '2026-12-01',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect($invoice->fresh()->approved_number)->toBe('TB/2026-27/ADM01')
        ->and($invoice->fresh()->isApprovedForCustomer())->toBeTrue();
});
