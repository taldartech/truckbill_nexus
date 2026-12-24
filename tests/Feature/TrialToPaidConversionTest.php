<?php

declare(strict_types=1);

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Subscription\Contract\CompanySubscriptionContractService;
use App\Domains\Subscription\Entitlement\CoreModuleEntitlementResolver;
use App\Domains\Subscription\Entitlement\SubscriptionEntitlementGate;
use App\Domains\Subscription\Enums\SubscriptionLifecycleStatus;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Domains\Subscription\Enums\SubscriptionTenure;
use App\Domains\Subscription\Lifecycle\SubscriptionLifecycleService;
use App\Domains\Subscription\Lifecycle\SubscriptionStatusEvaluator;
use App\Domains\Subscription\Lifecycle\SubscriptionTrialService;
use App\Domains\Subscription\Payments\PaymentEventProcessor;
use App\Domains\Subscription\Payments\PaymentIntentService;
use App\Http\Middleware\EnforceWebSessionPolicy;
use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\CompanySubscriptionTrial;
use App\Models\SubscriptionCatalogueVersion;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Support\Facades\Hash;
use Tests\Support\Payments\HarnessPaymentGateway;

beforeEach(function (): void {
    TenantContextHolder::clear();
    (new SubscriptionCatalogueSeeder)->run();
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-01-01 10:00:00', 'Asia/Kolkata'));
    Carbon::setTestNow(Carbon::parse('2026-01-01 10:00:00', 'Asia/Kolkata'));
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
    Carbon::setTestNow();
    TenantContextHolder::clear();
});

/**
 * @return array{owner: User, company: Company, trial: CompanySubscriptionTrial, plan: SubscriptionPlan, catalogue: SubscriptionCatalogueVersion}
 */
function trialToPaidWorkspace(string $name = 'Prakash Mourya Transport'): array
{
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, $name);
    $trial = CompanySubscriptionTrial::query()->where('company_id', $company->id)->firstOrFail();
    $catalogue = SubscriptionCatalogueVersion::query()->where('code', 'v2026-initial')->firstOrFail();
    $plan = SubscriptionPlan::query()
        ->where('catalogue_version_id', $catalogue->id)
        ->where('module', SubscriptionModule::Broker->value)
        ->where('is_active', true)
        ->orderBy('sort_order')
        ->firstOrFail();

    return compact('owner', 'company', 'trial', 'plan', 'catalogue');
}

function activatePaidFromTrial(
    User $owner,
    Company $company,
    SubscriptionCatalogueVersion $catalogue,
    SubscriptionPlan $plan,
    string $paidThrough = '2026-01-10',
    string $renewal = '2027-03-22',
): CompanySubscription {
    test()->actingAs($owner);
    $draft = app(CompanySubscriptionContractService::class)->createDraftContract(
        actor: $owner,
        company: $company,
        catalogue: $catalogue,
        planIds: [$plan->id],
        tenure: SubscriptionTenure::Yearly,
        commonRenewalDate: CarbonImmutable::parse($renewal),
    );

    return app(SubscriptionLifecycleService::class)->activateAfterVerifiedPayment(
        $draft,
        CarbonImmutable::parse($paidThrough),
        $owner,
    );
}

test('trial to paid conversion keeps the trial record and shows the paid renewal date', function (): void {
    ['owner' => $owner, 'company' => $company, 'trial' => $trial, 'plan' => $plan, 'catalogue' => $catalogue] = trialToPaidWorkspace();
    $originalEndsAt = $trial->ends_at->toIso8601String();

    $active = activatePaidFromTrial($owner, $company, $catalogue, $plan);
    $decision = app(SubscriptionStatusEvaluator::class)->evaluate($company->fresh());
    $trial->refresh();

    expect($active->status)->toBe('active')
        ->and($decision['status'])->toBe(SubscriptionLifecycleStatus::Active)
        ->and($decision['display_date_label'])->toBe('Renewal Date')
        ->and($decision['display_date'])->toBe('2027-03-22')
        ->and($decision['has_activated_paid_contract'])->toBeTrue()
        ->and($trial->ends_at->toIso8601String())->toBe($originalEndsAt)
        ->and(CompanySubscriptionTrial::query()->whereKey($trial->id)->exists())->toBeTrue();
});

test('paid entitlements take precedence over remaining trial modules after conversion', function (): void {
    ['owner' => $owner, 'company' => $company, 'plan' => $plan, 'catalogue' => $catalogue] = trialToPaidWorkspace('Paid Wins Co');
    activatePaidFromTrial($owner, $company, $catalogue, $plan);

    $entitled = array_map(
        static fn (SubscriptionModule $module): string => $module->value,
        app(CoreModuleEntitlementResolver::class)->entitledModules($company->fresh()),
    );

    expect($entitled)->toContain(SubscriptionModule::Broker->value)
        ->and(app(SubscriptionEntitlementGate::class)->evaluate($company->fresh())['status'])
        ->toBe(SubscriptionLifecycleStatus::Active);
});

test('trial reminders are excluded after paid activation', function (): void {
    ['owner' => $owner, 'company' => $company, 'plan' => $plan, 'catalogue' => $catalogue] = trialToPaidWorkspace('Reminder Co');
    activatePaidFromTrial($owner, $company, $catalogue, $plan);

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-01-09 10:00:00', 'Asia/Kolkata'));
    Carbon::setTestNow(Carbon::parse('2026-01-09 10:00:00', 'Asia/Kolkata'));

    expect(app(SubscriptionTrialService::class)->dispatchDueReminders($company->fresh()))->toBe([]);
});

test('paid expiry and grace do not restore trial access while the historical trial is still open', function (): void {
    ['owner' => $owner, 'company' => $company, 'trial' => $trial, 'plan' => $plan, 'catalogue' => $catalogue] = trialToPaidWorkspace('Expiry Co');
    activatePaidFromTrial($owner, $company, $catalogue, $plan, paidThrough: '2026-01-05', renewal: '2026-01-06');

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-01-06 10:00:00', 'Asia/Kolkata'));
    Carbon::setTestNow(Carbon::parse('2026-01-06 10:00:00', 'Asia/Kolkata'));
    $grace = app(SubscriptionStatusEvaluator::class)->evaluate($company->fresh());
    expect($trial->fresh()->ends_at->greaterThan(now()))->toBeTrue()
        ->and($grace['status'])->toBe(SubscriptionLifecycleStatus::PaidGrace)
        ->and($grace['display_date_label'])->toBe('Grace Period Ends On')
        ->and(app(CoreModuleEntitlementResolver::class)->entitledModules($company->fresh()))->toBe([]);

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-01-16 03:00:00', 'Asia/Kolkata'));
    Carbon::setTestNow(Carbon::parse('2026-01-16 03:00:00', 'Asia/Kolkata'));
    $expired = app(SubscriptionStatusEvaluator::class)->evaluate($company->fresh());
    $gate = app(SubscriptionEntitlementGate::class)->evaluate($company->fresh());

    expect($trial->fresh()->ends_at->greaterThan(now()))->toBeTrue()
        ->and($expired['status'])->toBe(SubscriptionLifecycleStatus::Restricted)
        ->and($expired['display_date_label'])->toBe('Expired On')
        ->and($gate['branch_mutations_allowed'])->toBeFalse()
        ->and(app(CoreModuleEntitlementResolver::class)->entitledModules($company->fresh()))->toBe([]);
});

test('cancelled paid subscription does not fall back to remaining trial access', function (): void {
    ['owner' => $owner, 'company' => $company, 'plan' => $plan, 'catalogue' => $catalogue] = trialToPaidWorkspace('Cancel Co');
    $active = activatePaidFromTrial($owner, $company, $catalogue, $plan, paidThrough: '2026-01-10', renewal: '2026-01-05');
    $lifecycle = app(SubscriptionLifecycleService::class);
    $lifecycle->requestCancellation($owner, $active, 'Cancel at renewal');

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-01-05 10:00:00', 'Asia/Kolkata'));
    Carbon::setTestNow(Carbon::parse('2026-01-05 10:00:00', 'Asia/Kolkata'));
    $lifecycle->finalizeDueCancellations();

    $decision = app(SubscriptionStatusEvaluator::class)->evaluate($company->fresh());
    expect($decision['status'])->toBe(SubscriptionLifecycleStatus::Cancelled)
        ->and($decision['display_date_label'])->toBe('Cancellation Date')
        ->and(app(SubscriptionEntitlementGate::class)->allowsBranchMutation($company->fresh()))->toBeFalse();
});

test('company entitlements stay isolated after one company converts to paid', function (): void {
    $owner = User::factory()->customer()->create();
    $workspace = app(CompanyWorkspaceService::class);
    $first = $workspace->createCompany($owner, 'Converted First Co');
    $second = $workspace->createCompany($owner, 'Unconverted Second Co');
    $catalogue = SubscriptionCatalogueVersion::query()->where('code', 'v2026-initial')->firstOrFail();
    $plan = SubscriptionPlan::query()
        ->where('catalogue_version_id', $catalogue->id)
        ->where('is_active', true)
        ->firstOrFail();

    activatePaidFromTrial($owner, $first, $catalogue, $plan);

    expect(app(SubscriptionStatusEvaluator::class)->evaluate($first->fresh())['status'])
        ->toBe(SubscriptionLifecycleStatus::Active)
        ->and(app(SubscriptionStatusEvaluator::class)->evaluate($second->fresh())['status'])
        ->toBe(SubscriptionLifecycleStatus::None)
        ->and(CompanySubscriptionTrial::query()->where('company_id', $second->id)->exists())->toBeFalse();
});

test('owner portal exposes paid renewal date after trial conversion', function (): void {
    ['owner' => $owner, 'company' => $company, 'plan' => $plan, 'catalogue' => $catalogue] = trialToPaidWorkspace();
    activatePaidFromTrial($owner, $company, $catalogue, $plan);

    $this->actingAs($owner);
    $this->withoutMiddleware([
        EnsureEmailIsVerified::class,
        EnforceWebSessionPolicy::class,
    ]);

    $this->get(route('owner.subscriptions.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/subscriptions/index')
            ->where('companies.data.0.subscription_status', 'active')
            ->where('companies.data.0.display_date_label', 'Renewal Date')
            ->where('companies.data.0.display_date', '2027-03-22')
            ->where('companies.data.0.trial_ends_at', null));

    $this->get(route('owner.companies.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/companies/index')
            ->where('companies.data.0.display_date_label', 'Renewal Date')
            ->where('companies.data.0.display_date', '2027-03-22'));

    $this->get(route('owner.home'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/home')
            ->where('companies.0.display_date_label', 'Renewal Date')
            ->where('companies.0.display_date', '2027-03-22'));

    $this->get(route('owner.companies.subscription', ['company' => $company]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/subscription/overview')
            ->where('lifecycle.status', 'active')
            ->where('lifecycle.display_date_label', 'Renewal Date')
            ->where('lifecycle.display_date', '2027-03-22')
            ->where('lifecycle.trial_ends_at', null)
            ->where('trial_entitlements', null));
});

test('razorpay captured payment converts a trial company onto the paid renewal date', function (): void {
    ['owner' => $owner, 'company' => $company, 'plan' => $plan, 'catalogue' => $catalogue] = trialToPaidWorkspace('Razorpay Convert Co');
    $this->actingAs($owner);
    $draft = app(CompanySubscriptionContractService::class)->createDraftContract(
        actor: $owner,
        company: $company,
        catalogue: $catalogue,
        planIds: [$plan->id],
        tenure: SubscriptionTenure::Yearly,
        commonRenewalDate: CarbonImmutable::parse('2027-03-22'),
    );
    $draft->forceFill(['status' => 'pending_payment'])->save();

    $gateway = new HarnessPaymentGateway;
    $intent = (new PaymentIntentService($gateway))->create(
        company: $company,
        purpose: 'subscription_activation',
        amount: '1000.00',
        idempotencyKey: 'trial-paid-rzp-1',
        subscription: $draft,
    );
    $event = [
        'event_id' => 'evt_trial_paid_1',
        'event_type' => 'payment.captured',
        'order_id' => $intent->gateway_order_id,
        'payment_id' => 'pay_trial_paid_1',
        'status' => 'captured',
        'amount' => '1000.00',
        'currency' => 'INR',
    ];
    $signed = $gateway->signWebhook($event);
    $processed = (new PaymentEventProcessor($gateway))->processVerifiedEvent(
        $signed['raw'],
        $signed['signature'],
        $event,
        $gateway->secret(),
    );

    $decision = app(SubscriptionStatusEvaluator::class)->evaluate($company->fresh());
    expect($processed->processing_status)->toBe('processed')
        ->and($draft->fresh()->status)->toBe('active')
        ->and($decision['status'])->toBe(SubscriptionLifecycleStatus::Active)
        ->and($decision['display_date'])->toBe('2027-03-22')
        ->and(CompanySubscriptionTrial::query()->where('company_id', $company->id)->exists())->toBeTrue();
});

test('backdated paid activation still supersedes the historical trial', function (): void {
    ['owner' => $owner, 'company' => $company, 'plan' => $plan, 'catalogue' => $catalogue] = trialToPaidWorkspace('Backdated Co');
    $this->actingAs($owner);
    $draft = app(CompanySubscriptionContractService::class)->createDraftContract(
        actor: $owner,
        company: $company,
        catalogue: $catalogue,
        planIds: [$plan->id],
        tenure: SubscriptionTenure::Yearly,
        commonRenewalDate: CarbonImmutable::parse('2027-03-22'),
    );
    $active = app(SubscriptionLifecycleService::class)->activateAfterVerifiedPayment(
        $draft,
        CarbonImmutable::parse('2027-03-22'),
        $owner,
        'Backdated activation',
        CarbonImmutable::parse('2025-12-01 10:00:00', 'Asia/Kolkata'),
    );

    $decision = app(SubscriptionStatusEvaluator::class)->evaluate($company->fresh());
    expect($active->activated_at?->toDateString())->toBe('2025-12-01')
        ->and($decision['status'])->toBe(SubscriptionLifecycleStatus::Active)
        ->and($decision['display_date_label'])->toBe('Renewal Date')
        ->and($decision['display_date'])->toBe('2027-03-22');
});
