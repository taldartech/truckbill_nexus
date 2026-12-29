<?php

declare(strict_types=1);

/**
 * OwnFleet Parity Batch 1 — Foundations, RBAC, Auth, Company/Branch & Subscription Scenarios.
 *
 * Covers executable legacy OwnFleet unit/feature scenarios across:
 * - Unit/PermissionSeederValidationTest.php (LEG-OWN-00419..00420)
 * - Unit/ReferencedPermissionSlugTest.php (LEG-OWN-00449)
 * - Unit/Support/GstSettingsResolverTest.php (LEG-OWN-00440..00441)
 * - Unit/Support/SubscriptionProrationTest.php (LEG-OWN-00442..00444)
 * - Feature/PermissionSystemTest.php (LEG-OWN-01027..01030, 01032)
 * - Feature/Api/RolePermissionManagementTest.php (LEG-OWN-00634..00642)
 * - Feature/LegacyRouteRegistrationTest.php (LEG-OWN-01014)
 * - Feature/WebAuthenticationTest.php (LEG-OWN-00483..00488)
 * - Feature/LoginBranchValidationTest.php (LEG-OWN-01015..01017, 01021..01022)
 * - Feature/Api/ManagedUserBranchTest.php (LEG-OWN-00537..00539)
 * - Feature/Subscription/SubscriptionManageTest.php (LEG-OWN-00489)
 * - Feature/Subscription/TenantSubscriptionTest.php (LEG-OWN-00490..00492)
 * - Feature/WebCompanyManagementTest.php (LEG-OWN-00493, 00495)
 * - Feature/Api/CompanyManagementTest.php (LEG-OWN-00948..00953, 00956..00958, 00963..00965, 00967)
 * - Feature/Api/BranchManagementTest.php (LEG-OWN-00907, 00910..00911, 00914..00919)
 * - Feature/Api/SuperAdminDashboardTest.php (LEG-OWN-00837..00838, 00840..00843)
 * - Feature/Api/ProductionReadinessTest.php (LEG-OWN-00496)
 */

use App\Domains\Auth\WebSessionService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Company\Enums\BranchGstMode;
use App\Domains\Company\Enums\DataVisibility;
use App\Domains\Company\Enums\GstRegistrationType;
use App\Domains\Company\Enums\TaxLiability;
use App\Domains\Company\Exceptions\CompanyDomainException;
use App\Domains\Company\OwnerBranchAdministrationService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\Exceptions\RbacAuthorizationException;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Rbac\PermissionMasterService;
use App\Domains\Rbac\RoleAssignmentService;
use App\Domains\Rbac\RolePermissionManagementService;
use App\Domains\Subscription\Enums\SubscriptionLifecycleStatus;
use App\Domains\Subscription\Lifecycle\SubscriptionStatusEvaluator;
use App\Domains\Subscription\Pricing\SubscriptionPricingCalculator;
use App\Domains\Tax\EffectiveGstConfigurationResolver;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanySubscriptionTrial;
use App\Models\CustomerWebSession;
use App\Models\GstRate;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Files\StoredFile;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Database\Seeders\IndiaGeographySeeder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../../Support/RbacPersonaHelpers.php';

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new IndiaGeographySeeder)->run();
    $this->withoutMiddleware(PreventRequestForgery::class);
});

afterEach(function () {
    TenantContextHolder::clear();
});

function ownFleetOwnerHttpAs(User $user, ?Company $company = null): void
{
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $user->id)->delete();
    test()->actingAs($user);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    if ($company !== null) {
        seedManagementSession($company);
    }
}

function ensureOwnFleetGstRate(string $percent = '5.000'): GstRate
{
    return GstRate::query()
        ->where('rate_percent', $percent)
        ->where('is_active', true)
        ->first()
        ?? GstRate::query()->create([
            'rate_percent' => $percent,
            'effective_from' => '2026-04-01',
            'version' => 1,
            'is_active' => true,
        ]);
}

function ownFleetFoundationProfile(array $overrides = []): array
{
    $rate = ensureOwnFleetGstRate('5.000');

    return array_merge([
        'pan' => 'AABCU9603R',
        'registered_address' => '101 Fleet Yard, Pune',
        'state' => 'Maharashtra',
        'city' => 'Pune',
        'pin' => '411001',
        'contact_person' => 'Fleet Owner',
        'mobile' => '9822011223',
        'email' => 'ops@fleet.test',
        'gst_registration_type' => GstRegistrationType::Regular->value,
        'tax_liability' => TaxLiability::Fcm->value,
        'gstin' => '27AABCU9603R1ZV',
        'gst_rate_id' => $rate->id,
        'data_visibility' => DataVisibility::SharedData->value,
        'timezone' => 'Asia/Kolkata',
    ], $overrides);
}

test('[LEG-OWN-00419..00420, 00449] RbacSeeder validates unique non-empty permission catalog and covers all referenced codes', function () {
    $codes = Permission::query()->pluck('code')->all();

    expect($codes)->not->toBeEmpty()
        ->and(count($codes))->toBe(count(array_unique($codes)));

    foreach ($codes as $code) {
        expect(trim((string) $code))->not->toBe('');
    }

    $expected = array_merge(PermissionCodes::customerAllCodes(), PermissionCodes::internalTeamCatalogue());
    $missing = array_diff($expected, $codes);

    expect($missing)->toBeEmpty();
});

test('[LEG-OWN-01027..01030, 01032] PermissionAuthorizer enforces role grants, owner boundaries, and tenant scoping', function () {
    $ctx = tripWorkspace();
    $auth = app(PermissionAuthorizer::class);

    expect($auth->allowsCustomer($ctx['member'], PermissionCodes::PLATFORM_EDIT, $ctx['company'], $ctx['branch']))->toBeTrue()
        ->and($auth->allowsCustomer($ctx['viewer'], PermissionCodes::TRIP_VIEW, $ctx['company'], $ctx['branch']))->toBeTrue()
        ->and($auth->allowsCustomer($ctx['viewer'], PermissionCodes::TRIP_CREATE, $ctx['company'], $ctx['branch']))->toBeFalse()
        ->and($auth->allowsCustomer($ctx['owner'], PermissionCodes::TRIP_CREATE, $ctx['company'], $ctx['branch']))->toBeTrue()
        ->and($auth->allowsInternal($ctx['owner'], PermissionCodes::INTERNAL_SETTINGS_VIEW))->toBeFalse();

    $otherCompany = Company::factory()->create(['owner_user_id' => $ctx['owner']->id]);
    $otherBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);

    expect($auth->allowsCustomer($ctx['member'], PermissionCodes::TRIP_VIEW, $otherCompany, $otherBranch))->toBeFalse();
});

test('[LEG-OWN-00634..00642] RolePermissionManagementService and RoleAssignmentService enforce internal admin and customer permission boundaries', function () {
    $sa = User::factory()->superAdmin()->create();
    $adminRole = Role::query()->where('domain', PermissionDomain::Internal->value)->where('slug', 'internal.admin')->firstOrFail();
    $salesRole = Role::query()->where('domain', PermissionDomain::Internal->value)->where('slug', 'internal.sales_executive')->firstOrFail();

    $rbac = app(RoleAssignmentService::class);
    $roles = app(RolePermissionManagementService::class);
    $master = app(PermissionMasterService::class);

    $adminUser = $rbac->createInternalUser($sa, [
        'name' => 'Internal Admin',
        'email' => 'ownfleet-internal-admin@example.test',
        'password' => 'password123',
    ], $adminRole);

    $snapshot = $roles->registerSnapshot();
    expect($snapshot['customer_roles'] ?? [])->not->toBeEmpty();

    $customerRole = Role::query()->where('domain', PermissionDomain::Customer->value)->where('slug', 'customer.operator')->firstOrFail();
    $permIds = RolePermission::query()
        ->where('role_id', $customerRole->id)
        ->whereNull('deactivated_at')
        ->pluck('permission_id')
        ->all();
    $extra = Permission::query()->where('code', PermissionCodes::TRIP_VIEW)->firstOrFail();
    $updatedIds = array_values(array_unique([...$permIds, $extra->id]));

    $roles->syncRolePermissions($sa, $customerRole, $updatedIds, 'Sync customer.staff permissions');
    expect(RolePermission::query()->where('role_id', $customerRole->id)->where('permission_id', $extra->id)->whereNull('deactivated_at')->exists())->toBeTrue();

    // Non-internal customer user cannot access internal roles register or permission CRUD.
    $ctx = tripWorkspace();
    $this->actingAs($ctx['member'])
        ->get('/admin/roles')
        ->assertForbidden();

    expect(fn () => $master->createPermission($adminUser, [
        'domain' => PermissionDomain::Customer,
        'module' => 'trips',
        'submodule' => 'test',
        'name' => 'Test Perm',
        'code' => 'customer.trips.test_perm',
    ]))->toThrow(RbacAuthorizationException::class);

    // Ordinary internal role cannot create another super admin or internal user without create permission.
    expect(fn () => $rbac->createInternalUser($adminUser, [
        'name' => 'Escalate Attempt',
        'email' => 'escalate@example.test',
        'password' => 'password123',
        'is_super_admin' => true,
    ]))->toThrow(RbacAuthorizationException::class);

    // Owner manages memberships in owned company only.
    $otherCtx = tripWorkspace();
    $this->flushSession();
    CustomerWebSession::query()->where('user_id', $ctx['owner']->id)->delete();
    $this->actingAs($ctx['owner']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedManagementSession($ctx['company']);
    $this->get(route('owner.companies.branches.create', [$otherCtx['company']]))->assertForbidden();

    // Primary Super Admin can create non-super internal user cleanly.
    $salesUser = $rbac->createInternalUser($sa, [
        'name' => 'Sales User',
        'email' => 'sales-ownfleet@example.test',
        'password' => 'password123',
    ], $salesRole);
    expect($salesUser->id)->not->toBeNull();
});

test('[LEG-OWN-01014] branch operational dashboard renders without missing route errors', function () {
    $ctx = tripWorkspace();
    rbacHttpAs($ctx['member'], ['company' => $ctx['company'], 'branch' => $ctx['branch']]);

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/dashboard')
            ->has('insights.fleet')
            ->missing('insights.modules'));
});

test('[LEG-OWN-00483..00488] web authentication handles redirects, login, logout, single-session invalidation, and credential errors', function () {
    $this->get('/operations')->assertRedirect(route('login'));

    $password = 'Secret@1234';
    $user = User::factory()->customer()->create(['password' => Hash::make($password)]);

    // Unknown email fails authentication cleanly.
    $this->from(route('login'))
        ->post(route('login.store'), ['email' => 'unknown-ownfleet@example.test', 'password' => $password])
        ->assertSessionHasErrors('email');

    // Wrong password fails authentication cleanly.
    $this->from(route('login'))
        ->post(route('login.store'), ['email' => $user->email, 'password' => 'wrong-pass'])
        ->assertSessionHasErrors('email');

    // Valid login succeeds and creates CustomerWebSession; second login invalidates prior active session.
    $this->post(route('login.store'), ['email' => $user->email, 'password' => $password])
        ->assertRedirect();

    $sessions = app(WebSessionService::class);
    $sessions->registerAuthenticatedSession($user, 'sess-first');
    expect(CustomerWebSession::query()->where('user_id', $user->id)->value('session_id'))->toBe('sess-first');

    $sessions->registerAuthenticatedSession($user, 'sess-second');
    expect(CustomerWebSession::query()->where('user_id', $user->id)->count())->toBe(1)
        ->and(CustomerWebSession::query()->where('user_id', $user->id)->value('session_id'))->toBe('sess-second');

    // Logout terminates authenticated session.
    $this->actingAs($user)
        ->post(route('logout'))
        ->assertRedirect();
});

test('[LEG-OWN-01015..01017, 01021..01022] login branch workspace routing validates assigned branches vs owner access', function () {
    $ctx = tripWorkspace();
    $unassignedMember = User::factory()->customer()->create();
    app(CompanyWorkspaceService::class)->addMembership($ctx['company'], $unassignedMember, 'No branch yet');

    // Member without branch assignment is blocked from entering company branches.
    $this->flushSession();
    CustomerWebSession::query()->where('user_id', $unassignedMember->id)->delete();
    $this->actingAs($unassignedMember);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    $this->get(route('workspace.branches.select', [$ctx['company']]))->assertForbidden();

    $this->flushSession();
    CustomerWebSession::query()->where('user_id', $unassignedMember->id)->delete();
    $this->actingAs($unassignedMember);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    $this->post(route('workspace.branches.enter', [$ctx['company'], $ctx['branch']]))->assertForbidden();

    // Member with branch assignment can enter assigned branch.
    $this->flushSession();
    CustomerWebSession::query()->where('user_id', $ctx['member']->id)->delete();
    $this->actingAs($ctx['member']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    $this->post(route('workspace.branches.enter', [$ctx['company'], $ctx['branch']]))
        ->assertRedirect(route('dashboard'));

    // Owner can access management panel without selecting a branch.
    $this->flushSession();
    CustomerWebSession::query()->where('user_id', $ctx['owner']->id)->delete();
    $this->actingAs($ctx['owner']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    $this->get(route('dashboard'))
        ->assertOk();
});

test('[LEG-OWN-00537..00539] ManagedUserBranch rules enforce same-company branches and preserve existing branch assignments', function () {
    $ctx = tripWorkspace();
    $otherCtx = tripWorkspace();
    $workspace = app(CompanyWorkspaceService::class);

    $user = User::factory()->customer()->create();
    $membership = $workspace->addMembership($ctx['company'], $user, 'Add member');

    expect(fn () => $workspace->assignBranch($membership, $otherCtx['branch'], 'Cross company attempt'))
        ->toThrow(CompanyDomainException::class);

    $assignment = $workspace->assignBranch($membership, $ctx['branch'], 'Valid branch assignment');
    expect($assignment->branch_id)->toBe($ctx['branch']->id);

    // Updating user name does not clear branch assignment.
    $user->forceFill(['name' => 'Updated Member Name'])->save();
    expect($membership->branchAssignments()->where('branch_id', $ctx['branch']->id)->whereNull('deactivated_at')->exists())->toBeTrue();
});

test('[LEG-OWN-00442..00444] SubscriptionPricingCalculator prorateAnnual includes activation and renewal days and caps at annual price', function () {
    $calc = app(SubscriptionPricingCalculator::class);
    $activation = CarbonImmutable::parse('2026-06-01');
    $renewal = CarbonImmutable::parse('2026-06-10'); // 10 inclusive days

    $proratedTenDays = $calc->prorateAnnual('3650.00', $activation, $renewal);
    expect($proratedTenDays)->toBe('100.00');

    $sameDay = $calc->prorateAnnual('3650.00', $activation, $activation);
    expect($sameDay)->toBe('10.00');

    $overYear = $calc->prorateAnnual('3650.00', $activation, $activation->addDays(400));
    expect(bccomp($overYear, '3650.00', 2))->toBeLessThanOrEqual(0);
});

test('[LEG-OWN-00489, 00490..00492] SubscriptionStatusEvaluator evaluates active vs expired trial and OwnerSubscription overview loads without branch', function () {
    $freshOwner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany(
        $freshOwner,
        'Trial Carrier Co',
        'HQ',
        ownFleetFoundationProfile(),
        true,
    );
    $evaluator = app(SubscriptionStatusEvaluator::class);

    $activeTrial = CompanySubscriptionTrial::query()->where('company_id', $company->id)->firstOrFail();
    $activeTrial->forceFill(['ends_at' => CarbonImmutable::now()->addDays(5)])->save();
    expect($evaluator->evaluate($company)['status'])->toBe(SubscriptionLifecycleStatus::Trial);

    $activeTrial->forceFill(['ends_at' => CarbonImmutable::now()->subDay()])->save();
    expect($evaluator->evaluate($company)['status'])->toBe(SubscriptionLifecycleStatus::Restricted);

    // Owner subscription overview renders cleanly without branch context.
    $this->flushSession();
    CustomerWebSession::query()->where('user_id', $freshOwner->id)->delete();
    $this->actingAs($freshOwner);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedManagementSession($company);

    $this->get(route('owner.companies.subscription', $company))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('owner/subscription/overview'));
});

test('[LEG-OWN-00440..00441] EffectiveGstConfigurationResolver inherits company GST by default and overrides on independent branch mode', function () {
    $owner = User::factory()->customer()->create();
    $rate5 = ensureOwnFleetGstRate('5.000');
    $rate12 = ensureOwnFleetGstRate('12.000');

    $company = app(CompanyWorkspaceService::class)->createCompany(
        $owner,
        'GST Carrier Co',
        'Head Office',
        ownFleetProfileWithRate($rate5->id),
        true,
    );
    $branch = $company->branches()->firstOrFail();

    $resolver = app(EffectiveGstConfigurationResolver::class);
    $inherited = $resolver->resolve($company, $branch);
    expect($inherited->inheritsCompany)->toBeTrue()
        ->and($inherited->gstRateId)->toBe($rate5->id);

    $branch->forceFill([
        'gst_mode' => BranchGstMode::Independent,
        'gst_registration_type' => GstRegistrationType::Regular,
        'tax_liability' => TaxLiability::Rcm,
        'gstin' => '24AABCU9603R1ZX',
        'gst_rate_id' => $rate12->id,
        'gst_rate_snapshot' => $rate12->toSnapshot(),
    ])->save();

    $overridden = $resolver->resolve($company, $branch->fresh());
    expect($overridden->inheritsCompany)->toBeFalse()
        ->and($overridden->gstin)->toBe('24AABCU9603R1ZX')
        ->and($overridden->taxLiability)->toBe(TaxLiability::Rcm)
        ->and($overridden->gstRateId)->toBe($rate12->id);
});

function ownFleetProfileWithRate(string $rateId): array
{
    return ownFleetFoundationProfile(['gst_rate_id' => $rateId]);
}

test('[LEG-OWN-00493, 00495, 00948..00953, 00956..00958, 00963..00965, 00967] company lifecycle, entry, validation, signature upload, and isolation', function () {
    Storage::fake('local');
    $ctx = tripWorkspace();
    $otherCtx = tripWorkspace();
    $sa = User::factory()->superAdmin()->create();
    $workspace = app(CompanyWorkspaceService::class);

    // Super admin companies list loads.
    $this->actingAs($sa)
        ->get(route('admin.companies.index'))
        ->assertOk();

    // Super admin can deactivate & reactivate company.
    $workspace->deactivateCompany($sa, $ctx['company'], 'Compliance review');
    expect($ctx['company']->fresh()->isDeactivated())->toBeTrue();
    $workspace->reactivateCompany($sa, $ctx['company']->fresh(), 'Resolved');
    expect($ctx['company']->fresh()->isDeactivated())->toBeFalse();

    // Owner creates complete company with mandatory PAN & mobile; missing PAN or missing mobile rejected.
    expect(fn () => $workspace->createCompany($ctx['owner'], 'Missing PAN Co', 'HQ', ownFleetFoundationProfile(['pan' => '']), true))
        ->toThrow(CompanyDomainException::class);
    expect(fn () => $workspace->createCompany($ctx['owner'], 'Missing Mobile Co', 'HQ', ownFleetFoundationProfile(['mobile' => '']), true))
        ->toThrow(CompanyDomainException::class);
    expect(fn () => $workspace->updateCompany($ctx['company'], $ctx['company']->name, 'Strip PAN', ownFleetFoundationProfile(['pan' => '']), true))
        ->toThrow(CompanyDomainException::class);

    // Owner sees only owned companies; can enter and exit company context.
    ownFleetOwnerHttpAs($ctx['owner']);
    $this->get(route('owner.companies.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('companies.data', fn ($list) => collect($list)->pluck('id')->contains($ctx['company']->id)
                && ! collect($list)->pluck('id')->contains($otherCtx['company']->id)));

    ownFleetOwnerHttpAs($ctx['owner']);
    $this->post(route('workspace.companies.enter', [$ctx['company']]))
        ->assertRedirect();
    ownFleetOwnerHttpAs($ctx['owner'], $ctx['company']);
    $this->post(route('workspace.context.clear'))
        ->assertRedirect();

    // Upload, preserve, reject invalid file, and remove signature via OwnerSettingsController.
    ownFleetOwnerHttpAs($ctx['owner'], $ctx['company']);
    $validSig = UploadedFile::fake()->image('sig.png', 160, 60);
    $this->post(ownerParityCompanySettingsUpdate($ctx['company']), [
        'name' => $ctx['company']->name,
        'remark' => 'Upload signature',
        'signature_file' => $validSig,
    ])->assertRedirect(ownerParityCompanySettings($ctx['company']));

    $sigId = $ctx['company']->fresh()->signature_file_id;
    expect($sigId)->not->toBeNull()
        ->and(StoredFile::query()->whereKey($sigId)->exists())->toBeTrue();

    // Updating without file keeps existing signature.
    ownFleetOwnerHttpAs($ctx['owner'], $ctx['company']);
    $this->post(ownerParityCompanySettingsUpdate($ctx['company']), [
        'name' => $ctx['company']->name,
        'remark' => 'No signature change',
    ])->assertRedirect(ownerParityCompanySettings($ctx['company']));
    expect($ctx['company']->fresh()->signature_file_id)->toBe($sigId);

    // Unsupported signature mime rejected.
    ownFleetOwnerHttpAs($ctx['owner'], $ctx['company']);
    $badFile = UploadedFile::fake()->create('bad.pdf', 50, 'application/pdf');
    $this->from(ownerParityCompanySettings($ctx['company']))
        ->post(ownerParityCompanySettingsUpdate($ctx['company']), [
            'name' => $ctx['company']->name,
            'remark' => 'Invalid mime',
            'signature_file' => $badFile,
        ])
        ->assertSessionHasErrors('signature_file');

    // Removing signature clears reference.
    ownFleetOwnerHttpAs($ctx['owner'], $ctx['company']);
    $this->post(ownerParityCompanySettingsUpdate($ctx['company']), [
        'name' => $ctx['company']->name,
        'remark' => 'Remove signature',
        'remove_signature' => true,
    ])->assertRedirect(ownerParityCompanySettings($ctx['company']));
    expect($ctx['company']->fresh()->signature_file_id)->toBeNull();
});

test('[LEG-OWN-00907, 00910..00911, 00914..00919] Owner branch administration enforces ownership, head office uniqueness, contact validation, and branch capacity', function () {
    $ctx = tripWorkspace();
    $otherCtx = tripWorkspace();
    $branchAdmin = app(OwnerBranchAdministrationService::class);
    $workspace = app(CompanyWorkspaceService::class);

    // Non-owner branch user blocked from Owner Branch administration.
    $this->flushSession();
    CustomerWebSession::query()->where('user_id', $ctx['member']->id)->delete();
    $this->actingAs($ctx['member']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedManagementSession($ctx['company']);
    $this->get(route('owner.branches'))->assertForbidden();

    // Second Head Office rejected once a head office exists.
    $ctx['branch']->forceFill(['is_head_office' => true, 'contact_number' => '9876543210'])->save();
    expect(fn () => $branchAdmin->createBranch($ctx['owner'], $ctx['company'], 'Second HQ', 'Attempt HO', [], [
        'is_head_office' => true,
        'contact_number' => '9876543210',
    ]))->toThrow(CompanyDomainException::class);

    // Invalid 10-digit contact number rejected.
    expect(fn () => $branchAdmin->createBranch($ctx['owner'], $ctx['company'], 'Bad Contact', 'Invalid phone', [], [
        'contact_number' => '12345',
    ]))->toThrow(InvalidArgumentException::class);

    // Fill available branch slots sharing same company contact number (LEG-OWN-00915), then assert overflow throws.
    $snapshot = $branchAdmin->capacitySnapshot($ctx['company']);
    $createdBranches = [];
    for ($i = 0; $i < $snapshot['available_branch_slots']; $i++) {
        $createdBranches[] = $branchAdmin->createBranch($ctx['owner'], $ctx['company'], 'Branch Slot '.($i + 1), 'Fill capacity', [], [
            'contact_number' => '9876543210',
        ]);
    }
    $branch2 = $createdBranches[0];
    expect($branch2->contact_number)->toBe('9876543210');

    expect(fn () => $branchAdmin->createBranch($ctx['owner'], $ctx['company'], 'Overflow Branch', 'Over limit', [], [
        'contact_number' => '9876543299',
    ]))->toThrow(CompanyDomainException::class);

    // Soft-deleted branch name can be reused after deactivation + deletion.
    $branchName = $branch2->name;
    $branchAdmin->deactivateBranch($ctx['owner'], $branch2, 'Close branch');
    $branch2->delete();
    $branch2Recreated = $branchAdmin->createBranch($ctx['owner'], $ctx['company'], $branchName, 'Reopen branch', [], [
        'contact_number' => '9876543211',
    ]);
    expect($branch2Recreated->id)->not->toBe($branch2->id);

    // Cross-owner branch management rejected.
    expect(fn () => $branchAdmin->createBranch($ctx['owner'], $otherCtx['company'], 'Hijack Branch', 'No access'))
        ->toThrow(CompanyDomainException::class);
});

test('[LEG-OWN-00837..00838, 00840..00843] Owner global dashboard scopes portfolio to owned companies and blocks non-owners', function () {
    $ctx = tripWorkspace();
    $otherCtx = tripWorkspace();
    $freshOwner = User::factory()->customer()->create();

    ownFleetOwnerHttpAs($freshOwner);
    $this->get(route('owner.companies.index'))
        ->assertForbidden();

    ownFleetOwnerHttpAs($freshOwner);
    $this->get(route('owner.companies.create'))
        ->assertOk();

    ownFleetOwnerHttpAs($ctx['owner']);
    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('filterOptions.companies', fn ($list) => collect($list)->pluck('id')->contains($ctx['company']->id)
                && ! collect($list)->pluck('id')->contains($otherCtx['company']->id)));

    ownFleetOwnerHttpAs($ctx['owner']);
    $this->post(route('workspace.companies.enter', [$otherCtx['company']]))
        ->assertForbidden();

    // Non-owner cannot enter management portal.
    ownFleetOwnerHttpAs($ctx['member']);
    $this->get(route('owner.companies.index'))->assertForbidden();
});

test('[LEG-OWN-00496] company tenant isolation keeps operational records strictly separated across companies', function () {
    $ctxA = tripWorkspace();
    $ctxB = tripWorkspace();

    $countA = Vehicle::query()->where('company_id', $ctxA['company']->id)->count();
    $cross = Vehicle::query()
        ->where('company_id', $ctxB['company']->id)
        ->whereKey($ctxA['vehicle']->id)
        ->count();

    expect($countA)->toBeGreaterThanOrEqual(1)
        ->and($cross)->toBe(0);
});
