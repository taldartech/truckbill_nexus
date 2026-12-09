<?php

use App\Domains\Crm\Enums\InterestedProduct;
use App\Domains\Crm\Enums\LeadSource;
use App\Domains\Crm\Enums\LeadStatus;
use App\Domains\Crm\Exceptions\CrmDomainException;
use App\Domains\Crm\InterestedProductModules;
use App\Domains\Crm\LeadService;
use App\Domains\Crm\Onboarding\LeadOnboardingService;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Entitlement\CoreModuleEntitlementResolver;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Domains\Subscription\Lifecycle\SubscriptionTrialService;
use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\CompanySubscriptionItem;
use App\Models\CompanySubscriptionTrial;
use App\Models\Crm\Lead;
use App\Models\Crm\LeadOnboardingInvitation;
use App\Models\SubscriptionCatalogueVersion;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    Mail::fake();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    config(['mail.default' => 'array']);
});

afterEach(function () {
    TenantContextHolder::clear();
});

/**
 * @param  list<string>  $products
 * @return array{owner: User, company: Company, invitation: LeadOnboardingInvitation, lead: Lead}
 */
function leadTrialWorkspace(array $products): array
{
    $sa = User::factory()->superAdmin()->create();
    $email = 'trial.'.uniqid('', true).'@example.com';

    $lead = app(LeadService::class)->create($sa, [
        'contact_name' => 'Trial Prospect',
        'email' => $email,
        'mobile' => '9876543210',
        'company_name' => 'Trial Co',
        'source' => LeadSource::Referral->value,
        'interested_products' => $products,
    ]);

    $invite = app(LeadOnboardingService::class)->sendInvite($sa, $lead->fresh());
    $token = $invite['plain_token'];

    $otp = test()->postJson(route('api.public.onboarding.otp.send', ['token' => $token]))
        ->json('debug_otp');
    test()->postJson(route('api.public.onboarding.otp.verify', ['token' => $token]), ['otp' => $otp])
        ->assertOk();
    test()->postJson(route('api.public.onboarding.policy', ['token' => $token]), [
        'policies' => array_keys(config('lead_onboarding.policies')),
    ])->assertOk();
    test()->postJson(route('api.public.onboarding.password', ['token' => $token]), [
        'password' => 'Owner-Pass!23456',
        'password_confirmation' => 'Owner-Pass!23456',
    ])->assertOk();
    test()->postJson(route('api.public.onboarding.complete', ['token' => $token]))->assertOk();

    $owner = User::query()->where('email', $email)->firstOrFail();
    $company = Company::factory()->create([
        'owner_user_id' => $owner->id,
        'name' => 'First Trial Co '.$email,
    ]);

    $trial = app(SubscriptionTrialService::class)->startFirstCompanyTrial($owner, $company);
    expect($trial)->not->toBeNull()
        ->and($trial?->trialed_modules)->toEqual($products);

    return [
        'owner' => $owner,
        'company' => $company->fresh(),
        'invitation' => $invite['invitation']->fresh(),
        'lead' => $lead->fresh(),
        'trial' => $trial,
    ];
}

/**
 * @return list<list<string>>
 */
function leadTrialCombinations(): array
{
    return [
        [InterestedProduct::Broker->value],
        [InterestedProduct::OwnFleet->value],
        [InterestedProduct::Partload->value],
        [InterestedProduct::Broker->value, InterestedProduct::OwnFleet->value],
        [InterestedProduct::Broker->value, InterestedProduct::Partload->value],
        [InterestedProduct::OwnFleet->value, InterestedProduct::Partload->value],
        InterestedProductModules::SELECTABLE,
    ];
}

test('lead multi-select products persist and map to legacy scalar', function () {
    $sa = User::factory()->superAdmin()->create();
    $lead = app(LeadService::class)->create($sa, [
        'contact_name' => 'Multi Product',
        'email' => 'multi.'.uniqid().'@example.com',
        'source' => LeadSource::Website->value,
        'interested_products' => [
            InterestedProduct::Broker->value,
            InterestedProduct::OwnFleet->value,
        ],
    ]);

    expect($lead->interestedProductCodes())->toEqual([
        InterestedProduct::Broker->value,
        InterestedProduct::OwnFleet->value,
    ])->and($lead->interested_product)->toBe(InterestedProduct::Combined);
});

test('onboarding invitation requires at least one interested product', function () {
    $sa = User::factory()->superAdmin()->create();
    $lead = app(LeadService::class)->create($sa, [
        'contact_name' => 'No Product',
        'email' => 'noproduct.'.uniqid().'@example.com',
        'source' => LeadSource::Website->value,
        'interested_products' => [],
    ]);

    expect($lead->interested_product)->toBe(InterestedProduct::Undecided)
        ->and($lead->hasSelectableInterestedProducts())->toBeFalse();

    expect(fn () => app(LeadOnboardingService::class)->sendInvite($sa, $lead))
        ->toThrow(
            CrmDomainException::class,
            'Please select at least one interested product before sending the onboarding invitation.',
        );
});

test('invitation snapshots products and ignores later lead product edits', function () {
    $sa = User::factory()->superAdmin()->create();
    $lead = app(LeadService::class)->create($sa, [
        'contact_name' => 'Snapshot',
        'email' => 'snap.'.uniqid().'@example.com',
        'source' => LeadSource::Website->value,
        'interested_products' => [InterestedProduct::Broker->value],
    ]);

    $invite = app(LeadOnboardingService::class)->sendInvite($sa, $lead);
    expect($invite['invitation']->approvedProductCodes())->toEqual([InterestedProduct::Broker->value]);

    app(LeadService::class)->update($sa, $lead->fresh(), [
        'interested_products' => [
            InterestedProduct::Broker->value,
            InterestedProduct::Partload->value,
        ],
    ]);

    expect($invite['invitation']->fresh()->approvedProductCodes())
        ->toEqual([InterestedProduct::Broker->value])
        ->and($lead->fresh()->interestedProductCodes())
        ->toEqual([
            InterestedProduct::Broker->value,
            InterestedProduct::Partload->value,
        ]);
});

foreach (leadTrialCombinations() as $products) {
    $label = implode('+', $products);

    test("trial combination {$label} activates only selected modules and add-ons", function () use ($products) {
        $ws = leadTrialWorkspace($products);
        $resolver = app(CoreModuleEntitlementResolver::class);
        $entitled = array_map(
            static fn (SubscriptionModule $m): string => $m->value,
            $resolver->entitledModules($ws['company']),
        );

        expect($entitled)->toEqual($products)
            ->and($ws['invitation']->approvedProductCodes())->toEqual($products)
            ->and($ws['lead']->status)->toBe(LeadStatus::Trial);

        $addons = $resolver->activeAddonCodes($ws['company']);
        if (in_array(InterestedProduct::Broker->value, $products, true)) {
            expect($addons)->toContain('lorry_hire_voucher');
        } else {
            expect($addons)->not->toContain('lorry_hire_voucher');
        }
        if (in_array(InterestedProduct::OwnFleet->value, $products, true)) {
            expect($addons)->toContain('vehicle_documents');
        } else {
            expect($addons)->not->toContain('vehicle_documents');
        }
        if (in_array(InterestedProduct::Partload->value, $products, true)) {
            expect($addons)->toContain('challan_main_challan');
        } else {
            expect($addons)->not->toContain('challan_main_challan');
        }

        $disabled = array_values(array_diff(InterestedProductModules::SELECTABLE, $products));
        foreach ($disabled as $module) {
            expect($resolver->isEntitled($ws['company'], SubscriptionModule::from($module)))->toBeFalse();
        }
    });
}

test('second company does not receive another product trial', function () {
    $ws = leadTrialWorkspace([InterestedProduct::Broker->value]);
    $second = Company::factory()->create([
        'owner_user_id' => $ws['owner']->id,
        'name' => 'Second Co',
    ]);

    $again = app(SubscriptionTrialService::class)->startFirstCompanyTrial($ws['owner'], $second);
    expect($again)->toBeNull();
});

test('paid subscription replaces trial modules even when trial window remains open', function () {
    $ws = leadTrialWorkspace([
        InterestedProduct::Broker->value,
        InterestedProduct::OwnFleet->value,
    ]);

    $catalogue = SubscriptionCatalogueVersion::query()->where('code', 'v2026-initial')->firstOrFail();
    $plan = SubscriptionPlan::query()
        ->where('catalogue_version_id', $catalogue->id)
        ->where('module', SubscriptionModule::Partload->value)
        ->where('is_active', true)
        ->orderBy('sort_order')
        ->firstOrFail();

    $subscription = CompanySubscription::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ws['company']->id,
        'catalogue_version_id' => $catalogue->id,
        'status' => 'active',
        'tenure' => 'annual',
        'activated_at' => now(),
        'paid_through_date' => now()->addYear()->toDateString(),
        'common_renewal_date' => now()->addYear()->toDateString(),
        'core_module_count' => 1,
    ]);

    CompanySubscriptionItem::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ws['company']->id,
        'company_subscription_id' => $subscription->id,
        'item_type' => 'plan',
        'plan_id' => $plan->id,
        'module' => SubscriptionModule::Partload->value,
        'code' => (string) $plan->code,
        'name' => $plan->name,
        'annual_price_snapshot' => $plan->annual_price,
        'quantity' => 1,
    ]);

    CompanyCapabilityResolver::invalidate($ws['company']);

    $resolver = app(CoreModuleEntitlementResolver::class);
    $entitled = array_map(
        static fn (SubscriptionModule $m): string => $m->value,
        $resolver->entitledModules($ws['company']->fresh()),
    );

    expect($entitled)->toEqual([SubscriptionModule::Partload->value])
        ->and($resolver->isEntitled($ws['company'], SubscriptionModule::Broker))->toBeFalse()
        ->and($resolver->isEntitled($ws['company'], SubscriptionModule::OwnFleet))->toBeFalse()
        ->and($resolver->activeAddonCodes($ws['company']))->not->toContain('lorry_hire_voucher');
});

test('legacy null trialed_modules continues to resolve all core modules', function () {
    $owner = User::factory()->customer()->create();
    $company = Company::factory()->create(['owner_user_id' => $owner->id]);

    CompanySubscriptionTrial::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $company->id,
        'owner_user_id' => $owner->id,
        'trialed_modules' => null,
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addDays(10),
        'timezone' => 'UTC',
        'reminder_sent_for_days' => [],
    ]);

    $entitled = array_map(
        static fn (SubscriptionModule $m): string => $m->value,
        app(CoreModuleEntitlementResolver::class)->entitledModules($company),
    );

    expect($entitled)->toEqual(InterestedProductModules::SELECTABLE);
});
