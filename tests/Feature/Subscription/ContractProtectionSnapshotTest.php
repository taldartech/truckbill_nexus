<?php

declare(strict_types=1);

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Company\OwnerUserProvisioningService;
use App\Domains\Subscription\Capacity\CompanyCapacityService;
use App\Domains\Subscription\Catalogue\CommercialCatalogueConfigService;
use App\Domains\Subscription\Catalogue\CommercialVersioningService;
use App\Domains\Subscription\Catalogue\SubscriptionCatalogueAdminService;
use App\Domains\Subscription\Entitlement\CoreModuleEntitlementResolver;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Payments\CheckoutVerificationService;
use App\Domains\Subscription\Payments\Gateway\FakePaymentGateway;
use App\Domains\Subscription\Payments\PaymentIntentService;
use App\Domains\Subscription\Purchase\SubscriptionPurchaseService;
use App\Domains\Subscription\Support\SubscriptionClock;
use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionBillingPeriod;
use App\Models\SubscriptionCatalogueVersion;
use App\Models\SubscriptionDiscountRule;
use App\Models\SubscriptionIncludedCapacityRule;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPricingPolicy;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Facades\Hash;

beforeEach(function (): void {
    TenantContextHolder::clear();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
    app()->forgetInstance(SubscriptionClock::class);
});

function payFakeCheckout(User $owner, Company $company, array $quoteInput): array
{
    $purchase = app(SubscriptionPurchaseService::class);
    $intents = app(PaymentIntentService::class);
    $checkout = $purchase->initiateCheckout($owner, $company, $quoteInput, $intents);

    $orderId = (string) $checkout['intent']->gateway_order_id;
    $paymentId = 'pay_fake_'.substr(md5($orderId), 0, 12);
    $sig = hash_hmac('sha256', $orderId.'|'.$paymentId, app(FakePaymentGateway::class)->secret());

    app(CheckoutVerificationService::class)->verifyOwnerCallback($owner, $company, $checkout['intent'], [
        'order_id' => $orderId,
        'payment_id' => $paymentId,
        'signature' => $sig,
    ]);

    return $checkout;
}

test('future price, capacity, owner billable seat, grace window, and storage size changes never reduce existing contracted capacity', function (): void {
    $admin = User::factory()->internal()->superAdmin()->create();
    $owner = User::factory()->customer()->create(['password' => Hash::make('secret')]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Protected Contract Logistics');

    $live = SubscriptionCatalogueVersion::query()->where('is_active', true)->firstOrFail();
    $brokerPlan = SubscriptionPlan::query()->where('catalogue_version_id', $live->id)->where('module', 'broker')->where('code', 'micro')->firstOrFail();
    $ownfleetPlan = SubscriptionPlan::query()->where('catalogue_version_id', $live->id)->where('module', 'ownfleet')->where('code', 'lite')->firstOrFail();
    $extraStorage = SubscriptionAddon::query()->where('catalogue_version_id', $live->id)->where('code', 'extra_storage')->firstOrFail();

    // Baseline purchase: 2 included branches, 6 included seats, 5 GB included storage + 1x extra_storage (5 GB),
    // owner_is_billable_seat = false, paid_grace_days = 10.
    payFakeCheckout($owner, $company, [
        'plan_ids' => [$brokerPlan->id, $ownfleetPlan->id],
        'addon_ids' => [$extraStorage->id],
        'addon_quantities' => [$extraStorage->id => 1],
        'tenure' => 'yearly',
    ]);

    /** @var CompanySubscription $contract */
    $contract = CompanySubscription::query()->where('company_id', $company->id)->where('status', 'active')->firstOrFail();
    expect($contract->contract_snapshot)->toBeArray()
        ->and($contract->contract_snapshot['included_capacity']['included_branches'])->toBe(2)
        ->and($contract->contract_snapshot['included_capacity']['included_seats'])->toBe(6)
        ->and($contract->contract_snapshot['lifecycle_terms']['owner_is_billable_seat'])->toBeFalse()
        ->and($contract->contract_snapshot['lifecycle_terms']['paid_grace_days'])->toBe(10);

    $originalCapacity = app(CompanyCapacityService::class)->evaluateForCompany($company);
    $originalStorageLimit = $originalCapacity['storage_limit_bytes'];
    expect($originalCapacity['included_branches'])->toBe(2)
        ->and($originalCapacity['included_seats'])->toBe(6)
        ->and($originalCapacity['owner_is_billable_seat'])->toBeFalse()
        ->and($originalStorageLimit)->toBeGreaterThan(5 * SubscriptionCatalogueAdminService::BYTES_PER_GB);

    $originalInvoiceAmount = (string) SubscriptionInvoice::query()->where('company_id', $company->id)->firstOrFail()->amount;

    // Admin slashes capacity rules, halves storage pack size, flips owner_is_billable_seat = true, reduces grace days to 2, and raises prices.
    $config = app(CommercialCatalogueConfigService::class);
    $branchesRule = SubscriptionIncludedCapacityRule::query()->where('catalogue_version_id', $live->id)->where('resource_type', 'branches')->firstOrFail();
    $usersRule = SubscriptionIncludedCapacityRule::query()->where('catalogue_version_id', $live->id)->where('resource_type', 'users')->firstOrFail();
    $storageRule = SubscriptionIncludedCapacityRule::query()->where('catalogue_version_id', $live->id)->where('resource_type', 'storage_gb')->firstOrFail();

    $config->updateCapacityRule($branchesRule, [
        'name' => $branchesRule->name,
        'aggregation_strategy' => $branchesRule->aggregation_strategy,
        'is_enabled' => true,
        'is_unlimited' => false,
        'included_quantity' => 1,
    ], 'Reduce future branch inclusion to 1');
    $config->updateCapacityRule($usersRule, [
        'name' => $usersRule->name,
        'aggregation_strategy' => $usersRule->aggregation_strategy,
        'is_enabled' => true,
        'is_unlimited' => false,
        'included_quantity' => 2,
    ], 'Reduce future user inclusion to 2');
    $config->updateCapacityRule($storageRule, [
        'name' => $storageRule->name,
        'aggregation_strategy' => $storageRule->aggregation_strategy,
        'is_enabled' => true,
        'is_unlimited' => false,
        'included_quantity' => 1,
    ], 'Reduce future storage inclusion to 1 GB');

    $this->actingAs($admin)->put(route('admin.subscription-catalogue.addons.update', $extraStorage), [
        'name' => $extraStorage->name,
        'annual_price' => '1800.00',
        'storage_gb_per_unit' => 2,
        'is_active' => true,
        'remark' => 'Shrink future storage pack to 2 GB',
    ])->assertRedirect();

    $config->updateLifecyclePolicy($admin, [
        'trial_days' => 15,
        'trial_enabled' => true,
        'trial_include_accounting' => false,
        'paid_grace_days' => 2,
        'owner_is_billable_seat' => true,
        'storage_alert_percent' => 80,
        'storage_block_percent' => 100,
        'quota_alert_percent' => 80,
        'quota_block_percent' => 100,
    ], 'Change future owner seat & grace policy');

    // Existing contract keeps 100% of its contracted branches, seats, storage, vehicle limit, and non-billable owner!
    $afterMutation = app(CompanyCapacityService::class)->evaluateForCompany($company);
    expect($afterMutation['included_branches'])->toBe(2)
        ->and($afterMutation['included_seats'])->toBe(6)
        ->and($afterMutation['owner_is_billable_seat'])->toBeFalse()
        ->and($afterMutation['storage_limit_bytes'])->toBe($originalStorageLimit)
        ->and(app(CompanyCapacityService::class)->ownerIsBillableSeatForCompany($company))->toBeFalse()
        ->and(app(OwnerUserProvisioningService::class)->seatCapacitySnapshot($company)['owner_is_billable_seat'])->toBeFalse()
        ->and((string) SubscriptionInvoice::query()->where('company_id', $company->id)->firstOrFail()->amount)->toBe($originalInvoiceAmount);

    // Even if this existing customer upgrades mid-term (e.g. adds Partload), their previously contracted capacity & non-billable owner cannot be reduced!
    $partloadPlan = SubscriptionPlan::query()->where('catalogue_version_id', $live->id)->where('module', 'partload')->where('is_active', true)->firstOrFail();
    payFakeCheckout($owner, $company, [
        'plan_ids' => [$partloadPlan->id],
        'mode' => 'upgrade',
    ]);

    $afterMidTermUpgrade = app(CompanyCapacityService::class)->evaluateForCompany($company);
    expect($afterMidTermUpgrade['included_branches'])->toBe(2)
        ->and($afterMidTermUpgrade['included_seats'])->toBe(6)
        ->and($afterMidTermUpgrade['owner_is_billable_seat'])->toBeFalse();

    // New customer purchasing now receives the new commercial rules (1 branch, 2 seats, owner billable = true, 2 GB pack).
    $newOwner = User::factory()->customer()->create(['password' => Hash::make('secret')]);
    $newCompany = app(CompanyWorkspaceService::class)->createCompany($newOwner, 'New Rules Carrier');
    payFakeCheckout($newOwner, $newCompany, [
        'plan_ids' => [$brokerPlan->id],
        'addon_ids' => [$extraStorage->id],
        'addon_quantities' => [$extraStorage->id => 1],
        'tenure' => 'yearly',
    ]);

    $newCapacity = app(CompanyCapacityService::class)->evaluateForCompany($newCompany);
    expect($newCapacity['included_branches'])->toBe(1)
        ->and($newCapacity['included_seats'])->toBe(2)
        ->and($newCapacity['owner_is_billable_seat'])->toBeTrue()
        ->and($newCapacity['storage_limit_bytes'])->toBe(3 * SubscriptionCatalogueAdminService::BYTES_PER_GB);
});

test('disabling a billing period or altering its discount/duration leaves existing contracts and mid-term upgrades intact', function (): void {
    $owner = User::factory()->customer()->create(['password' => Hash::make('secret')]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Quarterly Period Carrier');

    $live = SubscriptionCatalogueVersion::query()->where('is_active', true)->firstOrFail();
    $brokerPlan = SubscriptionPlan::query()->where('catalogue_version_id', $live->id)->where('module', 'broker')->where('code', 'micro')->firstOrFail();
    $ownfleetPlan = SubscriptionPlan::query()->where('catalogue_version_id', $live->id)->where('module', 'ownfleet')->where('code', 'lite')->firstOrFail();

    payFakeCheckout($owner, $company, [
        'plan_ids' => [$brokerPlan->id],
        'tenure' => 'quarterly',
    ]);

    /** @var CompanySubscription $contract */
    $contract = CompanySubscription::query()->where('company_id', $company->id)->where('status', 'active')->firstOrFail();
    expect($contract->tenure)->toBe('quarterly')
        ->and($contract->contract_snapshot['billing_period']['code'])->toBe('quarterly')
        ->and($contract->contract_snapshot['billing_period']['billing_months'])->toBe(3);

    // Admin disables quarterly billing period and alters its discount/duration.
    $quarterly = SubscriptionBillingPeriod::query()->where('code', 'quarterly')->firstOrFail();
    app(CommercialCatalogueConfigService::class)->updateBillingPeriod($quarterly, [
        'name' => 'Quarterly Discontinued',
        'duration_value' => 4,
        'duration_unit' => 'month',
        'discount_percent' => '0',
        'is_active' => false,
        'allow_new_purchase' => false,
        'allow_renewal' => false,
    ], 'Retire quarterly billing period');

    // Existing active contract preserves its original quarterly billing_period snapshot and can still mid-term upgrade!
    $contract->refresh();
    expect($contract->status)->toBe('active')
        ->and($contract->contract_snapshot['billing_period']['billing_months'])->toBe(3);

    $upgradeQuote = app(SubscriptionPurchaseService::class)->quote($company, [
        'plan_ids' => [$ownfleetPlan->id],
        'mode' => 'upgrade',
    ]);
    expect($upgradeQuote['payable'])->toBeTrue();

    // New customer cannot start a new purchase on disabled quarterly period.
    $newOwner = User::factory()->customer()->create();
    $newCompany = app(CompanyWorkspaceService::class)->createCompany($newOwner, 'Disabled Period Blocked Co');
    expect(fn () => app(SubscriptionPurchaseService::class)->quote($newCompany, [
        'plan_ids' => [$brokerPlan->id],
        'tenure' => 'quarterly',
    ]))->toThrow(SubscriptionDomainException::class, 'disabled');
});

test('changing add-on parent dependencies and discount rules does not corrupt active contracts or finalized invoices', function (): void {
    $admin = User::factory()->internal()->superAdmin()->create();
    $owner = User::factory()->customer()->create(['password' => Hash::make('secret')]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Dependency Protected Carrier');

    $live = SubscriptionCatalogueVersion::query()->where('is_active', true)->firstOrFail();
    $brokerPlan = SubscriptionPlan::query()->where('catalogue_version_id', $live->id)->where('module', 'broker')->where('code', 'micro')->firstOrFail();
    $accountingAddon = SubscriptionAddon::query()->where('catalogue_version_id', $live->id)->where('code', 'accounting')->firstOrFail();

    payFakeCheckout($owner, $company, [
        'plan_ids' => [$brokerPlan->id],
        'addon_ids' => [$accountingAddon->id],
        'tenure' => 'yearly',
    ]);

    expect(app(CoreModuleEntitlementResolver::class)->activeAddonCodes($company))->toContain('accounting');

    $invoiceBefore = SubscriptionInvoice::query()->where('company_id', $company->id)->firstOrFail();

    // Admin tightens Accounting add-on on live catalogue so it requires BOTH broker AND ownfleet ('all'),
    // and disables all discount rules & pricing toggles.
    $this->actingAs($admin)->put(route('admin.subscription-catalogue.addons.update', $accountingAddon), [
        'name' => $accountingAddon->name,
        'annual_price' => '3500.00',
        'parent_mode' => 'all',
        'required_parent_modules' => ['broker', 'ownfleet'],
        'required_parent_addon_codes' => [],
        'is_active' => true,
        'remark' => 'Require full suite for new accounting purchases',
    ])->assertRedirect();

    $config = app(CommercialCatalogueConfigService::class);
    $config->updatePricingPolicy($admin, [
        'bundle_discount_enabled' => false,
        'period_discount_enabled' => false,
        'renewal_discount_enabled' => false,
        'mid_term_discount_enabled' => false,
        'promo_codes_enabled' => false,
        'proration_enabled' => false,
        'monetary_cap_enabled' => false,
        'monetary_cap_percent' => 0,
        'stacking_mode' => SubscriptionPricingPolicy::STACKING_HIGHEST_ONLY,
        'quote_expiry_minutes' => 60,
    ], 'Disable future discounts');

    // Existing contract still keeps Accounting active because its contract item pinned parent_mode_snapshot = 'any' & ['broker','ownfleet','partload']!
    expect(app(CoreModuleEntitlementResolver::class)->activeAddonCodes($company))->toContain('accounting')
        ->and((string) $invoiceBefore->fresh()->amount)->toBe((string) $invoiceBefore->amount);

    // A new customer with only Broker cannot buy Accounting now under tightened dependency rules!
    $newOwner = User::factory()->customer()->create();
    $newCompany = app(CompanyWorkspaceService::class)->createCompany($newOwner, 'New Dep Enforced Co');
    $newQuote = app(SubscriptionPurchaseService::class)->quote($newCompany, [
        'plan_ids' => [$brokerPlan->id],
        'addon_ids' => [$accountingAddon->id],
        'tenure' => 'yearly',
    ]);
    expect($newQuote['payable'])->toBeFalse();
});

test('scheduled commercial draft preview impact reports period overrides, capacity, dependencies, discounts, and protected contracts without early activation', function (): void {
    $admin = User::factory()->internal()->superAdmin()->create();
    $owner = User::factory()->customer()->create(['password' => Hash::make('secret')]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Scheduled Preview Co');

    $live = SubscriptionCatalogueVersion::query()->where('is_active', true)->firstOrFail();
    $brokerLive = SubscriptionPlan::query()->where('catalogue_version_id', $live->id)->where('module', 'broker')->where('code', 'micro')->firstOrFail();
    payFakeCheckout($owner, $company, [
        'plan_ids' => [$brokerLive->id],
        'tenure' => 'yearly',
    ]);

    $clock = app(SubscriptionClock::class);
    $baseTime = CarbonImmutable::parse('2026-12-10 09:00:00', 'UTC');
    $clock->freeze($baseTime);

    $versioning = app(CommercialVersioningService::class);
    $config = app(CommercialCatalogueConfigService::class);

    $draft = $versioning->createDraftFromActive(
        actor: $admin,
        name: '2027 Scheduled Commercial Revision',
        effectiveFrom: $baseTime->addDays(10),
        remark: 'Prepare 2027 scheduled commercial update',
    );

    $draftBroker = SubscriptionPlan::query()->where('catalogue_version_id', $draft->id)->where('module', 'broker')->where('code', 'micro')->firstOrFail();
    $config->syncPlanPeriodPrices($draftBroker, ['monthly' => '750.00'], 'Add monthly price override in draft');

    $draftBranches = SubscriptionIncludedCapacityRule::query()->where('catalogue_version_id', $draft->id)->where('resource_type', 'branches')->firstOrFail();
    $config->updateCapacityRule($draftBranches, [
        'name' => $draftBranches->name,
        'aggregation_strategy' => 'cumulative',
        'is_enabled' => true,
        'is_unlimited' => false,
        'included_quantity' => 5,
    ], 'Expand draft branches to 5');

    $draftBundle = SubscriptionDiscountRule::query()->where('catalogue_version_id', $draft->id)->where('code', 'bundle_2_modules')->firstOrFail();
    $config->updateDiscountRule($draftBundle, [
        'name' => $draftBundle->name,
        'discount_value' => '18.00',
        'stacking_policy' => $draftBundle->stacking_policy,
        'priority' => $draftBundle->priority,
        'is_enabled' => true,
        'allow_initial' => true,
        'allow_upgrade' => true,
        'allow_renewal' => true,
    ], 'Boost 2-module bundle to 18%');

    $impact = $versioning->previewImpact($draft);
    expect($impact['active_subscriptions_unaffected'])->toBe(1)
        ->and($impact['period_price_changes'])->not->toBeEmpty()
        ->and($impact['capacity_rule_changes'])->not->toBeEmpty()
        ->and($impact['discount_rule_changes'])->not->toBeEmpty()
        ->and($impact['contract_protection_summary']['snapshot_protected_count'])->toBe(1)
        ->and($impact['contract_protection_summary']['verified_contracts_unaffected'])->toBeTrue()
        ->and(collect($impact['sample_quotes'])->pluck('scenario')->implode(' '))->toContain('Renewal')
        ->and(collect($impact['sample_quotes'])->pluck('scenario')->implode(' '))->toContain('Mid-term Upgrade');

    // Publish scheduled for +10 days -> does NOT activate prematurely!
    $versioning->publish($admin, $draft, $baseTime->addDays(10), 'Schedule 2027 revision');
    $prospectNow = app(SubscriptionPurchaseService::class)->quoteForProspect([
        'plan_ids' => [$brokerLive->id],
        'tenure' => 'monthly',
    ]);
    expect($prospectNow['catalogue_version_id'])->toBe($live->id);

    // Archived catalogues cannot be edited in-place.
    $archived = SubscriptionCatalogueVersion::query()->create([
        'code' => 'archived_old_test',
        'name' => 'Archived Catalogue',
        'effective_from' => now()->subYear(),
        'status' => SubscriptionCatalogueVersion::STATUS_ARCHIVED,
        'is_active' => false,
    ]);
    expect(fn () => $config->createCapacityRule($archived, [
        'name' => 'Blocked Rule',
        'resource_type' => 'branches',
        'scope_type' => 'global',
        'aggregation_strategy' => 'shared',
        'is_enabled' => true,
        'is_unlimited' => false,
        'included_quantity' => 9,
    ], 'Attempt archived edit'))->toThrow(SubscriptionDomainException::class, 'immutable');
});
