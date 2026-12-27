<?php

namespace App\Domains\Rbac;

use App\Domains\Rbac\Enums\PermissionDomain;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Explicit upgrade of unmodified legacy default roles.
 *
 * Ordinary reseeding never calls this. Customized roles are reported and left unchanged.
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
     *     missing: list<string>,
     *     unexpected: list<string>,
     *     withheld_history: list<string>
     * }>
     */
    public function inspect(): array
    {
        $rows = [];

        foreach ($this->targets() as $target) {
            $rows[] = $this->inspectRole($target['domain'], $target['slug'], $target['legacy'], $target['current']);
        }

        return $rows;
    }

    /**
     * Apply current defaults only to roles whose active grants still match the legacy baseline.
     *
     * @return array{applied: list<string>, skipped: list<array{slug: string, status: string}>}
     */
    public function applyLegacyBaselineUpgrades(): array
    {
        $applied = [];
        $skipped = [];
        $changed = false;

        DB::transaction(function () use (&$applied, &$skipped, &$changed): void {
            foreach ($this->inspect() as $row) {
                if ($row['status'] !== 'legacy_baseline') {
                    $skipped[] = ['slug' => $row['slug'], 'status' => $row['status']];

                    continue;
                }

                if ($this->grantMissingDefaults($row['domain'], $row['slug'], $row['missing'])) {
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
     * @return list<array{domain: PermissionDomain, slug: string, legacy: list<string>, current: list<string>}>
     */
    private function targets(): array
    {
        $targets = [];

        foreach (DefaultRolePermissionMatrix::customerLegacyBaseline() as $slug => $legacy) {
            $targets[] = [
                'domain' => PermissionDomain::Customer,
                'slug' => $slug,
                'legacy' => $legacy,
                'current' => DefaultRolePermissionMatrix::customerDefaults()[$slug],
            ];
        }

        foreach (DefaultRolePermissionMatrix::internalLegacyBaseline() as $slug => $legacy) {
            $targets[] = [
                'domain' => PermissionDomain::Internal,
                'slug' => $slug,
                'legacy' => $legacy,
                'current' => DefaultRolePermissionMatrix::internalDefaults()[$slug],
            ];
        }

        return $targets;
    }

    /**
     * @param  list<string>  $legacy
     * @param  list<string>  $current
     * @return array{
     *     domain: string,
     *     slug: string,
     *     status: string,
     *     missing: list<string>,
     *     unexpected: list<string>,
     *     withheld_history: list<string>
     * }
     */
    private function inspectRole(PermissionDomain $domain, string $slug, array $legacy, array $current): array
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
                'missing' => $current,
                'unexpected' => [],
                'withheld_history' => [],
            ];
        }

        $active = $this->activeCodes($role);
        $missing = array_values(array_diff($current, $active));
        $unexpected = array_values(array_diff($active, $current));
        $withheldHistory = $this->historicalCodes($role, $missing);

        $status = 'customized';
        if (DefaultRolePermissionMatrix::sameCodes($active, $current) && $withheldHistory === []) {
            $status = 'current';
        } elseif (DefaultRolePermissionMatrix::sameCodes($active, $legacy)) {
            $status = 'legacy_baseline';
        }

        return [
            'domain' => $domain->value,
            'slug' => $slug,
            'status' => $status,
            'missing' => $missing,
            'unexpected' => $unexpected,
            'withheld_history' => $withheldHistory,
        ];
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
            $code = $pivot->permission?->code;
            if (is_string($code) && $code !== '') {
                $codes[] = $code;
            }
        }

        return $codes;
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

    /**
     * @param  list<string>  $missing
     */
    private function grantMissingDefaults(string $domain, string $slug, array $missing): bool
    {
        if ($missing === []) {
            return false;
        }

        $role = Role::query()
            ->where('domain', $domain)
            ->where('slug', $slug)
            ->whereNull('deleted_at')
            ->firstOrFail();

        $permissions = Permission::query()
            ->whereIn('code', $missing)
            ->whereNull('deleted_at')
            ->get()
            ->keyBy('code');

        $now = now();
        $inserts = [];

        foreach ($missing as $code) {
            $permission = $permissions->get($code);
            if ($permission === null || $permission->deactivated_at !== null) {
                continue;
            }

            $alreadyRecorded = RolePermission::query()
                ->where('role_id', $role->id)
                ->where('permission_id', $permission->id)
                ->exists();

            if ($alreadyRecorded) {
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

        if ($inserts === []) {
            return false;
        }

        DB::table('role_permissions')->insert($inserts);

        return true;
    }
}
