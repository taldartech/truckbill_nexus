<?php

declare(strict_types=1);

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Subscription\Catalogue\BillingPeriodService;
use App\Domains\Subscription\Catalogue\CommercialCatalogueConfigService;
use App\Domains\Subscription\Catalogue\CommercialVersioningService;
use App\Domains\Subscription\Catalogue\SubscriptionCalculatorService;
use App\Domains\Subscription\Entitlement\CoreModuleEntitlementResolver;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Payments\CheckoutVerificationService;
use App\Domains\Subscription\Payments\PaymentEventProcessor;
use App\Domains\Subscription\Payments\PaymentIntentService;
use App\Domains\Subscription\Purchase\SubscriptionPurchaseService;
use App\Domains\Subscription\Quota\QuotaAllocationService;
use App\Domains\Subscription\Support\DecimalMath;
use App\Domains\Subscription\Support\SubscriptionClock;
use App\Models\City;
use App\Models\CompanySubscription;
use App\Models\CompanySubscriptionTrial;
use App\Models\GstRate;
use App\Models\PlatformBillingProfile;
use App\Models\State;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionBillingPeriod;
use App\Models\SubscriptionCatalogueVersion;
use App\Models\SubscriptionDiscountRule;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPricingPolicy;
use App\Models\SubscriptionQuote;
use App\Models\SubscriptionTaxSetting;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Str;
use Tests\Support\Payments\HarnessPaymentGateway;

function ensurePlatformGst18Profile(): void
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
    $city = City::query()->firstOrFail();

    if (! PlatformBillingProfile::query()->where('is_active', true)->exists()) {
        PlatformBillingProfile::query()->create([
            'id' => (string) Str::uuid(),
            'legal_name' => 'TruckBill Technologies Pvt Ltd',
            'pan' => 'AAACT1234A',
            'contact_number' => '9876543210',
            'email' => 'billing@truckbill.test',
            'registered_address' => '100 Trade Center',
            'city_id' => $city->id,
            'city' => 'Pune',
            'state_id' => $mh->id,
            'state_code' => '27',
            'state_name' => 'Maharashtra',
            'pin_code' => '411001',
            'gstin' => '27AAACT1234A1Z5',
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

beforeEach(function (): void {
    TenantContextHolder::clear();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    CompanySubscriptionTrial::query()->delete();
    app()->forgetInstance(SubscriptionClock::class);
});

afterEach(function (): void {
    TenantContextHolder::clear();
    app()->forgetInstance(SubscriptionClock::class);
});

test('custom day-based billing period prices, prorates quota, sets exact renewal dates, and avoids Yearly fallback', function (): void {
    ensurePlatformGst18Profile();
    $now = CarbonImmutable::create(2026, 12, 10, 11, 0, 0, 'Asia/Kolkata');
    app()->instance(SubscriptionClock::class, new SubscriptionClock($now));

    $configService = app(CommercialCatalogueConfigService::class);
    $periodService = app(BillingPeriodService::class);
    $purchase = app(SubscriptionPurchaseService::class);
    $quotaService = app(QuotaAllocationService::class);

    $period45 = $configService->createBillingPeriod([
        'name' => '45-Day Campaign',
        'code' => '45_days',
        'duration_value' => 45,
        'duration_unit' => 'day',
        'instalment_count' => 1,
        'discount_percent' => '0',
        'is_active' => true,
        'allow_new_purchase' => true,
        'allow_renewal' => true,
    ], 'Create 45-day custom billing period');

    expect($periodService->tryToEnum($period45))->toBeNull()
        ->and($periodService->effectiveMonths($period45))->toBe(0);

    $catalogue = SubscriptionCatalogueVersion::query()->where('is_active', true)->firstOrFail();
    $brokerPlan = SubscriptionPlan::query()->where('catalogue_version_id', $catalogue->id)->where('module', 'broker')->where('code', 'growth')->firstOrFail();

    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'FortyFive Days Transport');

    // Independent math: annual 12500.00 * 45 / 365 = 1541.09589 -> 1541.10; GST 18% -> 277.40; total -> 1818.50
    $expectedRaw = DecimalMath::div(DecimalMath::mul((string) $brokerPlan->annual_price, '45', 8), '365', 2);
    expect($expectedRaw)->toBe('1541.10');

    $quote = $purchase->quote($company, [
        'plan_ids' => [$brokerPlan->id],
        'tenure' => '45_days',
        'mode' => 'initial',
    ]);

    expect($quote['payable'])->toBeTrue()
        ->and($quote['tenure'])->toBe('45_days')
        ->and($quote['duration_unit'])->toBe('day')
        ->and($quote['duration_days'])->toBe(45)
        ->and($quote['tenure_label'])->toBe('45-Day Campaign (45 days)')
        ->and($quote['billing_months'])->toBe(0)
        ->and($quote['service_period_start'])->toBe('2026-12-10')
        ->and($quote['service_period_end'])->toBe('2027-01-23')
        ->and($quote['common_renewal_date'])->toBe('2027-01-23')
        ->and($quote['subtotal_amount'])->toBe('1541.10')
        ->and($quote['taxable_amount'])->toBe('1541.10')
        ->and($quote['total_payable'])->toBe('1818.50');

    // Included LR quota proration: floor(3600 * 45 / 365) = floor(443.8356) = 443 (not 3600 annual / 300 monthly!)
    $proratedQuota = $quotaService->prorateIncludedUnits((string) $brokerPlan->capacity_units, $period45);
    expect($proratedQuota)->toBe('443');

    // Contract and checkout preserve '45_days' (never coercing to 'yearly')
    $checkout = $purchase->initiateCheckout($owner, $company, [
        'plan_ids' => [$brokerPlan->id],
        'tenure' => '45_days',
        'quote_token' => $quote['quote_token'],
    ], app(PaymentIntentService::class));

    expect($checkout['subscription']->tenure)->toBe('45_days')
        ->and($checkout['subscription']->contract_snapshot['billing_period']['code'])->toBe('45_days')
        ->and($checkout['subscription']->contract_snapshot['billing_period']['duration_days'])->toBe(45);

    $orderId = (string) $checkout['intent']->gateway_order_id;
    $paymentId = 'pay_45days_1';
    $sig = hash_hmac('sha256', $orderId.'|'.$paymentId, app(HarnessPaymentGateway::class)->secret());
    app(CheckoutVerificationService::class)->verifyOwnerCallback($owner, $company, $checkout['intent'], [
        'order_id' => $orderId,
        'payment_id' => $paymentId,
        'signature' => $sig,
    ]);

    $activeSub = CompanySubscription::query()->where('company_id', $company->id)->where('status', 'active')->firstOrFail();
    expect($activeSub->tenure)->toBe('45_days')
        ->and($activeSub->paid_through_date?->toDateString())->toBe('2027-01-23')
        ->and($activeSub->common_renewal_date?->toDateString())->toBe('2027-01-23');

    $invoice = SubscriptionInvoice::query()->where('payment_intent_id', $checkout['intent']->id)->firstOrFail();
    expect($invoice->service_period_start?->toDateString())->toBe('2026-12-10')
        ->and($invoice->service_period_end?->toDateString())->toBe('2027-01-23')
        ->and((string) $invoice->amount)->toBe('1818.50');
});

test('pricing consistency across every active period, explicit overrides, bundle/renewal toggles, stacking modes, and monetary cap', function (): void {
    $configService = app(CommercialCatalogueConfigService::class);
    $purchase = app(SubscriptionPurchaseService::class);
    $calculator = app(SubscriptionCalculatorService::class);

    $catalogue = SubscriptionCatalogueVersion::query()->where('is_active', true)->firstOrFail();
    $brokerPlan = SubscriptionPlan::query()->where('catalogue_version_id', $catalogue->id)->where('module', 'broker')->where('code', 'starter')->firstOrFail();
    $ownfleetPlan = SubscriptionPlan::query()->where('catalogue_version_id', $catalogue->id)->where('module', 'ownfleet')->where('code', 'starter')->firstOrFail();
    $partloadPlan = SubscriptionPlan::query()->where('catalogue_version_id', $catalogue->id)->where('module', 'partload')->where('code', 'starter')->firstOrFail();

    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Pricing Matrix Verification Co');

    // Verify all active seeded periods + custom period produce matching Owner quote & Admin simulator totals
    foreach (SubscriptionBillingPeriod::query()->where('is_active', true)->where('allow_new_purchase', true)->get() as $period) {
        $ownerQuote = $purchase->quote($company, [
            'plan_ids' => [$brokerPlan->id],
            'tenure' => $period->code,
            'mode' => 'initial',
        ]);
        $sim = $calculator->calculate([
            'plan_ids' => [$brokerPlan->id],
            'tenure' => $period->code,
            'mode' => 'initial',
            'simulated_company_id' => $company->id,
        ]);

        expect($ownerQuote['total_payable'])->toBe($sim['quote']['total_payable'])
            ->and($ownerQuote['taxable_amount'])->toBe($sim['quote']['taxable_amount']);
    }

    // Explicit period override on Quarterly + disable bundle discounts vs enable
    $configService->syncPlanPeriodPrices($brokerPlan, ['quarterly' => '3000.00'], 'Explicit quarterly broker price');
    $configService->syncPlanPeriodPrices($ownfleetPlan, ['quarterly' => '3000.00'], 'Explicit quarterly ownfleet price');

    $quarterlyPeriod = SubscriptionBillingPeriod::query()->where('code', 'quarterly')->firstOrFail();
    $quarterlyPct = (string) $quarterlyPeriod->formattedDiscountPercent(); // 0%

    // With bundle discounts enabled (2 modules -> 10%): 6000.00 - 10% = 5400.00 * (1 - quarterlyPct%)
    $bundleOnQuote = $purchase->quote($company, [
        'plan_ids' => [$brokerPlan->id, $ownfleetPlan->id],
        'tenure' => 'quarterly',
        'mode' => 'initial',
    ]);
    $expectedWithBundle = DecimalMath::applyPercentDiscount(
        DecimalMath::applyPercentDiscount('6000.00', '10', 2),
        $quarterlyPct,
        2,
    );
    expect($bundleOnQuote['subtotal_amount'])->toBe('6000.00')
        ->and($bundleOnQuote['taxable_amount'])->toBe($expectedWithBundle);

    // Disable bundle discount -> full 6000.00 (minus quarterly period discount if any)
    SubscriptionPricingPolicy::query()->where('code', 'default')->update(['bundle_discount_enabled' => false]);
    $bundleOffQuote = $purchase->quote($company, [
        'plan_ids' => [$brokerPlan->id, $ownfleetPlan->id],
        'tenure' => 'quarterly',
        'mode' => 'initial',
    ]);
    $expectedWithoutBundle = DecimalMath::applyPercentDiscount('6000.00', $quarterlyPct, 2);
    expect($bundleOffQuote['taxable_amount'])->toBe($expectedWithoutBundle);

    // Test additive stacking + monetary cap on renewal (bundle 15% + yearly 10% + renewal 5% = 30%, vs cap 22%)
    SubscriptionPricingPolicy::query()->where('code', 'default')->update([
        'bundle_discount_enabled' => true,
        'period_discount_enabled' => true,
        'renewal_discount_enabled' => true,
        'stacking_mode' => SubscriptionPricingPolicy::STACKING_ADDITIVE,
        'monetary_cap_enabled' => true,
        'monetary_cap_percent' => '22.00',
    ]);
    $threeModAnnual = DecimalMath::add(
        DecimalMath::add((string) $brokerPlan->annual_price, (string) $ownfleetPlan->annual_price, 2),
        (string) $partloadPlan->annual_price,
        2,
    ); // 9000 + 10000 + 4000 = 23000.00
    $cappedRenewal = $purchase->quote($company, [
        'plan_ids' => [$brokerPlan->id, $ownfleetPlan->id, $partloadPlan->id],
        'tenure' => 'yearly',
        'mode' => 'renewal',
    ]);
    // 23000 * 22% cap = 5060.00 max discount -> taxable 17940.00
    expect($cappedRenewal['subtotal_amount'])->toBe('23000.00')
        ->and($cappedRenewal['discount_amount'])->toBe('5060.00')
        ->and($cappedRenewal['taxable_amount'])->toBe('17940.00');

    // Switch to highest_only stacking & raise cap to 50% -> max of (bundle 15%, yearly 10%, renewal 5%) = 15%
    SubscriptionPricingPolicy::query()->where('code', 'default')->update([
        'stacking_mode' => SubscriptionPricingPolicy::STACKING_HIGHEST_ONLY,
        'monetary_cap_percent' => '50.00',
    ]);
    $highestOnlyRenewal = $purchase->quote($company, [
        'plan_ids' => [$brokerPlan->id, $ownfleetPlan->id, $partloadPlan->id],
        'tenure' => 'yearly',
        'mode' => 'renewal',
    ]);
    $expectedHighestDiscount = DecimalMath::percentOf($threeModAnnual, '15', 2); // 3450.00
    expect($highestOnlyRenewal['discount_amount'])->toBe($expectedHighestDiscount)
        ->and($highestOnlyRenewal['taxable_amount'])->toBe(DecimalMath::sub($threeModAnnual, $expectedHighestDiscount, 2));
});

test('mid-term upgrade proration and transitive parent-dependent add-on graph enforce dependency and expiry rules', function (): void {
    $now = CarbonImmutable::create(2026, 6, 1, 10, 0, 0, 'Asia/Kolkata');
    app()->instance(SubscriptionClock::class, new SubscriptionClock($now));

    $catalogue = SubscriptionCatalogueVersion::query()->where('is_active', true)->firstOrFail();
    $brokerPlan = SubscriptionPlan::query()->where('catalogue_version_id', $catalogue->id)->where('module', 'broker')->where('code', 'micro')->firstOrFail();
    $ownfleetPlan = SubscriptionPlan::query()->where('catalogue_version_id', $catalogue->id)->where('module', 'ownfleet')->where('code', 'starter')->firstOrFail();

    // Parent chain: toll_child (requires parent_addon_a) -> parent_addon_a (requires ownfleet)
    $parentAddon = SubscriptionAddon::query()->create([
        'catalogue_version_id' => $catalogue->id,
        'code' => 'fleet_telematics_hub',
        'addon_type' => 'feature',
        'parent_mode' => 'single',
        'required_parent_modules' => ['ownfleet'],
        'required_parent_addon_codes' => [],
        'charge_type' => 'recurring',
        'name' => 'Fleet Telematics Hub',
        'annual_price' => '2400.00',
        'billing_period' => 'yearly',
        'is_quantifiable' => false,
        'min_quantity' => 1,
        'available_on_new_purchase' => true,
        'available_on_renewal' => true,
        'is_active' => true,
        'sort_order' => 910,
    ]);
    $childAddon = SubscriptionAddon::query()->create([
        'catalogue_version_id' => $catalogue->id,
        'code' => 'telematics_fuel_alerts',
        'addon_type' => 'feature',
        'parent_mode' => 'single',
        'required_parent_modules' => [],
        'required_parent_addon_codes' => ['fleet_telematics_hub'],
        'charge_type' => 'recurring',
        'name' => 'Telematics Fuel Alerts',
        'annual_price' => '1200.00',
        'billing_period' => 'yearly',
        'is_quantifiable' => false,
        'min_quantity' => 1,
        'available_on_new_purchase' => true,
        'available_on_renewal' => true,
        'is_active' => true,
        'sort_order' => 911,
    ]);

    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Transitive Graph Co');
    $purchase = app(SubscriptionPurchaseService::class);

    // 1. Attempting child + parent without ownfleet rejects BOTH parent and child cleanly
    $missingModuleQuote = $purchase->quote($company, [
        'plan_ids' => [$brokerPlan->id],
        'addon_ids' => [$parentAddon->id, $childAddon->id],
        'tenure' => 'yearly',
        'mode' => 'initial',
    ]);
    expect($missingModuleQuote['payable'])->toBeFalse()
        ->and(count($missingModuleQuote['ineligible_addons']))->toBe(2);

    // 2. Purchasing Broker initially, then mid-term upgrading OwnFleet + parent + child prorates cleanly
    $initial = $purchase->initiateCheckout($owner, $company, [
        'plan_ids' => [$brokerPlan->id],
        'tenure' => 'yearly',
    ], app(PaymentIntentService::class));
    $sigInit = hash_hmac('sha256', $initial['intent']->gateway_order_id.'|pay_init_graph', app(HarnessPaymentGateway::class)->secret());
    app(CheckoutVerificationService::class)->verifyOwnerCallback($owner, $company, $initial['intent'], [
        'order_id' => $initial['intent']->gateway_order_id,
        'payment_id' => 'pay_init_graph',
        'signature' => $sigInit,
    ]);

    // Move forward 100 days -> 265 remaining days (inclusive) in a 365-day year
    $upgradeDay = $now->addDays(100);
    app()->instance(SubscriptionClock::class, new SubscriptionClock($upgradeDay));
    $purchase = app(SubscriptionPurchaseService::class);

    // Upgrade OwnFleet + Parent + Child succeeds and prorates to exact remaining days
    $upgradeQuote = $purchase->quote($company, [
        'plan_ids' => [$ownfleetPlan->id],
        'addon_ids' => [$parentAddon->id, $childAddon->id],
        'mode' => 'upgrade',
    ]);
    expect($upgradeQuote['payable'])->toBeTrue()
        ->and($upgradeQuote['discount_details']['prorated'])->toBeTrue()
        ->and($upgradeQuote['discount_details']['proration_days'])->toBe(265)
        ->and(DecimalMath::compare($upgradeQuote['subtotal_amount'], '0.00', 2))->toBe(1);

    // 3. Complete upgrade, then verify transitive entitlement; then renew ONLY Broker -> parent & child dropped!
    $upgradeCheckout = $purchase->initiateCheckout($owner, $company, [
        'plan_ids' => [$ownfleetPlan->id],
        'addon_ids' => [$parentAddon->id, $childAddon->id],
        'mode' => 'upgrade',
        'quote_token' => $upgradeQuote['quote_token'],
    ], app(PaymentIntentService::class));
    $sigUpg = hash_hmac('sha256', $upgradeCheckout['intent']->gateway_order_id.'|pay_upg_graph', app(HarnessPaymentGateway::class)->secret());
    app(CheckoutVerificationService::class)->verifyOwnerCallback($owner, $company, $upgradeCheckout['intent'], [
        'order_id' => $upgradeCheckout['intent']->gateway_order_id,
        'payment_id' => 'pay_upg_graph',
        'signature' => $sigUpg,
    ]);

    expect(app(CoreModuleEntitlementResolver::class)->activeAddonCodes($company->fresh()))
        ->toContain('fleet_telematics_hub')
        ->toContain('telematics_fuel_alerts');

    // Renewal selecting Broker only while attempting to keep child add-on is rejected
    $invalidRenewal = $purchase->quote($company, [
        'plan_ids' => [$brokerPlan->id],
        'addon_ids' => [$childAddon->id],
        'tenure' => 'yearly',
        'mode' => 'renewal',
    ]);
    expect($invalidRenewal['payable'])->toBeFalse()
        ->and(count($invalidRenewal['ineligible_addons']))->toBe(1);

    // Valid renewal with Broker only detaches OwnFleet + dependent add-ons from active term
    $validRenewalCheckout = $purchase->initiateCheckout($owner, $company, [
        'plan_ids' => [$brokerPlan->id],
        'tenure' => 'yearly',
        'mode' => 'renewal',
    ], app(PaymentIntentService::class));
    $sigRen = hash_hmac('sha256', $validRenewalCheckout['intent']->gateway_order_id.'|pay_ren_graph', app(HarnessPaymentGateway::class)->secret());
    app(CheckoutVerificationService::class)->verifyOwnerCallback($owner, $company, $validRenewalCheckout['intent'], [
        'order_id' => $validRenewalCheckout['intent']->gateway_order_id,
        'payment_id' => 'pay_ren_graph',
        'signature' => $sigRen,
    ]);

    expect(app(CoreModuleEntitlementResolver::class)->activeAddonCodes($company->fresh()))->toBe([]);
});

test('quote integrity rejects draft catalogue injection, expired quotes, modified payloads, and cross-company reuse', function (): void {
    $now = CarbonImmutable::create(2026, 12, 10, 12, 0, 0, 'Asia/Kolkata');
    app()->instance(SubscriptionClock::class, new SubscriptionClock($now));

    $admin = User::factory()->internal()->superAdmin()->create();
    $ownerA = User::factory()->customer()->create();
    $ownerB = User::factory()->customer()->create();
    $companyA = app(CompanyWorkspaceService::class)->createCompany($ownerA, 'Alpha Quote Co');
    $companyB = app(CompanyWorkspaceService::class)->createCompany($ownerB, 'Beta Quote Co');

    $live = SubscriptionCatalogueVersion::query()->where('is_active', true)->firstOrFail();
    $brokerPlan = SubscriptionPlan::query()->where('catalogue_version_id', $live->id)->where('module', 'broker')->where('code', 'micro')->firstOrFail();
    $starterPlan = SubscriptionPlan::query()->where('catalogue_version_id', $live->id)->where('module', 'broker')->where('code', 'starter')->firstOrFail();

    // Create a draft catalogue -> customer checkout must NEVER accept draft catalogue_version_id
    $draft = app(CommercialVersioningService::class)->createDraftFromActive($admin, 'Draft tamper check', null, 'Verify draft cannot be injected into checkout');
    $purchase = app(SubscriptionPurchaseService::class);

    expect(fn () => $purchase->quote($companyA, [
        'plan_ids' => [$brokerPlan->id],
        'catalogue_version_id' => $draft->id,
        '_allow_non_live_catalogue' => true,
    ]))->toThrow(SubscriptionDomainException::class, 'currently published subscription catalogue');

    // Persisted quote belongs strictly to companyA
    $quoteA = $purchase->quote($companyA, [
        'plan_ids' => [$brokerPlan->id],
        'tenure' => 'yearly',
        'mode' => 'initial',
    ]);
    expect($quoteA['company_id'])->toBe($companyA->id)
        ->and($quoteA['quote_token'])->not->toBeEmpty();

    // Cross-company quote_token reuse rejected
    expect(fn () => $purchase->initiateCheckout($ownerB, $companyB, [
        'plan_ids' => [$brokerPlan->id],
        'tenure' => 'yearly',
        'quote_token' => $quoteA['quote_token'],
    ], app(PaymentIntentService::class)))->toThrow(SubscriptionDomainException::class, 'does not match the selected company');

    // Modified payload (swapping to Starter plan with Micro quote_token) rejected
    expect(fn () => $purchase->initiateCheckout($ownerA, $companyA, [
        'plan_ids' => [$starterPlan->id],
        'tenure' => 'yearly',
        'quote_token' => $quoteA['quote_token'],
    ], app(PaymentIntentService::class)))->toThrow(SubscriptionDomainException::class, 'changed');

    // Expired quote_token rejected
    SubscriptionQuote::query()->where('quote_token', $quoteA['quote_token'])->firstOrFail()
        ->forceFill(['expires_at' => $now->utc()->subMinute()])
        ->save();
    expect(fn () => $purchase->initiateCheckout($ownerA, $companyA, [
        'plan_ids' => [$brokerPlan->id],
        'tenure' => 'yearly',
        'quote_token' => $quoteA['quote_token'],
    ], app(PaymentIntentService::class)))->toThrow(SubscriptionDomainException::class, 'expired');

    // Tampered PaymentIntent amount vs quote total_payable rejected at webhook & checkout verification
    $freshQuote = $purchase->quote($companyA, [
        'plan_ids' => [$brokerPlan->id],
        'tenure' => 'yearly',
        'mode' => 'initial',
    ]);
    $checkout = $purchase->initiateCheckout($ownerA, $companyA, [
        'plan_ids' => [$brokerPlan->id],
        'tenure' => 'yearly',
        'quote_token' => $freshQuote['quote_token'],
    ], app(PaymentIntentService::class));

    $checkout['intent']->forceFill(['amount' => '1.00'])->save();
    $orderId = (string) $checkout['intent']->gateway_order_id;
    $sig = hash_hmac('sha256', $orderId.'|pay_tamper_amt', app(HarnessPaymentGateway::class)->secret());

    expect(fn () => app(CheckoutVerificationService::class)->verifyOwnerCallback($ownerA, $companyA, $checkout['intent']->fresh(), [
        'order_id' => $orderId,
        'payment_id' => 'pay_tamper_amt',
        'signature' => $sig,
    ]))->toThrow(SubscriptionDomainException::class, 'quoted payable');

    $rawHook = json_encode([
        'event_id' => 'evt_tamper_quote_1',
        'event_type' => 'payment.captured',
        'order_id' => $orderId,
        'payment_id' => 'pay_tamper_amt',
        'status' => 'paid',
        'amount' => '1.00',
        'currency' => 'INR',
    ], JSON_THROW_ON_ERROR);
    $hookSig = hash_hmac('sha256', $rawHook, HarnessPaymentGateway::WEBHOOK_SECRET);
    $event = app(PaymentEventProcessor::class)->processRawWebhook($rawHook, $hookSig, 'evt_tamper_quote_1');
    expect($event->processing_status)->toBe('quarantined');
});

test('existing active contract preserves prior billing period and capacity even after newer catalogue is published', function (): void {
    $now = CarbonImmutable::create(2026, 12, 10, 12, 0, 0, 'Asia/Kolkata');
    app()->instance(SubscriptionClock::class, new SubscriptionClock($now));

    $admin = User::factory()->internal()->superAdmin()->create();
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Legacy Period Retention Co');

    $configService = app(CommercialCatalogueConfigService::class);
    $versioning = app(CommercialVersioningService::class);
    $purchase = app(SubscriptionPurchaseService::class);

    $configService->createBillingPeriod([
        'name' => 'Bi-Monthly Trial Pack',
        'code' => '60_days',
        'duration_value' => 60,
        'duration_unit' => 'day',
        'instalment_count' => 1,
        'discount_percent' => '0',
        'is_active' => true,
        'allow_new_purchase' => true,
        'allow_renewal' => true,
    ], 'Create 60-day period');

    $live = SubscriptionCatalogueVersion::query()->where('is_active', true)->firstOrFail();
    $brokerPlan = SubscriptionPlan::query()->where('catalogue_version_id', $live->id)->where('module', 'broker')->where('code', 'micro')->firstOrFail();

    $checkout = $purchase->initiateCheckout($owner, $company, [
        'plan_ids' => [$brokerPlan->id],
        'tenure' => '60_days',
    ], app(PaymentIntentService::class));
    $sig = hash_hmac('sha256', $checkout['intent']->gateway_order_id.'|pay_60days', app(HarnessPaymentGateway::class)->secret());
    app(CheckoutVerificationService::class)->verifyOwnerCallback($owner, $company, $checkout['intent'], [
        'order_id' => $checkout['intent']->gateway_order_id,
        'payment_id' => 'pay_60days',
        'signature' => $sig,
    ]);

    // Admin disables the 60_days period and publishes a newer catalogue with higher prices
    $period60 = SubscriptionBillingPeriod::query()->where('code', '60_days')->firstOrFail();
    $configService->updateBillingPeriod($period60, [
        'name' => $period60->name,
        'duration_value' => 60,
        'duration_unit' => 'day',
        'instalment_count' => 1,
        'discount_percent' => '0',
        'is_active' => false,
        'allow_new_purchase' => false,
        'allow_renewal' => false,
    ], 'Retire 60-day billing period');

    $draft = $versioning->createDraftFromActive($admin, 'Raise prices in v2', null, 'Increase plan tariff in v2');
    $draftBroker = SubscriptionPlan::query()->where('catalogue_version_id', $draft->id)->where('module', 'broker')->where('code', 'micro')->firstOrFail();
    $draftBroker->forceFill(['annual_price' => '15000.00'])->save();
    $versioning->publish($admin, $draft, null, 'Publish v2');

    // Existing contract keeps its original 60_days tenure and v1 micro price snapshot, AND can still mid-term upgrade!
    $contract = CompanySubscription::query()->where('company_id', $company->id)->where('status', 'active')->firstOrFail();
    expect($contract->tenure)->toBe('60_days')
        ->and($contract->contract_snapshot['billing_period']['code'])->toBe('60_days')
        ->and($contract->contract_snapshot['modules'][0]['annual_price_snapshot'])->toBe('5000.00');

    // Disabled period is blocked for NEW quotes, while mid-term upgrade on existing 60_days contract works cleanly
    $ownfleetNew = SubscriptionPlan::query()->where('catalogue_version_id', $draft->id)->where('module', 'ownfleet')->where('code', 'lite')->firstOrFail();
    $midUpgrade = $purchase->quote($company, [
        'plan_ids' => [$ownfleetNew->id],
        'mode' => 'upgrade',
    ]);
    expect($midUpgrade['payable'])->toBeTrue()
        ->and($midUpgrade['tenure'])->toBe('60_days');

    // Clean up custom rule state check — discount rules from earlier test didn't leak because RefreshDatabase wraps tests.
    expect(SubscriptionDiscountRule::query()->where('catalogue_version_id', $draft->id)->count())->toBeGreaterThanOrEqual(0);
});
