<?php

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\RoleAssignmentService;
use App\Models\Role;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use App\Support\Workspace\WorkspaceSession;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
    TenantContextHolder::clear();
    (new RbacSeeder)->run();
});

afterEach(function () {
    TenantContextHolder::clear();
});

function panelSessionLogin(User $user, string $password = 'owner-secret'): void
{
    if (auth()->check()) {
        test()->post(route('logout'));
    }

    $response = test()->post(route('login.store'), [
        'email' => $user->email,
        'password' => $password,
    ]);
    $response->assertRedirect();
    foreach ($response->headers->getCookies() as $cookie) {
        test()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    }
}

function panelSessionCustomerRole(string $slug): Role
{
    return Role::query()
        ->where('domain', PermissionDomain::Customer->value)
        ->where('slug', $slug)
        ->firstOrFail();
}

test('owner login without branch context opens the owner dashboard', function () {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    app(CompanyWorkspaceService::class)->createCompany($owner, 'Owner Login Co');

    panelSessionLogin($owner);

    expect(session(WorkspaceSession::BRANCH_KEY))->toBeNull();

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/home')
            ->where('workspace.panel', 'owner')
            ->where('workspace.active_branch_id', null));
});

test('entering and exiting a branch switches dashboard and sidebar context', function () {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Enter Exit Co', 'Alpha');
    $branch = $company->branches()->where('name', 'Alpha')->firstOrFail();

    panelSessionLogin($owner);

    enterBranchWorkspace($company, $branch)->assertRedirect(route('dashboard'));

    expect(session(WorkspaceSession::BRANCH_KEY))->toBe($branch->id);

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/dashboard')
            ->where('branch.id', $branch->id)
            ->where('workspace.panel', 'branch')
            ->where('workspace.active_branch_id', $branch->id)
            ->where('workspace.active_company_id', $company->id));

    $this->post(route('workspace.context.leave-branch'))
        ->assertRedirect(route('dashboard'));

    expect(session(WorkspaceSession::BRANCH_KEY))->toBeNull();

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/home')
            ->where('workspace.panel', 'owner')
            ->where('workspace.active_branch_id', null));
});

test('branch session persists after refresh and navigation', function () {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Persist Co');
    $branch = $company->branches()->firstOrFail();

    panelSessionLogin($owner);
    enterBranchWorkspace($company, $branch)->assertRedirect();

    $this->get(route('dashboard'))->assertOk();
    $this->get(route('branch.parties.index'))->assertOk();
    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('branch.id', $branch->id));

    expect(session(WorkspaceSession::BRANCH_KEY))->toBe($branch->id);
});

test('owner panel routes are blocked while a branch is active', function () {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Owner Block Co');
    $branch = $company->branches()->firstOrFail();

    panelSessionLogin($owner);
    enterBranchWorkspace($company, $branch)->assertRedirect();

    $this->get(route('owner.companies.index'))->assertForbidden();
    $this->get(route('owner.branches.all'))->assertForbidden();
    $this->get(route('owner.users.all'))->assertForbidden();
    $this->get(route('owner.subscriptions.index'))->assertForbidden();
    $this->get(route('owner.companies.settings', $company))->assertForbidden();
    $this->get(route('owner.audit.all'))->assertForbidden();
    $this->get(route('owner.print-configuration.index'))->assertForbidden();
    $this->get('/management/companies')->assertRedirect('/companies');
    $this->get('/companies')->assertForbidden();
});

test('branch panel routes are blocked without branch context', function () {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    app(CompanyWorkspaceService::class)->createCompany($owner, 'Branch Block Co');

    panelSessionLogin($owner);

    $this->get(route('branch.lorry-receipts.index'))->assertRedirect(route('dashboard'));
    $this->get(route('branch.lorry-receipts.create'))->assertRedirect(route('dashboard'));
    $this->get('/broker/lorry-hires')->assertRedirect(route('dashboard'));
    $this->post(route('branch.lorry-receipts.store'), [])->assertStatus(409);
});

test('owner cannot enter another branch while a branch session is active', function () {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Switch Guard Co', 'Alpha');
    $alpha = $company->branches()->where('name', 'Alpha')->firstOrFail();
    $beta = $company->branches()->create([
        'name' => 'Beta',
        'created_by_user_id' => $owner->id,
    ]);

    panelSessionLogin($owner);
    enterBranchWorkspace($company, $alpha)->assertRedirect();

    $this->post(route('workspace.context.branch', [
        'company' => $company,
        'branch' => $beta,
    ]))->assertStatus(409);

    expect(session(WorkspaceSession::BRANCH_KEY))->toBe($alpha->id);
});

test('employee cannot open the owner panel or exit into it', function () {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Employee Co');
    $branch = $company->branches()->firstOrFail();
    $member = User::factory()->customer()->create([
        'password' => Hash::make('member-secret'),
        'email_verified_at' => now(),
    ]);
    $workspace = app(CompanyWorkspaceService::class);
    $membership = $workspace->addMembership($company, $member, 'Join');
    $assignment = $workspace->assignBranch($membership, $branch, 'Assign');
    app(RoleAssignmentService::class)->assignCustomerBranchRole(
        $owner,
        $membership,
        $branch,
        $assignment,
        panelSessionCustomerRole('customer.viewer'),
        'Grant viewer',
    );

    panelSessionLogin($member, 'member-secret');

    $this->get(route('owner.companies.index'))->assertForbidden();
    $this->post(route('workspace.context.leave-branch'))->assertForbidden();
    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('branch/dashboard'));
});

test('unauthorized branch selection is rejected', function () {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $other = User::factory()->customer()->create([
        'password' => Hash::make('other-secret'),
        'email_verified_at' => now(),
    ]);
    $workspace = app(CompanyWorkspaceService::class);
    $workspace->createCompany($owner, 'Mine Co');
    $foreign = $workspace->createCompany($other, 'Foreign Co');
    $foreignBranch = $foreign->branches()->firstOrFail();

    panelSessionLogin($owner);

    $this->post(route('workspace.branches.enter', [
        'company' => $foreign,
        'branch' => $foreignBranch,
    ]))->assertForbidden();

    expect(session(WorkspaceSession::BRANCH_KEY))->toBeNull();
});

test('cross company branch session cannot read another tenant parties', function () {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $other = User::factory()->customer()->create([
        'email_verified_at' => now(),
    ]);
    $workspace = app(CompanyWorkspaceService::class);
    $company = $workspace->createCompany($owner, 'Tenant A');
    $branch = $company->branches()->firstOrFail();
    $foreign = $workspace->createCompany($other, 'Tenant B');

    panelSessionLogin($owner);
    enterBranchWorkspace($company, $branch)->assertRedirect();

    $this->post(route('branch.parties.store'), [
        'name' => 'Tenant A Party',
        'contact_number' => '9000011111',
        'state' => 'MH',
        'city' => 'Pune',
        'roles' => [
            ['role' => 'customer', 'attributes' => []],
        ],
        'remark' => 'Created in tenant A',
    ])->assertRedirect();

    $this->assertDatabaseHas('parties', [
        'name' => 'Tenant A Party',
        'company_id' => $company->id,
    ]);
    $this->assertDatabaseMissing('parties', [
        'name' => 'Tenant A Party',
        'company_id' => $foreign->id,
    ]);
});

test('stale form submissions after context change are rejected', function () {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Stale Co');
    $branch = $company->branches()->firstOrFail();

    panelSessionLogin($owner);
    enterBranchWorkspace($company, $branch)->assertRedirect();

    $versionBefore = (int) session(WorkspaceSession::VERSION_KEY, 0);

    $this->post(route('workspace.context.leave-branch'))->assertRedirect();
    enterBranchWorkspace($company, $branch)->assertRedirect();

    $this->withHeaders(['X-Workspace-Context-Version' => (string) $versionBefore])
        ->post(route('branch.parties.store'), [
            'name' => 'Stale Party',
        ])
        ->assertStatus(409);

    $this->assertDatabaseMissing('parties', ['name' => 'Stale Party']);
});

test('invalid deactivated company branch context is cleared for the owner', function () {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Deact Co');
    $branch = $company->branches()->firstOrFail();
    $sa = User::factory()->superAdmin()->create();

    panelSessionLogin($owner);
    enterBranchWorkspace($company, $branch)->assertRedirect();

    app(CompanyWorkspaceService::class)->deactivateCompany($sa, $company, 'Block branch panel');

    $this->get(route('branch.parties.index'))->assertRedirect(route('dashboard'));
    expect(session(WorkspaceSession::BRANCH_KEY))->toBeNull();

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('owner/home'));
});

test('legacy management and operations urls redirect without changing panel rules', function () {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Legacy Url Co');
    $branch = $company->branches()->firstOrFail();

    panelSessionLogin($owner);

    $this->get('/management')->assertRedirect('/dashboard');
    $this->get('/management/companies')->assertRedirect('/companies');
    $this->get('/operations')->assertRedirect('/dashboard');

    enterBranchWorkspace($company, $branch)->assertRedirect();

    $this->get('/management/companies')->assertRedirect('/companies');
    $this->get('/companies')->assertForbidden();
    $this->get('/operations')->assertRedirect('/dashboard');
    $this->get('/dashboard')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('branch/dashboard'));
});

test('owner can enter a deactivated branch of an active company while members cannot', function () {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Deactivated Branch Co');
    $branch = $company->branches()->firstOrFail();
    $member = User::factory()->customer()->create([
        'password' => Hash::make('member-secret'),
        'email_verified_at' => now(),
    ]);
    $workspace = app(CompanyWorkspaceService::class);
    $membership = $workspace->addMembership($company, $member, 'Join');
    $assignment = $workspace->assignBranch($membership, $branch, 'Assign');
    app(RoleAssignmentService::class)->assignCustomerBranchRole(
        $owner,
        $membership,
        $branch,
        $assignment,
        panelSessionCustomerRole('customer.viewer'),
        'Grant viewer',
    );
    $branch->forceFill(['deactivated_at' => now()])->save();

    panelSessionLogin($member, 'member-secret');
    $this->post(route('workspace.branches.enter', [
        'company' => $company,
        'branch' => $branch,
    ]))->assertForbidden();
    expect(session(WorkspaceSession::BRANCH_KEY))->toBeNull();

    panelSessionLogin($owner);
    enterBranchWorkspace($company, $branch)->assertRedirect(route('dashboard'));
    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/dashboard')
            ->where('workspace.active_branch_id', $branch->id));
});

test('customer without a company can open create company and is denied other owner routes', function () {
    $customer = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);

    panelSessionLogin($customer);

    $this->get(route('owner.companies.create'))->assertOk();
    $this->get(route('owner.companies.index'))->assertForbidden();
    $this->get(route('owner.users.all'))->assertForbidden();
});

test('owner leave-branch can continue to filtered owner audit logs', function () {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Audit Leave Co');
    $branch = $company->branches()->firstOrFail();

    panelSessionLogin($owner);
    enterBranchWorkspace($company, $branch)->assertRedirect();

    $this->get(route('owner.audit.all'))
        ->assertForbidden();

    $this->post(route('workspace.context.leave-branch'), [
        'intended' => '/audit-logs?q=party-1',
    ])->assertRedirect('/audit-logs?q=party-1');

    expect(session(WorkspaceSession::BRANCH_KEY))->toBeNull();

    $this->get('/audit-logs?q=party-1')->assertOk();
});

test('owner leave-branch rejects a non-audit intended redirect', function () {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Audit Leave Reject Co');
    $branch = $company->branches()->firstOrFail();

    panelSessionLogin($owner);
    enterBranchWorkspace($company, $branch)->assertRedirect();

    $this->post(route('workspace.context.leave-branch'), [
        'intended' => 'https://evil.example/audit-logs',
    ])->assertSessionHasErrors('redirect');

    expect(session(WorkspaceSession::BRANCH_KEY))->toBe($branch->id);
});

test('internal administrators keep the existing dashboard', function () {
    $internal = User::factory()->internal()->create([
        'password' => Hash::make('internal-secret'),
        'email_verified_at' => now(),
    ]);

    panelSessionLogin($internal, 'internal-secret');

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('dashboard'));
});
