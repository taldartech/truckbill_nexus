<?php

declare(strict_types=1);

namespace App\Domains\Identity;

use App\Domains\Auth\WebSessionService;
use App\Domains\Identity\Exceptions\LastSuperAdminProtectedException;
use App\Domains\Rbac\Exceptions\RbacAuthorizationException;
use App\Domains\Rbac\Exceptions\RbacDomainException;
use App\Domains\Rbac\InternalAuthorization;
use App\Domains\Rbac\InternalSystemRoles;
use App\Domains\Rbac\PermissionCacheInvalidator;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Rbac\RoleAssignmentService;
use App\Models\InternalRoleAssignment;
use App\Models\Role;
use App\Models\User;
use InvalidArgumentException;

/**
 * Internal Team user create/edit orchestration. CRM lead assignments are preserved.
 */
final class InternalUserAdministrationService
{
    public function __construct(
        private readonly IdentityLifecycleService $identities = new IdentityLifecycleService,
        private readonly RoleAssignmentService $roles = new RoleAssignmentService,
        private readonly InternalAuthorization $auth = new InternalAuthorization,
        private readonly WebSessionService $webSessions = new WebSessionService,
        private readonly PermissionCacheInvalidator $cache = new PermissionCacheInvalidator,
    ) {}

    /**
     * @param  array{name: string, email: string, password: string, role_id: string, is_active?: bool}  $attributes
     */
    public function create(User $actor, array $attributes): User
    {
        $role = $this->resolveAssignableRole($actor, $attributes['role_id']);

        $user = $this->roles->createInternalUser($actor, [
            'name' => $attributes['name'],
            'email' => $attributes['email'],
            'password' => $attributes['password'],
            'is_super_admin' => InternalSystemRoles::isSuperAdminSlug($role->slug),
        ], InternalSystemRoles::isSuperAdminSlug($role->slug) ? null : $role);

        if (($attributes['is_active'] ?? true) === false) {
            $this->assertCanManageLifecycle($actor);
            $user = $this->identities->deactivate($user, 'Internal user created as inactive');
        }

        return $user->refresh();
    }

    /**
     * @param  array{name: string, email: string, role_id: string, password?: string|null, is_active: bool}  $attributes
     */
    public function update(User $actor, User $user, array $attributes): User
    {
        $this->assertCanEdit($actor);
        $this->assertInternalTarget($user);

        $role = $this->resolveAssignableRole($actor, $attributes['role_id']);
        $password = isset($attributes['password']) ? trim((string) $attributes['password']) : '';
        $emailChanged = strtolower(trim($attributes['email'])) !== strtolower((string) $user->email);
        $currentRoleId = $this->activeRoleId($user);
        $roleChanged = $currentRoleId !== $role->id;
        $statusChanged = $user->isActive() !== $attributes['is_active'];
        $passwordChanged = $password !== '';

        if ($roleChanged && $user->isSuperAdmin() && $user->isLastActiveSuperAdmin() && ! InternalSystemRoles::isSuperAdminSlug($role->slug)) {
            throw new LastSuperAdminProtectedException(
                'The last active Super Admin cannot be demoted (TB-AUTH-008).'
            );
        }

        if ($statusChanged && ! $attributes['is_active'] && $user->isLastActiveSuperAdmin()) {
            throw new LastSuperAdminProtectedException(
                'The last active Super Admin cannot be deactivated (TB-AUTH-008).'
            );
        }

        $user = $this->identities->updateProfile(
            $user,
            $attributes['name'],
            'Internal user profile updated',
            $passwordChanged ? $password : null,
        );

        if ($emailChanged) {
            $user = $this->identities->updateEmail($user, $attributes['email'], 'Internal user email updated');
        }

        if ($roleChanged) {
            if (! $actor->isSuperAdmin() && InternalSystemRoles::isSuperAdminSlug($role->slug)) {
                throw new RbacAuthorizationException('Only an authorized Super Admin may assign the Super Admin role.');
            }

            if (! $actor->isSuperAdmin() && $user->isSuperAdmin()) {
                throw new RbacAuthorizationException('Only an authorized Super Admin may change a Super Admin role.');
            }

            $this->roles->assignInternalRole($actor, $user, $role, 'Internal user role updated');
            $this->cache->bumpUser($user);
        }

        if ($statusChanged) {
            $this->assertCanManageLifecycle($actor);
            if ((int) $actor->id === (int) $user->id) {
                throw new InvalidArgumentException('You cannot change your own account status.');
            }
            $user = $attributes['is_active']
                ? $this->identities->reactivate($user, 'Internal user reactivated')
                : $this->identities->deactivate($user, 'Internal user deactivated');
        } elseif ($roleChanged || $emailChanged || $passwordChanged) {
            $this->webSessions->revokeAllSessionsForSecurityEvent(
                $user,
                'Internal user access changed; all web sessions revoked',
            );
        }

        return $user->refresh();
    }

    public function deactivate(User $actor, User $user, string $remark): User
    {
        $this->assertCanManageLifecycle($actor);
        $this->assertInternalTarget($user);
        if ((int) $actor->id === (int) $user->id) {
            throw new InvalidArgumentException('You cannot deactivate your own account.');
        }

        return $this->identities->deactivate($user, $remark);
    }

    public function reactivate(User $actor, User $user, string $remark): User
    {
        $this->assertCanManageLifecycle($actor);
        $this->assertInternalTarget($user);

        return $this->identities->reactivate($user, $remark);
    }

    public function delete(User $actor, User $user, string $remark): User
    {
        $this->assertCanManageLifecycle($actor);
        $this->assertInternalTarget($user);
        if ((int) $actor->id === (int) $user->id) {
            throw new InvalidArgumentException('You cannot delete your own account.');
        }

        return $this->identities->softDelete($user, $remark);
    }

    public function canEdit(User $actor): bool
    {
        return $actor->isSuperAdmin()
            || $this->auth->allows($actor, PermissionCodes::INTERNAL_USERS_EDIT)
            || $this->auth->allows($actor, PermissionCodes::INTERNAL_USERS_MANAGE);
    }

    public function canManageLifecycle(User $actor): bool
    {
        return $actor->isSuperAdmin()
            || $this->auth->allows($actor, PermissionCodes::INTERNAL_USERS_MANAGE);
    }

    private function resolveAssignableRole(User $actor, string $roleId): Role
    {
        $role = Role::query()->whereKey($roleId)->first();
        if (! $role instanceof Role || $role->domain->value !== 'internal' || ! $role->isActive()) {
            throw new RbacDomainException('Select an active Internal Team role.');
        }

        if (InternalSystemRoles::isSuperAdminSlug($role->slug) && ! $actor->isSuperAdmin()) {
            throw new RbacAuthorizationException('Only an authorized Super Admin may assign the Super Admin role.');
        }

        return $role;
    }

    private function assertCanEdit(User $actor): void
    {
        if (! $this->canEdit($actor)) {
            throw new RbacAuthorizationException('You are not authorized to edit Internal users.');
        }
    }

    private function assertCanManageLifecycle(User $actor): void
    {
        if (! $this->canManageLifecycle($actor)) {
            throw new RbacAuthorizationException('You are not authorized to change Internal user access.');
        }
    }

    private function assertInternalTarget(User $user): void
    {
        if (! $user->isInternal() || $user->trashed()) {
            throw new RbacDomainException('Only Internal Team users can be managed here.');
        }
    }

    private function activeRoleId(User $user): ?string
    {
        return InternalRoleAssignment::query()
            ->where('user_id', $user->id)
            ->whereNull('deactivated_at')
            ->value('role_id');
    }
}
