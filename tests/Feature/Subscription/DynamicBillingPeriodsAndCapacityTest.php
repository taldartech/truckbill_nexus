<?php

declare(strict_types=1);

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Company\Exceptions\CompanyDomainException;
use App\Domains\Company\OwnerBranchAdministrationService;
use App\Domains\Company\OwnerUserManagementService;
use App\Domains\Company\OwnerUserProvisioningService;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Exceptions\MasterDomainException;
use App\Domains\Master\Vehicle\VehicleService;
use App\Domains\Subscription\Capacity\CommercialCapacityResolver;
use App\Domains\Subscription\Catalogue\CommercialCatalogueConfigService;
use App\Domains\Subscription\Contract\CompanySubscriptionContractService;
use App\Domains\Subscription\Enums\SubscriptionTenure;
use App\Domains\Subscription\Exceptions\SubscriptionDomainException;
use App\Domains\Subscription\Lifecycle\SubscriptionLifecycleService;
use App\Domains\Subscription\Payments\PaymentIntentService;
use App\Domains\Subscription\Purchase\SubscriptionPurchaseService;
use App\Domains\Subscription\Quota\QuotaAllocationService;
use App\Models\Branch;
use App\Models\CompanySubscriptionTrial;
use App\Models\OwnerCatalogueItem;
use App\Models\Role;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionBillingPeriod;
use App\Models\SubscriptionCatalogueVersion;
use App\Models\SubscriptionIncludedCapacityRule;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Validation\ValidationException;

require_once dirname(__DIR__, 2).'/Support/TyreLayoutFixtures.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

test('admin can create, edit, and control new-vs-renewal billing periods with custom prices and proportional fallback', function (): void {
    $configService = app(CommercialCatalogueConfigService::class);
    $catalogue = SubscriptionCatalogueVersion::query()->where('is_active', true)->firstOrFail();
    $brokerPlan = SubscriptionPlan::query()->where('catalogue_version_id', $catalogue->id)->where('module', 'broker')->firstOrFail();
    $accountingAddon = SubscriptionAddon::query()->where('catalogue_version_id', $catalogue->id)->where('code', 'accounting')->firstOrFail();

    $biennial = $configService->createBillingPeriod([
        'name' => '2-Year Plan',
        'code' => 'biennial',
        'duration_value' => 2,
        'duration_unit' => 'year',
        'instalment_count' => 1,
        'discount_percent' => '18',
        'is_active' => true,
        'allow_new_purchase' => true,
        'allow_renewal' => false,
    ], 'Launch biennial commercial plan');

    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Dynamic Period Co');
    $purchase = app(SubscriptionPurchaseService::class);

    // Proportional fallback: 5000/year * 2 = 10000 before discount, then 18% period discount -> 8200.00
    $proportionalQuote = $purchase->quote($company, [
        'plan_ids' => [$brokerPlan->id],
        'tenure' => 'biennial',
        'mode' => 'initial',
    ]);
    expect($proportionalQuote['payable'])->toBeTrue()
        ->and($proportionalQuote['tenure'])->toBe('biennial')
        ->and($proportionalQuote['billing_months'])->toBe(24)
        ->and($proportionalQuote['subtotal_amount'])->toBe('10000.00')
        ->and($proportionalQuote['taxable_amount'])->toBe('8200.00');

    // Custom period price override on Broker + Accounting overrides proportional scaling
    $configService->syncPlanPeriodPrices($brokerPlan, ['biennial' => '16000.00'], 'Set explicit biennial broker price');
    $configService->syncAddonPeriodPrices($accountingAddon, ['biennial' => '4500.00'], 'Set explicit biennial accounting price');

    $overrideQuote = $purchase->quote($company, [
        'plan_ids' => [$brokerPlan->id],
        'addon_ids' => [$accountingAddon->id],
        'tenure' => 'biennial',
        'mode' => 'initial',
    ]);
    // Broker 16000 * (1 - 18%) = 13120.00; Accounting override = 4500.00 -> taxable = 17620.00
    expect($overrideQuote['payable'])->toBeTrue()
        ->and($overrideQuote['subtotal_amount'])->toBe('20500.00')
        ->and($overrideQuote['taxable_amount'])->toBe('17620.00');

    // Checkout & activate custom period contract cleanly without enum crashes
    $checkout = $purchase->initiateCheckout($owner, $company, [
        'plan_ids' => [$brokerPlan->id],
        'addon_ids' => [$accountingAddon->id],
        'tenure' => 'biennial',
    ], app(PaymentIntentService::class));

    expect($checkout['subscription']->tenure)->toBe('biennial');

    app(SubscriptionLifecycleService::class)->activateAfterVerifiedPayment(
        $checkout['subscription'],
        CarbonImmutable::parse((string) $overrideQuote['common_renewal_date']),
        remark: 'Activate biennial subscription',
    );

    // Renewal blocked because allow_renewal is false on biennial
    expect(fn () => $purchase->quote($company, [
        'plan_ids' => [$brokerPlan->id],
        'tenure' => 'biennial',
        'mode' => 'renewal',
    ]))->toThrow(SubscriptionDomainException::class);

    // At least one active billing period must remain active
    $allPeriods = SubscriptionBillingPeriod::query()->get();
    foreach ($allPeriods as $index => $period) {
        if ($index < $allPeriods->count() - 1) {
            $configService->updateBillingPeriod($period, [
                'name' => $period->name,
                'duration_value' => $period->duration_value,
                'duration_unit' => $period->duration_unit,
                'instalment_count' => $period->instalment_count,
                'discount_percent' => $period->discount_percent,
                'is_active' => false,
                'allow_new_purchase' => $period->allow_new_purchase,
                'allow_renewal' => $period->allow_renewal,
            ], 'Disable period');
        }
    }
    $lastActive = SubscriptionBillingPeriod::query()->where('is_active', true)->firstOrFail();
    expect(fn () => $configService->updateBillingPeriod($lastActive, [
        'name' => $lastActive->name,
        'duration_value' => $lastActive->duration_value,
        'duration_unit' => $lastActive->duration_unit,
        'instalment_count' => $lastActive->instalment_count,
        'discount_percent' => $lastActive->discount_percent,
        'is_active' => false,
        'allow_new_purchase' => $lastActive->allow_new_purchase,
        'allow_renewal' => $lastActive->allow_renewal,
    ], 'Cannot disable last active period'))->toThrow(ValidationException::class);
});

test('admin included capacity rules support disabled, limited, unlimited, and aggregation strategies', function (): void {
    $configService = app(CommercialCatalogueConfigService::class);
    $resolver = app(CommercialCapacityResolver::class);
    $catalogue = SubscriptionCatalogueVersion::query()->where('is_active', true)->firstOrFail();
    $brokerPlan = SubscriptionPlan::query()->where('catalogue_version_id', $catalogue->id)->where('module', 'broker')->firstOrFail();
    $ownFleetPlan = SubscriptionPlan::query()->where('catalogue_version_id', $catalogue->id)->where('module', 'ownfleet')->firstOrFail();

    $baseline = $resolver->resolve($catalogue, collect([$brokerPlan, $ownFleetPlan]));
    expect($baseline['included_branches'])->toBe(2)
        ->and($baseline['included_seats'])->toBe(6)
        ->and($baseline['included_storage_gb'])->toBe(5)
        ->and($baseline['ownfleet_vehicles'])->toBe((int) $ownFleetPlan->capacity_units)
        ->and($baseline['lr_credits_broker'])->toBe((int) $brokerPlan->capacity_units);

    // Unlimited storage & disabled SMS
    $storageRule = SubscriptionIncludedCapacityRule::query()
        ->where('catalogue_version_id', $catalogue->id)
        ->where('resource_type', 'storage_gb')
        ->firstOrFail();
    $configService->updateCapacityRule($storageRule, [
        'name' => $storageRule->name,
        'aggregation_strategy' => 'shared',
        'is_enabled' => true,
        'is_unlimited' => true,
        'included_quantity' => 0,
    ], 'Grant unlimited included storage');

    // Module-specific cumulative branches: global 2 + broker module 3 = 5 branches!
    $branchRule = SubscriptionIncludedCapacityRule::query()
        ->where('catalogue_version_id', $catalogue->id)
        ->where('resource_type', 'branches')
        ->firstOrFail();
    $configService->updateCapacityRule($branchRule, [
        'name' => $branchRule->name,
        'aggregation_strategy' => 'cumulative',
        'is_enabled' => true,
        'is_unlimited' => false,
        'included_quantity' => 2,
    ], 'Use cumulative branch rules');
    $configService->createCapacityRule($catalogue, [
        'name' => 'Broker Bonus Branches',
        'resource_type' => 'branches',
        'scope_type' => 'module',
        'module' => 'broker',
        'aggregation_strategy' => 'cumulative',
        'is_enabled' => true,
        'is_unlimited' => false,
        'included_quantity' => 3,
    ], 'Add broker bonus branches');

    $updated = $resolver->resolve($catalogue, collect([$brokerPlan, $ownFleetPlan]));
    expect($updated['storage_unlimited'])->toBeTrue()
        ->and($updated['included_branches'])->toBe(5);
});

test('capacity limits strictly enforce branches, seats including reactivation, and ownfleet vehicles', function (): void {
    $configService = app(CommercialCatalogueConfigService::class);
    $catalogue = SubscriptionCatalogueVersion::query()->where('is_active', true)->firstOrFail();
    $brokerPlan = SubscriptionPlan::query()->where('catalogue_version_id', $catalogue->id)->where('module', 'broker')->firstOrFail();
    $ownFleetPlan = SubscriptionPlan::query()->where('catalogue_version_id', $catalogue->id)->where('module', 'ownfleet')->firstOrFail();
    $ownFleetPlan->forceFill(['capacity_units' => 1])->save();

    // Tighten included capacity: 1 branch (Head Office only), 1 billable seat
    $branchRule = SubscriptionIncludedCapacityRule::query()
        ->where('catalogue_version_id', $catalogue->id)
        ->where('resource_type', 'branches')
        ->firstOrFail();
    $configService->updateCapacityRule($branchRule, [
        'name' => $branchRule->name,
        'aggregation_strategy' => 'shared',
        'is_enabled' => true,
        'is_unlimited' => false,
        'included_quantity' => 1,
    ], 'Limit to 1 branch');

    $seatRule = SubscriptionIncludedCapacityRule::query()
        ->where('catalogue_version_id', $catalogue->id)
        ->where('resource_type', 'users')
        ->firstOrFail();
    $configService->updateCapacityRule($seatRule, [
        'name' => $seatRule->name,
        'aggregation_strategy' => 'shared',
        'is_enabled' => true,
        'is_unlimited' => false,
        'included_quantity' => 1,
    ], 'Limit to 1 user seat');

    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Strict Capacity Co');
    $headOffice = Branch::query()->where('company_id', $company->id)->firstOrFail();

    // Activate Broker + OwnFleet subscription with OwnFleet capacity_units = 1
    $contract = app(CompanySubscriptionContractService::class)->createDraftContract(
        actor: $owner,
        company: $company,
        catalogue: $catalogue,
        planIds: [$brokerPlan->id, $ownFleetPlan->id],
        tenure: SubscriptionTenure::Yearly,
        commonRenewalDate: CarbonImmutable::now()->addYear(),
    );
    app(SubscriptionLifecycleService::class)->activateAfterVerifiedPayment(
        $contract,
        CarbonImmutable::now()->addYear(),
        remark: 'Activate 1-vehicle OwnFleet subscription',
    );

    // 1. Branch creation blocked because company already has Head Office (1/1)
    expect(fn () => app(OwnerBranchAdministrationService::class)->createBranch(
        actor: $owner,
        company: $company,
        name: 'Overflow Branch',
    ))->toThrow(CompanyDomainException::class);

    // 2. Seat provisioning: 1st active member succeeds, 2nd fails
    $operatorRole = Role::query()->where('slug', 'customer.operator')->firstOrFail();
    $provisioning = app(OwnerUserProvisioningService::class);

    $seat1Result = $provisioning->provision(
        $owner,
        'active1@strictcap.test',
        'Active One',
        [
            [
                'company_id' => $company->id,
                'assignments' => [['branch_id' => $headOffice->id, 'role_id' => $operatorRole->id]],
            ],
        ],
        'Seat occupied',
        'StrictCap-Seat1-Secret!',
    );
    $seat1User = User::query()->findOrFail($seat1Result['user_id']);

    // Seat capacity is now 1/1 used (by active1) — provisioning another user fails!
    expect(fn () => $provisioning->provision(
        $owner,
        'seat2@strictcap.test',
        'Seat Two',
        [
            [
                'company_id' => $company->id,
                'assignments' => [['branch_id' => $headOffice->id, 'role_id' => $operatorRole->id]],
            ],
        ],
        'Overflow seat',
        'StrictCap-Seat2-Secret!',
    ))->toThrow(CompanyDomainException::class);

    // Reactivation check: if seat1 is deactivated, another user occupies the single seat, then reactivating seat1 must block!
    $userManagement = app(OwnerUserManagementService::class);
    $userManagement->deactivateAccount($owner, $seat1User, 'Temp deactivate');

    $provisioning->provision(
        $owner,
        'active2@strictcap.test',
        'Active Two',
        [
            [
                'company_id' => $company->id,
                'assignments' => [['branch_id' => $headOffice->id, 'role_id' => $operatorRole->id]],
            ],
        ],
        'Occupy freed seat',
        'StrictCap-Seat2-Secret!',
    );

    expect(fn () => $userManagement->reactivateAccount($owner, $seat1User->fresh(), 'Reactivate beyond cap'))
        ->toThrow(CompanyDomainException::class);

    // 3. OwnFleet vehicle cap: 1 Own vehicle allowed, 2nd Own vehicle blocked!
    $truckType = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $owner->id,
        'catalogue_type' => OwnerCatalogueType::TruckType->value,
        'name' => 'Container 32ft',
        'is_active' => true,
    ]);
    $tyreLayout = createOwnerTyreLayout($owner, 'Standard 10W');
    $vehicleService = app(VehicleService::class);
    $vehicleService->create($owner, $company, $headOffice, [
        'registration_number' => 'MH12AB1001',
        'ownership' => 'own',
        'truck_type_id' => $truckType->id,
        'tyre_layout_id' => $tyreLayout->id,
    ], 'First Own vehicle');

    expect(fn () => $vehicleService->create($owner, $company, $headOffice, [
        'registration_number' => 'MH12AB1002',
        'ownership' => 'own',
        'truck_type_id' => $truckType->id,
        'tyre_layout_id' => $tyreLayout->id,
    ], 'Second Own vehicle beyond plan cap'))->toThrow(MasterDomainException::class);

    // Market vehicle is allowed even when Own vehicle slots are exhausted!
    $market = $vehicleService->create($owner, $company, $headOffice, [
        'registration_number' => 'MH12MK1003',
        'ownership' => 'market',
    ], 'Market truck allowed');
    expect($market->ownership->value)->toBe('market');

    // Transitioning Market -> Own must also block when Own slots are full!
    expect(fn () => $vehicleService->update($owner, $market, [
        'ownership' => 'own',
        'truck_type_id' => $truckType->id,
        'tyre_layout_id' => $tyreLayout->id,
    ], 'Transition beyond Own cap'))->toThrow(MasterDomainException::class);
});

test('admin lifecycle policy dynamically configures trial duration, trial enabled toggle, grace days, and quota thresholds', function (): void {
    $adminUser = User::factory()->internal()->superAdmin()->create();
    $configService = app(CommercialCatalogueConfigService::class);

    $configService->updateLifecyclePolicy($adminUser, [
        'trial_days' => 21,
        'trial_enabled' => true,
        'trial_include_accounting' => true,
        'paid_grace_days' => 14,
        'owner_is_billable_seat' => true,
        'storage_alert_percent' => 75,
        'storage_block_percent' => 95,
        'quota_alert_percent' => 70,
        'quota_block_percent' => 90,
    ], 'Customize lifecycle thresholds');

    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Policy Driven Co');
    $trial = CompanySubscriptionTrial::query()->where('company_id', $company->id)->first();

    expect($trial)->not->toBeNull()
        ->and((int) round($trial->starts_at->diffInDays($trial->ends_at)))->toBe(21);

    $quotaService = app(QuotaAllocationService::class);
    $quotaCounter = $quotaService->ensureCounter($company, 'broker_lr_monthly', '100.0000');
    $quotaCounter->forceFill(['used_units' => '70.0000'])->save();
    $stateAt70 = $quotaService->thresholdState($quotaCounter);
    expect($stateAt70['alert'])->toBeTrue()
        ->and($stateAt70['block'])->toBeFalse();

    $quotaCounter->forceFill(['used_units' => '90.0000'])->save();
    $stateAt90 = $quotaService->thresholdState($quotaCounter);
    expect($stateAt90['alert'])->toBeTrue()
        ->and($stateAt90['block'])->toBeTrue();

    // Disable trial globally -> new company does not receive a trial
    $configService->updateLifecyclePolicy($adminUser, [
        'trial_days' => 21,
        'trial_enabled' => false,
        'trial_include_accounting' => false,
        'paid_grace_days' => 14,
        'owner_is_billable_seat' => false,
        'storage_alert_percent' => 80,
        'storage_block_percent' => 100,
        'quota_alert_percent' => 80,
        'quota_block_percent' => 100,
    ], 'Disable trials globally');

    $secondOwner = User::factory()->customer()->create();
    $secondCompany = app(CompanyWorkspaceService::class)->createCompany($secondOwner, 'No Trial Co');
    expect(CompanySubscriptionTrial::query()->where('company_id', $secondCompany->id)->exists())->toBeFalse();
});

test('admin catalogue endpoints create dynamic billing periods, sync period prices, manage capacity rules, and quote owner checkout', function (): void {
    $admin = User::factory()->internal()->superAdmin()->create();

    $catalogue = SubscriptionCatalogueVersion::query()->where('is_active', true)->firstOrFail();
    $brokerPlan = SubscriptionPlan::query()->where('catalogue_version_id', $catalogue->id)->where('module', 'broker')->firstOrFail();

    $this->actingAs($admin)
        ->post(route('admin.subscription-catalogue.billing-periods.store'), [
            'name' => 'Semi-Annual Promo',
            'code' => 'semi_promo',
            'duration_value' => 180,
            'duration_unit' => 'day',
            'discount_percent' => '12',
            'is_active' => true,
            'allow_new_purchase' => true,
            'allow_renewal' => true,
            'remark' => 'Create 180-day period via HTTP',
        ])
        ->assertRedirect();

    $this->actingAs($admin)
        ->put(route('admin.subscription-catalogue.plans.period-prices', $brokerPlan), [
            'period_prices' => ['semi_promo' => '5200.00'],
            'remark' => 'Sync semi_promo plan price override',
        ])
        ->assertRedirect();

    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Http Period Quote Co');

    $this->actingAs($owner)
        ->postJson(route('owner.companies.subscription.quote', $company), [
            'plan_ids' => [$brokerPlan->id],
            'tenure' => 'semi_promo',
            'mode' => 'initial',
        ])
        ->assertOk()
        ->assertJsonPath('tenure', 'semi_promo')
        ->assertJsonPath('subtotal_amount', '5200.00')
        ->assertJsonPath('taxable_amount', '4576.00');
});
