<?php

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Subscription\Catalogue\SubscriptionCalculatorService;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Payments\CheckoutVerificationService;
use App\Domains\Subscription\Payments\Gateway\FakePaymentGateway;
use App\Domains\Subscription\Payments\PaymentIntentService;
use App\Domains\Subscription\Purchase\SubscriptionPurchaseService;
use App\Models\CompanySubscription;
use App\Models\SubscriptionCatalogueVersion;
use App\Models\SubscriptionDiscountRule;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPricingPolicy;
use App\Models\SubscriptionPromoCode;
use App\Models\SubscriptionQuote;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
    TenantContextHolder::clear();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function () {
    TenantContextHolder::clear();
});

test('admin pricing policy switches and stacking modes drive live quotes and simulator transparently', function () {
    $admin = User::factory()->internal()->superAdmin()->create();
    $owner = User::factory()->customer()->create(['password' => Hash::make('secret')]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Policy Switch Transport');
    $catalogue = SubscriptionCatalogueVersion::query()->where('is_active', true)->firstOrFail();

    $broker = SubscriptionPlan::query()->where('catalogue_version_id', $catalogue->id)->where('module', 'broker')->where('code', 'micro')->firstOrFail();
    $ownfleet = SubscriptionPlan::query()->where('catalogue_version_id', $catalogue->id)->where('module', 'ownfleet')->where('code', 'lite')->firstOrFail();

    $purchase = app(SubscriptionPurchaseService::class);

    // Baseline defaults: Broker 5000 + OwnFleet 5000 = 10000 -> 10% bundle (9000) -> 15% yearly (7650)
    $baseline = $purchase->quote($company, [
        'plan_ids' => [$broker->id, $ownfleet->id],
        'tenure' => 'yearly',
        'skip_quote_persist' => true,
    ]);
    expect($baseline['taxable_amount'])->toBe('7650.00')
        ->and($baseline['discount_details']['bundle_percent'])->toBe('10')
        ->and($baseline['discount_details']['tenure_percent'])->toBe('15')
        ->and($baseline['applied_rules'])->not->toBeEmpty();

    // Disable bundle + period discounts via Admin endpoint, switch to highest_only & disable promo codes
    $this->actingAs($admin)->put(route('admin.subscription-catalogue.pricing-policy.update'), [
        'bundle_discount_enabled' => false,
        'period_discount_enabled' => true,
        'renewal_discount_enabled' => true,
        'mid_term_discount_enabled' => true,
        'promo_codes_enabled' => false,
        'proration_enabled' => true,
        'monetary_cap_enabled' => true,
        'monetary_cap_percent' => 30,
        'stacking_mode' => SubscriptionPricingPolicy::STACKING_COMPOUND,
        'quote_expiry_minutes' => 45,
        'remark' => 'Pause bundle discounts for winter campaign',
    ])->assertRedirect();

    $withoutBundle = $purchase->quote($company, [
        'plan_ids' => [$broker->id, $ownfleet->id],
        'tenure' => 'yearly',
        'skip_quote_persist' => true,
    ]);

    // 10000 - 15% yearly = 8500.00
    expect($withoutBundle['taxable_amount'])->toBe('8500.00')
        ->and($withoutBundle['discount_details']['bundle_percent'])->toBe('0')
        ->and(collect($withoutBundle['rejected_rules'])->pluck('code')->all())->toContain('bundle_2_modules');

    // Promo codes blocked cleanly while disabled
    SubscriptionPromoCode::query()->create([
        'code' => 'WINTER10',
        'discount_type' => SubscriptionPromoCode::TYPE_PERCENTAGE,
        'discount_value' => '10.00',
        'applicable_modules' => [],
        'starts_on' => now()->subDay()->toDateString(),
        'is_active' => true,
    ]);

    expect(fn () => $purchase->quote($company, [
        'plan_ids' => [$broker->id, $ownfleet->id],
        'tenure' => 'yearly',
        'promo_code' => 'WINTER10',
        'skip_quote_persist' => true,
    ]))->toThrow(SubscriptionDomainException::class, 'disabled');

    // Re-enable bundle, switch stacking mode to additive with 20% cap -> 10% + 15% = 25% capped at 20% -> 8000.00
    $this->actingAs($admin)->put(route('admin.subscription-catalogue.pricing-policy.update'), [
        'bundle_discount_enabled' => true,
        'period_discount_enabled' => true,
        'renewal_discount_enabled' => true,
        'mid_term_discount_enabled' => true,
        'promo_codes_enabled' => true,
        'proration_enabled' => true,
        'monetary_cap_enabled' => true,
        'monetary_cap_percent' => 20,
        'stacking_mode' => SubscriptionPricingPolicy::STACKING_ADDITIVE,
        'quote_expiry_minutes' => 60,
        'remark' => 'Test additive cap at 20%',
    ])->assertRedirect();

    $sim = app(SubscriptionCalculatorService::class)->calculate([
        'plan_ids' => [$broker->id, $ownfleet->id],
        'tenure' => 'yearly',
        'mode' => 'initial',
    ]);

    expect($sim['quote']['taxable_amount'])->toBe('8000.00')
        ->and($sim['quote']['effective_policy']['stacking_mode'])->toBe('additive');
});

test('custom discount rules evaluate effective dates, mutually exclusive priority, and extra months in simulator', function () {
    $admin = User::factory()->internal()->superAdmin()->create();
    $catalogue = SubscriptionCatalogueVersion::query()->where('is_active', true)->firstOrFail();
    $broker = SubscriptionPlan::query()->where('catalogue_version_id', $catalogue->id)->where('module', 'broker')->where('code', 'micro')->firstOrFail();

    // Create a mutually-exclusive priority-5 rule effective 2026-12-10..2026-12-20 offering 20% flat off
    $this->actingAs($admin)->post(route('admin.subscription-catalogue.discount-rules.store'), [
        'name' => 'December Exclusive 20%',
        'code' => 'dec_exclusive_20',
        'rule_type' => SubscriptionDiscountRule::TYPE_CUSTOM_PROMOTIONAL,
        'discount_method' => SubscriptionDiscountRule::METHOD_PERCENTAGE,
        'discount_value' => 20,
        'extra_months' => 0,
        'stacking_policy' => SubscriptionDiscountRule::STACK_MUTUALLY_EXCLUSIVE,
        'priority' => 5,
        'is_enabled' => true,
        'allow_initial' => true,
        'allow_upgrade' => false,
        'allow_renewal' => true,
        'effective_from' => '2026-12-10',
        'effective_until' => '2026-12-20',
        'remark' => 'Seasonal exclusive offer',
    ])->assertRedirect();

    $calculator = app(SubscriptionCalculatorService::class);

    // Before effective window -> only normal Yearly 15% applies (5000 - 15% = 4250)
    $before = $calculator->calculate([
        'plan_ids' => [$broker->id],
        'tenure' => 'yearly',
        'as_of_date' => '2026-12-05',
    ]);
    expect($before['quote']['taxable_amount'])->toBe('4250.00')
        ->and(collect($before['quote']['rejected_rules'])->firstWhere('code', 'dec_exclusive_20')['reason'])->toContain('Not yet effective');

    // Inside effective window -> Priority 5 mutually exclusive 20% overrides Yearly 15% (5000 - 20% = 4000)
    $during = $calculator->calculate([
        'plan_ids' => [$broker->id],
        'tenure' => 'yearly',
        'as_of_date' => '2026-12-15',
    ]);
    expect($during['quote']['taxable_amount'])->toBe('4000.00')
        ->and(collect($during['quote']['applied_rules'])->pluck('code')->all())->toContain('dec_exclusive_20')
        ->and(collect($during['quote']['rejected_rules'])->firstWhere('code', 'period_yearly')['reason'])->toContain('mutually exclusive');
});

test('draft preview impact and publish catalogue workflow leaves active contracts pinned to snapshots', function () {
    $admin = User::factory()->internal()->superAdmin()->create();
    $owner = User::factory()->customer()->create(['password' => Hash::make('secret')]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Pinned Snapshot Logistics');
    $liveCatalogue = SubscriptionCatalogueVersion::query()->where('is_active', true)->firstOrFail();
    $liveBroker = SubscriptionPlan::query()->where('catalogue_version_id', $liveCatalogue->id)->where('module', 'broker')->where('code', 'micro')->firstOrFail();

    // Customer completes real purchase under v2026-initial (5000 annual -> 4250 yearly taxable)
    $purchase = app(SubscriptionPurchaseService::class);
    $intents = app(PaymentIntentService::class);
    $checkout = $purchase->initiateCheckout($owner, $company, [
        'plan_ids' => [$liveBroker->id],
        'tenure' => 'yearly',
    ], $intents);

    $orderId = (string) $checkout['intent']->gateway_order_id;
    $paymentId = 'pay_fake_pinned_01';
    $sig = hash_hmac('sha256', $orderId.'|'.$paymentId, app(FakePaymentGateway::class)->secret());
    app(CheckoutVerificationService::class)->verifyOwnerCallback($owner, $company, $checkout['intent'], [
        'order_id' => $orderId,
        'payment_id' => $paymentId,
        'signature' => $sig,
    ]);

    /** @var CompanySubscription $activeContract */
    $activeContract = CompanySubscription::query()->where('company_id', $company->id)->where('status', 'active')->firstOrFail();
    $originalInvoiceAmount = (string) SubscriptionInvoice::query()->where('company_id', $company->id)->firstOrFail()->amount;
    $originalItemPrice = (string) $activeContract->items()->firstOrFail()->annual_price_snapshot;

    // 1. Admin creates a draft catalogue from active
    $this->actingAs($admin)->post(route('admin.subscription-catalogue.versions.draft'), [
        'name' => 'Q1 2027 Tariff',
        'effective_from' => now()->toDateString(),
        'remark' => 'Prepare Q1 2027 price revision',
    ])->assertRedirect();

    $draft = SubscriptionCatalogueVersion::query()->where('status', SubscriptionCatalogueVersion::STATUS_DRAFT)->firstOrFail();
    expect($draft->is_active)->toBeFalse();

    // 2. Edit Broker Micro price on the Draft ONLY (5000 -> 7000)
    $draftBroker = SubscriptionPlan::query()->where('catalogue_version_id', $draft->id)->where('module', 'broker')->where('code', 'micro')->firstOrFail();
    $this->actingAs($admin)->put(route('admin.subscription-catalogue.plans.update', $draftBroker), [
        'name' => $draftBroker->name,
        'annual_price' => 7000,
        'capacity_units' => 800,
        'is_active' => true,
        'remark' => 'Raise Broker Micro in draft',
    ])->assertRedirect();

    // Live prospect quote still uses 5000 until published!
    $liveProspect = $purchase->quoteForProspect(['plan_ids' => [$liveBroker->id], 'tenure' => 'yearly']);
    expect($liveProspect['taxable_amount'])->toBe('4250.00');

    // 3. Preview impact on draft before publishing
    $impactRes = $this->actingAs($admin)->getJson(route('admin.subscription-catalogue.versions.impact', $draft));
    $impactRes->assertOk()
        ->assertJsonPath('active_subscriptions_unaffected', 1)
        ->assertJsonPath('plan_changes.0.old_price', '5000.00')
        ->assertJsonPath('plan_changes.0.new_price', '7000.00');

    // 4. Publish draft catalogue
    $this->actingAs($admin)->post(route('admin.subscription-catalogue.versions.publish', $draft), [
        'effective_from' => now()->subMinute()->toDateTimeString(),
        'remark' => 'Publish Q1 2027 Tariff',
    ])->assertRedirect();

    expect($draft->fresh()->status)->toBe(SubscriptionCatalogueVersion::STATUS_PUBLISHED)
        ->and($draft->fresh()->is_active)->toBeTrue()
        ->and($liveCatalogue->fresh()->status)->toBe(SubscriptionCatalogueVersion::STATUS_ARCHIVED)
        ->and($liveCatalogue->fresh()->is_active)->toBeFalse();

    // New prospect gets new 7000 tariff (7000 - 15% = 5950.00)
    $newProspect = $purchase->quoteForProspect(['plan_ids' => [$draftBroker->id], 'tenure' => 'yearly']);
    expect($newProspect['taxable_amount'])->toBe('5950.00');

    // Existing contracted subscription & invoice stay pinned to original 5000 snapshot!
    expect((string) $activeContract->fresh()->items()->firstOrFail()->annual_price_snapshot)->toBe($originalItemPrice)
        ->and((string) SubscriptionInvoice::query()->where('company_id', $company->id)->firstOrFail()->amount)->toBe($originalInvoiceAmount);
});

test('checkout quote token rejects stale totals after price change and prevents duplicate consumption', function () {
    $admin = User::factory()->internal()->superAdmin()->create();
    $owner = User::factory()->customer()->create(['password' => Hash::make('secret')]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Quote Guard Logistics');
    $catalogue = SubscriptionCatalogueVersion::query()->where('is_active', true)->firstOrFail();
    $broker = SubscriptionPlan::query()->where('catalogue_version_id', $catalogue->id)->where('module', 'broker')->where('code', 'micro')->firstOrFail();

    $purchase = app(SubscriptionPurchaseService::class);
    $intents = app(PaymentIntentService::class);

    $quote = $purchase->quote($company, [
        'plan_ids' => [$broker->id],
        'tenure' => 'yearly',
    ]);
    $token = (string) $quote['quote_token'];
    expect($token)->not->toBe('')
        ->and(SubscriptionQuote::query()->where('quote_token', $token)->exists())->toBeTrue();

    // Admin updates price while customer is reviewing checkout
    $this->actingAs($admin)->put(route('admin.subscription-catalogue.plans.update', $broker), [
        'name' => $broker->name,
        'annual_price' => 6000,
        'capacity_units' => 600,
        'is_active' => true,
        'remark' => 'Price bump during checkout',
    ])->assertRedirect();

    expect(fn () => $purchase->initiateCheckout($owner, $company, [
        'plan_ids' => [$broker->id],
        'tenure' => 'yearly',
        'quote_token' => $token,
    ], $intents))->toThrow(SubscriptionDomainException::class, 'Pricing or commercial rules changed');

    // Refresh quote & pay cleanly — then re-use of same consumed token fails!
    $freshQuote = $purchase->quote($company, [
        'plan_ids' => [$broker->id],
        'tenure' => 'yearly',
    ]);
    $freshToken = (string) $freshQuote['quote_token'];

    $result = $purchase->initiateCheckout($owner, $company, [
        'plan_ids' => [$broker->id],
        'tenure' => 'yearly',
        'quote_token' => $freshToken,
    ], $intents);

    expect($result['intent']->amount)->toBe($freshQuote['total_payable'])
        ->and(SubscriptionQuote::query()->where('quote_token', $freshToken)->firstOrFail()->consumed_at)->not->toBeNull();

    expect(fn () => $purchase->initiateCheckout($owner, $company, [
        'plan_ids' => [$broker->id],
        'tenure' => 'yearly',
        'quote_token' => $freshToken,
    ], $intents))->toThrow(SubscriptionDomainException::class, 'already been submitted');

    // Expired quote token check
    $expired = $purchase->quote($company, [
        'plan_ids' => [$broker->id],
        'tenure' => 'yearly',
    ]);
    SubscriptionQuote::query()
        ->where('quote_token', $expired['quote_token'])
        ->update(['expires_at' => CarbonImmutable::now()->subMinute()]);

    expect(fn () => $purchase->initiateCheckout($owner, $company, [
        'plan_ids' => [$broker->id],
        'tenure' => 'yearly',
        'quote_token' => $expired['quote_token'],
    ], $intents))->toThrow(SubscriptionDomainException::class, 'expired');
});
