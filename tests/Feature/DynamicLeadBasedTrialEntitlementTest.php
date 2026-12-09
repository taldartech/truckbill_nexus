<?php

use App\Domains\Crm\Enums\InterestedProduct;
use App\Domains\Crm\Exceptions\CrmDomainException;
use App\Domains\Crm\InterestedProductModules;
use App\Domains\Crm\LeadService;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Entitlement\CoreModuleEntitlementResolver;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Domains\Subscription\Lifecycle\LeadTrialEntitlementSyncService;
use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\CompanySubscriptionItem;
use App\Models\CompanySubscriptionTrial;
use App\Models\Crm\LeadActivity;
use App\Models\SubscriptionCatalogueVersion;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Facades\Artisan;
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
 * @return list<string>
 */
function entitledCodes(Company $company): array
{
    return array_map(
        static fn (SubscriptionModule $m): string => $m->value,
        app(CoreModuleEntitlementResolver::class)->entitledModules($company->fresh()),
    );
}

test('broker trial gains ownfleet when lead products are updated', function () {
    $ws = leadTrialWorkspace([InterestedProduct::Broker->value]);
    $sa = User::factory()->superAdmin()->create();
    $endsAt = $ws['trial']->ends_at->toIso8601String();

    app(LeadService::class)->update($sa, $ws['lead']->fresh(), [
        'interested_products' => [
            InterestedProduct::Broker->value,
            InterestedProduct::OwnFleet->value,
        ],
        'trial_product_change_reason' => 'Customer requested OwnFleet during trial',
    ]);

    expect(entitledCodes($ws['company']))->toEqual([
        InterestedProduct::Broker->value,
        InterestedProduct::OwnFleet->value,
    ])
        ->and($ws['trial']->fresh()->trialed_modules)->toEqual([
            InterestedProduct::Broker->value,
            InterestedProduct::OwnFleet->value,
        ])
        ->and($ws['trial']->fresh()->ends_at->toIso8601String())->toBe($endsAt);

    expect(LeadActivity::query()
        ->where('lead_id', $ws['lead']->id)
        ->where('activity_type', 'trial_products_synced')
        ->exists())->toBeTrue();
});

test('broker and ownfleet trial gains partload when lead products are updated', function () {
    $ws = leadTrialWorkspace([
        InterestedProduct::Broker->value,
        InterestedProduct::OwnFleet->value,
    ]);
    $sa = User::factory()->superAdmin()->create();

    app(LeadService::class)->update($sa, $ws['lead']->fresh(), [
        'interested_products' => InterestedProductModules::SELECTABLE,
        'trial_product_change_reason' => 'Add Partload for evaluation',
    ]);

    expect(entitledCodes($ws['company']))->toEqual(InterestedProductModules::SELECTABLE);
});

test('all-product trial can remove broker without extending trial', function () {
    $ws = leadTrialWorkspace(InterestedProductModules::SELECTABLE);
    $sa = User::factory()->superAdmin()->create();
    $endsAt = $ws['trial']->ends_at->copy();

    app(LeadService::class)->update($sa, $ws['lead']->fresh(), [
        'interested_products' => [
            InterestedProduct::OwnFleet->value,
            InterestedProduct::Partload->value,
        ],
        'trial_product_change_reason' => 'Remove Broker per customer focus',
    ]);

    expect(entitledCodes($ws['company']))->toEqual([
        InterestedProduct::OwnFleet->value,
        InterestedProduct::Partload->value,
    ])
        ->and(app(CoreModuleEntitlementResolver::class)->isEntitled(
            $ws['company']->fresh(),
            SubscriptionModule::Broker,
        ))->toBeFalse()
        ->and($ws['trial']->fresh()->ends_at->equalTo($endsAt))->toBeTrue();
});

test('re-adding a removed product restores access without duplicate trial credits or extension', function () {
    $ws = leadTrialWorkspace([
        InterestedProduct::Broker->value,
        InterestedProduct::OwnFleet->value,
    ]);
    $sa = User::factory()->superAdmin()->create();
    $endsAt = $ws['trial']->ends_at->toIso8601String();

    app(LeadService::class)->update($sa, $ws['lead']->fresh(), [
        'interested_products' => [InterestedProduct::Broker->value],
        'trial_product_change_reason' => 'Temporarily remove OwnFleet',
    ]);
    expect(entitledCodes($ws['company']))->toEqual([InterestedProduct::Broker->value]);

    app(LeadService::class)->update($sa, $ws['lead']->fresh(), [
        'interested_products' => [
            InterestedProduct::Broker->value,
            InterestedProduct::OwnFleet->value,
        ],
        'trial_product_change_reason' => 'Restore OwnFleet',
    ]);

    expect(entitledCodes($ws['company']))->toEqual([
        InterestedProduct::Broker->value,
        InterestedProduct::OwnFleet->value,
    ])
        ->and($ws['trial']->fresh()->ends_at->toIso8601String())->toBe($endsAt)
        ->and(CompanySubscriptionTrial::query()->where('company_id', $ws['company']->id)->count())->toBe(1);
});

test('active trial lead cannot clear all interested products', function () {
    $ws = leadTrialWorkspace([InterestedProduct::Broker->value]);
    $sa = User::factory()->superAdmin()->create();

    expect(fn () => app(LeadService::class)->update($sa, $ws['lead']->fresh(), [
        'interested_products' => [],
        'trial_product_change_reason' => 'Clear all',
    ]))->toThrow(CrmDomainException::class, 'At least one interested product is required');
});

test('active trial product change requires a meaningful reason', function () {
    $ws = leadTrialWorkspace([InterestedProduct::Broker->value]);
    $sa = User::factory()->superAdmin()->create();

    expect(fn () => app(LeadService::class)->update($sa, $ws['lead']->fresh(), [
        'interested_products' => [
            InterestedProduct::Broker->value,
            InterestedProduct::OwnFleet->value,
        ],
    ]))->toThrow(CrmDomainException::class, 'A meaningful reason is required');
});

test('reconcile dry-run and apply synchronize legacy null trialed_modules from lead', function () {
    $ws = leadTrialWorkspace([InterestedProduct::Broker->value]);
    $ws['trial']->forceFill(['trialed_modules' => null])->save();
    CompanyCapabilityResolver::invalidate($ws['company']);

    // Live Lead resolution still authorizes Broker before snapshot sync.
    expect(entitledCodes($ws['company']))->toEqual([InterestedProduct::Broker->value]);

    $dry = app(LeadTrialEntitlementSyncService::class)->reconcileActiveTrials(dryRun: true);
    expect($dry['synced'])->toBeGreaterThan(0)
        ->and($ws['trial']->fresh()->trialed_modules)->toBeNull();

    $apply = app(LeadTrialEntitlementSyncService::class)->reconcileActiveTrials(dryRun: false);
    expect($apply['synced'])->toBeGreaterThan(0)
        ->and($ws['trial']->fresh()->trialed_modules)->toEqual([InterestedProduct::Broker->value]);

    Artisan::call('subscription:reconcile-lead-trial-entitlements', ['--dry-run' => true]);
    expect(Artisan::output())->toContain('Dry-run');
});

test('existing trial without valid lead association is flagged and grants no fabricated modules', function () {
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

    $result = app(LeadTrialEntitlementSyncService::class)->reconcileActiveTrials(dryRun: true);
    $flagged = collect($result['flagged'])->firstWhere('company_id', $company->id);

    expect($flagged)->not->toBeNull()
        ->and($flagged['reason'])->toBe('missing_or_ambiguous_lead')
        ->and(entitledCodes($company))->toEqual([]);
});

test('changing lead products after trial expiry does not reactivate trial access', function () {
    $ws = leadTrialWorkspace([InterestedProduct::Broker->value]);
    $sa = User::factory()->superAdmin()->create();
    $ws['trial']->forceFill([
        'ends_at' => now()->subDay(),
    ])->save();
    CompanyCapabilityResolver::invalidate($ws['company']);

    app(LeadService::class)->update($sa, $ws['lead']->fresh(), [
        'interested_products' => InterestedProductModules::SELECTABLE,
    ]);

    expect(entitledCodes($ws['company']))->not->toContain(InterestedProduct::OwnFleet->value)
        ->and($ws['trial']->fresh()->trialed_modules)->toEqual([InterestedProduct::Broker->value]);
});

test('lead product changes after paid activation do not alter purchased entitlements', function () {
    $ws = leadTrialWorkspace(InterestedProductModules::SELECTABLE);
    $sa = User::factory()->superAdmin()->create();

    $catalogue = SubscriptionCatalogueVersion::query()->where('code', 'v2026-initial')->firstOrFail();
    $plan = SubscriptionPlan::query()
        ->where('catalogue_version_id', $catalogue->id)
        ->where('module', SubscriptionModule::Broker->value)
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
        'module' => SubscriptionModule::Broker->value,
        'code' => (string) $plan->code,
        'name' => $plan->name,
        'annual_price_snapshot' => $plan->annual_price,
        'quantity' => 1,
    ]);
    CompanyCapabilityResolver::invalidate($ws['company']);

    app(LeadService::class)->update($sa, $ws['lead']->fresh(), [
        'interested_products' => [InterestedProduct::Partload->value],
    ]);

    expect(entitledCodes($ws['company']))->toEqual([InterestedProduct::Broker->value])
        ->and($ws['trial']->fresh()->trialed_modules)->toEqual(InterestedProductModules::SELECTABLE);
});

test('customer cannot mutate lead trial products', function () {
    $ws = leadTrialWorkspace([InterestedProduct::Broker->value]);
    $customer = $ws['owner'];

    expect(fn () => app(LeadService::class)->update($customer, $ws['lead']->fresh(), [
        'interested_products' => InterestedProductModules::SELECTABLE,
        'trial_product_change_reason' => 'Self upgrade',
    ]))->toThrow(CrmDomainException::class);
});
