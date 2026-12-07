<?php

declare(strict_types=1);

require_once __DIR__.'/RbacPersonaHelpers.php';
require_once __DIR__.'/OwnFleetTripHelpers.php';

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Rbac\RoleAssignmentService;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\Role;
use App\Models\Support\SupportCategory;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\SupportCategorySeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;

function platformSupportTestBootstrap(): void
{
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new SupportCategorySeeder)->run();
    tripGrantMany('customer.admin', [
        PermissionCodes::SUPPORT_VIEW,
        PermissionCodes::SUPPORT_CREATE,
        PermissionCodes::SUPPORT_REPLY,
    ]);
}

function platformSupportCategory(): SupportCategory
{
    return SupportCategory::query()->where('slug', 'billing-subscription')->firstOrFail();
}

function platformSupportIsolatedCompany(): array
{
    $owner = User::factory()->customer()->create(['password' => Hash::make('platform-support-secret')]);
    $workspace = app(CompanyWorkspaceService::class);
    $company = $workspace->createCompany($owner, 'Platform Support Co '.uniqid('', true));
    $branch = $company->branches()->firstOrFail();

    platformSupportGrantBranchAdmin($owner, $company, $branch, $owner);

    return compact('owner', 'company', 'branch');
}

function platformSupportGrantBranchAdmin(
    User $actor,
    Company $company,
    Branch $branch,
    User $targetUser,
): void {
    $membership = CompanyMembership::query()
        ->where('company_id', $company->id)
        ->where('user_id', $targetUser->id)
        ->firstOrFail();
    $assignment = $membership->branchAssignments()->where('branch_id', $branch->id)->first()
        ?? app(CompanyWorkspaceService::class)->assignBranch($membership, $branch, 'Platform support test branch');
    $role = Role::query()
        ->where('slug', 'customer.admin')
        ->where('domain', PermissionDomain::Customer->value)
        ->firstOrFail();
    app(RoleAssignmentService::class)->assignCustomerBranchRole(
        $actor,
        $membership,
        $branch,
        $assignment,
        $role,
        'Platform support test role',
    );
}

function platformSupportInternalManager(): User
{
    $sa = User::factory()->superAdmin()->create();

    $user = User::factory()->internal()->create([
        'password' => Hash::make('internal-support-secret'),
    ]);
    $role = Role::query()
        ->where('domain', PermissionDomain::Internal->value)
        ->where('slug', 'internal.support_manager')
        ->firstOrFail();
    app(RoleAssignmentService::class)->assignInternalRole($sa, $user, $role, 'Platform support test manager');

    return $user;
}
