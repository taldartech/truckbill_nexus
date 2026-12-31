<?php

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Rbac\DefaultRolePermissionMatrix;
use App\Domains\Rbac\DefaultRoleUpgradeService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCacheInvalidator;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Rbac\RoleAssignmentService;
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
function matrixActiveCodes(string $slug, PermissionDomain $domain = PermissionDomain::Customer): array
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

test('every permission code constant is registered once with a stable code', function (): void {
    $codes = array_merge(PermissionCodes::customerAllCodes(), PermissionCodes::internalTeamCatalogue());

    expect($codes)->toHaveCount(count(array_unique($codes)));

    foreach ($codes as $code) {
        expect(Permission::query()->where('code', $code)->whereNull('deleted_at')->count())->toBe(1);
    }

    $seeded = Permission::query()->whereNull('deleted_at')->pluck('code')->all();
    expect($seeded)->toEqualCanonicalizing($codes);
});

test('fresh default roles receive the implemented matrix and internal domains stay isolated', function (): void {
    foreach (DefaultRolePermissionMatrix::customerDefaults() as $slug => $codes) {
        expect(matrixActiveCodes($slug))->toEqualCanonicalizing($codes);
    }

    foreach (DefaultRolePermissionMatrix::internalDefaults() as $slug => $codes) {
        expect(matrixActiveCodes($slug, PermissionDomain::Internal))->toEqualCanonicalizing($codes);
    }

    expect(matrixActiveCodes('internal.admin', PermissionDomain::Internal))->not->toBe([])
        ->and(matrixActiveCodes('internal.sales_executive', PermissionDomain::Internal))->toContain(PermissionCodes::INTERNAL_CRM_VIEW)
        ->and(matrixActiveCodes('internal.admin', PermissionDomain::Internal))->not->toContain(PermissionCodes::INTERNAL_SETTINGS_MANAGE)
        ->and(matrixActiveCodes('internal.admin', PermissionDomain::Internal))->not->toContain(PermissionCodes::INTERNAL_SUBSCRIPTION_DIRECT_PAYMENT_VERIFY)
        ->and(matrixActiveCodes('internal.admin', PermissionDomain::Internal))->not->toContain(PermissionCodes::INTERNAL_ULIP_MANAGE)
        ->and(matrixActiveCodes('customer.admin'))->toContain(PermissionCodes::PLATFORM_DELETE)
        ->and(matrixActiveCodes('customer.admin'))->toContain(PermissionCodes::LR_DELETE)
        ->and(matrixActiveCodes('customer.operator'))->not->toContain(PermissionCodes::LR_EDIT)
        ->and(matrixActiveCodes('customer.viewer'))->not->toContain(PermissionCodes::LR_CREATE);

    $customerCodes = PermissionCodes::customerAllCodes();
    foreach (['internal.super_admin', 'internal.admin', 'internal.sales_executive', 'internal.support_executive', 'internal.support_manager', 'internal.support_admin'] as $slug) {
        foreach (matrixActiveCodes($slug, PermissionDomain::Internal) as $code) {
            expect($customerCodes)->not->toContain($code);
        }
    }
});

test('repeated seeding keeps ids and does not restore revoked or deactivated records', function (): void {
    $admin = Role::query()->where('slug', 'customer.admin')->firstOrFail();
    $permission = Permission::query()->where('code', PermissionCodes::LR_VIEW)->firstOrFail();
    $roleId = $admin->id;
    $permissionId = $permission->id;
    $pivotCount = RolePermission::query()->count();

    $pivot = RolePermission::query()
        ->where('role_id', $admin->id)
        ->where('permission_id', $permission->id)
        ->whereNull('deactivated_at')
        ->firstOrFail();
    $pivot->forceFill(['deactivated_at' => now()])->save();

    $permission->forceFill(['deactivated_at' => now()])->save();
    $admin->forceFill(['deactivated_at' => now()])->save();

    $custom = Role::query()->create([
        'id' => (string) Str::uuid(),
        'domain' => PermissionDomain::Customer->value,
        'name' => 'Custom Dispatcher',
        'slug' => 'customer.custom_dispatcher',
        'description' => 'Custom role',
        'is_default' => false,
        'is_system' => false,
    ]);
    $createPermission = Permission::query()->where('code', PermissionCodes::LR_CREATE)->firstOrFail();
    RolePermission::query()->create([
        'id' => (string) Str::uuid(),
        'role_id' => $custom->id,
        'permission_id' => $createPermission->id,
    ]);

    (new RbacSeeder)->run();
    (new RbacSeeder)->run();

    expect(Role::query()->where('slug', 'customer.admin')->value('id'))->toBe($roleId)
        ->and(Permission::query()->where('code', PermissionCodes::LR_VIEW)->value('id'))->toBe($permissionId)
        ->and(Permission::query()->where('code', PermissionCodes::LR_VIEW)->value('deactivated_at'))->not->toBeNull()
        ->and(Role::query()->whereKey($roleId)->value('deactivated_at'))->not->toBeNull()
        ->and(RolePermission::query()->whereKey($pivot->id)->value('deactivated_at'))->not->toBeNull()
        ->and(matrixActiveCodes('customer.admin'))->not->toContain(PermissionCodes::LR_VIEW)
        ->and(Role::query()->where('slug', 'customer.custom_dispatcher')->exists())->toBeTrue()
        ->and(matrixActiveCodes('customer.custom_dispatcher'))->toBe([PermissionCodes::LR_CREATE])
        ->and(RolePermission::query()->count())->toBe($pivotCount + 1);
});

test('legacy baseline is recognized and the upgrade command applies approved defaults', function (): void {
    $legacy = DefaultRolePermissionMatrix::customerLegacyBaseline();

    foreach ($legacy as $slug => $codes) {
        $role = Role::query()->where('slug', $slug)->where('domain', PermissionDomain::Customer->value)->firstOrFail();
        DB::table('role_permissions')->where('role_id', $role->id)->delete();

        foreach ($codes as $code) {
            RolePermission::query()->create([
                'id' => (string) Str::uuid(),
                'role_id' => $role->id,
                'permission_id' => Permission::query()->where('code', $code)->value('id'),
            ]);
        }
    }

    $generation = app(PermissionCacheInvalidator::class)->globalGeneration();

    Artisan::call('rbac:upgrade-default-roles');
    expect(matrixActiveCodes('customer.admin'))->not->toContain(PermissionCodes::LR_VIEW);

    $dryRun = Artisan::output();
    expect($dryRun)->toContain('legacy_baseline')
        ->and($dryRun)->toContain('Current');

    Artisan::call('rbac:upgrade-default-roles', ['--apply' => true]);

    expect(matrixActiveCodes('customer.admin'))->toEqualCanonicalizing(DefaultRolePermissionMatrix::customerDefaults()['customer.admin'])
        ->and(app(PermissionCacheInvalidator::class)->globalGeneration())->toBeGreaterThan($generation);
});

test('ordinary reseed upgrades an unmodified previous module matrix and leaves customized roles unchanged', function (): void {
    $previous = DefaultRolePermissionMatrix::customerPreviousModuleMatrix();

    foreach ($previous as $slug => $codes) {
        $role = Role::query()->where('slug', $slug)->where('domain', PermissionDomain::Customer->value)->firstOrFail();
        DB::table('role_permissions')->where('role_id', $role->id)->delete();

        foreach ($codes as $code) {
            RolePermission::query()->create([
                'id' => (string) Str::uuid(),
                'role_id' => $role->id,
                'permission_id' => Permission::query()->where('code', $code)->value('id'),
            ]);
        }
    }

    $operator = Role::query()->where('slug', 'customer.operator')->firstOrFail();
    RolePermission::query()->create([
        'id' => (string) Str::uuid(),
        'role_id' => $operator->id,
        'permission_id' => Permission::query()->where('code', PermissionCodes::LR_EDIT)->value('id'),
    ]);

    (new RbacSeeder)->run();

    expect(matrixActiveCodes('customer.admin'))->toEqualCanonicalizing(DefaultRolePermissionMatrix::customerDefaults()['customer.admin'])
        ->and(matrixActiveCodes('customer.admin'))->toContain(PermissionCodes::LR_DELETE)
        ->and(matrixActiveCodes('customer.operator'))->toContain(PermissionCodes::LR_EDIT);
});

test('upgrade leaves a customized default role unchanged and reports missing grants', function (): void {
    $role = Role::query()->where('slug', 'customer.operator')->firstOrFail();
    $permission = Permission::query()->where('code', PermissionCodes::LR_EDIT)->firstOrFail();
    RolePermission::query()->create([
        'id' => (string) Str::uuid(),
        'role_id' => $role->id,
        'permission_id' => $permission->id,
    ]);

    $before = matrixActiveCodes('customer.operator');
    $report = app(DefaultRoleUpgradeService::class)->inspect();
    $operator = collect($report)->firstWhere('slug', 'customer.operator');

    app(DefaultRoleUpgradeService::class)->applyLegacyBaselineUpgrades();

    expect($operator['status'])->toBe('customized')
        ->and(matrixActiveCodes('customer.operator'))->toEqualCanonicalizing($before)
        ->and($before)->toContain(PermissionCodes::LR_EDIT);
});

test('default viewer cannot create and default operator cannot edit through the authorizer', function (): void {
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Matrix Co');
    $branch = $company->branches()->firstOrFail();
    $rbac = app(RoleAssignmentService::class);
    $auth = app(PermissionAuthorizer::class);

    $viewer = User::factory()->customer()->create();
    $viewerMembership = app(CompanyWorkspaceService::class)->addMembership($company, $viewer, 'Viewer');
    $viewerAssignment = app(CompanyWorkspaceService::class)->assignBranch($viewerMembership, $branch, 'HO');
    $rbac->assignCustomerBranchRole(
        $owner,
        $viewerMembership,
        $branch,
        $viewerAssignment,
        Role::query()->where('slug', 'customer.viewer')->firstOrFail(),
        'Assign viewer',
    );

    $operator = User::factory()->customer()->create();
    $operatorMembership = app(CompanyWorkspaceService::class)->addMembership($company, $operator, 'Operator');
    $operatorAssignment = app(CompanyWorkspaceService::class)->assignBranch($operatorMembership, $branch, 'HO');
    $rbac->assignCustomerBranchRole(
        $owner,
        $operatorMembership,
        $branch,
        $operatorAssignment,
        Role::query()->where('slug', 'customer.operator')->firstOrFail(),
        'Assign operator',
    );

    expect($auth->allowsCustomer($viewer, PermissionCodes::LR_VIEW, $company, $branch))->toBeTrue()
        ->and($auth->allowsCustomer($viewer, PermissionCodes::LR_CREATE, $company, $branch))->toBeFalse()
        ->and($auth->allowsCustomer($operator, PermissionCodes::LR_CREATE, $company, $branch))->toBeTrue()
        ->and($auth->allowsCustomer($operator, PermissionCodes::LR_EDIT, $company, $branch))->toBeFalse()
        ->and($auth->allowsCustomer($operator, PermissionCodes::LR_DELETE, $company, $branch))->toBeFalse()
        ->and($auth->allowsCustomer($operator, PermissionCodes::REPORTS_EXPORT, $company, $branch))->toBeFalse();
});

test('ordinary internal users cannot open gst administration without the gst permission', function (): void {
    $internal = User::factory()->internal()->create();
    app(RoleAssignmentService::class)->assignInternalRole(
        User::factory()->superAdmin()->create(),
        $internal,
        Role::query()->where('slug', 'internal.support_executive')->where('domain', PermissionDomain::Internal->value)->firstOrFail(),
        'Assign support executive',
    );

    $this->actingAs($internal)
        ->get(route('admin.gst-rates'))
        ->assertForbidden();
});
