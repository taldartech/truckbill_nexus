<?php

use App\Domains\Identity\Exceptions\LastSuperAdminProtectedException;
use App\Domains\Identity\IdentityLifecycleService;
use App\Domains\Identity\InternalUserAdministrationService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\PermissionResolver;
use App\Domains\Rbac\RoleAssignmentService;
use App\Models\Crm\Lead;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

test('internal user can be edited without changing the existing password', function (): void {
    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    $salesRole = Role::query()->where('slug', 'internal.sales_executive')->where('domain', PermissionDomain::Internal->value)->firstOrFail();
    $user = app(RoleAssignmentService::class)->createInternalUser($sa, [
        'name' => 'Original Name',
        'email' => 'edit.keep.'.uniqid().'@example.com',
        'password' => 'original-password',
    ], $salesRole);
    $hash = $user->getAuthPassword();

    $this->actingAs($sa)
        ->put(route('admin.internal-users.update', $user), [
            'name' => 'Updated Name',
            'email' => $user->email,
            'role_id' => $salesRole->id,
            'password' => '',
            'password_confirmation' => '',
            'is_active' => true,
        ])
        ->assertRedirect(route('admin.internal-users.index'));

    expect($user->fresh()->name)->toBe('Updated Name')
        ->and($user->fresh()->getAuthPassword())->toBe($hash)
        ->and(Hash::check('original-password', $user->fresh()->getAuthPassword()))->toBeTrue();
});

test('changing an internal user password revokes existing sessions', function (): void {
    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    $salesRole = Role::query()->where('slug', 'internal.sales_executive')->where('domain', PermissionDomain::Internal->value)->firstOrFail();
    $user = app(RoleAssignmentService::class)->createInternalUser($sa, [
        'name' => 'Password Change',
        'email' => 'password.change.'.uniqid().'@example.com',
        'password' => 'original-password',
    ], $salesRole);
    $versionBefore = (int) $user->web_session_version;

    $this->actingAs($sa)
        ->put(route('admin.internal-users.update', $user), [
            'name' => $user->name,
            'email' => $user->email,
            'role_id' => $salesRole->id,
            'password' => 'New-Password-123!',
            'password_confirmation' => 'New-Password-123!',
            'is_active' => true,
        ])
        ->assertRedirect(route('admin.internal-users.index'));

    expect(Hash::check('New-Password-123!', $user->fresh()->getAuthPassword()))->toBeTrue()
        ->and((int) $user->fresh()->web_session_version)->toBeGreaterThan($versionBefore);
});

test('changing an internal user role updates permissions and preserves CRM assignments', function (): void {
    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    $salesRole = Role::query()->where('slug', 'internal.sales_executive')->where('domain', PermissionDomain::Internal->value)->firstOrFail();
    $adminRole = Role::query()->where('slug', 'internal.admin')->where('domain', PermissionDomain::Internal->value)->firstOrFail();
    $user = app(RoleAssignmentService::class)->createInternalUser($sa, [
        'name' => 'Role Change',
        'email' => 'role.change.'.uniqid().'@example.com',
        'password' => 'original-password',
    ], $salesRole);
    $lead = Lead::factory()->create([
        'assigned_to_user_id' => $user->id,
        'created_by_user_id' => $sa->id,
    ]);

    $this->actingAs($sa)
        ->put(route('admin.internal-users.update', $user), [
            'name' => $user->name,
            'email' => $user->email,
            'role_id' => $adminRole->id,
            'is_active' => true,
        ])
        ->assertRedirect(route('admin.internal-users.index'));

    expect(app(PermissionResolver::class)->codesForInternal($user->fresh()))->toContain('internal.crm.manage')
        ->and($lead->fresh()->assigned_to_user_id)->toBe($user->id);
});

test('last super admin cannot be demoted or deleted', function (): void {
    $only = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    $salesRole = Role::query()->where('slug', 'internal.sales_executive')->where('domain', PermissionDomain::Internal->value)->firstOrFail();

    expect(fn () => app(InternalUserAdministrationService::class)->update($only, $only, [
        'name' => $only->name,
        'email' => $only->email,
        'role_id' => $salesRole->id,
        'password' => null,
        'is_active' => true,
    ]))->toThrow(LastSuperAdminProtectedException::class);

    expect(fn () => app(IdentityLifecycleService::class)->softDelete($only, 'Attempt last SA delete'))
        ->toThrow(LastSuperAdminProtectedException::class);

    expect($only->fresh()->isSuperAdmin())->toBeTrue()
        ->and($only->fresh()->trashed())->toBeFalse();
});
