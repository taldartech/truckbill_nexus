<?php

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\RoleAssignmentService;
use App\Models\Role;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use App\Support\Workspace\WorkspaceSession;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    TenantContextHolder::clear();
});

afterEach(function () {
    TenantContextHolder::clear();
});

function loginRootCustomer(User $user, string $password = 'password'): TestResponse
{
    $response = test()->post(route('login.store'), [
        'email' => $user->email,
        'password' => $password,
    ]);
    $response->assertRedirect();
    foreach ($response->headers->getCookies() as $cookie) {
        test()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    }

    return $response;
}

test('unauthenticated visitors are redirected from the root URL to login', function () {
    $this->get(route('home'))
        ->assertRedirect(route('login'));
});

test('unauthenticated root visits land on login without a redirect loop', function () {
    $this->followingRedirects()
        ->get(route('home'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('auth/login'));
});

test('authenticated internal users are redirected from the root URL to the dashboard', function () {
    $internal = User::factory()->superAdmin()->create();

    $this->actingAs($internal)
        ->get(route('home'))
        ->assertRedirect(route('dashboard'));

    $this->get(route('dashboard'))->assertOk();
});

test('authenticated owners are redirected from the root URL to the owner dashboard', function () {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('password'),
    ]);
    app(CompanyWorkspaceService::class)->createCompany($owner, 'Root Owner Co');

    loginRootCustomer($owner)->assertRedirect(route('dashboard'));

    $this->get(route('home'))
        ->assertRedirect(route('dashboard'));

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('owner/home'));
});

test('authenticated owners keep an active branch session when visiting the root URL', function () {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('password'),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Root Branch Co');
    $branch = $company->branches()->where('name', 'Head Office')->firstOrFail();

    loginRootCustomer($owner);
    seedBranchSession($company, $branch);

    $this->get(route('home'))
        ->assertRedirect(route('dashboard'));

    expect(session(WorkspaceSession::BRANCH_KEY))->toBe($branch->id);

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/dashboard')
            ->where('workspace.active_company_id', $company->id)
            ->where('branch.id', $branch->id));
});

test('authenticated branch users with an active session keep that branch when visiting the root URL', function () {
    $owner = User::factory()->customer()->create();
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Member Session Co');
    $branch = $company->branches()->where('name', 'Head Office')->firstOrFail();
    $member = User::factory()->customer()->create([
        'password' => Hash::make('password'),
    ]);
    $membership = app(CompanyWorkspaceService::class)->addMembership($company, $member, 'Join');
    $assignment = app(CompanyWorkspaceService::class)->assignBranch($membership, $branch, 'Assign');
    app(RoleAssignmentService::class)->assignCustomerBranchRole(
        $owner,
        $membership,
        $branch,
        $assignment,
        Role::query()
            ->where('domain', PermissionDomain::Customer->value)
            ->where('slug', 'customer.viewer')
            ->firstOrFail(),
        'Grant viewer for branch panel',
    );

    loginRootCustomer($member);
    seedBranchSession($company, $branch);

    $this->get(route('home'))
        ->assertRedirect(route('dashboard'));

    expect(session(WorkspaceSession::BRANCH_KEY))->toBe($branch->id);
});

test('authenticated branch users with multiple authorized branches are sent to workspace selection', function () {
    $owner = User::factory()->customer()->create();
    $workspace = app(CompanyWorkspaceService::class);
    $company = $workspace->createCompany($owner, 'Member Select Co');
    $headOffice = $company->branches()->where('name', 'Head Office')->firstOrFail();
    $secondBranch = $workspace->createBranch($company, 'Surat Hub');
    $member = User::factory()->customer()->create([
        'password' => Hash::make('password'),
    ]);
    $membership = $workspace->addMembership($company, $member, 'Join');
    $headOfficeAssignment = $workspace->assignBranch($membership, $headOffice, 'Assign HO');
    $secondAssignment = $workspace->assignBranch($membership, $secondBranch, 'Assign Surat');
    $role = Role::query()
        ->where('domain', PermissionDomain::Customer->value)
        ->where('slug', 'customer.admin')
        ->firstOrFail();
    $roles = app(RoleAssignmentService::class);
    $roles->assignCustomerBranchRole($owner, $membership, $headOffice, $headOfficeAssignment, $role, 'Admin HO');
    $roles->assignCustomerBranchRole($owner, $membership, $secondBranch, $secondAssignment, $role, 'Admin Surat');

    loginRootCustomer($member)
        ->assertRedirect(route('workspace.branches.select', ['company' => $company]));

    $this->get(route('home'))
        ->assertRedirect(route('workspace.branches.select', ['company' => $company]));
});

test('deactivated authenticated users are redirected from the root URL to login', function () {
    $user = User::factory()->customer()->deactivated()->create();

    $this->actingAs($user)
        ->get(route('home'))
        ->assertRedirect(route('login'));
});

test('login remains available after the public welcome page is removed', function () {
    $this->get(route('login'))->assertOk();
    $this->get(route('password.request'))->assertOk();
});
