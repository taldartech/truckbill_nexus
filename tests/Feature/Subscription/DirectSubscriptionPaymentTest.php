<?php

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Subscription\Catalogue\SubscriptionCatalogueAdminService;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Entitlement\CoreModuleEntitlementResolver;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Payments\DirectSubscriptionPaymentService;
use App\Domains\Subscription\Payments\Gateway\PaymentGatewayAuthorization;
use App\Domains\Subscription\Purchase\SubscriptionPurchaseService;
use App\Models\City;
use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\CustomerWebSession;
use App\Models\DirectPaymentReceipt;
use App\Models\GstRate;
use App\Models\PlatformBillingProfile;
use App\Models\State;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPricingPolicy;
use App\Models\SubscriptionPromoCode;
use App\Models\SubscriptionTaxSetting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 10:00:00', 'Asia/Kolkata'));
    (new SubscriptionCatalogueSeeder)->run();
    directPaySeedBilling();
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function directPaySeedBilling(): void
{
    $mh = State::query()->firstOrCreate(
        ['code' => 'MH'],
        ['id' => (string) Str::uuid(), 'name' => 'Maharashtra', 'gst_code' => '27', 'is_active' => true, 'country_code' => 'IN'],
    );
    City::query()->firstOrCreate(
        ['state_id' => $mh->id, 'name_normalized' => 'pune'],
        ['id' => (string) Str::uuid(), 'name' => 'Pune', 'is_active' => true],
    );
    $gst18 = GstRate::query()->firstOrCreate(
        ['rate_percent' => '18.000', 'version' => 1],
        ['id' => (string) Str::uuid(), 'effective_from' => '2025-04-01', 'is_active' => true],
    );
    $pune = City::query()->firstOrFail();

    if (! PlatformBillingProfile::query()->where('is_active', true)->exists()) {
        PlatformBillingProfile::query()->create([
            'id' => (string) Str::uuid(),
            'legal_name' => 'TruckBill Technologies Pvt Ltd',
            'pan' => 'AAACT1234A',
            'contact_number' => '9876543210',
            'email' => 'billing@truckbill.test',
            'registered_address' => '100 Trade Center',
            'city_id' => $pune->id,
            'city' => 'Pune',
            'state_id' => $mh->id,
            'state_code' => '27',
            'state_name' => 'Maharashtra',
            'pin_code' => '411001',
            'gstin' => '27AAACT1234A1Z5',
            'bank_name' => 'HDFC Bank',
            'bank_account_number' => '50200012345678',
            'bank_ifsc' => 'HDFC0001234',
            'is_active' => true,
        ]);
    }

    if (SubscriptionTaxSetting::current() === null) {
        SubscriptionTaxSetting::query()->create([
            'gst_rate_id' => $gst18->id,
            'gst_rate_percent' => $gst18->rate_percent,
        ]);
    }
}

/**
 * @return array{admin: User, owner: User, company: Company, plan: SubscriptionPlan, profile: PlatformBillingProfile}
 */
function directPaySetup(): array
{
    $admin = User::factory()->superAdmin()->create([
        'password' => Hash::make('secret-123'),
        'email_verified_at' => now(),
    ]);
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('secret-123'),
        'email_verified_at' => now(),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Direct Pay Logistics');
    $catalogue = app(SubscriptionCatalogueAdminService::class)->activeCatalogue();
    $plan = SubscriptionPlan::query()
        ->where('catalogue_version_id', $catalogue->id)
        ->where('module', 'broker')
        ->where('code', 'like', '%micro%')
        ->first()
        ?? SubscriptionPlan::query()
            ->where('catalogue_version_id', $catalogue->id)
            ->where('module', 'broker')
            ->orderBy('sort_order')
            ->firstOrFail();
    $profile = PlatformBillingProfile::query()->where('is_active', true)->firstOrFail();

    return compact('admin', 'owner', 'company', 'plan', 'profile');
}

function directPayLoginAs(User $user, string $password = 'secret-123'): void
{
    if (auth()->check()) {
        $logout = test()->post(route('logout'));
        foreach ($logout->headers->getCookies() as $cookie) {
            test()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
        }
    }
    test()->flushSession();
    auth()->guard('web')->logout();
    app('auth')->forgetGuards();
    CustomerWebSession::query()->where('user_id', $user->id)->delete();
    $login = test()->post(route('login.store'), [
        'email' => $user->email,
        'password' => $password,
    ]);
    $login->assertRedirect();
    foreach ($login->headers->getCookies() as $cookie) {
        test()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    }
}

test('direct_payment gateway remains allowed in production without fake or razorpay', function () {
    $app = Mockery::mock(Application::class);
    $app->shouldReceive('isProduction')->andReturn(true);
    $app->shouldReceive('environment')->with('testing')->andReturn(false);
    $app->shouldReceive('environment')->with('local')->andReturn(false);

    $auth = new PaymentGatewayAuthorization($app);
    expect(fn () => $auth->assertGatewayAllowed('direct_payment'))->not->toThrow(Throwable::class);
});

test('internal team can record verify and activate a new subscription via direct payment', function () {
    ['admin' => $admin, 'company' => $company, 'plan' => $plan, 'profile' => $profile] = directPaySetup();
    $service = app(DirectSubscriptionPaymentService::class);
    $quote = app(SubscriptionPurchaseService::class)->quote($company, [
        'plan_ids' => [$plan->id],
        'addon_ids' => [],
        'tenure' => 'yearly',
        'skip_quote_persist' => true,
    ]);
    $payable = (string) $quote['total_payable'];

    $result = $service->record(
        actor: $admin,
        company: $company,
        quoteInput: [
            'plan_ids' => [$plan->id],
            'addon_ids' => [],
            'tenure' => 'yearly',
        ],
        paymentInput: [
            'payment_mode' => 'neft',
            'platform_billing_profile_id' => $profile->id,
            'payment_date' => '2026-12-07',
            'transaction_reference' => 'UTRDPTEST0001',
            'remark' => 'Funds received in HDFC operating account.',
            'activate_immediately' => false,
            'confirm_funds_received' => false,
        ],
    );

    $receipt = $result['receipt'];
    $intent = $result['intent'];
    expect($intent->gateway)->toBe('direct_payment')
        ->and($receipt->verification_status)->toBe(DirectPaymentReceipt::STATUS_PENDING_VERIFICATION)
        ->and($intent->gateway_order_id)->not->toStartWith('order_fake_')
        ->and($intent->gateway_order_id)->toStartWith('order_direct_');

    $activated = $service->verifyAndActivate($admin, $receipt->fresh(), confirmFundsReceived: true);
    expect($activated['activated'])->toBeTrue()
        ->and($activated['receipt']->verification_status)->toBe(DirectPaymentReceipt::STATUS_APPLIED)
        ->and(bccomp((string) $activated['receipt']->allocated_amount, $payable, 2))->toBe(0)
        ->and(bccomp((string) $activated['receipt']->unallocated_amount, '0.00', 2))->toBe(0);

    $subscription = CompanySubscription::query()
        ->where('company_id', $company->id)
        ->where('status', 'active')
        ->first();
    expect($subscription)->not->toBeNull();

    $capabilities = app(CompanyCapabilityResolver::class);
    $modules = app(CoreModuleEntitlementResolver::class);
    expect($capabilities->allowsRead($company->fresh(), CompanyCapabilities::ENQUIRIES))->toBeTrue()
        ->and($modules->activeAddonCodes($company->fresh()))->not->toContain('lorry_hire_voucher')
        ->and($modules->activeAddonCodes($company->fresh()))->not->toContain('invoice');
});

test('record with activate immediately verifies and activates when funds match', function () {
    ['admin' => $admin, 'company' => $company, 'plan' => $plan, 'profile' => $profile] = directPaySetup();
    $service = app(DirectSubscriptionPaymentService::class);
    $quote = app(SubscriptionPurchaseService::class)->quote($company, [
        'plan_ids' => [$plan->id],
        'addon_ids' => [],
        'tenure' => 'yearly',
        'skip_quote_persist' => true,
    ]);
    $payable = (string) $quote['total_payable'];

    $result = $service->record(
        actor: $admin,
        company: $company,
        quoteInput: ['plan_ids' => [$plan->id], 'addon_ids' => [], 'tenure' => 'yearly'],
        paymentInput: [
            'payment_mode' => 'imps',
            'platform_billing_profile_id' => $profile->id,
            'payment_date' => '2026-12-07',
            'transaction_reference' => 'UTRDPTEST0002',
            'remark' => 'Verified NEFT credit in platform account.',
            'activate_immediately' => true,
            'confirm_funds_received' => true,
        ],
    );

    expect($result['activated'])->toBeTrue()
        ->and($result['receipt']->verification_status)->toBe(DirectPaymentReceipt::STATUS_APPLIED);
});

test('direct payment records authoritative payable without remarks and applies gst', function () {
    ['admin' => $admin, 'company' => $company, 'plan' => $plan, 'profile' => $profile] = directPaySetup();
    $service = app(DirectSubscriptionPaymentService::class);
    $quote = app(SubscriptionPurchaseService::class)->quote($company, [
        'plan_ids' => [$plan->id],
        'addon_ids' => [],
        'tenure' => 'yearly',
        'skip_quote_persist' => true,
    ]);

    expect($quote['billing_profile_configured'])->toBeTrue()
        ->and((float) ($quote['gst']['total_tax_amount'] ?? 0))->toBeGreaterThan(0.0);

    $result = $service->record(
        actor: $admin,
        company: $company,
        quoteInput: ['plan_ids' => [$plan->id], 'addon_ids' => [], 'tenure' => 'yearly'],
        paymentInput: [
            'payment_mode' => 'neft',
            'platform_billing_profile_id' => $profile->id,
            'payment_date' => '2026-12-07',
            'transaction_reference' => 'UTRNOREMARK001',
            'remark' => null,
            'activate_immediately' => true,
            'confirm_funds_received' => true,
        ],
    );

    expect($result['activated'])->toBeTrue()
        ->and($result['receipt']->remark)->toBeNull()
        ->and(bccomp((string) $result['receipt']->amount_received, (string) $quote['total_payable'], 2))->toBe(0)
        ->and(bccomp((string) $result['receipt']->allocated_amount, (string) $quote['total_payable'], 2))->toBe(0);
});

test('direct payment coupon and configured gst produce authoritative payable matching subscription invoice', function () {
    ['admin' => $admin, 'company' => $company, 'plan' => $plan, 'profile' => $profile] = directPaySetup();

    $policy = SubscriptionPricingPolicy::current()
        ?? SubscriptionPricingPolicy::query()->create([
            'id' => (string) Str::uuid(),
            'code' => 'default',
            'promo_codes_enabled' => true,
            'bundle_discount_enabled' => false,
            'period_discount_enabled' => false,
            'renewal_discount_enabled' => false,
            'mid_term_discount_enabled' => false,
            'proration_enabled' => true,
            'monetary_cap_enabled' => false,
            'monetary_cap_percent' => '0.00',
            'stacking_mode' => SubscriptionPricingPolicy::STACKING_HIGHEST_ONLY,
            'quote_expiry_minutes' => 60,
        ]);
    $policy->forceFill([
        'promo_codes_enabled' => true,
        'bundle_discount_enabled' => false,
        'period_discount_enabled' => false,
        'renewal_discount_enabled' => false,
        'mid_term_discount_enabled' => false,
        'monetary_cap_enabled' => false,
    ])->save();

    // Illustrative: ₹5,000 list − ₹500 coupon = ₹4,500 taxable @ configured 18% GST ⇒ ₹5,310 payable.
    $plan->forceFill(['annual_price' => '5000.00'])->save();

    SubscriptionPromoCode::query()->create([
        'id' => (string) Str::uuid(),
        'code' => 'DP500OFF',
        'discount_type' => SubscriptionPromoCode::TYPE_FIXED,
        'discount_value' => '500.00',
        'extra_months' => 0,
        'applicable_modules' => ['broker'],
        'starts_on' => '2025-01-01',
        'ends_on' => null,
        'max_uses' => null,
        'uses_count' => 0,
        'is_active' => true,
        'created_by_user_id' => $admin->id,
    ]);

    $quote = app(SubscriptionPurchaseService::class)->quote($company, [
        'plan_ids' => [$plan->id],
        'addon_ids' => [],
        'tenure' => 'yearly',
        'promo_code' => 'DP500OFF',
        'skip_quote_persist' => true,
    ]);

    expect($quote['billing_profile_configured'])->toBeTrue()
        ->and((string) $quote['subtotal_amount'])->toBe('5000.00')
        ->and((string) $quote['taxable_amount'])->toBe('4500.00')
        ->and((string) $quote['gst']['total_tax_amount'])->toBe('810.00')
        ->and((string) $quote['total_payable'])->toBe('5310.00');

    $result = app(DirectSubscriptionPaymentService::class)->record(
        actor: $admin,
        company: $company,
        quoteInput: [
            'plan_ids' => [$plan->id],
            'addon_ids' => [],
            'tenure' => 'yearly',
            'promo_code' => 'DP500OFF',
        ],
        paymentInput: [
            'payment_mode' => 'neft',
            'platform_billing_profile_id' => $profile->id,
            'payment_date' => '2026-12-07',
            'transaction_reference' => 'UTRCOUPONGST001',
            'remark' => null,
            'activate_immediately' => true,
            'confirm_funds_received' => true,
        ],
    );

    expect($result['activated'])->toBeTrue()
        ->and((string) $result['receipt']->amount_received)->toBe('5310.00');

    $invoice = SubscriptionInvoice::query()
        ->where('company_id', $company->id)
        ->orderByDesc('created_at')
        ->first();
    expect($invoice)->not->toBeNull()
        ->and((string) $invoice->taxable_amount)->toBe('4500.00')
        ->and((string) $invoice->total_tax_amount)->toBe('810.00')
        ->and((string) $invoice->amount)->toBe('5310.00');
});

test('direct payment quote endpoint accepts promo_code and create page omits amount received', function () {
    ['admin' => $admin, 'company' => $company, 'plan' => $plan] = directPaySetup();
    directPayLoginAs($admin);

    $this->get(route('admin.direct-payments.create', ['customer_company' => $company->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/direct-payments/create')
            ->missing('amount_received'));

    $response = $this->postJson(route('admin.direct-payments.quote'), [
        'customer_company' => $company->id,
        'plan_ids' => [$plan->id],
        'addon_ids' => [],
        'tenure' => 'yearly',
        'promo_code' => 'DOES-NOT-EXIST-XYZ',
    ]);

    // Invalid coupon should not silently succeed with a discounted payable.
    expect($response->status())->toBeIn([200, 422]);
    if ($response->status() === 200) {
        $payload = $response->json('quote');
        expect($payload['promo']['code'] ?? null)->toBeNull();
    }
});

test('uncleared cheque cannot activate', function () {
    ['admin' => $admin, 'company' => $company, 'plan' => $plan, 'profile' => $profile] = directPaySetup();
    $service = app(DirectSubscriptionPaymentService::class);

    $result = $service->record(
        actor: $admin,
        company: $company,
        quoteInput: ['plan_ids' => [$plan->id], 'addon_ids' => [], 'tenure' => 'yearly'],
        paymentInput: [
            'payment_mode' => 'cheque',
            'platform_billing_profile_id' => $profile->id,
            'payment_date' => '2026-12-07',
            'cheque_number' => 'CHQ778899',
            'remark' => 'Cheque deposited pending clearance.',
            'activate_immediately' => false,
        ],
    );

    expect(fn () => $service->verifyAndActivate($admin, $result['receipt'], confirmFundsReceived: true))
        ->toThrow(SubscriptionDomainException::class);
});

test('duplicate transaction reference is rejected', function () {
    ['admin' => $admin, 'company' => $company, 'plan' => $plan, 'profile' => $profile] = directPaySetup();
    $service = app(DirectSubscriptionPaymentService::class);

    $service->record(
        actor: $admin,
        company: $company,
        quoteInput: ['plan_ids' => [$plan->id], 'addon_ids' => [], 'tenure' => 'yearly'],
        paymentInput: [
            'payment_mode' => 'neft',
            'platform_billing_profile_id' => $profile->id,
            'payment_date' => '2026-12-07',
            'transaction_reference' => 'UTRDUPLICATE001',
            'remark' => 'First recording of this UTR.',
        ],
    );

    expect(fn () => $service->record(
        actor: $admin,
        company: $company,
        quoteInput: ['plan_ids' => [$plan->id], 'addon_ids' => [], 'tenure' => 'yearly'],
        paymentInput: [
            'payment_mode' => 'neft',
            'platform_billing_profile_id' => $profile->id,
            'payment_date' => '2026-12-07',
            'transaction_reference' => 'UTRDUPLICATE001',
            'remark' => 'Duplicate UTR must be rejected.',
        ],
    ))->toThrow(SubscriptionDomainException::class);
});

test('company owner cannot access direct payment admin endpoints', function () {
    ['owner' => $owner, 'company' => $company] = directPaySetup();
    directPayLoginAs($owner);

    $this->get(route('admin.direct-payments.create', ['customer_company' => $company->id]))
        ->assertForbidden();
});

test('authorized internal user can open create and index pages', function () {
    ['admin' => $admin, 'company' => $company] = directPaySetup();
    directPayLoginAs($admin);

    $this->get(route('admin.direct-payments.index'))
        ->assertOk();

    $this->get(route('admin.direct-payments.create', ['customer_company' => $company->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/direct-payments/create')
            ->has('company')
            ->has('payment_modes')
            ->has('receiving_accounts'));
});

test('addon upgrade via direct payment preserves common renewal date', function () {
    ['admin' => $admin, 'company' => $company, 'plan' => $plan, 'profile' => $profile] = directPaySetup();
    $service = app(DirectSubscriptionPaymentService::class);
    $purchase = app(SubscriptionPurchaseService::class);
    $catalogue = app(SubscriptionCatalogueAdminService::class)->activeCatalogue();

    $baseQuote = $purchase->quote($company, [
        'plan_ids' => [$plan->id],
        'addon_ids' => [],
        'tenure' => 'yearly',
        'skip_quote_persist' => true,
    ]);
    $base = $service->record(
        actor: $admin,
        company: $company,
        quoteInput: ['plan_ids' => [$plan->id], 'addon_ids' => [], 'tenure' => 'yearly'],
        paymentInput: [
            'payment_mode' => 'neft',
            'platform_billing_profile_id' => $profile->id,
            'payment_date' => '2026-12-07',
            'transaction_reference' => 'UTRBASEACTIVATE',
            'remark' => 'Base broker subscription activated.',
            'activate_immediately' => true,
            'confirm_funds_received' => true,
        ],
    );
    expect($base['activated'])->toBeTrue();

    $subscription = CompanySubscription::query()
        ->where('company_id', $company->id)
        ->where('status', 'active')
        ->firstOrFail();
    $renewal = $subscription->common_renewal_date?->toDateString();

    $addon = SubscriptionAddon::query()
        ->where('catalogue_version_id', $catalogue->id)
        ->where('is_active', true)
        ->where(function ($q): void {
            $q->where('code', 'like', '%lorry%')
                ->orWhere('code', 'like', '%voucher%')
                ->orWhere('name', 'like', '%Lorry%');
        })
        ->first();

    if ($addon === null) {
        $this->markTestSkipped('No lorry-hire / voucher addon in seeded catalogue.');
    }

    $upgradeQuote = $purchase->quote($company->fresh(), [
        'plan_ids' => [$plan->id],
        'addon_ids' => [$addon->id],
        'tenure' => 'yearly',
        'skip_quote_persist' => true,
    ]);

    $upgrade = $service->record(
        actor: $admin,
        company: $company->fresh(),
        quoteInput: [
            'plan_ids' => [$plan->id],
            'addon_ids' => [$addon->id],
            'tenure' => 'yearly',
        ],
        paymentInput: [
            'payment_mode' => 'upi',
            'platform_billing_profile_id' => $profile->id,
            'payment_date' => '2026-12-07',
            'transaction_reference' => 'UTRADDONACTIVATE',
            'remark' => 'Addon upgrade paid by UPI transfer.',
            'activate_immediately' => true,
            'confirm_funds_received' => true,
        ],
    );

    expect($upgrade['activated'])->toBeTrue();
    $subscription->refresh();
    expect($subscription->common_renewal_date?->toDateString())->toBe($renewal);
});
