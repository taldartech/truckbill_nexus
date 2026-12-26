<?php

use App\Domains\Company\CompanyAccessService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Models\Branch;
use App\Models\BranchRoleAssignment;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\Role;
use App\Models\User;
use App\Support\Audit\AuditEntry;
use App\Support\Tenant\TenantContextHolder;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
    TenantContextHolder::clear();
});

afterEach(function () {
    TenantContextHolder::clear();
});

function ownerPanelWorkspace(): CompanyWorkspaceService
{
    return app(CompanyWorkspaceService::class);
}

/**
 * @return array{owner: User, company: Company, headOffice: Branch}
 */
function createManagedOwnerWorkspace(string $name = 'Managed Co'): array
{
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
    ]);
    $company = ownerPanelWorkspace()->createCompany($owner, $name);
    $headOffice = $company->branches()->where('name', 'Head Office')->firstOrFail();

    return compact('owner', 'company', 'headOffice');
}

test('owner can update company profile name with remark', function () {
    ['owner' => $owner, 'company' => $company] = createManagedOwnerWorkspace();

    loginOwnerPanelCustomer($owner);
    enterManagementCompany($company)->assertRedirect();

    $this->post(route('owner.companies.settings.update', $company), [
        'name' => 'Renamed Logistics',
        'remark' => 'Legal trading name update',
    ])->assertRedirect(route('owner.companies.settings', $company));

    expect($company->fresh()->name)->toBe('Renamed Logistics');
});

test('owner profile update rejects empty remark and member cannot update', function () {
    ['owner' => $owner, 'company' => $company, 'headOffice' => $headOffice] = createManagedOwnerWorkspace();
    $member = User::factory()->customer()->create([
        'password' => Hash::make('member-secret'),
    ]);
    $membership = ownerPanelWorkspace()->addMembership($company, $member, 'Join');
    ownerPanelWorkspace()->assignBranch($membership, $headOffice, 'Assign');

    loginOwnerPanelCustomer($owner);
    enterManagementCompany($company)->assertRedirect();

    $this->from(route('owner.companies.settings', $company))
        ->post(route('owner.companies.settings.update', $company), [
            'name' => 'Nope',
            'remark' => '',
        ])
        ->assertSessionHasErrors('remark');

    loginOwnerPanelCustomer($member, 'member-secret');
    $this->post(route('owner.companies.settings.update', $company), [
        'name' => 'Hijack',
        'remark' => 'Attempt',
    ])->assertForbidden();

    expect($company->fresh()->name)->toBe('Managed Co');
});

test('deactivated company profile is read-only for owner', function () {
    ['owner' => $owner, 'company' => $company] = createManagedOwnerWorkspace();
    $sa = User::factory()->superAdmin()->create();
    ownerPanelWorkspace()->deactivateCompany($sa, $company, 'Pause trading');

    loginOwnerPanelCustomer($owner);
    enterManagementCompany($company)->assertRedirect();

    $this->get(route('owner.companies.settings', $company))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/settings')
            ->where('canEditProfile', false)
            ->where('ownerPanelScope', CompanyAccessService::OWNER_PANEL_ADMIN_BILLING_ONLY));

    $this->post(route('owner.companies.settings.update', $company), [
        'name' => 'Should Fail',
        'remark' => 'Write while deactivated',
    ])->assertForbidden();
});

test('owner can create member deactivate membership and assign branch role', function () {
    ['owner' => $owner, 'company' => $company, 'headOffice' => $headOffice] = createManagedOwnerWorkspace();
    $role = Role::factory()->create([
        'domain' => PermissionDomain::Customer,
        'name' => 'Branch Clerk',
        'slug' => 'branch-clerk-'.uniqid(),
    ]);

    loginOwnerPanelCustomer($owner);
    enterManagementCompany($company)->assertRedirect();

    $memberUser = User::factory()->customer()->create([
        'name' => 'Accepted Member',
        'email' => 'accepted.member@example.com',
        'password' => Hash::make('member-secret-pass'),
    ]);
    $membership = ownerPanelWorkspace()->addMembership($company, $memberUser, 'Join');
    ownerPanelWorkspace()->assignBranch($membership, $headOffice, 'Assign branch');

    $this->get(route('owner.companies.users.show', [
        'company' => $company,
        'membership' => $membership,
    ]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/users/show')
            ->where('membership.is_owner', false)
            ->where('canManage', true));

    $this->post(route('owner.companies.users.assign-role', [
        'company' => $company,
        'membership' => $membership,
        'branch' => $headOffice,
    ]), [
        'role_id' => $role->id,
        'remark' => 'Grant clerk',
    ])->assertRedirect(route('owner.users.manage', [
        'user' => $memberUser,
    ]));

    $roleAssignment = BranchRoleAssignment::query()
        ->where('company_membership_id', $membership->id)
        ->whereNull('deactivated_at')
        ->firstOrFail();

    expect($roleAssignment->role_id)->toBe($role->id);

    $this->post(route('owner.companies.users.roles.revoke', [
        'company' => $company,
        'roleAssignment' => $roleAssignment,
    ]), [
        'remark' => 'Revoke clerk',
    ])->assertRedirect();

    expect($roleAssignment->fresh()->isActive())->toBeFalse();

    $this->post(route('owner.companies.users.deactivate', [
        'company' => $company,
        'membership' => $membership,
    ]), [
        'remark' => 'Left company',
    ])->assertRedirect(route('owner.users.manage', ['user' => $memberUser]));

    expect($membership->fresh()->isActive())->toBeFalse();
});

test('owner cannot deactivate own membership or escalate member via owner routes', function () {
    ['owner' => $owner, 'company' => $company, 'headOffice' => $headOffice] = createManagedOwnerWorkspace();
    $ownerMembership = CompanyMembership::query()
        ->where('company_id', $company->id)
        ->where('user_id', $owner->id)
        ->firstOrFail();

    $member = User::factory()->customer()->create([
        'password' => Hash::make('member-secret'),
    ]);
    $membership = ownerPanelWorkspace()->addMembership($company, $member, 'Join');
    ownerPanelWorkspace()->assignBranch($membership, $headOffice, 'Assign');

    loginOwnerPanelCustomer($owner);
    enterManagementCompany($company)->assertRedirect();

    $this->from(route('owner.companies.users.show', [
        'company' => $company,
        'membership' => $ownerMembership,
    ]))
        ->post(route('owner.companies.users.deactivate', [
            'company' => $company,
            'membership' => $ownerMembership,
        ]), [
            'remark' => 'Self deactivate',
        ])
        ->assertSessionHasErrors('remark');

    loginOwnerPanelCustomer($member, 'member-secret');
    $this->post(route('owner.users.store.global'), [
        'name' => 'Evil User',
        'email' => 'evil@example.com',
        'password' => 'EvilSecret123!',
        'password_confirmation' => 'EvilSecret123!',
    ])->assertForbidden();
});

test('owner cannot manage another company memberships and audit is company scoped', function () {
    ['owner' => $ownerA, 'company' => $companyA] = createManagedOwnerWorkspace('Alpha Co');
    ['owner' => $ownerB, 'company' => $companyB, 'headOffice' => $headOfficeB] = createManagedOwnerWorkspace('Beta Co');

    $memberB = User::factory()->customer()->create([
        'password' => Hash::make('member-secret'),
    ]);
    $membershipB = ownerPanelWorkspace()->addMembership($companyB, $memberB, 'Join B');
    ownerPanelWorkspace()->assignBranch($membershipB, $headOfficeB, 'Assign B');

    loginOwnerPanelCustomer($ownerA);
    enterManagementCompany($companyA)->assertRedirect();

    $this->get(route('owner.companies.users.show', [
        'company' => $companyA,
        'membership' => $membershipB,
    ]))->assertNotFound();

    $this->post(route('workspace.context.company', ['company' => $companyB]))->assertForbidden();

    $this->get(route('owner.companies.audit', $companyA))
        ->assertRedirect(route('owner.audit.all', ['company' => $companyA->id]));

    $foreignCount = AuditEntry::query()->where('company_id', $companyB->id)->count();
    expect($foreignCount)->toBeGreaterThan(0);

    $this->get(route('owner.audit.all', ['company' => $companyA->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/audit/all')
            ->where('entries.meta.total', AuditEntry::query()->where('company_id', $companyA->id)->count()));

    expect($ownerB->id)->not->toBe($ownerA->id);
});
