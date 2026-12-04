<?php

declare(strict_types=1);

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Subscription\Capacity\CompanyCapacityService;
use App\Domains\Subscription\Catalogue\CommercialVersioningService;
use App\Domains\Subscription\Catalogue\EffectiveCatalogueResolver;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Payments\CheckoutVerificationService;
use App\Domains\Subscription\Payments\Gateway\FakePaymentGateway;
use App\Domains\Subscription\Payments\PaymentIntentService;
use App\Domains\Subscription\Purchase\SubscriptionPurchaseService;
use App\Domains\Subscription\Support\SubscriptionClock;
use App\Models\CompanySubscription;
use App\Models\SubscriptionCatalogueVersion;
use App\Models\SubscriptionIncludedCapacityRule;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\CommercialConfigurationSeeder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

beforeEach(function (): void {
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new CommercialConfigurationSeeder)->run();
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

test('effective catalogue resolver enforces boundary timestamps, scheduled versions, and multiple scheduled priority', function (): void {
    $t0 = CarbonImmutable::parse('2026-12-01 10:00:00 UTC');
    CarbonImmutable::setTestNow($t0);
    app(SubscriptionClock::class)->freeze($t0);

    $admin = User::factory()->internal()->superAdmin()->create();
    $owner = User::factory()->customer()->create(['password' => Hash::make('secret')]);
    $companyNoPaid = app(CompanyWorkspaceService::class)->createCompany($owner, 'Boundary Check Logistics');

    $resolver = app(EffectiveCatalogueResolver::class);
    $versioning = app(CommercialVersioningService::class);
    $capacity = app(CompanyCapacityService::class);
    $purchase = app(SubscriptionPurchaseService::class);

    $baseLive = $resolver->resolveLiveOrFail();
    $baseBroker = SubscriptionPlan::query()->where('catalogue_version_id', $baseLive->id)->where('module', 'broker')->where('code', 'micro')->firstOrFail();

    // 1. Draft creation: edit price and capacity in draft ONLY
    $draft1 = $versioning->createDraftFromActive($admin, 'Draft T+5', $t0->addDays(5), 'Schedule T+5 price increase');
    SubscriptionPlan::query()
        ->where('catalogue_version_id', $draft1->id)
        ->where('module', 'broker')
        ->where('code', 'micro')
        ->update(['annual_price' => '7500.00']);
    SubscriptionIncludedCapacityRule::query()
        ->where('catalogue_version_id', $draft1->id)
        ->where('code', 'included_branches')
        ->update(['included_quantity' => 5]);

    // Draft must NOT affect company without paid subscription or live quotes (explicit injection rejected; normal quote uses live)
    expect($resolver->resolveLiveOrFail()->id)->toBe($baseLive->id);
    expect($capacity->evaluateForCompany($companyNoPaid)['included_branches'])->toBe(2);
    expect(fn () => $purchase->quoteForProspect([
        'plan_ids' => [$baseBroker->id],
        'tenure' => 'yearly',
        'catalogue_version_id' => $draft1->id,
    ]))->toThrow(SubscriptionDomainException::class, 'currently published subscription catalogue');
    $liveQuoteCheck = $purchase->quoteForProspect([
        'plan_ids' => [$baseBroker->id],
        'tenure' => 'yearly',
    ]);
    expect($liveQuoteCheck['taxable_amount'])->toBe('4250.00'); // 5000 - 15%

    // 2. Publish T+5 as future scheduled -> is_active is true in DB, yet MUST NOT activate before T+5!
    $scheduledT5 = $versioning->publish($admin, $draft1, $t0->addDays(5), 'Publish scheduled T+5');
    expect($scheduledT5->is_active)->toBeTrue();
    expect($resolver->resolveLiveOrFail()->id)->toBe($baseLive->id);
    expect($capacity->evaluateForCompany($companyNoPaid)['included_branches'])->toBe(2);

    // 3. Create & publish second future scheduled version for T+10 (price = 9000, branches = 8)
    $draft2 = $versioning->createDraftFromActive($admin, 'Draft T+10', $t0->addDays(10), 'Schedule T+10');
    SubscriptionPlan::query()
        ->where('catalogue_version_id', $draft2->id)
        ->where('module', 'broker')
        ->where('code', 'micro')
        ->update(['annual_price' => '9000.00']);
    SubscriptionIncludedCapacityRule::query()
        ->where('catalogue_version_id', $draft2->id)
        ->where('code', 'included_branches')
        ->update(['included_quantity' => 8]);
    $scheduledT10 = $versioning->publish($admin, $draft2, $t0->addDays(10), 'Publish scheduled T+10');

    // 4. Immediate publication MUST NOT silently cancel scheduled T+5 or T+10 configurations!
    $draftImmediate = $versioning->createDraftFromActive($admin, 'Immediate Patch', $t0, 'Immediate tariff fix');
    SubscriptionPlan::query()
        ->where('catalogue_version_id', $draftImmediate->id)
        ->where('module', 'broker')
        ->where('code', 'micro')
        ->update(['annual_price' => '5500.00']);
    $immediate = $versioning->publish($admin, $draftImmediate, $t0, 'Publish immediate');

    expect($immediate->fresh()->status)->toBe(SubscriptionCatalogueVersion::STATUS_PUBLISHED);
    expect($baseLive->fresh()->status)->toBe(SubscriptionCatalogueVersion::STATUS_ARCHIVED);
    expect($scheduledT5->fresh()->status)->toBe(SubscriptionCatalogueVersion::STATUS_PUBLISHED);
    expect($scheduledT10->fresh()->status)->toBe(SubscriptionCatalogueVersion::STATUS_PUBLISHED);
    expect($resolver->resolveLiveOrFail()->id)->toBe($immediate->id);
    expect($resolver->resolveScheduled())->toHaveCount(2);

    // 5. One second BEFORE T+5 -> immediate patch (5500) is still live, NOT T+5!
    $beforeT5 = $t0->addDays(5)->subSecond();
    CarbonImmutable::setTestNow($beforeT5);
    app(SubscriptionClock::class)->freeze($beforeT5);
    expect($resolver->resolveLiveOrFail()->id)->toBe($immediate->id);
    expect($capacity->evaluateForCompany($companyNoPaid)['included_branches'])->toBe(2);

    // 6. Exact T+5 boundary -> T+5 becomes live immediately!
    $atT5 = $t0->addDays(5);
    CarbonImmutable::setTestNow($atT5);
    app(SubscriptionClock::class)->freeze($atT5);
    expect($resolver->resolveLiveOrFail()->id)->toBe($scheduledT5->id);
    expect($capacity->evaluateForCompany($companyNoPaid)['included_branches'])->toBe(5);

    // 7. After T+10 -> T+10 becomes live deterministically, and housekeeping archives superseded versions
    $afterT10 = $t0->addDays(10)->addHour();
    CarbonImmutable::setTestNow($afterT10);
    app(SubscriptionClock::class)->freeze($afterT10);
    expect($resolver->resolveLiveOrFail()->id)->toBe($scheduledT10->id);
    expect($capacity->evaluateForCompany($companyNoPaid)['included_branches'])->toBe(8);

    $archivedCount = $versioning->archiveSupersededEffectiveVersions($afterT10);
    expect($archivedCount)->toBeGreaterThanOrEqual(2);
    expect($scheduledT10->fresh()->is_active)->toBeTrue();
});

test('concurrent draft creation, double publish, and historical contracted catalogue resolution are protected', function (): void {
    $admin = User::factory()->internal()->superAdmin()->create();
    $owner = User::factory()->customer()->create(['password' => Hash::make('secret')]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Contract Archive Co');

    $versioning = app(CommercialVersioningService::class);
    $resolver = app(EffectiveCatalogueResolver::class);
    $live = $resolver->resolveLiveOrFail();
    $liveBroker = SubscriptionPlan::query()->where('catalogue_version_id', $live->id)->where('module', 'broker')->where('code', 'micro')->firstOrFail();

    // Purchase active subscription under $live (2 included branches)
    $purchase = app(SubscriptionPurchaseService::class);
    $checkout = $purchase->initiateCheckout($owner, $company, [
        'plan_ids' => [$liveBroker->id],
        'tenure' => 'yearly',
    ], app(PaymentIntentService::class));

    $orderId = (string) $checkout['intent']->gateway_order_id;
    $paymentId = 'pay_fake_hist_01';
    $sig = hash_hmac('sha256', $orderId.'|'.$paymentId, app(FakePaymentGateway::class)->secret());
    app(CheckoutVerificationService::class)->verifyOwnerCallback($owner, $company, $checkout['intent'], [
        'order_id' => $orderId,
        'payment_id' => $paymentId,
        'signature' => $sig,
    ]);

    /** @var CompanySubscription $subscription */
    $subscription = CompanySubscription::query()->where('company_id', $company->id)->where('status', 'active')->firstOrFail();

    // Create draft #1; second draft attempt fails AND raw DB constraint enforces single draft
    $draft = $versioning->createDraftFromActive($admin, 'Draft One', now()->addDay(), 'First draft');
    expect(fn () => $versioning->createDraftFromActive($admin, 'Draft Two', now()->addDay(), 'Second draft'))
        ->toThrow(SubscriptionDomainException::class);

    expect(fn () => DB::transaction(fn () => SubscriptionCatalogueVersion::query()->create([
        'id' => (string) Str::uuid(),
        'code' => 'raw_dup_draft',
        'name' => 'Duplicate Raw Draft',
        'status' => SubscriptionCatalogueVersion::STATUS_DRAFT,
        'is_active' => false,
    ])))->toThrow(QueryException::class);

    // Modify draft included branches from 2 -> 6 and publish immediately (archiving $live!)
    SubscriptionIncludedCapacityRule::query()
        ->where('catalogue_version_id', $draft->id)
        ->where('code', 'included_branches')
        ->update(['included_quantity' => 6]);
    $versioning->publish($admin, $draft, now()->subMinute(), 'Publish new tariff');

    // Second concurrent publish on same already-published version must throw
    expect(fn () => $versioning->publish($admin, $draft->fresh(), now()->subMinute(), 'Concurrent re-publish'))
        ->toThrow(SubscriptionDomainException::class);

    // Archived $live catalogue is STILL resolved for historical contract!
    expect($live->fresh()->status)->toBe(SubscriptionCatalogueVersion::STATUS_ARCHIVED);
    expect($resolver->resolveForCompanyContract($subscription)?->id)->toBe($live->id);
    expect(app(CompanyCapacityService::class)->evaluateForCompany($company)['included_branches'])->toBe(2);
});
