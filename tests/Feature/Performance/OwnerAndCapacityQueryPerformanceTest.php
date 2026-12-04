<?php

declare(strict_types=1);

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Company\OwnerBranchAdministrationService;
use App\Domains\Company\OwnerGlobalPanelService;
use App\Domains\Company\OwnerUserProvisioningService;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Rbac\PermissionResolver;
use App\Domains\Rbac\RoleAssignmentService;
use App\Domains\Subscription\Capacity\CompanyCapacityService;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Domains\Subscription\Lifecycle\SubscriptionStatusEvaluator;
use App\Domains\Subscription\Lifecycle\SubscriptionTrialService;
use App\Http\Middleware\EnforceWebSessionPolicy;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\CompanySubscription;
use App\Models\Role;
use App\Models\SubscriptionCatalogueVersion;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

function countExecutedQueries(callable $callback): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $callback();

        return count(DB::getQueryLog());
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
}

test('PERF-001 and PERF-002 batch owner global panel queries match single-company evaluation in constant queries', function (): void {
    $owner = User::factory()->customer()->create([
        'email_verified_at' => now(),
    ]);
    $workspace = app(CompanyWorkspaceService::class);
    $trialService = app(SubscriptionTrialService::class);
    $roles = app(RoleAssignmentService::class);
    $panel = app(OwnerGlobalPanelService::class);
    $evaluator = app(SubscriptionStatusEvaluator::class);

    $operatorRole = Role::query()
        ->where('domain', PermissionDomain::Customer->value)
        ->where('slug', 'customer.operator')
        ->firstOrFail();

    $catalogueVersionId = SubscriptionCatalogueVersion::query()->firstOrFail()->id;
    $companies = collect();

    // 1. Active paid Broker subscription
    $c1 = $workspace->createCompany($owner, 'Perf Alpha Logistics');
    tripActivatePaidModules($owner, $c1, [SubscriptionModule::Broker->value]);
    $companies->push($c1);

    // 2. Active trial
    $c2 = $workspace->createCompany($owner, 'Perf Beta Trial');
    $trialService->startFirstCompanyTrial($owner, $c2);
    $companies->push($c2);

    // 3. Expired paid subscription overridden by newer draft
    $c3 = $workspace->createCompany($owner, 'Perf Gamma DraftOverride');
    tripActivatePaidModules($owner, $c3, [SubscriptionModule::OwnFleet->value]);
    CompanySubscription::query()
        ->where('company_id', $c3->id)
        ->where('status', 'active')
        ->update([
            'paid_through_date' => now()->subDays(30)->toDateString(),
            'grace_ends_on' => now()->subDays(20)->toDateString(),
            'created_at' => now()->subDays(40),
        ]);
    CompanySubscription::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $c3->id,
        'catalogue_version_id' => $catalogueVersionId,
        'status' => 'draft',
        'tenure' => 'monthly',
        'created_at' => now(),
    ]);
    $companies->push($c3);

    // 4. Cancelled subscription
    $c4 = $workspace->createCompany($owner, 'Perf Delta Cancelled');
    CompanySubscription::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $c4->id,
        'catalogue_version_id' => $catalogueVersionId,
        'status' => 'cancelled',
        'tenure' => 'monthly',
        'cancelled_at' => now(),
        'created_at' => now(),
    ]);
    $companies->push($c4);

    // 5. No subscription / none
    $c5 = $workspace->createCompany($owner, 'Perf Epsilon None');
    $companies->push($c5);

    // Assign members + branch roles across companies for PERF-001
    foreach ($companies as $idx => $company) {
        $branch = Branch::query()->where('company_id', $company->id)->firstOrFail();
        $member = User::factory()->customer()->create(['email_verified_at' => now()]);
        $membership = $workspace->addMembership($company, $member, "Perf member {$idx}");
        $assignment = $workspace->assignBranch($membership, $branch, "Perf branch {$idx}");
        $roles->assignCustomerBranchRole($owner, $membership, $branch, $assignment, $operatorRole, "Perf role {$idx}");
    }

    // Compare batch lifecycle vs single evaluate
    $batchResult = $evaluator->evaluateBatch($companies);
    foreach ($companies as $company) {
        expect($batchResult[$company->id]['lifecycle']['status'])
            ->toBe($evaluator->evaluate($company)['status']);
    }

    // Batch company & subscription presentation uses constant queries regardless of 5 companies
    $companyQueryCount = countExecutedQueries(function () use ($panel, $owner): void {
        $payload = $panel->dashboardPayload($owner);
        expect($payload['companies'])->toHaveCount(5);
    });
    expect($companyQueryCount)->toBeLessThanOrEqual(8);

    $subscriptionQueryCount = countExecutedQueries(function () use ($panel, $companies): void {
        $rows = $panel->presentSubscriptionRows($companies);
        expect($rows)->toHaveCount(5);
    });
    expect($subscriptionQueryCount)->toBeLessThanOrEqual(4);

    // Equivalence check: presentSubscriptionRows == presentSubscriptionRow
    $batchSubs = $panel->presentSubscriptionRows($companies);
    foreach ($companies as $i => $company) {
        expect($batchSubs[$i]['subscription_status'])->toBe($panel->presentSubscriptionRow($company)['subscription_status'])
            ->and($batchSubs[$i]['active_modules'])->toBe($panel->presentSubscriptionRow($company)['active_modules']);
    }

    // PERF-001: paginateOwnedMemberships eager loads roleAssignments without N+1 queries
    $paginator = $panel->paginateOwnedMemberships($owner);
    $membershipRowQueries = countExecutedQueries(function () use ($paginator, $panel, $operatorRole): void {
        $rows = $paginator->getCollection()->map(
            fn (CompanyMembership $membership): array => $panel->presentMembershipRow($membership),
        );
        expect($rows)->toHaveCount(10);
        $memberRows = $rows->filter(fn (array $row): bool => ! $row['is_owner']);
        expect($memberRows)->toHaveCount(5);
        foreach ($memberRows as $row) {
            expect($row['roles'])->toContain($operatorRole->name);
        }
    });
    expect($membershipRowQueries)->toBe(0);
});

test('PERF-003 and PERF-004 capacity evaluation eliminates membership and branch loops while preserving exact counts', function (): void {
    $owner = User::factory()->customer()->create([
        'email_verified_at' => now(),
    ]);
    $workspace = app(CompanyWorkspaceService::class);
    $roles = app(RoleAssignmentService::class);
    $capacityService = app(CompanyCapacityService::class);
    $provisioning = app(OwnerUserProvisioningService::class);
    $branchAdmin = app(OwnerBranchAdministrationService::class);

    $viewerRole = Role::query()
        ->where('domain', PermissionDomain::Customer->value)
        ->where('slug', 'customer.viewer')
        ->firstOrFail();

    $smallCo = $workspace->createCompany($owner, 'Perf Capacity Small');
    tripActivatePaidModules($owner, $smallCo, [SubscriptionModule::OwnFleet->value]);
    $smallBranch = Branch::query()->where('company_id', $smallCo->id)->firstOrFail();

    // Create 1 active member in smallCo
    $u0 = User::factory()->customer()->create(['email_verified_at' => now()]);
    $m0 = $workspace->addMembership($smallCo, $u0, 'Small member');
    $a0 = $workspace->assignBranch($m0, $smallBranch, 'Small assign');
    $roles->assignCustomerBranchRole($owner, $m0, $smallBranch, $a0, $viewerRole, 'Small role');

    // Create 6 active members + 1 deactivated member + own & market vehicles in bigCo
    $bigCo = $workspace->createCompany($owner, 'Perf Capacity Big');
    tripActivatePaidModules($owner, $bigCo, [SubscriptionModule::OwnFleet->value]);
    $bigBranch = Branch::query()->where('company_id', $bigCo->id)->firstOrFail();

    for ($i = 0; $i < 6; $i++) {
        $member = User::factory()->customer()->create(['email_verified_at' => now()]);
        $membership = $workspace->addMembership($bigCo, $member, "Member {$i}");
        $assignment = $workspace->assignBranch($membership, $bigBranch, "Assign {$i}");
        $roles->assignCustomerBranchRole($owner, $membership, $bigBranch, $assignment, $viewerRole, "Role {$i}");
    }

    // Deactivated member should NOT count as billable seat
    $inactiveUser = User::factory()->customer()->create([
        'email_verified_at' => now(),
        'deactivated_at' => now(),
    ]);
    $inactiveMembership = $workspace->addMembership($bigCo, $inactiveUser, 'Inactive user');
    $workspace->assignBranch($inactiveMembership, $bigBranch, 'Inactive assign');

    Vehicle::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $bigCo->id,
        'branch_id' => null,
        'registration_number' => 'MH12AB1001',
        'ownership' => VehicleOwnership::Own->value,
        'is_active' => true,
    ]);
    Vehicle::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $bigCo->id,
        'branch_id' => null,
        'registration_number' => 'MH12AB1002',
        'ownership' => VehicleOwnership::Market->value,
        'is_active' => true,
    ]);

    // Single-company evaluate() must use the exact same query count for 1 member vs 6 members
    $smallQueries = countExecutedQueries(fn () => $capacityService->evaluate($smallCo));
    $bigQueries = countExecutedQueries(fn () => $capacityService->evaluate($bigCo));
    expect($bigQueries)->toBe($smallQueries);

    $evalBig = $capacityService->evaluate($bigCo);
    expect($evalBig['used_billable_seats'])->toBe(6)
        ->and($evalBig['used_vehicles'])->toBe(2)
        ->and($evalBig['used_own_vehicles'])->toBe(1);

    // Extra companies to test batch snapshot parity & HTTP option endpoints
    $extraCompanies = collect([$smallCo, $bigCo]);
    for ($c = 1; $c <= 3; $c++) {
        $co = $workspace->createCompany($owner, "Perf Extra Co {$c}");
        tripActivatePaidModules($owner, $co, [SubscriptionModule::Broker->value]);
        $extraCompanies->push($co);
    }

    /** @var Collection<int, Company> $extraCompanies */
    $batchSeats = $provisioning->seatCapacitySnapshots($extraCompanies);
    $batchBranches = $branchAdmin->capacitySnapshots($extraCompanies);
    foreach ($extraCompanies as $co) {
        expect($batchSeats[$co->id])->toBe($provisioning->seatCapacitySnapshot($co))
            ->and($batchBranches[$co->id])->toBe($branchAdmin->capacitySnapshot($co));
    }

    $this->actingAs($owner);
    $this->withoutMiddleware([
        EnsureEmailIsVerified::class,
        EnforceWebSessionPolicy::class,
    ]);

    $usersCreateQueries = countExecutedQueries(function (): void {
        $this->get(route('owner.users.create.global'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('companyOptions', 5));
    });
    expect($usersCreateQueries)->toBeLessThanOrEqual(20);

    $branchesCreateQueries = countExecutedQueries(function (): void {
        $this->get(route('owner.branches.create.global'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('companyOptions', 5));
    });
    expect($branchesCreateQueries)->toBeLessThanOrEqual(20);
});

test('capability and permission caches strictly isolate tenants and invalidate cleanly', function (): void {
    $owner = User::factory()->customer()->create(['email_verified_at' => now()]);
    $workspace = app(CompanyWorkspaceService::class);
    $roles = app(RoleAssignmentService::class);
    $capabilities = app(CompanyCapabilityResolver::class);
    $permissions = app(PermissionResolver::class);

    $companyA = $workspace->createCompany($owner, 'Cache Isolation A');
    $companyB = $workspace->createCompany($owner, 'Cache Isolation B');
    $branchA1 = Branch::query()->where('company_id', $companyA->id)->firstOrFail();
    $branchA2 = $workspace->createBranch($companyA, 'Cache Branch A2', 'Add second branch');

    tripActivatePaidModules($owner, $companyA, [SubscriptionModule::Broker->value]);
    tripActivatePaidModules($owner, $companyB, [SubscriptionModule::OwnFleet->value]);

    // Company A has Broker, not OwnFleet; Company B has OwnFleet, not Broker
    expect($capabilities->allowsMutate($companyA, CompanyCapabilities::BROKER_LR))->toBeTrue()
        ->and($capabilities->allowsMutate($companyA, CompanyCapabilities::OWNFLEET_TRIPS))->toBeFalse()
        ->and($capabilities->allowsMutate($companyB, CompanyCapabilities::OWNFLEET_TRIPS))->toBeTrue()
        ->and($capabilities->allowsMutate($companyB, CompanyCapabilities::BROKER_LR))->toBeFalse();

    // Same user with different branch roles on Branch A1 vs Branch A2 stays strictly branch-isolated
    $operatorRole = Role::query()->where('domain', PermissionDomain::Customer->value)->where('slug', 'customer.operator')->firstOrFail();
    $viewerRole = Role::query()->where('domain', PermissionDomain::Customer->value)->where('slug', 'customer.viewer')->firstOrFail();

    $member = User::factory()->customer()->create(['email_verified_at' => now()]);
    $membership = $workspace->addMembership($companyA, $member, 'Branch isolation member');
    $assign1 = $workspace->assignBranch($membership, $branchA1, 'Assign A1');
    $assign2 = $workspace->assignBranch($membership, $branchA2, 'Assign A2');
    $roles->assignCustomerBranchRole($owner, $membership, $branchA1, $assign1, $operatorRole, 'Operator on A1');
    $roles->assignCustomerBranchRole($owner, $membership, $branchA2, $assign2, $viewerRole, 'Viewer on A2');

    $codesA1 = $permissions->codesForCustomerBranch($member, $companyA, $branchA1);
    $codesA2 = $permissions->codesForCustomerBranch($member, $companyA, $branchA2);

    expect($codesA1)->not->toBe($codesA2)
        ->and($codesA1)->toContain(PermissionCodes::PLATFORM_CREATE)
        ->and($codesA2)->not->toContain(PermissionCodes::PLATFORM_CREATE);

    // Deactivating company A invalidates only company A
    $superAdmin = User::factory()->superAdmin()->create(['email_verified_at' => now()]);
    $workspace->deactivateCompany($superAdmin, $companyA, 'Deactivate A for cache test');
    expect($capabilities->allowsMutate($companyA->fresh(), CompanyCapabilities::BROKER_LR))->toBeFalse()
        ->and($capabilities->allowsMutate($companyB->fresh(), CompanyCapabilities::OWNFLEET_TRIPS))->toBeTrue();
});
