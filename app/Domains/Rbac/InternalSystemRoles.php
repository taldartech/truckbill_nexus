<?php

declare(strict_types=1);

namespace App\Domains\Rbac;

use App\Domains\Identity\Enums\IdentityType;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\Exceptions\RbacDomainException;
use App\Models\InternalRoleAssignment;
use App\Models\Role;
use App\Models\User;

/**
 * Protected Internal system role slugs.
 */
final class InternalSystemRoles
{
    public const SUPER_ADMIN = 'internal.super_admin';

    public const ADMIN = 'internal.admin';

    public const SALES_EXECUTIVE = 'internal.sales_executive';

    public const SUPPORT_ADMIN = 'internal.support_admin';

    public const SUPPORT_MANAGER = 'internal.support_manager';

    public const SUPPORT_EXECUTIVE = 'internal.support_executive';

    public static function isSuperAdminSlug(string $slug): bool
    {
        return $slug === self::SUPER_ADMIN;
    }

    public static function superAdminRole(): Role
    {
        $role = Role::query()
            ->where('domain', PermissionDomain::Internal)
            ->where('slug', self::SUPER_ADMIN)
            ->first();

        if ($role instanceof Role) {
            if (! $role->isActive()) {
                $role->forceFill(['deactivated_at' => null])->save();
            }

            return $role->refresh();
        }

        $role = new Role;
        $role->forceFill([
            'domain' => PermissionDomain::Internal,
            'name' => 'Super Admin',
            'slug' => self::SUPER_ADMIN,
            'description' => 'Protected system role with complete Internal administrative access.',
            'is_default' => true,
            'is_system' => true,
            'deactivated_at' => null,
        ]);
        $role->save();

        return $role->refresh();
    }

    public static function assignSuperAdmin(User $user): void
    {
        if ($user->identity_type !== IdentityType::Internal) {
            throw new RbacDomainException('Super Admin can only be assigned to Internal identities.');
        }

        $role = self::superAdminRole();
        $existing = InternalRoleAssignment::query()
            ->where('user_id', $user->id)
            ->whereNull('deactivated_at')
            ->whereNull('deleted_at')
            ->first();

        if ($existing !== null && $existing->role_id === $role->id) {
            return;
        }

        if ($existing !== null) {
            $existing->forceFill(['deactivated_at' => now()])->save();
        }

        $assignment = new InternalRoleAssignment;
        $assignment->forceFill([
            'user_id' => $user->id,
            'role_id' => $role->id,
            'deactivated_at' => null,
        ]);
        $assignment->save();
    }
}
