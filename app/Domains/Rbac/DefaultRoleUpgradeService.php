<?php

namespace App\Domains\Rbac;

use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\Exceptions\RbacDomainException;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Upgrade unmodified or uninitialized default roles to the approved matrix.
 *
 * Customized roles are reported and left unchanged unless an explicit reset is requested.
 */
final class DefaultRoleUpgradeService
{
    public function __construct(
        private readonly PermissionCacheInvalidator $cache = new PermissionCacheInvalidator,
    ) {}

    /**
     * @return list<array{
     *     domain: string,
     *     slug: string,
     *     status: string,
     *     current_count: int,
     *     expected_count: int,
     *     missing: list<string>,
     *     unexpected: list<string>,
     *     withheld_history: list<string>
     * }>
     */
    public function inspect(): array
    {
        $rows = [];

        foreach ($this->targets() as $target) {
            $rows[] = $this->inspectRole($target['domain'], $target['slug'], $target['current']);
        }

        return $rows;
    }

    /**
     * Apply current defaults to uninitialized roles and recognized previous matrices.
     *
     * @return array{applied: list<string>, skipped: list<array{slug: string, status: string}>}
     */
    public function applyApprovedUpgrades(): array
    {
        $applied = [];
        $skipped = [];
        $changed = false;

        DB::transaction(function () use (&$applied, &$skipped, &$changed): void {
            foreach ($this->inspect() as $row) {
                if (! $this->isUpgradeable($row['status'])) {
                    $skipped[] = ['slug' => $row['slug'], 'status' => $row['status']];

                    continue;
                }

                if ($this->syncRoleToDefaults($row['domain'], $row['slug'], reactivateHistory: false)) {
                    $changed = true;
                }

                $applied[] = $row['slug'];
            }
        });

        if ($changed) {
            $this->cache->bumpGlobal();
        }

        return ['applied' => $applied, 'skipped' => $skipped];
    }

    /**
     * Kept for existing call sites. Applies the approved upgrade path.
     *
     * @return array{applied: list<string>, skipped: list<array{slug: string, status: string}>}
     */
    public function applyLegacyBaselineUpgrades(): array
    {
        return $this->applyApprovedUpgrades();
    }

    /**
     * Reset one system default role to the approved matrix.
     *
     * @return array{slug: string, changed: bool, current_count: int, expected_count: int}
     */
    public function resetSystemRole(string $slug): array
    {
        $target = $this->targetBySlug($slug);
        $changed = false;

        DB::transaction(function () use ($target, &$changed): void {
            $changed = $this->syncRoleToDefaults($target['domain']->value, $target['slug'], reactivateHistory: true);
        });

        if ($changed) {
            $this->cache->bumpGlobal();
        }

        $active = $this->activeCodesForSlug($target['domain'], $target['slug']);

        return [
            'slug' => $target['slug'],
            'changed' => $changed,
            'current_count' => count($active),
            'expected_count' => count($target['current']),
        ];
    }

    public function isUpgradeable(string $status): bool
    {
        return in_array($status, ['uninitialized', 'previous_baseline', 'legacy_baseline'], true);
    }

    /**
     * @return list<array{domain: PermissionDomain, slug: string, current: list<string>}>
     */
    private function targets(): array
    {
        $targets = [];

        foreach (DefaultRolePermissionMatrix::customerDefaults() as $slug => $current) {
            $targets[] = [
                'domain' => PermissionDomain::Customer,
                'slug' => $slug,
                'current' => $current,
            ];
        }

        foreach (DefaultRolePermissionMatrix::internalDefaults() as $slug => $current) {
            $targets[] = [
                'domain' => PermissionDomain::Internal,
                'slug' => $slug,
                'current' => $current,
            ];
        }

        return $targets;
    }

    /**
     * @return array{domain: PermissionDomain, slug: string, current: list<string>}
     */
    private function targetBySlug(string $slug): array
    {
        foreach ($this->targets() as $target) {
            if ($target['slug'] === $slug) {
                return $target;
            }
        }

        throw new RbacDomainException("Unknown system default role [{$slug}].");
    }

    /**
     * @param  list<string>  $current
     * @return array{
     *     domain: string,
     *     slug: string,
     *     status: string,
     *     current_count: int,
     *     expected_count: int,
     *     missing: list<string>,
     *     unexpected: list<string>,
     *     withheld_history: list<string>
     * }
     */
    private function inspectRole(PermissionDomain $domain, string $slug, array $current): array
    {
        $role = Role::query()
            ->where('domain', $domain->value)
            ->where('slug', $slug)
            ->whereNull('deleted_at')
            ->first();

        if ($role === null) {
            return [
                'domain' => $domain->value,
                'slug' => $slug,
                'status' => 'missing_role',
                'current_count' => 0,
                'expected_count' => count($current),
                'missing' => $current,
                'unexpected' => [],
                'withheld_history' => [],
            ];
        }

        $active = $this->activeCodes($role);
        $missing = array_values(array_diff($current, $active));
        $unexpected = array_values(array_diff($active, $current));
        $withheldHistory = $this->historicalCodes($role, $missing);
        $hasHistory = $this->hasAnyGrantHistory($role);

        $status = 'customized';
        if (DefaultRolePermissionMatrix::sameCodes($active, $current)) {
            $status = 'current';
        } elseif ($active === [] && ! $hasHistory) {
            $status = 'uninitialized';
        } elseif ($active !== [] && $this->matchesRecognizedPrevious($slug, $active)) {
            $status = $this->matchesLegacyBaseline($slug, $active) ? 'legacy_baseline' : 'previous_baseline';
        }

        return [
            'domain' => $domain->value,
            'slug' => $slug,
            'status' => $status,
            'current_count' => count($active),
            'expected_count' => count($current),
            'missing' => $missing,
            'unexpected' => $unexpected,
            'withheld_history' => $withheldHistory,
        ];
    }

    /**
     * @param  list<string>  $active
     */
    private function matchesRecognizedPrevious(string $slug, array $active): bool
    {
        foreach (DefaultRolePermissionMatrix::recognizedPreviousMatrices($slug) as $previous) {
            if (DefaultRolePermissionMatrix::sameCodes($active, $previous)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $active
     */
    private function matchesLegacyBaseline(string $slug, array $active): bool
    {
        $legacy = DefaultRolePermissionMatrix::customerLegacyBaseline()[$slug]
            ?? DefaultRolePermissionMatrix::internalLegacyBaseline()[$slug]
            ?? null;

        return is_array($legacy) && DefaultRolePermissionMatrix::sameCodes($active, $legacy);
    }

    /**
     * @return list<string>
     */
    private function activeCodes(Role $role): array
    {
        $codes = [];

        $pivots = RolePermission::query()
            ->where('role_id', $role->id)
            ->whereNull('deactivated_at')
            ->whereNull('deleted_at')
            ->with('permission')
            ->get();

        foreach ($pivots as $pivot) {
            $permission = $pivot->permission;
            if ($permission === null || $permission->deactivated_at !== null || $permission->deleted_at !== null) {
                continue;
            }

            if ($permission->code !== '') {
                $codes[] = $permission->code;
            }
        }

        return $codes;
    }

    /**
     * @return list<string>
     */
    private function activeCodesForSlug(PermissionDomain $domain, string $slug): array
    {
        $role = Role::query()
            ->where('domain', $domain->value)
            ->where('slug', $slug)
            ->whereNull('deleted_at')
            ->first();

        return $role === null ? [] : $this->activeCodes($role);
    }

    private function hasAnyGrantHistory(Role $role): bool
    {
        return RolePermission::query()
            ->where('role_id', $role->id)
            ->exists();
    }

    /**
     * @param  list<string>  $codes
     * @return list<string>
     */
    private function historicalCodes(Role $role, array $codes): array
    {
        if ($codes === []) {
            return [];
        }

        $permissionIds = Permission::query()
            ->whereIn('code', $codes)
            ->pluck('id', 'code');

        $historical = [];
        foreach ($codes as $code) {
            $permissionId = $permissionIds[$code] ?? null;
            if ($permissionId === null) {
                continue;
            }

            $exists = RolePermission::query()
                ->where('role_id', $role->id)
                ->where('permission_id', $permissionId)
                ->exists();

            if ($exists) {
                $historical[] = $code;
            }
        }

        return $historical;
    }

    private function syncRoleToDefaults(string $domain, string $slug, bool $reactivateHistory): bool
    {
        $target = $this->targetBySlug($slug);
        if ($target['domain']->value !== $domain) {
            throw new RbacDomainException("Default role [{$slug}] is not in domain [{$domain}].");
        }

        $role = Role::query()
            ->where('domain', $domain)
            ->where('slug', $slug)
            ->whereNull('deleted_at')
            ->firstOrFail();

        $active = $this->activeCodes($role);
        $missing = array_values(array_diff($target['current'], $active));
        $unexpected = array_values(array_diff($active, $target['current']));
        $changed = false;

        if ($this->grantMissingDefaults($role, $missing, $reactivateHistory)) {
            $changed = true;
        }

        if ($this->deactivateUnexpectedDefaults($role, $unexpected)) {
            $changed = true;
        }

        return $changed;
    }

    /**
     * @param  list<string>  $missing
     */
    private function grantMissingDefaults(Role $role, array $missing, bool $reactivateHistory): bool
    {
        if ($missing === []) {
            return false;
        }

        $permissions = Permission::query()
            ->whereIn('code', $missing)
            ->whereNull('deleted_at')
            ->get()
            ->keyBy('code');

        $now = now();
        $inserts = [];
        $changed = false;

        foreach ($missing as $code) {
            $permission = $permissions->get($code);
            if ($permission === null || $permission->deactivated_at !== null) {
                continue;
            }

            $pivot = RolePermission::query()
                ->where('role_id', $role->id)
                ->where('permission_id', $permission->id)
                ->orderByDesc('created_at')
                ->first();

            if ($pivot !== null) {
                if ($reactivateHistory && $pivot->deactivated_at !== null) {
                    $pivot->forceFill(['deactivated_at' => null, 'updated_at' => $now])->save();
                    $changed = true;
                }

                continue;
            }

            $inserts[] = [
                'id' => (string) Str::uuid(),
                'role_id' => $role->id,
                'permission_id' => $permission->id,
                'deactivated_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($inserts !== []) {
            DB::table('role_permissions')->insert($inserts);
            $changed = true;
        }

        return $changed;
    }

    /**
     * @param  list<string>  $unexpected
     */
    private function deactivateUnexpectedDefaults(Role $role, array $unexpected): bool
    {
        if ($unexpected === []) {
            return false;
        }

        $permissionIds = Permission::query()
            ->whereIn('code', $unexpected)
            ->pluck('id');

        if ($permissionIds->isEmpty()) {
            return false;
        }

        $updated = RolePermission::query()
            ->where('role_id', $role->id)
            ->whereIn('permission_id', $permissionIds)
            ->whereNull('deactivated_at')
            ->whereNull('deleted_at')
            ->update([
                'deactivated_at' => now(),
                'updated_at' => now(),
            ]);

        return $updated > 0;
    }
}
