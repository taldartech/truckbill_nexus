<?php

require_once __DIR__.'/TyreLayoutFixtures.php';

use App\Domains\Auth\WebSessionService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Party\DriverTypePolicy;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\OwnFleet\Trip\TripMovementService;
use App\Domains\OwnFleet\Trip\TripService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Rbac\RoleAssignmentService;
use App\Domains\Subscription\Contract\CompanySubscriptionContractService;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Domains\Subscription\Enums\SubscriptionTenure;
use App\Domains\Subscription\Lifecycle\SubscriptionLifecycleService;
use App\Domains\Subscription\Support\SubscriptionClock;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanySubscriptionTrial;
use App\Models\LorryReceipt;
use App\Models\OwnerCatalogueItem;
use App\Models\Party;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Station;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionCatalogueVersion;
use App\Models\SubscriptionPlan;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

if (! function_exists('tripGrant')) {
    function tripGrant(string $roleSlug, string $permissionCode): void
    {
        tripGrantMany($roleSlug, [$permissionCode]);
    }
}

if (! function_exists('tripGrantMany')) {
    /**
     * @param  list<string>  $permissionCodes
     */
    function tripGrantMany(string $roleSlug, array $permissionCodes): void
    {
        if ($permissionCodes === []) {
            return;
        }

        $role = Role::query()
            ->where('domain', PermissionDomain::Customer->value)
            ->where('slug', $roleSlug)
            ->firstOrFail();

        $permissionIds = Permission::query()
            ->whereIn('code', $permissionCodes)
            ->pluck('id', 'code')
            ->all();

        foreach ($permissionCodes as $code) {
            if (! isset($permissionIds[$code])) {
                throw new RuntimeException("Missing permission [{$code}] for role [{$roleSlug}].");
            }
        }

        $existing = RolePermission::query()
            ->where('role_id', $role->id)
            ->whereIn('permission_id', array_values($permissionIds))
            ->get(['id', 'permission_id', 'deactivated_at']);

        $existingIds = $existing->pluck('permission_id')->flip()->all();
        $deactivatedIds = $existing
            ->filter(fn (RolePermission $grant): bool => $grant->deactivated_at !== null)
            ->pluck('id')
            ->all();

        if ($deactivatedIds !== []) {
            RolePermission::query()
                ->whereIn('id', $deactivatedIds)
                ->update(['deactivated_at' => null]);
        }

        $now = now();
        $inserts = [];
        foreach (array_values(array_unique(array_values($permissionIds))) as $permissionId) {
            if (isset($existingIds[$permissionId])) {
                continue;
            }

            $inserts[] = [
                'id' => (string) Str::uuid(),
                'role_id' => $role->id,
                'permission_id' => $permissionId,
                'deactivated_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($inserts !== []) {
            DB::table('role_permissions')->insert($inserts);
        }

        if ($inserts !== [] || $deactivatedIds !== []) {
            Cache::flush();
        }
    }
}

if (! function_exists('tripRevoke')) {
    /**
     * @param  string|list<string>  $permissionCodes
     */
    function tripRevoke(string $roleSlug, string|array $permissionCodes): void
    {
        $permissionCodes = is_array($permissionCodes) ? $permissionCodes : [$permissionCodes];
        if ($permissionCodes === []) {
            return;
        }

        $role = Role::query()
            ->where('domain', PermissionDomain::Customer->value)
            ->where('slug', $roleSlug)
            ->firstOrFail();

        $permissionIds = Permission::query()
            ->whereIn('code', $permissionCodes)
            ->pluck('id')
            ->all();

        RolePermission::query()
            ->where('role_id', $role->id)
            ->whereIn('permission_id', $permissionIds)
            ->whereNull('deactivated_at')
            ->update(['deactivated_at' => now()]);

        Cache::flush();
    }
}

if (! function_exists('tripWorkspace')) {
    /**
     * @param  list<string>  $modules
     * @param  list<string>  $addonCodes
     * @return array{
     *     owner: User,
     *     company: Company,
     *     branch: Branch,
     *     member: User,
     *     viewer: User,
     *     vehicle: Vehicle,
     *     primaryDriver: Party,
     *     substituteDriver: Party,
     *     fromStation: Station,
     *     toStation: Station,
     *     goodsType: OwnerCatalogueItem,
     *     packageType: OwnerCatalogueItem
     * }
     */
    function tripWorkspace(
        array $modules = [SubscriptionModule::OwnFleet->value],
        array $addonCodes = [],
    ): array {
        $workspace = app(CompanyWorkspaceService::class);
        $rbac = app(RoleAssignmentService::class);

        tripGrantMany('customer.admin', [
            PermissionCodes::LR_VIEW,
            PermissionCodes::LR_CREATE,
            PermissionCodes::LR_EDIT,
            PermissionCodes::TRIP_VIEW,
            PermissionCodes::TRIP_CREATE,
            PermissionCodes::TRIP_EDIT,
            PermissionCodes::TRIP_DISPATCH,
            PermissionCodes::TRIP_COMPLETE,
            PermissionCodes::TRIP_CANCEL,
            PermissionCodes::TRIP_DELETE,
            PermissionCodes::INVOICE_VIEW,
            PermissionCodes::INVOICE_CREATE,
            PermissionCodes::INVOICE_EDIT,
            PermissionCodes::INVOICE_CANCEL,
            PermissionCodes::INVOICE_DELETE,
            PermissionCodes::INVOICE_PRINT,
            PermissionCodes::PAYMENT_VIEW,
            PermissionCodes::PAYMENT_CREATE,
        ]);
        tripGrantMany('customer.viewer', [
            PermissionCodes::LR_VIEW,
            PermissionCodes::TRIP_VIEW,
            PermissionCodes::INVOICE_VIEW,
            PermissionCodes::PAYMENT_VIEW,
        ]);

        static $hashedSecrets = [];
        $secretFor = static function (string $plain) use (&$hashedSecrets): string {
            return $hashedSecrets[$plain] ??= Hash::make($plain);
        };

        $owner = User::factory()->customer()->create(['password' => $secretFor('owner-secret')]);
        $company = $workspace->createCompany($owner, 'Trip Co');
        $branch = $company->branches()->firstOrFail();

        tripActivatePaidModules($owner, $company, $modules, addonCodes: $addonCodes);

        test()->actingAs($owner);
        session()->forget(WebSessionService::SESSION_VERSION_KEY);

        $member = User::factory()->customer()->create(['password' => $secretFor('member-secret')]);
        $membership = $workspace->addMembership($company, $member, 'Join');
        $memberAssignment = $workspace->assignBranch($membership, $branch, 'Assign');
        $rbac->assignCustomerBranchRole(
            $owner,
            $membership,
            $branch,
            $memberAssignment,
            Role::query()->where('slug', 'customer.admin')->where('domain', PermissionDomain::Customer->value)->firstOrFail(),
            'Grant admin',
        );

        $viewer = User::factory()->customer()->create(['password' => $secretFor('viewer-secret')]);
        $viewerMembership = $workspace->addMembership($company, $viewer, 'Join viewer');
        $viewerAssignment = $workspace->assignBranch($viewerMembership, $branch, 'Assign viewer');
        $rbac->assignCustomerBranchRole(
            $owner,
            $viewerMembership,
            $branch,
            $viewerAssignment,
            Role::query()->where('slug', 'customer.viewer')->where('domain', PermissionDomain::Customer->value)->firstOrFail(),
            'Grant viewer',
        );

        $goodsType = OwnerCatalogueItem::factory()->create([
            'owner_user_id' => $owner->id,
            'catalogue_type' => OwnerCatalogueType::GoodsType->value,
            'name' => 'General',
            'code' => 'GEN',
            'is_active' => true,
        ]);
        $packageType = OwnerCatalogueItem::factory()->create([
            'owner_user_id' => $owner->id,
            'catalogue_type' => OwnerCatalogueType::PackageType->value,
            'name' => 'Bag',
            'code' => 'BAG',
            'is_active' => true,
        ]);

        $parties = app(PartyService::class);
        TenantContextHolder::inject(new TenantContext(
            companyId: $company->id,
            branchId: $branch->id,
            ownerId: (string) $company->owner_user_id,
        ));

        $primaryDriver = $parties->create(
            actor: $owner,
            company: $company,
            branch: null,
            attributes: [
                'name' => 'Primary Driver',
                'contact_number' => '9800030001',
                'state' => 'MH',
                'city' => 'Pune',
                'is_gst_applicable' => false,
            ],
            roles: [[
                'role' => PartyRoleType::Driver->value,
                'attributes' => [
                    'driver_type' => app(DriverTypePolicy::class)->defaultType($company)->value,
                    'license_number' => 'MH12TRIP1001',
                    'joining_date' => '2024-01-01',
                ],
            ]],
            remark: 'Create primary driver',
        );
        $substituteDriver = $parties->create(
            actor: $owner,
            company: $company,
            branch: null,
            attributes: [
                'name' => 'Substitute Driver',
                'contact_number' => '9800030002',
                'state' => 'MH',
                'city' => 'Pune',
                'is_gst_applicable' => false,
            ],
            roles: [[
                'role' => PartyRoleType::Driver->value,
                'attributes' => [
                    'driver_type' => 'temporary',
                ],
            ]],
            remark: 'Create substitute driver',
        );

        $fromStation = Station::factory()->create([
            'owner_user_id' => $owner->id,
            'name' => 'Origin Hub',
            'is_active' => true,
        ]);
        $toStation = Station::factory()->create([
            'owner_user_id' => $owner->id,
            'name' => 'Destination Hub',
            'is_active' => true,
        ]);

        $truckType = OwnerCatalogueItem::factory()->create([
            'owner_user_id' => $owner->id,
            'catalogue_type' => OwnerCatalogueType::TruckType->value,
            'name' => '12 Tyre',
            'code' => null,
            'is_active' => true,
        ]);
        $tyreLayout = createOwnerTyreLayout($owner, '6x2');

        $vehicle = Vehicle::query()->create([
            'company_id' => $company->id,
            'branch_id' => null,
            'registration_number' => 'MH12TRIP0001',
            'is_active' => true,
            'ownership' => VehicleOwnership::Own->value,
            'truck_type_id' => $truckType->id,
            'tyre_layout_id' => $tyreLayout->id,
            'primary_driver_party_id' => $primaryDriver->id,
        ]);

        return [
            'owner' => $owner,
            'company' => $company,
            'branch' => $branch,
            'member' => $member,
            'viewer' => $viewer,
            'vehicle' => $vehicle,
            'primaryDriver' => $primaryDriver,
            'substituteDriver' => $substituteDriver,
            'fromStation' => $fromStation,
            'toStation' => $toStation,
            'goodsType' => $goodsType,
            'packageType' => $packageType,
        ];
    }
}

if (! function_exists('tripActivatePaidModules')) {
    /**
     * @param  list<string>  $modules
     * @param  list<string>  $addonCodes
     */
    function tripActivatePaidModules(
        User $owner,
        Company $company,
        array $modules,
        CarbonImmutable $paidThroughDate = new CarbonImmutable('2027-12-31'),
        array $addonCodes = [],
    ): void {
        CompanySubscriptionTrial::query()->where('owner_user_id', $owner->id)->delete();

        $catalogue = SubscriptionCatalogueVersion::query()->where('code', 'v2026-initial')->firstOrFail();
        $planIds = [];
        foreach ($modules as $module) {
            $plan = SubscriptionPlan::query()
                ->where('catalogue_version_id', $catalogue->id)
                ->where('module', $module)
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->firstOrFail();
            $planIds[] = $plan->id;
        }

        $addonIds = [];
        foreach ($addonCodes as $code) {
            $addon = SubscriptionAddon::query()
                ->where('catalogue_version_id', $catalogue->id)
                ->where('code', $code)
                ->where('is_active', true)
                ->firstOrFail();
            $addonIds[] = $addon->id;
        }

        test()->actingAs($owner);
        $draft = app(CompanySubscriptionContractService::class)->createDraftContract(
            actor: $owner,
            company: $company,
            catalogue: $catalogue,
            planIds: $planIds,
            addonIds: $addonIds,
            tenure: SubscriptionTenure::Yearly,
            commonRenewalDate: $paidThroughDate,
        );

        $lifecycle = new SubscriptionLifecycleService(clock: new SubscriptionClock);
        $lifecycle->activateAfterVerifiedPayment($draft, $paidThroughDate, $owner);
    }
}

if (! function_exists('tripActivate')) {
    function tripActivate(Company $company, Branch $branch): void
    {
        TenantContextHolder::inject(new TenantContext(
            companyId: $company->id,
            branchId: $branch->id,
            ownerId: (string) $company->owner_user_id,
        ));
    }
}

if (! function_exists('tripCompanyTimezone')) {
    function tripCompanyTimezone(Company $company): string
    {
        return filled($company->timezone) ? (string) $company->timezone : 'Asia/Kolkata';
    }
}

if (! function_exists('tripCompanyToday')) {
    function tripCompanyToday(array $ctx): string
    {
        return now(tripCompanyTimezone($ctx['company']))->toDateString();
    }
}

if (! function_exists('tripExpenseDate')) {
    function tripExpenseDate(array $ctx): string
    {
        return tripCompanyToday($ctx);
    }
}

if (! function_exists('tripCreateOwnFleetLr')) {
    function tripCreateOwnFleetLr(array $ctx, ?string $lrDate = null): LorryReceipt
    {
        $customer = $ctx['billingCustomer'] ?? tripCreateBillingCustomer($ctx);

        return app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
            'workflow_context' => LrWorkflowContext::OwnFleet->value,
            'vehicle_id' => $ctx['vehicle']->id,
            'number_mode' => 'auto',
            'lr_date' => $lrDate ?? tripCompanyToday($ctx),
            'from_station_id' => $ctx['fromStation']->id,
            'to_station_id' => $ctx['toStation']->id,
            'billing_customer_party_id' => $customer->id,
            'goods' => [
                [
                    'goods_type_id' => $ctx['goodsType']->id,
                    'package_type_id' => $ctx['packageType']->id,
                    'goods_description' => 'Steel coils',
                    'package_count' => 5,
                    'actual_weight' => 1000,
                    'charged_weight' => 1000,
                    'freight_rate_type' => FreightRateType::FixedAmount->value,
                    'freight_rate' => 12000,
                    'goods_value' => 500000,
                ],
            ],
        ]);
    }
}

if (! function_exists('tripCreatePendingTrip')) {
    function tripCreatePendingTrip(array $ctx): Trip
    {
        $lr = tripCreateOwnFleetLr($ctx);

        return app(TripService::class)->createFromLorryReceipt($lr, $ctx['member'], [
            'vehicle_id' => $ctx['vehicle']->id,
        ]);
    }
}

if (! function_exists('tripCreateBillingCustomer')) {
    function tripCreateBillingCustomer(array $ctx, string $pan = 'AABCP1234E'): Party
    {
        TenantContextHolder::inject(new TenantContext(
            companyId: $ctx['company']->id,
            branchId: $ctx['branch']->id,
            ownerId: (string) $ctx['company']->owner_user_id,
        ));

        return app(PartyService::class)->create(
            actor: $ctx['member'],
            company: $ctx['company'],
            branch: null,
            attributes: [
                'name' => 'Invoice Customer',
                'contact_number' => '9800040001',
                'state' => 'MH',
                'city' => 'Pune',
                'pan' => $pan,
                'is_gst_applicable' => true,
            ],
            roles: [[
                'role' => PartyRoleType::Customer->value,
                'attributes' => [],
            ]],
            remark: 'Trip invoice billing customer',
        );
    }
}

if (! function_exists('tripAssignBillingCustomer')) {
    function tripAssignBillingCustomer(LorryReceipt $lr, Party $customer, array $ctx): LorryReceipt
    {
        tripActivate($ctx['company'], $ctx['branch']);
        $lr->forceFill(['billing_customer_party_id' => $customer->id])->save();

        return $lr->fresh();
    }
}

if (! function_exists('tripCompleteTrip')) {
    function tripCompleteTrip(array $ctx, Trip $trip): Trip
    {
        $movements = app(TripMovementService::class);
        if ($trip->pickups()->count() === 0) {
            tripFullyAllocateForInvoice($ctx, $trip);
        }
        $service = app(TripService::class);
        $dispatched = $service->dispatch($trip, $ctx['member'], [
            'starting_odometer' => '1000',
        ]);

        return $service->complete($dispatched->fresh(), $ctx['member'], [
            'ending_odometer' => '1150',
        ]);
    }
}

if (! function_exists('tripFullyAllocateForInvoice')) {
    function tripFullyAllocateForInvoice(array $ctx, Trip $trip): void
    {
        $movements = app(TripMovementService::class);
        $pickup = $movements->addPickup($trip, $ctx['member'], [
            'station_id' => $ctx['fromStation']->id,
            'weight' => '100',
            'pickup_date' => tripCompanyToday($ctx),
        ]);
        $drop = $movements->addDrop($trip, $ctx['member'], [
            'station_id' => $ctx['toStation']->id,
        ]);
        $movements->upsertAllocation($trip, $ctx['member'], [
            'trip_pickup_id' => $pickup->id,
            'trip_drop_id' => $drop->id,
            'allocation_weight' => '100',
            'freight' => '1500',
        ]);
    }
}

if (! function_exists('tripOwnerExpenseCategory')) {
    function tripOwnerExpenseCategory(array $ctx, string $name): OwnerCatalogueItem
    {
        $existing = OwnerCatalogueItem::query()
            ->where('owner_user_id', $ctx['owner']->id)
            ->where('catalogue_type', OwnerCatalogueType::ExpenseCategory->value)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return OwnerCatalogueItem::factory()->create([
            'owner_user_id' => $ctx['owner']->id,
            'catalogue_type' => OwnerCatalogueType::ExpenseCategory->value,
            'name' => $name,
            'is_active' => true,
        ]);
    }
}

if (! function_exists('tripEnsureCompanyGstSnapshot')) {
    function tripEnsureCompanyGstSnapshot(Company $company): void
    {
        if ($company->gst_rate_snapshot !== null) {
            return;
        }

        $company->forceFill([
            'gst_rate_snapshot' => [
                'gst_rate_id' => 'test-rate',
                'rate_percent' => '18.000',
                'version' => 1,
                'effective_from' => '2026-04-01',
            ],
        ])->save();
    }
}
