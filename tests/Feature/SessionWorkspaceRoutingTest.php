<?php

use App\Domains\Company\CompanyWorkspaceService;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use App\Support\Workspace\WorkspaceSession;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
    TenantContextHolder::clear();
});

afterEach(function () {
    TenantContextHolder::clear();
});

function sessionRoutingLogin(User $user, string $password = 'owner-secret'): void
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

test('owner dashboard uses /dashboard and requires ownership', function () {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    app(CompanyWorkspaceService::class)->createCompany($owner, 'Session Route Co');

    sessionRoutingLogin($owner);

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('owner/home'));

    expect(url('/dashboard'))->toEndWith('/dashboard');
    expect(route('dashboard'))->toEndWith('/dashboard');
});

test('legacy session-scoped management routes redirect to owner lists', function () {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Context Co');

    sessionRoutingLogin($owner);

    $this->get(route('owner.settings'))
        ->assertRedirect('/companies');

    enterManagementCompany($company, internalRoute('owner.companies.settings', ['company' => $company]))
        ->assertRedirect(internalRoute('owner.companies.settings', ['company' => $company]));

    $this->get(route('owner.companies.settings', $company))->assertOk();
    $this->get(route('owner.companies.subscription', $company))->assertOk();
});

test('company context accepts absolute same-origin redirect and rejects external targets', function () {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Redirect Co');

    sessionRoutingLogin($owner);

    enterManagementCompany($company, route('owner.companies.settings', $company))
        ->assertRedirect(internalRoute('owner.companies.settings', ['company' => $company]));

    $this->post(route('workspace.context.company', ['company' => $company]), [
        'redirect' => 'https://evil.example/phish',
    ])->assertSessionHasErrors('redirect');

    $this->post(route('workspace.context.company', ['company' => $company]), [
        'redirect' => '//evil.example/phish',
    ])->assertSessionHasErrors('redirect');
});

test('branch routes resolve from session and reject missing context', function () {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Branch Session Co');
    $branch = $company->branches()->firstOrFail();

    sessionRoutingLogin($owner);

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('owner/home'));

    enterBranchWorkspace($company, $branch)->assertRedirect(route('dashboard'));

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/dashboard')
            ->where('company.id', $company->id)
            ->where('branch.id', $branch->id)
            ->where('links.dashboard', internalRoute('dashboard'))
            ->where('links.settings', internalRoute('branch.settings')));
    $this->get(route('branch.masters.index'))
        ->assertRedirect(route('branch.parties.index'));
    $this->get(route('branch.parties.index'))->assertOk();
});

test('global branches enter panel posts context then opens selected branch dashboard', function () {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Enter Panel Co', 'Alpha');
    $alpha = $company->branches()->where('name', 'Alpha')->firstOrFail();
    $beta = $company->branches()->create([
        'name' => 'Beta',
        'created_by_user_id' => $owner->id,
    ]);

    sessionRoutingLogin($owner);

    enterBranchWorkspace($company, $alpha, internalRoute('dashboard'))
        ->assertRedirect(internalRoute('dashboard'));

    expect(session(WorkspaceSession::BRANCH_KEY))->toBe($alpha->id);

    $this->get(route('owner.branches.all'))->assertForbidden();

    $versionAfterEnter = (int) session(WorkspaceSession::VERSION_KEY, 0);

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/dashboard')
            ->where('branch.id', $alpha->id)
            ->where('branch.name', 'Alpha')
            ->where('company.name', 'Enter Panel Co'));

    expect((int) session(WorkspaceSession::VERSION_KEY, 0))->toBe($versionAfterEnter);

    $this->post(route('workspace.context.branch', [
        'company' => $company,
        'branch' => $beta,
    ]), [
        'redirect' => internalRoute('dashboard'),
    ])->assertStatus(409);

    $this->post(route('workspace.context.leave-branch'))->assertRedirect(route('dashboard'));

    enterBranchWorkspace($company, $beta, internalRoute('dashboard'))
        ->assertRedirect(internalRoute('dashboard'));

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('branch.id', $beta->id)
            ->where('branch.name', 'Beta'));

    $this->post(route('branch.parties.store'), [
        'name' => 'Context Party',
        'contact_number' => '9000033333',
        'state' => 'MH',
        'city' => 'Pune',
        'roles' => [
            ['role' => 'customer', 'attributes' => []],
        ],
        'remark' => 'Created after branch switch',
    ])->assertSessionHasNoErrors()->assertRedirect();

    $this->assertDatabaseHas('parties', [
        'name' => 'Context Party',
        'company_id' => $company->id,
    ]);
});

test('deactivated branch cannot be entered via context switch while another branch is active', function () {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Deact Branch Co', 'Keep');
    $keep = $company->branches()->where('name', 'Keep')->firstOrFail();
    $dead = $company->branches()->create([
        'name' => 'Dead',
        'created_by_user_id' => $owner->id,
        'deactivated_at' => now(),
    ]);

    sessionRoutingLogin($owner);
    enterBranchWorkspace($company, $keep)->assertRedirect();

    $this->post(route('workspace.context.branch', [
        'company' => $company,
        'branch' => $dead,
    ]), [
        'redirect' => internalRoute('dashboard'),
    ])->assertStatus(409);
});

test('owner may enter a deactivated branch after leaving the current branch', function () {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Resolve Work Co', 'Keep');
    $dead = $company->branches()->create([
        'name' => 'Dead',
        'created_by_user_id' => $owner->id,
        'deactivated_at' => now(),
    ]);

    sessionRoutingLogin($owner);

    enterBranchWorkspace($company, $dead)->assertRedirect(route('dashboard'));
    expect(session(WorkspaceSession::BRANCH_KEY))->toBe($dead->id);
});

test('branch context switch denied for foreign company', function () {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $other = User::factory()->customer()->create();
    $workspace = app(CompanyWorkspaceService::class);
    $workspace->createCompany($owner, 'Mine Co');
    $foreign = $workspace->createCompany($other, 'Foreign Co');
    $foreignBranch = $foreign->branches()->firstOrFail();

    sessionRoutingLogin($owner);

    $this->post(route('workspace.context.branch', [
        'company' => $foreign,
        'branch' => $foreignBranch,
    ]))->assertForbidden();
});

test('stale workspace context version rejects mutations', function () {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Version Co');
    $branch = $company->branches()->firstOrFail();

    sessionRoutingLogin($owner);
    enterBranchWorkspace($company, $branch)->assertRedirect();

    $versionBefore = (int) session(WorkspaceSession::VERSION_KEY, 0);
    $this->post(route('workspace.context.leave-branch'))->assertRedirect();
    enterBranchWorkspace($company, $branch)->assertRedirect();

    $this->withHeaders(['X-Workspace-Context-Version' => (string) $versionBefore])
        ->post(route('branch.parties.store'), [
            'name' => 'Stale Party',
        ])
        ->assertStatus(409);
});

test('legacy owner and branch uuid urls do not silently switch context', function () {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Legacy Co');
    $branch = $company->branches()->firstOrFail();

    sessionRoutingLogin($owner);

    $this->get('/owner')->assertRedirect('/dashboard');
    $this->get('/owner/companies')->assertRedirect('/companies');
    $this->get("/owner/companies/{$company->id}/settings")
        ->assertRedirect('/companies');

    $this->get("/branch/companies/{$company->id}/branches/{$branch->id}")
        ->assertRedirect(route('workspace.landing'));
});

test('internal users cannot access owner panel routes', function () {
    $internal = User::factory()->internal()->create([
        'password' => Hash::make('internal-secret'),
        'email_verified_at' => now(),
    ]);
    sessionRoutingLogin($internal, 'internal-secret');

    $this->get(route('owner.companies.index'))->assertForbidden();
    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('dashboard'));
});
