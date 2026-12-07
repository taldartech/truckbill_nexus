<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Identity\Enums\IdentityType;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\RoleAssignmentService;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SupportCategorySeeder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;

/**
 * Deterministic non-production auth personas for Playwright login smoke and Support journeys.
 * Uses dedicated e2e@truckbill.test identities so contaminated local Super Admin rows do not block smoke.
 */
#[Signature('e2e:ensure-auth-smoke {--password=e2e-password-123 : Shared password for e2e auth personas}')]
#[Description('Ensure isolated Super Admin / Owner / Branch personas for auth and support E2E (non-production only)')]
class E2eEnsureAuthSmokeCommand extends Command
{
    public const SUPER_ADMIN_EMAIL = 'e2e.superadmin@truckbill.test';

    public const OWNER_EMAIL = 'e2e.support.owner@truckbill.test';

    public const BRANCH_EMAIL = 'e2e.support.branch@truckbill.test';

    public const FIXTURE_RELATIVE = 'storage/app/e2e/auth-smoke.json';

    public function handle(CompanyWorkspaceService $workspace, RoleAssignmentService $roles): int
    {
        if (app()->isProduction()) {
            $this->error('Refused: e2e:ensure-auth-smoke must not run in production.');

            return self::FAILURE;
        }

        (new RbacSeeder)->run();
        (new SupportCategorySeeder)->run();

        $password = (string) ($this->option('password') ?: 'e2e-password-123');

        $superAdmin = $this->upsertInternalSuperAdmin($password);
        $owner = $this->upsertCustomer(self::OWNER_EMAIL, 'E2E Support Owner', $password);
        $company = Company::query()
            ->where('owner_user_id', $owner->id)
            ->where('name', 'E2E Support Co')
            ->first()
            ?? $workspace->createCompany($owner, 'E2E Support Co');
        $branch = $company->branches()->firstOrFail();

        $branchUser = $this->upsertCustomer(self::BRANCH_EMAIL, 'E2E Support Branch', $password);
        $membership = CompanyMembership::query()->firstOrCreate(
            [
                'company_id' => $company->id,
                'user_id' => $branchUser->id,
            ],
            [
                'status' => 'active',
                'joined_at' => now(),
            ],
        );
        $assignment = $membership->branchAssignments()->where('branch_id', $branch->id)->first()
            ?? $workspace->assignBranch($membership, $branch, 'E2E support branch assignment');

        $role = Role::query()
            ->where('slug', 'customer.admin')
            ->where('domain', PermissionDomain::Customer->value)
            ->firstOrFail();
        try {
            $roles->assignCustomerBranchRole(
                $superAdmin,
                $membership,
                $branch,
                $assignment,
                $role,
                'E2E support branch role',
            );
        } catch (\Throwable) {
            // Idempotent: active branch role may already exist from a prior ensure run.
        }

        $payload = [
            'super_admin_email' => self::SUPER_ADMIN_EMAIL,
            'owner_email' => self::OWNER_EMAIL,
            'branch_email' => self::BRANCH_EMAIL,
            'password' => $password,
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'database' => (string) config('database.connections.'.config('database.default').'.database'),
            'connection' => (string) config('database.default'),
        ];

        $absolute = base_path(self::FIXTURE_RELATIVE);
        File::ensureDirectoryExists(dirname($absolute));
        File::put($absolute, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        $this->info('Auth smoke fixtures ready at '.self::FIXTURE_RELATIVE);

        return self::SUCCESS;
    }

    private function upsertInternalSuperAdmin(string $password): User
    {
        $user = User::query()->where('email', self::SUPER_ADMIN_EMAIL)->first();
        if ($user === null) {
            $user = new User;
            $user->forceFill([
                'name' => 'E2E Super Admin',
                'email' => self::SUPER_ADMIN_EMAIL,
                'identity_type' => IdentityType::Internal,
                'is_super_admin' => true,
                'password' => Hash::make($password),
                'email_verified_at' => now(),
            ])->save();

            return $user->refresh();
        }

        $user->forceFill([
            'name' => 'E2E Super Admin',
            'identity_type' => IdentityType::Internal,
            'is_super_admin' => true,
            'password' => Hash::make($password),
            'email_verified_at' => $user->email_verified_at ?? now(),
            'deactivated_at' => null,
        ])->save();

        return $user->refresh();
    }

    private function upsertCustomer(string $email, string $name, string $password): User
    {
        $user = User::query()->where('email', $email)->first();
        if ($user === null) {
            $user = User::factory()->customer()->create([
                'name' => $name,
                'email' => $email,
                'password' => Hash::make($password),
                'email_verified_at' => now(),
            ]);

            return $user;
        }

        $user->forceFill([
            'name' => $name,
            'identity_type' => IdentityType::Customer,
            'is_super_admin' => false,
            'password' => Hash::make($password),
            'email_verified_at' => $user->email_verified_at ?? now(),
            'deactivated_at' => null,
        ])->save();

        return $user->refresh();
    }
}
