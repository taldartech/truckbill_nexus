<?php

use App\Domains\Rbac\InternalSystemRoles;
use App\Models\InternalRoleAssignment;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

test('super admin privilege is resolved from the protected system role', function (): void {
    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);

    expect(Schema::hasColumn('users', 'is_super_admin'))->toBeFalse()
        ->and($sa->isSuperAdmin())->toBeTrue()
        ->and(User::query()->superAdmins()->whereKey($sa->id)->exists())->toBeTrue()
        ->and(InternalRoleAssignment::query()
            ->where('user_id', $sa->id)
            ->whereNull('deactivated_at')
            ->whereHas('role', fn ($query) => $query->where('slug', InternalSystemRoles::SUPER_ADMIN))
            ->exists())->toBeTrue();

    $this->actingAs($sa)
        ->get(route('admin.internal-users.index'))
        ->assertOk();
});

test('rbac seeder can run repeatedly without duplicating roles or permissions', function (): void {
    $this->seed(RbacSeeder::class);
    $roleCount = Role::query()->count();
    $permissionCount = Permission::query()->count();
    $pivotCount = RolePermission::query()->count();

    $this->seed(RbacSeeder::class);
    $this->seed(RbacSeeder::class);

    expect(Role::query()->count())->toBe($roleCount)
        ->and(Permission::query()->count())->toBe($permissionCount)
        ->and(RolePermission::query()->count())->toBe($pivotCount)
        ->and(Role::query()->where('slug', InternalSystemRoles::SUPER_ADMIN)->count())->toBe(1);
});
