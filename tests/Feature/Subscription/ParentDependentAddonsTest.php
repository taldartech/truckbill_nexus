<?php

declare(strict_types=1);

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Subscription\Catalogue\AddonDependencyResolver;
use App\Domains\Subscription\Catalogue\SubscriptionCatalogueAdminService;
use App\Domains\Subscription\Contract\CompanySubscriptionContractService;
use App\Domains\Subscription\Entitlement\CoreModuleEntitlementResolver;
use App\Domains\Subscription\Enums\SubscriptionTenure;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Lifecycle\SubscriptionLifecycleService;
use App\Domains\Subscription\Payments\PaymentIntentService;
use App\Domains\Subscription\Purchase\SubscriptionPurchaseService;
use App\Domains\Subscription\Support\SubscriptionClock;
use App\Models\CompanySubscription;
use App\Models\CompanySubscriptionItem;
use App\Models\CompanySubscriptionTrial;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionCatalogueVersion;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    TenantContextHolder::clear();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

test('seeded parent dependencies map broker, ownfleet, partload, and global add-ons accurately', function (): void {
    $catalogue = SubscriptionCatalogueVersion::query()->where('is_active', true)->firstOrFail();
    $addons = SubscriptionAddon::query()->where('catalogue_version_id', $catalogue->id)->get()->keyBy('code');

    expect($addons['lorry_hire_voucher']->parentMode())->toBe('single')
        ->and($addons['lorry_hire_voucher']->requiredModules())->toBe(['broker'])
        ->and($addons['tyre']->parentMode())->toBe('single')
        ->and($addons['tyre']->requiredModules())->toBe(['ownfleet'])
        ->and($addons['challan_main_challan']->parentMode())->toBe('single')
        ->and($addons['challan_main_challan']->requiredModules())->toBe(['partload'])
        ->and($addons['accounting']->parentMode())->toBe('none')
        ->and($addons['extra_branch']->parentMode())->toBe('none')
        ->and($addons['lr_credits_broker']->charge_type)->toBe('usage_pack');
});

test('parent-dependent add-ons reject ineligible checkout, calculator, and contract combinations', function (): void {
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Dependency Test Co');
    $catalogue = SubscriptionCatalogueVersion::query()->where('is_active', true)->firstOrFail();
    $brokerPlan = SubscriptionPlan::query()->where('catalogue_version_id', $catalogue->id)->where('module', 'broker')->firstOrFail();
    $ownFleetPlan = SubscriptionPlan::query()->where('catalogue_version_id', $catalogue->id)->where('module', 'ownfleet')->firstOrFail();
    $tyreAddon = SubscriptionAddon::query()->where('catalogue_version_id', $catalogue->id)->where('code', 'tyre')->firstOrFail();
    $accountingAddon = SubscriptionAddon::query()->where('catalogue_version_id', $catalogue->id)->where('code', 'accounting')->firstOrFail();

    $purchase = app(SubscriptionPurchaseService::class);
    $badQuote = $purchase->quote($company, [
        'plan_ids' => [$brokerPlan->id],
        'addon_ids' => [$tyreAddon->id],
        'tenure' => SubscriptionTenure::Yearly->value,
    ]);

    expect($badQuote['payable'])->toBeFalse()
        ->and($badQuote['ineligible_addons'])->toHaveCount(1)
        ->and($badQuote['ineligible_addons'][0]['code'])->toBe('tyre');

    expect(fn () => $purchase->initiateCheckout($owner, $company, [
        'plan_ids' => [$brokerPlan->id],
        'addon_ids' => [$tyreAddon->id],
        'tenure' => SubscriptionTenure::Yearly->value,
    ], app(PaymentIntentService::class)))->toThrow(SubscriptionDomainException::class);

    $this->actingAs($owner);
    expect(fn () => app(CompanySubscriptionContractService::class)->createDraftContract(
        actor: $owner,
        company: $company,
        catalogue: $catalogue,
        planIds: [$brokerPlan->id],
        tenure: SubscriptionTenure::Yearly,
        commonRenewalDate: now()->addYear(),
        addonIds: [$tyreAddon->id],
    ))->toThrow(SubscriptionDomainException::class);

    $validQuote = $purchase->quote($company, [
        'plan_ids' => [$ownFleetPlan->id],
        'addon_ids' => [$tyreAddon->id, $accountingAddon->id],
        'tenure' => SubscriptionTenure::Yearly->value,
    ]);
    expect($validQuote['payable'])->toBeTrue()
        ->and($validQuote['ineligible_addons'])->toBeEmpty();
});

test('multi-parent any and all rules and circular dependency prevention work in admin catalogue', function (): void {
    $catalogue = SubscriptionCatalogueVersion::query()->where('is_active', true)->firstOrFail();
    $admin = app(SubscriptionCatalogueAdminService::class);

    $addonA = $admin->createAddon([
        'name' => 'Multi Module Telemetry',
        'addon_type' => 'feature',
        'parent_mode' => AddonDependencyResolver::PARENT_MODE_ALL,
        'required_parent_modules' => ['broker', 'ownfleet'],
        'annual_price' => '2500.00',
    ], 'Create multi-parent addon');

    $addonB = $admin->createAddon([
        'name' => 'Telemetry Alerts',
        'addon_type' => 'feature',
        'parent_mode' => AddonDependencyResolver::PARENT_MODE_ANY,
        'required_parent_modules' => [],
        'required_parent_addon_codes' => [$addonA->code],
        'annual_price' => '999.00',
    ], 'Create chained addon');

    expect(fn () => $admin->updateAddon($addonA, [
        'name' => $addonA->name,
        'annual_price' => '2500.00',
        'parent_mode' => AddonDependencyResolver::PARENT_MODE_ALL,
        'required_parent_modules' => ['broker', 'ownfleet'],
        'required_parent_addon_codes' => [$addonB->code],
        'is_active' => true,
    ], 'Attempt circular cycle'))->toThrow(ValidationException::class);

    $resolver = new AddonDependencyResolver;
    expect($resolver->isEligible($addonA, ['broker'], []))->toBeFalse()
        ->and($resolver->isEligible($addonA, ['broker', 'ownfleet'], []))->toBeTrue()
        ->and($resolver->isEligible($addonB, ['broker', 'ownfleet'], []))->toBeFalse()
        ->and($resolver->isEligible($addonB, ['broker', 'ownfleet'], [$addonA->code]))->toBeTrue();
});

test('parent expiry suspends dependent active add-on capability without deleting historical rows', function (): void {
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Parent Expiry Co');
    CompanySubscriptionTrial::query()->where('owner_user_id', $owner->id)->delete();

    $catalogue = SubscriptionCatalogueVersion::query()->where('is_active', true)->firstOrFail();
    $brokerPlan = SubscriptionPlan::query()->where('catalogue_version_id', $catalogue->id)->where('module', 'broker')->firstOrFail();
    $ownFleetPlan = SubscriptionPlan::query()->where('catalogue_version_id', $catalogue->id)->where('module', 'ownfleet')->firstOrFail();
    $tyreAddon = SubscriptionAddon::query()->where('catalogue_version_id', $catalogue->id)->where('code', 'tyre')->firstOrFail();
    $accountingAddon = SubscriptionAddon::query()->where('catalogue_version_id', $catalogue->id)->where('code', 'accounting')->firstOrFail();

    $this->actingAs($owner);
    $draft = app(CompanySubscriptionContractService::class)->createDraftContract(
        actor: $owner,
        company: $company,
        catalogue: $catalogue,
        planIds: [$brokerPlan->id, $ownFleetPlan->id],
        tenure: SubscriptionTenure::Yearly,
        commonRenewalDate: CarbonImmutable::now()->addYear(),
        addonIds: [$tyreAddon->id, $accountingAddon->id],
    );
    app(SubscriptionLifecycleService::class)->activateAfterVerifiedPayment($draft, CarbonImmutable::now()->addYear(), $owner);

    $resolver = new CoreModuleEntitlementResolver(clock: new SubscriptionClock);
    expect($resolver->activeAddonCodes($company))->toContain('tyre', 'accounting');

    // Simulate OwnFleet parent module no longer renewed/active while Broker remains active.
    CompanySubscriptionItem::query()
        ->where('company_subscription_id', $draft->id)
        ->where('module', 'ownfleet')
        ->delete();

    $freshSub = CompanySubscription::query()->with('items')->findOrFail($draft->id);
    expect($freshSub->items->where('code', 'tyre')->count())->toBe(1)
        ->and($resolver->activeAddonCodes($company->fresh()))->not->toContain('tyre')
        ->and($resolver->activeAddonCodes($company->fresh()))->toContain('accounting')
        ->and($resolver->suspendedAddonDetails($company->fresh()))->toHaveCount(1)
        ->and($resolver->suspendedAddonDetails($company->fresh())[0]['code'])->toBe('tyre');
});
