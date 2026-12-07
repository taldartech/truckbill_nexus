<?php

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Subscription\Billing\PlatformBillingProfileService;
use App\Domains\Subscription\Billing\SubscriptionInvoiceService;
use App\Domains\Subscription\Contract\CompanySubscriptionContractService;
use App\Domains\Subscription\Enums\SubscriptionTenure;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Payments\CheckoutVerificationService;
use App\Domains\Subscription\Payments\Gateway\DisabledPaymentGateway;
use App\Domains\Subscription\Payments\Gateway\PaymentGateway;
use App\Domains\Subscription\Payments\Gateway\PaymentGatewayAuthorization;
use App\Domains\Subscription\Payments\PaymentEventProcessor;
use App\Domains\Subscription\Payments\PaymentIntentService;
use App\Domains\Subscription\Payments\RazorpayCredentialStore;
use App\Domains\Subscription\Payments\RazorpayWebhookNormalizer;
use App\Domains\Subscription\Payments\Support\RazorpayMoney;
use App\Models\City;
use App\Models\State;
use App\Models\SubscriptionCatalogueVersion;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\Payments\HarnessPaymentGateway;

beforeEach(function () {
    TenantContextHolder::clear();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    config([
        'subscription.payments.razorpay.enabled' => false,
        'subscription.payments.razorpay.key_id' => '',
        'subscription.payments.razorpay.key_secret' => '',
        'subscription.payments.razorpay.webhook_secret' => '',
    ]);
    app(RazorpayCredentialStore::class)->forgetCache();
});

afterEach(function () {
    CarbonImmutable::setTestNow();
    Carbon::setTestNow();
    TenantContextHolder::clear();
    Mockery::close();
});

function paymentProvidersLogin(User $user, string $password = 'owner-secret'): void
{
    if (auth()->check()) {
        test()->post(route('logout'));
    }
    test()->flushSession();
    $login = test()->post(route('login.store'), ['email' => $user->email, 'password' => $password]);
    $login->assertRedirect();
    foreach ($login->headers->getCookies() as $cookie) {
        test()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    }
}

function paymentProvidersOwnerDraft(): array
{
    $owner = User::factory()->customer()->create(['password' => Hash::make('owner-secret')]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Payment Providers Co');
    $catalogue = SubscriptionCatalogueVersion::query()->where('code', 'v2026-initial')->firstOrFail();
    $plan = SubscriptionPlan::query()->where('catalogue_version_id', $catalogue->id)->where('is_active', true)->firstOrFail();
    test()->actingAs($owner);
    $draft = app(CompanySubscriptionContractService::class)->createDraftContract(
        actor: $owner,
        company: $company,
        catalogue: $catalogue,
        planIds: [$plan->id],
        tenure: SubscriptionTenure::Yearly,
        commonRenewalDate: CarbonImmutable::parse('2027-12-01'),
    );

    return compact('owner', 'company', 'draft');
}

function makeNonTestingApp(bool $production = false): Application
{
    $app = Mockery::mock(Application::class);
    $app->shouldReceive('isProduction')->andReturn($production);
    $app->shouldReceive('environment')->with('testing')->andReturn(false);
    $app->shouldReceive('environment')->with('local')->andReturn(false);
    $app->shouldReceive('make')->with(RazorpayCredentialStore::class)->andReturn(new RazorpayCredentialStore);

    return $app;
}

test('paise conversion is exact', function () {
    expect(RazorpayMoney::toPaise('10.00'))->toBe(1000)
        ->and(RazorpayMoney::fromPaise(1000))->toBe('10.00')
        ->and(RazorpayMoney::toPaise('99.99'))->toBe(9999);
});

test('disabled configuration rejects simulated gateways and keeps online checkout unavailable', function () {
    config([
        'subscription.payments.razorpay.enabled' => false,
        'subscription.payments.razorpay.key_id' => 'rzp_test_ci_key',
        'subscription.payments.razorpay.key_secret' => 'test_secret',
        'subscription.payments.razorpay.webhook_secret' => 'wh_secret',
    ]);
    app(RazorpayCredentialStore::class)->forgetCache();

    $prodAuth = new PaymentGatewayAuthorization(makeNonTestingApp(production: true));
    expect(fn () => $prodAuth->assertGatewayAllowed('razorpay_test'))->toThrow(SubscriptionDomainException::class)
        ->and(fn () => $prodAuth->assertGatewayAllowed('fake'))->toThrow(SubscriptionDomainException::class)
        ->and($prodAuth->selectedGateway())->toBe('disabled')
        ->and($prodAuth->resolveBindingClass())->toBe(DisabledPaymentGateway::class)
        ->and($prodAuth->isOnlineCheckoutAvailable())->toBeFalse()
        ->and($prodAuth->isWebhookEndpointEnabled())->toBeFalse()
        ->and(fn () => $prodAuth->assertGatewayAllowed('direct_payment'))->not->toThrow(Throwable::class);

    $stagingAuth = new PaymentGatewayAuthorization(makeNonTestingApp());
    expect(fn () => $stagingAuth->assertGatewayAllowed('razorpay_test'))->toThrow(SubscriptionDomainException::class)
        ->and($stagingAuth->isOnlineCheckoutAvailable())->toBeFalse();
});

test('enabled configuration accepts credentials without test or live prefix restrictions', function () {
    config([
        'subscription.payments.razorpay.enabled' => true,
        'subscription.payments.razorpay.key_id' => 'rzp_test_ci_key',
        'subscription.payments.razorpay.key_secret' => 'test_secret',
        'subscription.payments.razorpay.webhook_secret' => 'wh_secret',
    ]);
    app(RazorpayCredentialStore::class)->forgetCache();

    $auth = new PaymentGatewayAuthorization(makeNonTestingApp());
    expect($auth->selectedGateway())->toBe('razorpay')
        ->and($auth->isOnlineCheckoutAvailable())->toBeTrue()
        ->and(fn () => $auth->assertGatewayAllowed('razorpay'))->not->toThrow(Throwable::class);

    config(['subscription.payments.razorpay.key_id' => 'rzp_live_merchant']);
    app(RazorpayCredentialStore::class)->forgetCache();
    $live = new PaymentGatewayAuthorization(makeNonTestingApp(production: true));
    expect($live->selectedGateway())->toBe('razorpay')
        ->and(fn () => $live->assertGatewayAllowed('razorpay'))->not->toThrow(Throwable::class);
});

test('missing razorpay credentials fail closed without harness fallback outside testing', function () {
    config([
        'subscription.payments.razorpay.enabled' => true,
        'subscription.payments.razorpay.key_id' => '',
        'subscription.payments.razorpay.key_secret' => '',
        'subscription.payments.razorpay.webhook_secret' => '',
    ]);
    app(RazorpayCredentialStore::class)->forgetCache();

    $auth = new PaymentGatewayAuthorization(makeNonTestingApp());

    expect(fn () => $auth->assertGatewayAllowed('razorpay_test'))->toThrow(SubscriptionDomainException::class)
        ->and(fn () => $auth->assertGatewayAllowed('razorpay'))->toThrow(SubscriptionDomainException::class)
        ->and($auth->selectedGateway())->toBe('disabled')
        ->and($auth->isOnlineCheckoutAvailable())->toBeFalse();
});

test('testing environment binds harness gateway only through pest container rebinding', function () {
    expect(app(PaymentGateway::class))->toBeInstanceOf(HarnessPaymentGateway::class)
        ->and(app(PaymentGatewayAuthorization::class)->selectedGateway())->toBe('disabled')
        ->and(fn () => app(PaymentGatewayAuthorization::class)->assertGatewayAllowed('harness'))->not->toThrow(Throwable::class);

    $prodAuth = new PaymentGatewayAuthorization(makeNonTestingApp());
    expect(fn () => $prodAuth->assertGatewayAllowed('harness'))->toThrow(SubscriptionDomainException::class);
});

test('razorpay webhook normalizer maps payment captured events', function () {
    $normalized = (new RazorpayWebhookNormalizer)->normalize([
        'event' => 'payment.captured',
        'payload' => [
            'payment' => [
                'entity' => [
                    'id' => 'pay_test_1',
                    'order_id' => 'order_test_1',
                    'status' => 'captured',
                    'amount' => 50000,
                    'currency' => 'INR',
                ],
            ],
        ],
    ], 'evt_delivery_1');

    expect($normalized['event_id'])->toBe('evt_delivery_1')
        ->and($normalized['order_id'])->toBe('order_test_1')
        ->and($normalized['payment_id'])->toBe('pay_test_1')
        ->and($normalized['amount'])->toBe('500.00')
        ->and($normalized['status'])->toBe('captured');
});

test('webhook rejects invalid signature and does not trust mismatched payload bytes', function () {
    $gateway = new HarnessPaymentGateway;
    $processor = new PaymentEventProcessor($gateway);
    $event = [
        'event_id' => 'evt_bad',
        'order_id' => 'order_x',
        'payment_id' => 'pay_x',
        'status' => 'captured',
        'amount' => '10.00',
        'currency' => 'INR',
    ];
    $signed = $gateway->signWebhook($event);
    $rejected = $processor->processRawWebhook($signed['raw'], 'wrong', null, $gateway->secret());
    expect($rejected->processing_status)->toBe('rejected');
});

test('webhook endpoint is closed when live razorpay is not authorized', function () {
    $this->post(route('webhooks.razorpay'), ['event' => 'payment.captured'])->assertNotFound();
});

test('client amount cannot override server payable amount', function () {
    ['company' => $company, 'draft' => $draft] = paymentProvidersOwnerDraft();
    $gateway = new HarnessPaymentGateway;
    $intents = new PaymentIntentService($gateway);
    $intent = $intents->create($company, 'subscription_activation', (string) $draft->discounted_annual_total, 'amt-1', subscription: $draft);

    $tampered = [
        'event_id' => 'evt_amt',
        'order_id' => $intent->gateway_order_id,
        'payment_id' => 'pay_amt',
        'status' => 'captured',
        'amount' => '1.00',
        'currency' => 'INR',
    ];
    $signed = $gateway->signWebhook($tampered);
    $event = (new PaymentEventProcessor($gateway))->processRawWebhook($signed['raw'], $signed['signature'], null, $gateway->secret());

    expect($event->processing_status)->toBe('quarantined')
        ->and($intent->fresh()->status)->not->toBe('paid');
});

test('checkout verification rejects cross-company intent', function () {
    ['owner' => $ownerA, 'company' => $companyA, 'draft' => $draftA] = paymentProvidersOwnerDraft();
    $ownerB = User::factory()->customer()->create();
    $companyB = app(CompanyWorkspaceService::class)->createCompany($ownerB, 'Other Co');
    $gateway = new HarnessPaymentGateway;
    $intent = (new PaymentIntentService($gateway))->create($companyA, 'subscription_activation', '100.00', 'xco-1', subscription: $draftA);
    $paymentId = 'pay_x';
    $sig = hash_hmac('sha256', $intent->gateway_order_id.'|'.$paymentId, $gateway->secret());

    expect(fn () => (new CheckoutVerificationService($gateway, new PaymentEventProcessor($gateway)))
        ->verifyOwnerCallback($ownerA, $companyB, $intent, [
            'order_id' => $intent->gateway_order_id,
            'payment_id' => $paymentId,
            'signature' => $sig,
        ]))->toThrow(SubscriptionDomainException::class);
});

test('failed intent can be retried without reusing the failed row', function () {
    ['company' => $company, 'draft' => $draft] = paymentProvidersOwnerDraft();
    $gateway = new HarnessPaymentGateway;
    $intents = new PaymentIntentService($gateway);
    $first = $intents->create($company, 'subscription_activation', '100.00', 'retry-key', subscription: $draft);
    $first->forceFill(['status' => 'failed'])->save();

    $second = $intents->create($company, 'subscription_activation', '100.00', 'retry-key', subscription: $draft);

    expect($second->id)->not->toBe($first->id)
        ->and($second->status)->toBe('order_created')
        ->and($second->gateway_order_id)->not->toBe($first->gateway_order_id);
});

test('verified harness payment activates subscription and queues pending approval invoice', function () {
    ['owner' => $owner, 'company' => $company, 'draft' => $draft] = paymentProvidersOwnerDraft();
    $gateway = new HarnessPaymentGateway;
    $intent = (new PaymentIntentService($gateway))->create(
        $company,
        'subscription_activation',
        '100.00',
        'inv-after-pay',
        subscription: $draft,
    );
    fulfillHarnessOwnerCheckout($owner, $company, $intent);

    $invoice = SubscriptionInvoice::query()
        ->where('payment_intent_id', $intent->id)
        ->first();

    expect($invoice)->not->toBeNull()
        ->and($invoice->status)->toBe('pending_approval')
        ->and($invoice->approved_number)->toBeNull()
        ->and($draft->fresh()->status)->toBe('active');
});

test('super admin can approve subscription invoice with billing profile and manual invoice number', function () {
    $frozenUtc = CarbonImmutable::parse('2026-11-30 16:35:00', 'UTC');
    CarbonImmutable::setTestNow($frozenUtc);
    Carbon::setTestNow($frozenUtc);

    ['company' => $company, 'draft' => $draft] = paymentProvidersOwnerDraft();
    $gateway = new HarnessPaymentGateway;
    $intent = (new PaymentIntentService($gateway))->create($company, 'subscription_activation', '50.00', 'sa-inv', subscription: $draft);
    $intent->forceFill(['status' => 'paid', 'verification_status' => 'verified'])->save();
    $invoice = app(SubscriptionInvoiceService::class)
        ->createPendingApprovalFromPayment($intent);

    $sa = User::factory()->superAdmin()->create();
    $state = State::query()->firstOrCreate(
        ['code' => 'MH'],
        ['id' => (string) Str::uuid(), 'name' => 'Maharashtra', 'gst_code' => '27', 'is_active' => true],
    );
    $city = City::query()->firstOrCreate(
        ['state_id' => $state->id, 'name_normalized' => 'pune'],
        ['id' => (string) Str::uuid(), 'name' => 'Pune', 'is_active' => true],
    );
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

    test()->actingAs($sa);

    $invoiceDate = CarbonImmutable::now('Asia/Kolkata')->toDateString();
    $this->post(route('admin.subscription-invoices.approve', $invoice), [
        'billing_profile_id' => $profile->id,
        'invoice_number' => 'TB/2026-27/SA01',
        'invoice_date' => $invoiceDate,
    ])->assertSessionHasNoErrors()->assertRedirect();

    $approved = $invoice->fresh();
    expect($approved->isApprovedForCustomer())->toBeTrue()
        ->and($approved->approved_number)->toBe('TB/2026-27/SA01')
        ->and($approved->invoice_date?->toDateString())->toBe('2026-11-30')
        ->and(in_array($approved->status, ['approved', 'issued', 'emailed'], true))->toBeTrue();
});

test('owner cannot approve invoice numbers', function () {
    $frozenUtc = CarbonImmutable::parse('2026-11-30 16:35:00', 'UTC');
    CarbonImmutable::setTestNow($frozenUtc);
    Carbon::setTestNow($frozenUtc);

    ['owner' => $owner, 'company' => $company, 'draft' => $draft] = paymentProvidersOwnerDraft();
    $gateway = new HarnessPaymentGateway;
    $intent = (new PaymentIntentService($gateway))->create($company, 'subscription_activation', '50.00', 'own-inv', subscription: $draft);
    $intent->forceFill(['status' => 'paid', 'verification_status' => 'verified'])->save();
    $invoice = app(SubscriptionInvoiceService::class)
        ->createPendingApprovalFromPayment($intent);

    paymentProvidersLogin($owner);
    $this->post(route('admin.subscription-invoices.approve', $invoice), [
        'billing_profile_id' => (string) Str::uuid(),
        'invoice_number' => 'HACKED',
        'invoice_date' => CarbonImmutable::now('Asia/Kolkata')->toDateString(),
    ])->assertForbidden();
});
