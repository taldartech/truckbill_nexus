<?php

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Identity\Enums\IdentityType;
use App\Models\BranchAssignment;
use App\Models\BranchRoleAssignment;
use App\Models\CompanyMembership;
use App\Models\Invitation;
use App\Models\Role;
use App\Models\User;
use App\Support\Outbox\OutboxMessage;
use App\Support\Tenant\TenantContextHolder;
use App\Support\Workspace\WorkspaceSession;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    TenantContextHolder::clear();
    $this->seed(RbacSeeder::class);
    $this->workspace = app(CompanyWorkspaceService::class);
});

afterEach(function () {
    TenantContextHolder::clear();
});

function loginOwnerForUserCreate(User $user, string $password = 'owner-secret'): TestResponse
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

    return $response;
}

test('owner can open global add user form with company preselect', function () {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $company = $this->workspace->createCompany($owner, 'Create User Co', 'Main');

    loginOwnerForUserCreate($owner);

    $this->get(route('owner.users.create.global', ['company' => $company->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/users/create')
            ->where('preselectedCompanyId', $company->id)
            ->has('passwordRules')
            ->where('links.store', route('owner.users.store.global')));

    $this->get(route('owner.users.all'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('links.create')
            ->where('canManage', true));
});

test('owner can create user directly with password and branch roles and user can log in immediately', function () {
    Mail::fake();

    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $company = $this->workspace->createCompany($owner, 'Direct Create Co', 'North');
    $branch = $company->branches()->where('name', 'North')->firstOrFail();
    $role = Role::query()->where('slug', 'customer.viewer')->firstOrFail();

    loginOwnerForUserCreate($owner);
    $outboxCountBefore = OutboxMessage::query()->count();

    $this->post(route('owner.users.store.global'), [
        'name' => 'Direct Member',
        'email' => 'direct-member@example.test',
        'password' => 'MemberPass123!',
        'password_confirmation' => 'MemberPass123!',
        'companies' => [
            [
                'company_id' => $company->id,
                'assignments' => [
                    [
                        'branch_id' => $branch->id,
                        'role_id' => $role->id,
                    ],
                ],
            ],
        ],
    ])->assertRedirect(route('owner.users.all', ['company' => $company->id]));

    $createdUser = User::query()
        ->where('email', 'direct-member@example.test')
        ->first();

    expect($createdUser)->not->toBeNull()
        ->and($createdUser->name)->toBe('Direct Member')
        ->and($createdUser->identity_type)->toBe(IdentityType::Customer)
        ->and($createdUser->password)->not->toBe('MemberPass123!')
        ->and(Hash::check('MemberPass123!', (string) $createdUser->password))->toBeTrue();

    $membership = CompanyMembership::query()
        ->where('company_id', $company->id)
        ->where('user_id', $createdUser->id)
        ->whereNull('deactivated_at')
        ->first();

    expect($membership)->not->toBeNull();
    expect(BranchAssignment::query()->where('company_membership_id', $membership->id)->where('branch_id', $branch->id)->exists())->toBeTrue();
    expect(BranchRoleAssignment::query()->where('company_membership_id', $membership->id)->where('branch_id', $branch->id)->where('role_id', $role->id)->exists())->toBeTrue();

    expect(Invitation::query()->where('email', 'direct-member@example.test')->exists())->toBeFalse();
    expect(OutboxMessage::query()->count())->toBe($outboxCountBefore);
    Mail::assertNothingSent();
    Mail::assertNothingQueued();

    // Newly created user can log in directly without any invitation or email verification step.
    $this->post(route('logout'));
    $this->post(route('login.store'), [
        'email' => 'direct-member@example.test',
        'password' => 'MemberPass123!',
    ])->assertRedirect();
    expect(auth()->id())->toBe($createdUser->id);
});

test('owner can create new user across multiple companies and duplicate email is blocked with exact error', function () {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $companyA = $this->workspace->createCompany($owner, 'Alpha Co', 'Branch A');
    $companyB = $this->workspace->createCompany($owner, 'Beta Co', 'Branch B');
    $companyC = $this->workspace->createCompany($owner, 'Gamma Co', 'Branch C');
    $branchA = $companyA->branches()->where('name', 'Branch A')->firstOrFail();
    $branchB = $companyB->branches()->where('name', 'Branch B')->firstOrFail();
    $branchC = $companyC->branches()->where('name', 'Branch C')->firstOrFail();
    $role = Role::query()->where('slug', 'customer.operator')->firstOrFail();

    loginOwnerForUserCreate($owner);

    // Multi-company creation in one submit creates one User and memberships for both companies.
    $this->post(route('owner.users.store.global'), [
        'name' => 'Multi Co User',
        'email' => 'multi-co@example.test',
        'password' => 'MultiPass123!',
        'password_confirmation' => 'MultiPass123!',
        'companies' => [
            [
                'company_id' => $companyA->id,
                'assignments' => [['branch_id' => $branchA->id, 'role_id' => $role->id]],
            ],
            [
                'company_id' => $companyB->id,
                'assignments' => [['branch_id' => $branchB->id, 'role_id' => $role->id]],
            ],
        ],
    ])->assertRedirect(route('owner.users.all', ['company' => $companyA->id]));

    $multiUser = User::query()->where('email', 'multi-co@example.test')->sole();
    expect(CompanyMembership::query()->where('user_id', $multiUser->id)->count())->toBe(2);

    $passwordHashBefore = $multiUser->getAuthPassword();

    // Duplicate email submission on Create User must fail with "This email already exists."
    // and leave the existing account, name, password, and company assignments untouched.
    $this->from(route('owner.users.create.global'))
        ->post(route('owner.users.store.global'), [
            'name' => 'Hijack Name',
            'email' => 'multi-co@example.test',
            'password' => 'DifferentPass123!',
            'password_confirmation' => 'DifferentPass123!',
            'companies' => [
                [
                    'company_id' => $companyC->id,
                    'assignments' => [['branch_id' => $branchC->id, 'role_id' => $role->id]],
                ],
            ],
        ])
        ->assertRedirect(route('owner.users.create.global'))
        ->assertSessionHasErrors(['email' => 'This email already exists.']);

    $freshMulti = $multiUser->fresh();
    expect($freshMulti->name)->toBe('Multi Co User')
        ->and($freshMulti->getAuthPassword())->toBe($passwordHashBefore)
        ->and(CompanyMembership::query()->where('user_id', $multiUser->id)->count())->toBe(2)
        ->and(CompanyMembership::query()->where('user_id', $multiUser->id)->where('company_id', $companyC->id)->exists())->toBeFalse();
});

test('owner can assign existing user to another company without changing details, password, or previous companies', function () {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $companyA = $this->workspace->createCompany($owner, 'First Co', 'Branch 1');
    $companyB = $this->workspace->createCompany($owner, 'Second Co', 'Branch 2');
    $branch1 = $companyA->branches()->where('name', 'Branch 1')->firstOrFail();
    $branch2 = $companyB->branches()->where('name', 'Branch 2')->firstOrFail();
    $role = Role::query()->where('slug', 'customer.operator')->firstOrFail();

    $member = User::factory()->customer()->create([
        'name' => 'Existing Member',
        'email' => 'existing-member@example.test',
        'password' => Hash::make('SameSecret123!'),
        'email_verified_at' => now(),
    ]);
    $membershipA = $this->workspace->addMembership($companyA, $member, 'Initial');
    $this->workspace->assignBranch($membershipA, $branch1, 'Initial branch');
    $passwordHashBefore = $member->getAuthPassword();

    loginOwnerForUserCreate($owner);

    // Assign form lists Company A as read-only assignedCompanies and excludes it from companyOptions.
    $this->get(route('owner.users.assign-company', ['user' => $member]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/users/assign-company')
            ->where('targetUser.name', 'Existing Member')
            ->where('targetUser.email', 'existing-member@example.test')
            ->has('assignedCompanies', 1)
            ->where('assignedCompanies.0.company.id', $companyA->id)
            ->has('companyOptions', 1)
            ->where('companyOptions.0.id', $companyB->id));

    // Duplicate assignment to Company A is rejected on the backend.
    $this->from(route('owner.users.assign-company', ['user' => $member]))
        ->post(route('owner.users.assign-company.store', ['user' => $member]), [
            'companies' => [
                [
                    'company_id' => $companyA->id,
                    'assignments' => [['branch_id' => $branch1->id, 'role_id' => $role->id]],
                ],
            ],
        ])
        ->assertRedirect(route('owner.users.assign-company', ['user' => $member]))
        ->assertSessionHasErrors('companies');

    // Valid assignment to Company B succeeds and preserves details, password, and Company A.
    $this->post(route('owner.users.assign-company.store', ['user' => $member]), [
        'companies' => [
            [
                'company_id' => $companyB->id,
                'assignments' => [['branch_id' => $branch2->id, 'role_id' => $role->id]],
            ],
        ],
    ])->assertRedirect(route('owner.users.manage', ['user' => $member]));

    $freshMember = $member->fresh();
    expect($freshMember->name)->toBe('Existing Member')
        ->and($freshMember->email)->toBe('existing-member@example.test')
        ->and($freshMember->getAuthPassword())->toBe($passwordHashBefore)
        ->and(CompanyMembership::query()->where('user_id', $member->id)->where('company_id', $companyA->id)->whereNull('deactivated_at')->exists())->toBeTrue()
        ->and(CompanyMembership::query()->where('user_id', $member->id)->where('company_id', $companyB->id)->whereNull('deactivated_at')->exists())->toBeTrue();

    // User can still log in with the same password after being assigned to another company.
    $this->post(route('logout'));
    $this->post(route('login.store'), [
        'email' => 'existing-member@example.test',
        'password' => 'SameSecret123!',
    ])->assertRedirect();
    expect(auth()->id())->toBe($member->id);
});

test('global user create validates password confirmation, required new-user fields, and internal boundary', function () {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $company = $this->workspace->createCompany($owner, 'Validation Co', 'Main');
    $branch = $company->branches()->where('name', 'Main')->firstOrFail();
    $role = Role::query()->where('slug', 'customer.viewer')->firstOrFail();
    $internal = User::factory()->internal()->create(['email' => 'internal@example.test']);

    loginOwnerForUserCreate($owner);

    $this->from(route('owner.users.create.global'))
        ->post(route('owner.users.store.global'), [
            'name' => 'Mismatch User',
            'email' => 'mismatch@example.test',
            'password' => 'SecretPass123!',
            'password_confirmation' => 'DifferentPass123!',
            'companies' => [
                [
                    'company_id' => $company->id,
                    'assignments' => [['branch_id' => $branch->id, 'role_id' => $role->id]],
                ],
            ],
        ])
        ->assertRedirect(route('owner.users.create.global'))
        ->assertSessionHasErrors('password');

    $this->from(route('owner.users.create.global'))
        ->post(route('owner.users.store.global'), [
            'email' => 'missing-fields@example.test',
            'companies' => [
                [
                    'company_id' => $company->id,
                    'assignments' => [['branch_id' => $branch->id, 'role_id' => $role->id]],
                ],
            ],
        ])
        ->assertRedirect(route('owner.users.create.global'))
        ->assertSessionHasErrors(['name', 'password']);

    $this->from(route('owner.users.create.global'))
        ->post(route('owner.users.store.global'), [
            'name' => 'Internal Attempt',
            'email' => $internal->email,
            'password' => 'SecretPass123!',
            'password_confirmation' => 'SecretPass123!',
            'companies' => [
                [
                    'company_id' => $company->id,
                    'assignments' => [['branch_id' => $branch->id, 'role_id' => $role->id]],
                ],
            ],
        ])
        ->assertRedirect(route('owner.users.create.global'))
        ->assertSessionHasErrors(['email' => 'This email already exists.']);

    expect(User::query()->whereIn('email', ['mismatch@example.test', 'missing-fields@example.test'])->exists())->toBeFalse();
});

test('company users listing redirects to global register with company filter', function () {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $company = $this->workspace->createCompany($owner, 'Redirect Users Co', 'Main');

    loginOwnerForUserCreate($owner);
    enterManagementCompany($company)->assertRedirect();

    $this->get(route('owner.users'))
        ->assertRedirect(route('owner.users.all', ['company' => $company->id]));
});

test('company row action urls use filtered global registers without session', function () {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $company = $this->workspace->createCompany($owner, 'Action URL Co', 'Main');

    loginOwnerForUserCreate($owner);

    $usersUrl = internalRoute('owner.users.all', ['company' => $company->id]);
    $branchesUrl = internalRoute('owner.branches.all', ['company' => $company->id]);
    $auditUrl = internalRoute('owner.audit.all', ['company' => $company->id]);
    $subscriptionUrl = internalRoute('owner.companies.subscription', ['company' => $company]);

    $this->get(route('owner.companies.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('companies.data.0.urls.users', $usersUrl)
            ->where('companies.data.0.urls.branches', $branchesUrl)
            ->where('companies.data.0.urls.audit', $auditUrl)
            ->where('companies.data.0.urls.subscription', $subscriptionUrl));

    expect(session(WorkspaceSession::COMPANY_KEY))->toBeNull();

    $this->get($usersUrl)
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('owner/users/all'));

    $this->get($branchesUrl)
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('owner/branches/all'));

    $this->get($auditUrl)
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('owner/audit/all'));

    $this->get($subscriptionUrl)
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/subscription/overview')
            ->where('company.id', $company->id));
});
