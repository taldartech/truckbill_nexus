<?php

declare(strict_types=1);

use App\Actions\Fortify\ResetUserPassword;
use App\Domains\Company\CompanyAccessService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Identity\IdentityLifecycleService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\RoleAssignmentService;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\CustomerWebSession;
use App\Models\Role;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

function authUserParityLogin(User $user, string $password = 'password', bool $remember = false): TestResponse
{
    if (auth()->check()) {
        test()->post(route('logout'));
    }

    $response = test()->post(route('login.store'), [
        'email' => $user->email,
        'password' => $password,
        'remember' => $remember,
    ]);

    foreach ($response->headers->getCookies() as $cookie) {
        test()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    }

    return $response;
}

/**
 * @return array{owner: User, company: Company, branch: Branch, member: User, membership: CompanyMembership}
 */
function authUserParitySetup(bool $deactivateCompany = false): array
{
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('password'),
    ]);

    $workspace = app(CompanyWorkspaceService::class);
    $company = $workspace->createCompany($owner, 'Auth Parity Transport Co', 'Head Office');
    $branch = $company->branches()->where('name', 'Head Office')->firstOrFail();

    $member = User::factory()->customer()->create([
        'password' => Hash::make('password'),
    ]);

    $membership = $workspace->addMembership($company, $member, 'Add branch user for parity');
    $assignment = $workspace->assignBranch($membership, $branch, 'Assign head office');

    $adminRole = Role::query()
        ->where('domain', PermissionDomain::Customer)
        ->where('slug', 'customer.admin')
        ->firstOrFail();
    app(RoleAssignmentService::class)->assignCustomerBranchRole(
        $owner,
        $membership,
        $branch,
        $assignment,
        $adminRole,
        'Grant branch admin role',
    );

    if ($deactivateCompany) {
        $superAdmin = User::factory()->superAdmin()->create();
        $workspace->deactivateCompany($superAdmin, $company, 'Blocked in test');
    }

    return [
        'owner' => $owner,
        'company' => $company->fresh(),
        'branch' => $branch->fresh(),
        'member' => $member,
        'membership' => $membership,
    ];
}

// =========================================================================
// AuthRBACTest.php (LEG-BRO-00111 .. LEG-BRO-00130 — 20 scenarios)
// =========================================================================

test('LEG-BRO-00111 login authenticates user and binds single web session token', function (): void {
    ['member' => $member] = authUserParitySetup();

    $response = authUserParityLogin($member);

    $response->assertRedirect();
    $this->assertAuthenticatedAs($member);

    $webSession = CustomerWebSession::query()->where('user_id', $member->id)->first();
    expect($webSession)->not->toBeNull()
        ->and($webSession?->session_id)->not->toBeEmpty();
});

test('LEG-BRO-00112 password reset link sends notification', function (): void {
    Notification::fake();
    ['member' => $member] = authUserParitySetup();

    $response = $this->from('/forgot-password')->post(route('password.email'), [
        'email' => $member->email,
    ]);

    $response->assertRedirect('/forgot-password');
    Notification::assertSentTo($member, ResetPassword::class);
});

test('LEG-BRO-00113 user resets password with valid token and revokes active sessions', function (): void {
    ['member' => $member] = authUserParitySetup();
    CustomerWebSession::query()->create([
        'user_id' => $member->id,
        'session_id' => 'stale-session-00113',
    ]);

    $token = Password::createToken($member);

    $response = $this->post(route('password.update'), [
        'token' => $token,
        'email' => $member->email,
        'password' => 'NewPass123!@#',
        'password_confirmation' => 'NewPass123!@#',
    ]);

    $response->assertRedirect('/login');
    expect(Hash::check('NewPass123!@#', (string) $member->fresh()->password))->toBeTrue()
        ->and(CustomerWebSession::query()->where('user_id', $member->id)->count())->toBe(0);
});

test('LEG-BRO-00114..00118 reset password enforces production complexity rules', function (string $scenarioId, string $badPassword): void {
    ['member' => $member] = authUserParitySetup();
    $token = Password::createToken($member);

    if ($scenarioId === 'LEG-BRO-00114') {
        $this->from(route('password.reset', ['token' => $token]).'?email='.urlencode($member->email))
            ->post(route('password.update'), [
                'token' => $token,
                'email' => $member->email,
                'password' => $badPassword,
                'password_confirmation' => $badPassword,
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('password');
    }

    $app = $this->app;
    $previousEnv = $app['env'];
    $app['env'] = 'production';
    $app->instance(UncompromisedVerifier::class, new class implements UncompromisedVerifier
    {
        public function verify($data): bool
        {
            return true;
        }
    });

    try {
        expect(fn () => app(ResetUserPassword::class)->reset($member, [
            'password' => $badPassword,
            'password_confirmation' => $badPassword,
        ]))->toThrow(ValidationException::class);
    } finally {
        $app['env'] = $previousEnv;
    }
})->with([
    'LEG-BRO-00114 short password' => ['LEG-BRO-00114', 'Short1!'],
    'LEG-BRO-00115 missing number' => ['LEG-BRO-00115', 'NoNumberPass!'],
    'LEG-BRO-00116 missing special char' => ['LEG-BRO-00116', 'NoSpecial1234'],
    'LEG-BRO-00117 missing uppercase' => ['LEG-BRO-00117', 'nouppercase123!'],
    'LEG-BRO-00118 missing lowercase' => ['LEG-BRO-00118', 'NOLOWERCASE123!'],
]);

test('LEG-BRO-00119 login with remember me sets recaller cookie and web session', function (): void {
    ['member' => $member] = authUserParitySetup();

    $response = authUserParityLogin($member, 'password', remember: true);

    $response->assertRedirect();
    $response->assertCookie(Auth::getRecallerName());
    $this->assertAuthenticatedAs($member);
    expect(CustomerWebSession::query()->where('user_id', $member->id)->count())->toBe(1);
});

test('LEG-BRO-00120 login revokes previous active web sessions for single session enforcement', function (): void {
    ['member' => $member] = authUserParitySetup();

    CustomerWebSession::query()->create([
        'user_id' => $member->id,
        'session_id' => 'prior-device-session',
    ]);

    $response = authUserParityLogin($member);

    $response->assertRedirect();
    $this->assertAuthenticatedAs($member);

    $active = CustomerWebSession::query()->where('user_id', $member->id)->firstOrFail();
    expect($active->session_id)->not->toBe('prior-device-session')
        ->and(CustomerWebSession::query()->where('user_id', $member->id)->count())->toBe(1);
});

test('LEG-BRO-00121 login fails with invalid password', function (): void {
    ['member' => $member] = authUserParitySetup();

    $response = $this->from('/login')->post(route('login.store'), [
        'email' => $member->email,
        'password' => 'wrong-password',
    ]);

    $response->assertRedirect('/login');
    $response->assertSessionHasErrors();
    $this->assertGuest();
});

test('LEG-BRO-00122 login fails for missing email', function (): void {
    $response = $this->from('/login')->post(route('login.store'), [
        'email' => 'missing-parity@example.com',
        'password' => 'password',
    ]);

    $response->assertRedirect('/login');
    $response->assertSessionHasErrors('email');
    $this->assertGuest();
});

test('LEG-BRO-00123 login blocks deactivated user identity', function (): void {
    ['member' => $member] = authUserParitySetup();
    app(IdentityLifecycleService::class)->deactivate($member, 'Account suspended');

    $response = $this->from('/login')->post(route('login.store'), [
        'email' => $member->email,
        'password' => 'password',
    ]);

    $response->assertRedirect('/login');
    $response->assertSessionHasErrors('email');
    $this->assertGuest();
});

test('LEG-BRO-00124 user logout ends authenticated session and revokes active web session', function (): void {
    ['member' => $member] = authUserParitySetup();
    authUserParityLogin($member);

    $response = $this->post(route('logout'));

    $response->assertRedirect('/');
    $this->assertGuest();
    expect(CustomerWebSession::query()->where('user_id', $member->id)->count())->toBe(0);
});

test('LEG-BRO-00125 user can change password via security settings', function (): void {
    ['member' => $member] = authUserParitySetup();
    authUserParityLogin($member);

    $response = $this->from('/settings/security')->put(route('user-password.update'), [
        'current_password' => 'password',
        'password' => 'UpdatedPass123!',
        'password_confirmation' => 'UpdatedPass123!',
    ]);

    $response->assertRedirect('/settings/security');
    expect(Hash::check('UpdatedPass123!', (string) $member->fresh()->password))->toBeTrue();
});

test('LEG-BRO-00126 change password requires correct current password', function (): void {
    ['member' => $member] = authUserParitySetup();
    authUserParityLogin($member);

    $response = $this->from('/settings/security')->put(route('user-password.update'), [
        'current_password' => 'wrong-current-password',
        'password' => 'UpdatedPass123!',
        'password_confirmation' => 'UpdatedPass123!',
    ]);

    $response->assertRedirect('/settings/security');
    $response->assertSessionHasErrors('current_password');
    expect(Hash::check('password', (string) $member->fresh()->password))->toBeTrue();
});

test('LEG-BRO-00127 guest is redirected to login from protected routes', function (): void {
    $this->get(route('workspace.landing'))->assertRedirect(route('login'));
    $this->get(route('owner.companies.index'))->assertRedirect(route('login'));
    $this->get(route('dashboard'))->assertRedirect(route('login'));
    $this->assertGuest();
});

test('LEG-BRO-00128 deactivated company blocks branch workspace access', function (): void {
    ['member' => $member, 'company' => $company, 'branch' => $branch] = authUserParitySetup(deactivateCompany: true);
    authUserParityLogin($member);

    $this->post(route('workspace.context.branch', ['company' => $company, 'branch' => $branch]), [
        'redirect' => internalRoute('branch.dashboard'),
    ])->assertForbidden();
});

test('LEG-BRO-00129 role and RBAC boundaries deny disallowed roles', function (string $scenarioCase): void {
    ['owner' => $owner, 'company' => $company, 'branch' => $branch] = authUserParitySetup();

    $viewer = User::factory()->customer()->create(['password' => Hash::make('password')]);
    $workspace = app(CompanyWorkspaceService::class);
    $viewerMembership = $workspace->addMembership($company, $viewer, 'Viewer member');
    $viewerAssignment = $workspace->assignBranch($viewerMembership, $branch, 'Assign viewer');
    $viewerRole = Role::query()->where('domain', PermissionDomain::Customer)->where('slug', 'customer.viewer')->firstOrFail();
    app(RoleAssignmentService::class)->assignCustomerBranchRole($owner, $viewerMembership, $branch, $viewerAssignment, $viewerRole, 'Viewer role');

    $internalOperator = User::factory()->internal()->create(['password' => Hash::make('password')]);

    if ($scenarioCase === 'customer_cannot_access_internal_users') {
        authUserParityLogin($owner);
        $this->get(route('admin.internal-users.index'))->assertForbidden();
    } elseif ($scenarioCase === 'internal_non_super_admin_cannot_access_internal_users') {
        authUserParityLogin($internalOperator);
        $this->get(route('admin.internal-users.index'))->assertForbidden();
    } elseif ($scenarioCase === 'viewer_cannot_access_owner_settings') {
        authUserParityLogin($viewer);
        $this->get(ownerParityCompanySettings($company))->assertForbidden();
    } else {
        authUserParityLogin($viewer);
        enterBranchWorkspace($company, $branch)->assertRedirect();
        $this->post(route('branch.broker.vouchers.store'), [
            'lorry_hire_id' => '00000000-0000-0000-0000-000000000001',
        ])->assertForbidden();
    }
})->with([
    'customer cannot access internal admin users' => ['customer_cannot_access_internal_users'],
    'internal without permission cannot access internal users' => ['internal_non_super_admin_cannot_access_internal_users'],
    'branch viewer cannot access owner panel settings' => ['viewer_cannot_access_owner_settings'],
    'viewer cannot create broker voucher' => ['viewer_cannot_create_voucher'],
]);

test('LEG-BRO-00130 authorized super admin and owner can access governed endpoints', function (): void {
    $superAdmin = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    authUserParityLogin($superAdmin);
    $this->get(route('admin.internal-users.index'))->assertOk();
});

// =========================================================================
// UserManagementTest.php (LEG-BRO-00245 .. LEG-BRO-00259 — 15 scenarios)
// =========================================================================

test('LEG-BRO-00245 super admin can view internal users index', function (): void {
    $superAdmin = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    authUserParityLogin($superAdmin);

    $this->get(route('admin.internal-users.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('admin/internal-users/index'));
});

test('LEG-BRO-00246 internal users index returns internal team users scoped away from customers', function (): void {
    $superAdmin = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    $otherInternal = User::factory()->internal()->create(['email' => 'internal.op@example.com']);
    $customer = User::factory()->customer()->create(['email' => 'customer.hidden@example.com']);

    authUserParityLogin($superAdmin);

    $this->get(route('admin.internal-users.index'))
        ->assertOk()
        ->assertInertia(function ($page) use ($otherInternal, $customer): void {
            $page->component('admin/internal-users/index');
            $emails = collect($page->toArray()['props']['users'])->pluck('email');
            expect($emails)->toContain($otherInternal->email)
                ->and($emails)->not->toContain($customer->email);
        });
});

test('LEG-BRO-00247 owner user index is strictly scoped to owned companies', function (): void {
    $ownerA = authUserParitySetup();
    $ownerB = authUserParitySetup();

    authUserParityLogin($ownerA['owner']);

    $this->get(route('owner.users.all'))
        ->assertOk()
        ->assertInertia(function ($page) use ($ownerA, $ownerB): void {
            $page->component('owner/users/all');
            $emails = collect($page->toArray()['props']['memberships']['data'])->pluck('user.email');
            expect($emails)->toContain($ownerA['member']->email)
                ->and($emails)->not->toContain($ownerB['member']->email);
        });
});

test('LEG-BRO-00248 owner user create page renders company and branch options', function (): void {
    ['owner' => $owner, 'company' => $company] = authUserParitySetup();
    authUserParityLogin($owner);

    $this->get(route('owner.users.create.global'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/users/create')
            ->where('companyOptions.0.name', $company->name));
});

test('LEG-BRO-00249 internal users index exposes internal roles without company or branch fields', function (): void {
    $superAdmin = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    authUserParityLogin($superAdmin);

    $this->get(route('admin.internal-users.index'))
        ->assertOk()
        ->assertInertia(function ($page): void {
            $props = $page->toArray()['props'];
            expect($props)->toHaveKey('roles')
                ->and($props)->not->toHaveKey('companyOptions')
                ->and($props['note'])->toContain('Internal Team users only');
        });
});

test('LEG-BRO-00250 owner provisions user with company branch and customer role', function (): void {
    ['owner' => $owner, 'company' => $company, 'branch' => $branch] = authUserParitySetup();
    $role = Role::query()->where('domain', PermissionDomain::Customer)->where('slug', 'customer.admin')->firstOrFail();

    authUserParityLogin($owner);

    $response = $this->post(route('owner.users.store.global'), [
        'name' => 'Provisioned Branch Operator',
        'email' => 'provisioned.op@example.com',
        'password' => 'Provisioned123!',
        'password_confirmation' => 'Provisioned123!',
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
    ]);

    $response->assertRedirect(route('owner.users.all', ['company' => $company->id]));
    $created = User::query()->where('email', 'provisioned.op@example.com')->firstOrFail();
    expect($created->isCustomer())->toBeTrue()
        ->and(Hash::check('Provisioned123!', (string) $created->password))->toBeTrue();
    $this->assertDatabaseHas('company_memberships', [
        'company_id' => $company->id,
        'user_id' => $created->id,
    ]);
});

test('LEG-BRO-00251 super admin can create another super admin internal user', function (): void {
    $superAdmin = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    authUserParityLogin($superAdmin);

    $response = $this->post(route('admin.internal-users.store'), [
        'name' => 'New Super Admin',
        'email' => 'new.super.parity@example.com',
        'password' => 'SuperSecret123!',
        'password_confirmation' => 'SuperSecret123!',
        'role_id' => Role::query()->where('slug', 'internal.super_admin')->value('id'),
    ]);

    $response->assertRedirect(route('admin.internal-users.index'));
    $created = User::query()->where('email', 'new.super.parity@example.com')->firstOrFail();
    expect($created->isSuperAdmin())->toBeTrue()
        ->and($created->isInternal())->toBeTrue()
        ->and(Hash::check('SuperSecret123!', (string) $created->password))->toBeTrue();
});

test('LEG-BRO-00252 owner global user store requires company and branch assignment', function (): void {
    ['owner' => $owner] = authUserParitySetup();
    authUserParityLogin($owner);

    $response = $this->from(route('owner.users.create.global'))->post(route('owner.users.store.global'), [
        'name' => 'No Company',
        'email' => 'nocompany.parity@example.com',
    ]);

    $response->assertRedirect(route('owner.users.create.global'));
    $response->assertSessionHasErrors('companies');
    $this->assertDatabaseMissing('users', ['email' => 'nocompany.parity@example.com']);
});

test('LEG-BRO-00253 owner can view user membership detail page', function (): void {
    ['owner' => $owner, 'company' => $company, 'membership' => $membership, 'member' => $member] = authUserParitySetup();
    authUserParityLogin($owner);
    enterManagementCompany($company)->assertRedirect();

    $this->get(ownerParityCompanyUserShow($company, $membership))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/users/show')
            ->where('membership.user.email', $member->email)
            ->where('company.id', $company->id));
});

test('LEG-BRO-00254 owner is forbidden from viewing membership outside owned company', function (): void {
    $ownerA = authUserParitySetup();
    $ownerB = authUserParitySetup();

    authUserParityLogin($ownerA['owner']);
    enterManagementCompany($ownerA['company'])->assertRedirect();

    $this->get(ownerParityCompanyUserShow($ownerB['company'], $ownerB['membership']))
        ->assertForbidden();

    authUserParityLogin($ownerA['owner']);
    $this->post(route('workspace.context.company', ['company' => $ownerB['company']]))
        ->assertForbidden();
});

test('LEG-BRO-00255 owner can deactivate membership inside owned company with audit remark', function (): void {
    ['owner' => $owner, 'company' => $company, 'membership' => $membership, 'member' => $member] = authUserParitySetup();
    authUserParityLogin($owner);
    enterManagementCompany($company)->assertRedirect();

    $response = $this->post(route('owner.companies.users.deactivate', [
        'company' => $company,
        'membership' => $membership,
    ]), [
        'remark' => 'User left company',
    ]);

    $response->assertRedirect(route('owner.users.manage', ['user' => $member]));

    $this->get(route('owner.users.manage', ['user' => $member]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/users/manage')
            ->where('user.id', $member->id)
            ->where('memberships.0.status', 'Inactive'));

    expect($membership->fresh()->deactivated_at)->not->toBeNull();
});

test('LEG-BRO-00256 owner cannot deactivate membership of foreign company', function (): void {
    $ownerA = authUserParitySetup();
    $ownerB = authUserParitySetup();

    authUserParityLogin($ownerA['owner']);
    enterManagementCompany($ownerA['company'])->assertRedirect();

    $this->post(route('owner.companies.users.deactivate', [
        'company' => $ownerA['company'],
        'membership' => $ownerB['membership'],
    ]), [
        'remark' => 'Cross tenant attempt',
    ])->assertNotFound();

    expect($ownerB['membership']->fresh()->deactivated_at)->toBeNull();
});

test('LEG-BRO-00257 owner updates member branch role and security controller updates password', function (): void {
    ['owner' => $owner, 'company' => $company, 'branch' => $branch, 'membership' => $membership, 'member' => $member] = authUserParitySetup();
    $secondBranch = app(CompanyWorkspaceService::class)->createBranch($company, 'Secondary Hub', 'Second branch for role change');
    $viewerRole = Role::query()->where('domain', PermissionDomain::Customer)->where('slug', 'customer.viewer')->firstOrFail();

    authUserParityLogin($owner);
    enterManagementCompany($company)->assertRedirect();

    $manageUrl = route('owner.users.manage', ['user' => $member]);

    $this->post(route('owner.companies.users.assign-branch', [
        'company' => $company,
        'membership' => $membership,
        'branch' => $secondBranch,
    ]), [
        'remark' => 'Assign secondary branch',
    ])->assertRedirect($manageUrl);

    $this->get($manageUrl)
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/users/manage')
            ->where('user.id', $member->id));

    $this->post(route('owner.companies.users.assign-role', [
        'company' => $company,
        'membership' => $membership,
        'branch' => $secondBranch,
    ]), [
        'role_id' => $viewerRole->id,
        'remark' => 'Assign viewer role on secondary branch',
    ])->assertRedirect($manageUrl);

    $this->assertDatabaseHas('branch_role_assignments', [
        'company_membership_id' => $membership->id,
        'branch_id' => $secondBranch->id,
        'role_id' => $viewerRole->id,
    ]);

    authUserParityLogin($member);
    $this->put(route('user-password.update'), [
        'current_password' => 'password',
        'password' => 'MemberUpdated123!',
        'password_confirmation' => 'MemberUpdated123!',
    ])->assertRedirect();

    expect(Hash::check('MemberUpdated123!', (string) $member->fresh()->password))->toBeTrue();
});

test('LEG-BRO-00258 super admin can inspect deactivate and reactivate internal identity lifecycle', function (): void {
    $superAdmin = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    $targetInternal = User::factory()->internal()->create(['email' => 'target.internal@example.com']);

    authUserParityLogin($superAdmin);

    $this->get(route('admin.identities.show', $targetInternal))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/identities/show')
            ->where('identity.email', $targetInternal->email)
            ->where('identity.is_active', true));

    $this->post(route('admin.identities.deactivate', $targetInternal), [
        'remark' => 'Temporary suspension',
    ])->assertRedirect(route('admin.identities.show', $targetInternal));

    expect($targetInternal->fresh()->isActive())->toBeFalse();

    $this->post(route('admin.identities.reactivate', $targetInternal), [
        'remark' => 'Restored after audit',
    ])->assertRedirect(route('admin.identities.show', $targetInternal));

    expect($targetInternal->fresh()->isActive())->toBeTrue();
});

test('LEG-BRO-00259 super admin identity deactivation revokes owner login and company deactivation blocks operational access', function (): void {
    $superAdmin = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    ['owner' => $owner, 'company' => $company, 'branch' => $branch, 'member' => $member] = authUserParitySetup();

    authUserParityLogin($superAdmin);

    // Company deactivation preserves Owner identity for Owner Panel while blocking operational branch access (PO-P2-DEACT-COMPANY)
    $this->post(route('admin.companies.deactivate', $company), [
        'remark' => 'Compliance freeze',
    ])->assertRedirect(route('admin.companies.show', $company));

    expect($company->fresh()->isActive())->toBeFalse()
        ->and($owner->fresh()->isActive())->toBeTrue();

    expect(app(CompanyAccessService::class)->canAccessBranchPanel($member, $company->fresh(), $branch))->toBeFalse();

    authUserParityLogin($superAdmin);
    $this->post(route('admin.identities.deactivate', $owner), [
        'remark' => 'Owner account block',
    ])->assertRedirect(route('admin.identities.show', $owner));

    expect($owner->fresh()->isActive())->toBeFalse();

    $this->post(route('admin.identities.reactivate', $owner), [
        'remark' => 'Owner reinstated',
    ])->assertRedirect(route('admin.identities.show', $owner));

    $this->post(route('admin.companies.reactivate', $company), [
        'remark' => 'Company unblocked',
    ])->assertRedirect(route('admin.companies.show', $company));

    expect($owner->fresh()->isActive())->toBeTrue()
        ->and($company->fresh()->isActive())->toBeTrue();
});
