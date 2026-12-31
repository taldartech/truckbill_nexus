<?php

use App\Support\Database\SoftDeleteUniqueIndex;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Move Super Admin privilege from users.is_super_admin to the protected
 * internal.super_admin role, then drop the obsolete flag.
 */
return new class extends Migration
{
    public function up(): void
    {
        $roleId = $this->ensureSuperAdminRole();

        if (Schema::hasColumn('users', 'is_super_admin')) {
            $this->migrateFlagHolders($roleId);

            SoftDeleteUniqueIndex::dropCheckConstraintIfExists(
                'users',
                'users_is_super_admin_internal_only_check',
            );

            Schema::table('users', function (Blueprint $table) {
                if (Schema::hasIndex('users', ['is_super_admin'])) {
                    $table->dropIndex(['is_super_admin']);
                }
                $table->dropColumn('is_super_admin');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users', 'is_super_admin')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('is_super_admin')->default(false)->after('identity_type');
                $table->index('is_super_admin');
            });

            SoftDeleteUniqueIndex::addCheckConstraint(
                'users',
                'users_is_super_admin_internal_only_check',
                "(is_super_admin = false) OR (is_super_admin = true AND identity_type = 'internal')",
            );
        }

        $roleId = DB::table('roles')
            ->where('domain', 'internal')
            ->where('slug', 'internal.super_admin')
            ->whereNull('deleted_at')
            ->value('id');

        if ($roleId === null) {
            return;
        }

        $userIds = DB::table('internal_role_assignments')
            ->where('role_id', $roleId)
            ->whereNull('deactivated_at')
            ->whereNull('deleted_at')
            ->pluck('user_id');

        if ($userIds->isNotEmpty()) {
            DB::table('users')
                ->whereIn('id', $userIds->all())
                ->update(['is_super_admin' => true]);
        }
    }

    private function ensureSuperAdminRole(): string
    {
        $existing = DB::table('roles')
            ->where('domain', 'internal')
            ->where('slug', 'internal.super_admin')
            ->whereNull('deleted_at')
            ->value('id');

        if (is_string($existing) && $existing !== '') {
            DB::table('roles')->where('id', $existing)->update([
                'name' => 'Super Admin',
                'is_default' => true,
                'is_system' => true,
                'deactivated_at' => null,
                'updated_at' => now(),
            ]);

            return $existing;
        }

        $roleId = (string) Str::uuid();
        $now = now();

        DB::table('roles')->insert([
            'id' => $roleId,
            'domain' => 'internal',
            'name' => 'Super Admin',
            'slug' => 'internal.super_admin',
            'description' => 'Protected system role with complete Internal administrative access.',
            'is_default' => true,
            'is_system' => true,
            'deactivated_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $roleId;
    }

    private function migrateFlagHolders(string $roleId): void
    {
        $now = now();
        $userIds = DB::table('users')
            ->where('is_super_admin', true)
            ->where('identity_type', 'internal')
            ->pluck('id');

        foreach ($userIds as $userId) {
            $active = DB::table('internal_role_assignments')
                ->where('user_id', $userId)
                ->whereNull('deactivated_at')
                ->whereNull('deleted_at')
                ->first();

            if ($active !== null && (string) $active->role_id === $roleId) {
                continue;
            }

            if ($active !== null) {
                DB::table('internal_role_assignments')
                    ->where('id', $active->id)
                    ->update([
                        'deactivated_at' => $now,
                        'updated_at' => $now,
                    ]);
            }

            DB::table('internal_role_assignments')->insert([
                'id' => (string) Str::uuid(),
                'user_id' => $userId,
                'role_id' => $roleId,
                'deactivated_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }
};
