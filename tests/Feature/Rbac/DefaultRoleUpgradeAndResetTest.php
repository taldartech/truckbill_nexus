<?php

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Rbac\DefaultRolePermissionMatrix;
use App\Domains\Rbac\DefaultRoleUpgradeService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Rbac\RoleAssignmentService;
use App\Domains\Rbac\RolePermissionManagementService;
use App\Models\BranchRoleAssignment;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

/**
 * @return list<string>
 */
function upgradeActiveCodes(string $slug, PermissionDomain $domain = PermissionDomain::Customer): array
{
    $role = Role::query()
        ->where('domain', $domain->value)
        ->where('slug', $slug)
        ->firstOrFail();

    return RolePermission::query()
        ->where('role_id', $role->id)
        ->whereNull('deactivated_at')
        ->whereNull('deleted_at')
        ->with('permission')
        ->get()
        ->pluck('permission.code')
        ->filter()
        ->values()
        ->all();
}

test('uninitialized internal admin and sales executive are initialized without treating revoked history as empty', function (): void {
    $admin = Role::query()->where('slug', 'internal.admin')->where('domain', PermissionDomain::Internal->value)->firstOrFail();
    $sales = Role::query()->where('slug', 'internal.sales_executive')->where('domain', PermissionDomain::Internal->value)->firstOrFail();

    DB::table('role_permissions')->whereIn('role_id', [$admin->id, $sales->id])->delete();

    $report = collect(app(DefaultRoleUpgradeService::class)->inspect());
    expect($report->firstWhere('slug', 'internal.admin')['status'])->toBe('uninitialized')
        ->and($report->firstWhere('slug', 'internal.sales_executive')['status'])->toBe('uninitialized');

    app(DefaultRoleUpgradeService::class)->applyApprovedUpgrades();

    expect(upgradeActiveCodes('internal.admin', PermissionDomain::Internal))
        ->toEqualCanonicalizing(DefaultRolePermissionMatrix::internalDefaults()['internal.admin'])
        ->and(upgradeActiveCodes('internal.sales_executive', PermissionDomain::Internal))
        ->toEqualCanonicalizing(DefaultRolePermissionMatrix::internalDefaults()['internal.sales_executive']);

    $crmView = Permission::query()->where('code', PermissionCodes::INTERNAL_CRM_VIEW)->firstOrFail();
    RolePermission::query()
        ->where('role_id', $sales->id)
        ->where('permission_id', $crmView->id)
        ->update(['deactivated_at' => now()]);
    RolePermission::query()
        ->where('role_id', $sales->id)
        ->whereNull('deactivated_at')
        ->update(['deactivated_at' => now()]);

    $afterRevoke = collect(app(DefaultRoleUpgradeService::class)->inspect())->firstWhere('slug', 'internal.sales_executive');
    expect($afterRevoke['status'])->toBe('customized');

    app(DefaultRoleUpgradeService::class)->applyApprovedUpgrades();
    expect(upgradeActiveCodes('internal.sales_executive', PermissionDomain::Internal))->toBe([]);
});

test('reset restores one system role without recreating user assignments', function (): void {
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Reset Co');
    $branch = $company->branches()->firstOrFail();
    $member = User::factory()->customer()->create();
    $membership = app(CompanyWorkspaceService::class)->addMembership($company, $member, 'Join');
    $assignment = app(CompanyWorkspaceService::class)->assignBranch($membership, $branch, 'HO');
    $role = Role::query()->where('slug', 'customer.operator')->firstOrFail();
    app(RoleAssignmentService::class)->assignCustomerBranchRole(
        $owner,
        $membership,
        $branch,
        $assignment,
        $role,
        'Assign operator',
    );

    $assignmentId = BranchRoleAssignment::query()->where('role_id', $role->id)->value('id');
    $edit = Permission::query()->where('code', PermissionCodes::LR_EDIT)->firstOrFail();
    RolePermission::query()->create([
        'id' => (string) Str::uuid(),
        'role_id' => $role->id,
        'permission_id' => $edit->id,
    ]);

    Artisan::call('rbac:upgrade-default-roles', ['--reset' => 'customer.operator']);
    expect(upgradeActiveCodes('customer.operator'))->toContain(PermissionCodes::LR_EDIT);

    Artisan::call('rbac:upgrade-default-roles', ['--reset' => 'customer.operator', '--apply' => true]);

    expect(upgradeActiveCodes('customer.operator'))->toEqualCanonicalizing(DefaultRolePermissionMatrix::customerDefaults()['customer.operator'])
        ->and(upgradeActiveCodes('customer.operator'))->not->toContain(PermissionCodes::LR_EDIT)
        ->and(BranchRoleAssignment::query()->whereKey($assignmentId)->exists())->toBeTrue();
});

test('roles register reports effective permission counts and initialization state', function (): void {
    $snapshot = app(RolePermissionManagementService::class)->registerSnapshot();
    $admin = collect($snapshot['customer_roles'])->firstWhere('slug', 'customer.admin');
    $expected = count(DefaultRolePermissionMatrix::customerDefaults()['customer.admin']);

    expect($admin['permission_count'])->toBe($expected)
        ->and($admin['expected_permission_count'])->toBe($expected)
        ->and($admin['requires_initialization'])->toBeFalse()
        ->and($admin['description'])->toContain('authorized branches');

    $role = Role::query()->where('slug', 'internal.admin')->where('domain', PermissionDomain::Internal->value)->firstOrFail();
    DB::table('role_permissions')->where('role_id', $role->id)->delete();

    $fresh = collect(app(RolePermissionManagementService::class)->registerSnapshot()['internal_roles'])->firstWhere('slug', 'internal.admin');
    expect($fresh['permission_count'])->toBe(0)
        ->and($fresh['requires_initialization'])->toBeTrue();
});

test('customer admin can delete while operator and viewer cannot, and no-freight roles cannot view freight', function (): void {
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Matrix Access Co');
    $branch = $company->branches()->firstOrFail();
    $rbac = app(RoleAssignmentService::class);
    $auth = app(PermissionAuthorizer::class);

    $assign = function (string $slug, string $label) use ($owner, $company, $branch, $rbac): User {
        $user = User::factory()->customer()->create();
        $membership = app(CompanyWorkspaceService::class)->addMembership($company, $user, $label);
        $assignment = app(CompanyWorkspaceService::class)->assignBranch($membership, $branch, 'HO');
        $rbac->assignCustomerBranchRole(
            $owner,
            $membership,
            $branch,
            $assignment,
            Role::query()->where('slug', $slug)->firstOrFail(),
            $label,
        );

        return $user;
    };

    $admin = $assign('customer.admin', 'Admin');
    $operator = $assign('customer.operator', 'Operator');
    $viewer = $assign('customer.viewer', 'Viewer');
    $noFreight = $assign('customer.operator_no_freight', 'No freight');

    expect($auth->allowsCustomer($admin, PermissionCodes::LR_CREATE, $company, $branch))->toBeTrue()
        ->and($auth->allowsCustomer($admin, PermissionCodes::LR_EDIT, $company, $branch))->toBeTrue()
        ->and($auth->allowsCustomer($admin, PermissionCodes::LR_DELETE, $company, $branch))->toBeTrue()
        ->and($auth->allowsCustomer($operator, PermissionCodes::LR_CREATE, $company, $branch))->toBeTrue()
        ->and($auth->allowsCustomer($operator, PermissionCodes::LR_EDIT, $company, $branch))->toBeFalse()
        ->and($auth->allowsCustomer($operator, PermissionCodes::LR_DELETE, $company, $branch))->toBeFalse()
        ->and($auth->allowsCustomer($viewer, PermissionCodes::LR_CREATE, $company, $branch))->toBeFalse()
        ->and($auth->allowsCustomer($viewer, PermissionCodes::LR_EDIT, $company, $branch))->toBeFalse()
        ->and($auth->allowsCustomer($noFreight, PermissionCodes::LR_CREATE, $company, $branch))->toBeTrue()
        ->and($auth->allowsCustomer($noFreight, PermissionCodes::PLATFORM_VIEW_FREIGHT, $company, $branch))->toBeFalse();

    $otherOwner = User::factory()->customer()->create();
    $otherCompany = app(CompanyWorkspaceService::class)->createCompany($otherOwner, 'Other Co');
    $otherBranch = $otherCompany->branches()->firstOrFail();

    expect($auth->allowsCustomer($admin, PermissionCodes::LR_VIEW, $otherCompany, $otherBranch))->toBeFalse()
        ->and($auth->allowsCustomer($admin, PermissionCodes::LR_VIEW, $company, $otherBranch))->toBeFalse();
});
