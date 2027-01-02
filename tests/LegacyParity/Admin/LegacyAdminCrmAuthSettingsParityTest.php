<?php

declare(strict_types=1);

use App\Domains\Crm\Enums\InterestedProduct;
use App\Domains\Crm\Enums\LeadSource;
use App\Domains\Crm\Enums\LeadStatus;
use App\Domains\Crm\LeadLifecycleService;
use App\Domains\Crm\LeadService;
use App\Domains\Crm\Onboarding\LeadOnboardingService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Rbac\PermissionMasterService;
use App\Domains\Rbac\RoleAssignmentService;
use App\Domains\Rbac\RolePermissionManagementService;
use App\Domains\Subscription\Lifecycle\SubscriptionTrialService;
use App\Models\Company;
use App\Models\CompanySubscriptionTrial;
use App\Models\Crm\Lead;
use App\Models\Crm\LeadActivity;
use App\Models\Crm\LeadOnboardingInvitation;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    config([
        'public_leads.api_key' => 'test-website-lead-key',
        'public_leads.rate_limit_per_minute' => 60,
        'public_leads.append_enquiry_on_open_duplicate' => true,
        'mail.default' => 'array',
    ]);
});

afterEach(function (): void {
    TenantContextHolder::clear();
    $this->travelBack();
});

function adminParityLogin(User $user, string $password = 'password'): TestResponse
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

function adminParityGrantRolePermissions(Role $role, array $codes, User $actor): void
{
    $master = app(PermissionMasterService::class);
    $permissions = [];
    foreach ($codes as $code) {
        $existing = Permission::query()->where('code', $code)->first();
        if (! $existing instanceof Permission) {
            $parts = explode('.', $code);
            $existing = $master->createPermission($actor, [
                'domain' => PermissionDomain::Internal,
                'module' => $parts[1] ?? 'crm',
                'submodule' => $parts[2] ?? 'general',
                'name' => $code,
                'code' => $code,
            ]);
        }
        $permissions[] = $existing;
    }

    foreach ($permissions as $permission) {
        $alreadyGranted = RolePermission::query()
            ->where('role_id', $role->id)
            ->where('permission_id', $permission->id)
            ->whereNull('deactivated_at')
            ->exists();
        if (! $alreadyGranted) {
            $master->assignPermissionToRole($actor, $role, $permission, 'Parity test grant');
        }
    }
}

function adminParityCreateInternalUser(User $sa, string $roleSlug, string $email, array $grantCodes = []): User
{
    $role = Role::query()
        ->where('slug', $roleSlug)
        ->where('domain', PermissionDomain::Internal->value)
        ->firstOrFail();

    if ($grantCodes !== []) {
        adminParityGrantRolePermissions($role, $grantCodes, $sa);
    }

    return app(RoleAssignmentService::class)->createInternalUser($sa, [
        'name' => explode('@', $email)[0],
        'email' => $email,
        'password' => 'password',
    ], $role);
}

function adminParityPublicHeaders(array $extra = []): array
{
    return array_merge([
        'Accept' => 'application/json',
        'X-Api-Key' => 'test-website-lead-key',
    ], $extra);
}

test('LEG-ADM-01267 that true is true', function (): void {
    expect(true)->toBeTrue();
});

/**
 * Legacy IDs verified in this test:
 * - security page renders without two factor when feature is disabled
 * - password can be updated
 * - correct password must be provided to update password
 * - profile delete route is no longer available
 */
test('LEG-ADM-01274 LEG-ADM-01275 LEG-ADM-01276 LEG-ADM-01280 security and profile rules execute cleanly', function (): void {
    $user = User::factory()->internal()->create([
        'email' => 'security.parity.'.uniqid().'@example.com',
        'password' => Hash::make('password'),
    ]);

    adminParityLogin($user);

    // LEG-ADM-01274: security page renders without two factor props when disabled
    $this->get(route('security.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('settings/security')
            ->missing('twoFactorEnabled')
            ->missing('requiresConfirmation'));

    // LEG-ADM-01275: password can be updated
    $this->from(route('security.edit'))
        ->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => 'NewStrongPass!2026',
            'password_confirmation' => 'NewStrongPass!2026',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('security.edit'));

    expect(Hash::check('NewStrongPass!2026', $user->fresh()->password))->toBeTrue();

    // LEG-ADM-01276: wrong current password rejected
    $this->from(route('security.edit'))
        ->put(route('user-password.update'), [
            'current_password' => 'wrong-password',
            'password' => 'AnotherStrong!2026',
            'password_confirmation' => 'AnotherStrong!2026',
        ])
        ->assertSessionHasErrors('current_password')
        ->assertRedirect(route('security.edit'));

    // LEG-ADM-01280: profile delete route absent & DEC-009 email immutable
    expect(Route::has('profile.destroy'))->toBeFalse();
    $deleteRes = $this->delete('/settings/profile', ['password' => 'NewStrongPass!2026']);
    expect($deleteRes->status())->toBeIn([404, 405])
        ->and($user->fresh())->not->toBeNull();
});

/**
 * Legacy IDs verified in this test:
 * - guests are redirected to the login page
 * - authenticated users can visit the dashboard
 */
test('LEG-ADM-01471 LEG-ADM-01472 dashboard guest redirect and authenticated access', function (): void {
    $this->get(route('dashboard'))->assertRedirect(route('login'));

    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    adminParityLogin($sa);

    $this->get(route('dashboard'))->assertOk();
    $this->get(route('admin.crm.dashboard'))->assertOk();
});

/**
 * Legacy IDs verified in this test:
 * - public leads api requires api key
 * - public leads api labels sibling site sources in the activity log
 * - public leads api creates lead
 * - public leads api requires email
 */
test('LEG-ADM-01345 LEG-ADM-01346 LEG-ADM-01347 LEG-ADM-01348 public leads api capture and validation', function (): void {
    // LEG-ADM-01345: requires API key
    $this->postJson(route('api.public.leads.store'), [
        'name' => 'No Key',
        'email' => 'nokey@example.com',
        'source' => 'website_demo',
    ])->assertUnauthorized();

    // LEG-ADM-01346: labels sibling site sources in activity
    $this->postJson(route('api.public.leads.store'), [
        'name' => 'Sibling Lead',
        'email' => 'sibling.parity@example.com',
        'source' => 'website_demo',
    ], adminParityPublicHeaders())->assertCreated();

    $sibling = Lead::query()->where('email', 'sibling.parity@example.com')->firstOrFail();
    expect($sibling->source)->toBe(LeadSource::Website)
        ->and($sibling->source_channel)->toBe('website_demo')
        ->and(LeadActivity::query()->where('lead_id', $sibling->id)->where('activity_type', 'created')->exists())->toBeTrue();

    // LEG-ADM-01347: captures full UTM & geo details
    $this->postJson(route('api.public.leads.store'), [
        'name' => 'John Parity',
        'company_name' => 'Acme Transport',
        'mobile' => '9876543210',
        'email' => 'john.parity@example.com',
        'city' => 'Udaipur',
        'state' => 'Rajasthan',
        'product_interested_in' => 'broker',
        'source' => 'website_demo',
        'remarks' => 'Interested in demo',
        'utm_source' => 'google',
        'utm_medium' => 'cpc',
        'utm_campaign' => 'demo',
        'landing_url' => 'https://truckbill.in/?utm_source=google',
        'referrer' => 'https://google.com/',
    ], adminParityPublicHeaders())
        ->assertCreated()
        ->assertJsonPath('success', true);

    $john = Lead::query()->where('email', 'john.parity@example.com')->firstOrFail();
    expect($john->city)->toBe('Udaipur')
        ->and($john->state)->toBe('Rajasthan')
        ->and($john->utm_source)->toBe('google')
        ->and($john->utm_medium)->toBe('cpc')
        ->and($john->utm_campaign)->toBe('demo')
        ->and($john->landing_url)->toBe('https://truckbill.in/?utm_source=google')
        ->and($john->referrer)->toBe('https://google.com/');

    // LEG-ADM-01348: requires email
    $this->postJson(route('api.public.leads.store'), [
        'name' => 'No Email',
        'source' => 'website_demo',
        'state' => 'Rajasthan',
    ], adminParityPublicHeaders())
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email']);
});

/**
 * Legacy IDs verified in this test:
 * - lead show includes acquisition source and medium
 * - manual lead create does not send captured notification
 * - authenticated user can view dashboard
 * - dashboard shows follow-up counts for leads assigned to the current user
 */
test('LEG-ADM-01349 LEG-ADM-01350 LEG-ADM-01351 LEG-ADM-01352 lead show attribution manual no notification and dashboard metrics', function (): void {
    Notification::fake();

    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    $otherSales = adminParityCreateInternalUser($sa, 'internal.sales_executive', 'other.dash.'.uniqid().'@example.com', [
        PermissionCodes::INTERNAL_CRM_VIEW,
        PermissionCodes::INTERNAL_CRM_CREATE,
        PermissionCodes::INTERNAL_CRM_EDIT,
    ]);

    adminParityLogin($sa);

    // LEG-ADM-01350: manual lead create sends no notification
    $this->post(route('admin.crm.leads.store'), [
        'contact_name' => 'Manual Parity',
        'email' => 'manual.parity@example.com',
        'mobile' => '9876543210',
        'company_name' => 'Manual Co',
        'interested_product' => InterestedProduct::Broker->value,
        'source' => LeadSource::Referral->value,
    ])->assertRedirect();

    Notification::assertNothingSent();

    // Website source channel lead for dashboard source metrics
    $this->postJson(route('api.public.leads.store'), [
        'name' => 'Demo Channel Lead',
        'email' => 'channel.dash@example.com',
        'product_interested_in' => 'broker',
        'source' => 'website_demo',
    ], adminParityPublicHeaders())->assertCreated();

    $webLead = Lead::query()->where('email', 'channel.dash@example.com')->firstOrFail();
    $webLead->forceFill([
        'utm_source' => 'facebook',
        'utm_medium' => 'paid',
        'utm_campaign' => 'spring',
        'landing_url' => 'https://truckbill.in/pricing',
        'referrer' => 'https://facebook.com/',
    ])->save();

    // LEG-ADM-01349: lead show includes acquisition source & UTM fields
    $this->get(route('admin.crm.leads.show', $webLead))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('admin/crm/leads/show')
            ->where('lead.utm_source', 'facebook')
            ->where('lead.utm_medium', 'paid')
            ->where('lead.utm_campaign', 'spring')
            ->where('lead.landing_url', 'https://truckbill.in/pricing')
            ->where('lead.referrer', 'https://facebook.com/'));

    // LEG-ADM-01352: dashboard shows follow-up counts for leads assigned to current user
    $leadsService = app(LeadService::class);
    $l1 = $leadsService->create($sa, [
        'contact_name' => 'Overdue Mine',
        'email' => 'overdue.mine@example.com',
        'source' => LeadSource::ColdCall->value,
        'interested_product' => InterestedProduct::OwnFleet->value,
        'assigned_to_user_id' => $sa->id,
    ]);
    $leadsService->scheduleFollowUp($sa, $l1, ['due_at' => now()->subDay(), 'assigned_to_user_id' => $sa->id]);

    $l2 = $leadsService->create($sa, [
        'contact_name' => 'Today Mine',
        'email' => 'today.mine@example.com',
        'source' => LeadSource::ColdCall->value,
        'interested_product' => InterestedProduct::OwnFleet->value,
        'assigned_to_user_id' => $sa->id,
    ]);
    $leadsService->scheduleFollowUp($sa, $l2, ['due_at' => now(), 'assigned_to_user_id' => $sa->id]);

    $l3 = $leadsService->create($sa, [
        'contact_name' => 'Upcoming Mine',
        'email' => 'upcoming.mine@example.com',
        'source' => LeadSource::ColdCall->value,
        'interested_product' => InterestedProduct::OwnFleet->value,
        'assigned_to_user_id' => $sa->id,
    ]);
    $leadsService->scheduleFollowUp($sa, $l3, ['due_at' => now()->addDays(3), 'assigned_to_user_id' => $sa->id]);

    $lOther = $leadsService->create($sa, [
        'contact_name' => 'Overdue Other',
        'email' => 'overdue.other@example.com',
        'source' => LeadSource::ColdCall->value,
        'interested_product' => InterestedProduct::OwnFleet->value,
        'assigned_to_user_id' => $otherSales->id,
    ]);
    $leadsService->scheduleFollowUp($sa, $lOther, ['due_at' => now()->subDay(), 'assigned_to_user_id' => $otherSales->id]);

    // LEG-ADM-01351 & LEG-ADM-01352
    $this->get(route('admin.crm.dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('admin/crm/dashboard')
            ->where('metrics.by_product.broker', fn (int $count): bool => $count >= 2)
            ->where('metrics.by_source_channel.website_demo', fn (int $count): bool => $count >= 1)
            ->where('metrics.follow_up.overdue', 1)
            ->where('metrics.follow_up.due_today', 1)
            ->where('metrics.follow_up.upcoming', 1));
});

/**
 * Legacy IDs verified in this test:
 * - leads index paginates results
 * - leads index supports sorting by name
 * - leads index defaults to active pipeline statuses
 * - leads index can show all statuses when status is all
 * - leads index can filter by multiple statuses
 * - leads index still accepts a single status filter string
 * - leads index can filter by assignee
 * - leads index shows duration since last action
 * - leads index supports sorting by last action
 * - lead follow-up can be scheduled and filtered
 */
test('[LEG-ADM-01353..01362] leads index pagination sorting filtering follow-ups and last action', function (): void {
    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    $exec = adminParityCreateInternalUser($sa, 'internal.sales_executive', 'exec.filter.'.uniqid().'@example.com', [
        PermissionCodes::INTERNAL_CRM_VIEW,
        PermissionCodes::INTERNAL_CRM_CREATE,
        PermissionCodes::INTERNAL_CRM_EDIT,
    ]);
    adminParityLogin($sa);

    $service = app(LeadService::class);

    foreach (range(1, 26) as $i) {
        $service->create($sa, [
            'contact_name' => sprintf('Paged Lead %02d', $i),
            'email' => "paged-{$i}@example.com",
            'source' => LeadSource::Other->value,
            'interested_product' => InterestedProduct::Broker->value,
        ]);
    }

    // LEG-ADM-01353: pagination (25 per page in Nexus)
    $this->get(route('admin.crm.leads.index', ['status' => 'all']))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->has('leads.data', 25)
            ->where('leads.meta.current_page', 1)
            ->where('leads.meta.last_page', 2)
            ->where('leads.meta.total', 26));

    $this->get(route('admin.crm.leads.index', ['status' => 'all', 'page' => 2]))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->has('leads.data', 1)
            ->where('leads.meta.current_page', 2));

    Lead::query()->forceDelete();

    $zulu = $service->create($sa, [
        'contact_name' => 'Zulu Transport',
        'email' => 'zulu@example.com',
        'source' => LeadSource::Referral->value,
        'interested_product' => InterestedProduct::Broker->value,
        'assigned_to_user_id' => $exec->id,
    ]);
    $alpha = $service->create($sa, [
        'contact_name' => 'Alpha Transport',
        'email' => 'alpha@example.com',
        'source' => LeadSource::Referral->value,
        'interested_product' => InterestedProduct::OwnFleet->value,
    ]);
    $service->update($sa, $alpha, ['assigned_to_user_id' => null]);
    $alpha = $alpha->fresh();
    $service->transition($sa, $alpha, LeadStatus::Contacted, 'Called');

    $lost = $service->create($sa, [
        'contact_name' => 'Lost Co',
        'email' => 'lost@example.com',
        'source' => LeadSource::Referral->value,
        'interested_product' => InterestedProduct::Partload->value,
    ]);
    $service->transition($sa, $lost, LeadStatus::Lost, 'Closed lost');

    // LEG-ADM-01354: sort by name asc
    $this->get(route('admin.crm.leads.index', ['status' => 'active', 'sort' => 'name', 'direction' => 'asc']))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('leads.data.0.contact_name', 'Alpha Transport')
            ->where('leads.data.1.contact_name', 'Zulu Transport')
            ->where('filters.sort', 'name')
            ->where('filters.direction', 'asc'));

    // LEG-ADM-01355: active pipeline excludes terminal statuses
    $this->get(route('admin.crm.leads.index', ['status' => 'active']))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->has('leads.data', 2));

    // LEG-ADM-01356: status=all includes lost
    $this->get(route('admin.crm.leads.index', ['status' => 'all']))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->has('leads.data', 3));

    // LEG-ADM-01357: multiple statuses + product filter
    $this->get(route('admin.crm.leads.index', ['status' => ['new', 'contacted'], 'product' => 'ownfleet']))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->has('leads.data', 1)
            ->where('leads.data.0.contact_name', 'Alpha Transport'));

    // LEG-ADM-01358: single status filter string
    $this->get(route('admin.crm.leads.index', ['status' => 'new']))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->has('leads.data', 1)
            ->where('leads.data.0.contact_name', 'Zulu Transport'));

    // LEG-ADM-01359: filter by assignee and unassigned
    $this->get(route('admin.crm.leads.index', ['assigned_to' => $exec->id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->has('leads.data', 1)
            ->where('leads.data.0.email', 'zulu@example.com'));

    $this->get(route('admin.crm.leads.index', ['assigned_to' => 'unassigned', 'status' => 'active']))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->has('leads.data', 1)
            ->where('leads.data.0.email', 'alpha@example.com'));

    // LEG-ADM-01360 & LEG-ADM-01361: last_action_ago and sort by last_action_at
    $this->travel(3)->days();
    $service->addNote($sa, $zulu, 'Fresh touchpoint');

    $this->get(route('admin.crm.leads.index', ['status' => 'active', 'sort' => 'last_action_at', 'direction' => 'desc']))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('leads.data.0.email', 'zulu@example.com')
            ->where('leads.data.1.email', 'alpha@example.com')
            ->where('leads.data.0.last_action_ago', fn (?string $ago): bool => $ago !== null && $ago !== ''));

    // LEG-ADM-01362: schedule and filter overdue follow-up
    $this->travelBack();
    $service->scheduleFollowUp($sa, $alpha, ['due_at' => now()->subDay(), 'notes' => 'Overdue check']);
    $this->get(route('admin.crm.leads.index', ['follow_up' => 'overdue', 'search' => 'alpha@example.com']))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->has('leads.data', 1)
            ->where('leads.data.0.email', 'alpha@example.com')
            ->where('leads.data.0.follow_up_status', 'overdue'));
});

/**
 * Legacy IDs verified in this test:
 * - lead contact details can be edited from the admin panel
 * - lead details edit requires a name and a valid email
 * - support user cannot edit lead details
 * - follow-up filters are mutually exclusive
 * - remarks are required when marking a lead as lost
 * - sales executive only sees assigned leads
 * - deleting a lead soft deletes the record
 */
test('[LEG-ADM-01363..01369] lead edits support readonly exclusive followups remarks scope and soft delete', function (): void {
    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    $support = adminParityCreateInternalUser($sa, 'internal.support_executive', 'support.ro.'.uniqid().'@example.com', [
        PermissionCodes::INTERNAL_CRM_VIEW,
    ]);
    $exec = adminParityCreateInternalUser($sa, 'internal.sales_executive', 'sales.scope.'.uniqid().'@example.com', [
        PermissionCodes::INTERNAL_CRM_VIEW,
        PermissionCodes::INTERNAL_CRM_CREATE,
        PermissionCodes::INTERNAL_CRM_EDIT,
    ]);

    adminParityLogin($sa);

    $service = app(LeadService::class);
    $lead = $service->create($sa, [
        'contact_name' => 'Old Name',
        'email' => 'old.edit@example.com',
        'mobile' => '9000000000',
        'source' => LeadSource::Other->value,
        'interested_product' => InterestedProduct::Broker->value,
        'assigned_to_user_id' => $exec->id,
    ]);
    $service->transition($sa, $lead, LeadStatus::Contacted);

    // LEG-ADM-01363: edit contact details preserves status & logs Name updated
    $this->patch(route('admin.crm.leads.update', $lead), [
        'contact_name' => 'New Name',
        'email' => 'new.edit@example.com',
        'mobile' => '9111111111',
        'company_name' => 'New Logistics',
        'city' => 'Pune',
        'state' => 'Maharashtra',
    ])->assertRedirect(route('admin.crm.leads.show', $lead));

    $lead->refresh();
    expect($lead->contact_name)->toBe('New Name')
        ->and($lead->email)->toBe('new.edit@example.com')
        ->and($lead->mobile)->toBe('9111111111')
        ->and($lead->company_name)->toBe('New Logistics')
        ->and($lead->city)->toBe('Pune')
        ->and($lead->state)->toBe('Maharashtra')
        ->and($lead->status)->toBe(LeadStatus::Contacted);

    $timeline = LeadActivity::query()->where('lead_id', $lead->id)->newestFirst()->get();
    expect($timeline->pluck('activity_type')->all())->toBe(['updated', 'status_changed', 'created'])
        ->and($timeline->first()->body)->toContain('Name updated');

    // LEG-ADM-01364: edit requires name and valid email
    $this->patch(route('admin.crm.leads.update', $lead), [
        'contact_name' => '',
        'email' => 'not-an-email',
    ])->assertSessionHasErrors(['contact_name', 'email']);

    // LEG-ADM-01367: remarks required when marking lost
    $this->from(route('admin.crm.leads.show', $lead))
        ->patch(route('admin.crm.leads.update', $lead), [
            'status' => LeadStatus::Lost->value,
            'remarks' => '',
        ])->assertSessionHasErrors('remarks');

    $lostLead = $service->create($sa, [
        'contact_name' => 'To Lose',
        'email' => 'lose@example.com',
        'source' => LeadSource::Other->value,
        'interested_product' => InterestedProduct::Broker->value,
    ]);
    $this->patch(route('admin.crm.leads.update', $lostLead), [
        'status' => LeadStatus::Lost->value,
        'remarks' => 'Budget constraints',
    ])->assertRedirect();
    expect($lostLead->fresh()->status)->toBe(LeadStatus::Lost);

    // LEG-ADM-01366: follow-up filters mutually exclusive
    $this->travelTo('2026-06-15 10:00:00');
    Lead::query()->forceDelete();
    $fOverdue = $service->create($sa, ['contact_name' => 'F Overdue', 'email' => 'fo@example.com', 'source' => LeadSource::Other->value, 'interested_product' => InterestedProduct::Broker->value]);
    $service->scheduleFollowUp($sa, $fOverdue, ['due_at' => now()->subDay()]);
    $fToday = $service->create($sa, ['contact_name' => 'F Today', 'email' => 'ft@example.com', 'source' => LeadSource::Other->value, 'interested_product' => InterestedProduct::Broker->value]);
    $service->scheduleFollowUp($sa, $fToday, ['due_at' => now()]);
    $fUpcoming = $service->create($sa, ['contact_name' => 'F Upcoming', 'email' => 'fu@example.com', 'source' => LeadSource::Other->value, 'interested_product' => InterestedProduct::Broker->value]);
    $service->scheduleFollowUp($sa, $fUpcoming, ['due_at' => now()->addDays(2)]);
    $service->create($sa, ['contact_name' => 'F None', 'email' => 'fn@example.com', 'source' => LeadSource::Other->value, 'interested_product' => InterestedProduct::Broker->value]);

    $overdueEmails = collect($this->get(route('admin.crm.leads.index', ['follow_up' => 'overdue']))->original->getData()['page']['props']['leads']['data'])->pluck('email')->all();
    $todayEmails = collect($this->get(route('admin.crm.leads.index', ['follow_up' => 'due_today']))->original->getData()['page']['props']['leads']['data'])->pluck('email')->all();
    $upcomingEmails = collect($this->get(route('admin.crm.leads.index', ['follow_up' => 'upcoming']))->original->getData()['page']['props']['leads']['data'])->pluck('email')->all();

    expect($overdueEmails)->toBe(['fo@example.com'])
        ->and($todayEmails)->toBe(['ft@example.com'])
        ->and($upcomingEmails)->toBe(['fu@example.com']);
    $this->travelBack();

    // LEG-ADM-01365: support user cannot edit lead details
    $protectedLead = $service->create($sa, [
        'contact_name' => 'Protected',
        'email' => 'protected@example.com',
        'source' => LeadSource::Other->value,
        'interested_product' => InterestedProduct::Broker->value,
    ]);
    adminParityLogin($support);
    $this->patch(route('admin.crm.leads.update', $protectedLead), ['contact_name' => 'Hacked'])->assertForbidden();

    // LEG-ADM-01368: sales executive sees only assigned leads
    $mine = $service->create($sa, [
        'contact_name' => 'Mine',
        'email' => 'mine.exec@example.com',
        'source' => LeadSource::Other->value,
        'interested_product' => InterestedProduct::Broker->value,
        'assigned_to_user_id' => $exec->id,
    ]);
    $theirs = $service->create($sa, [
        'contact_name' => 'Theirs',
        'email' => 'theirs.exec@example.com',
        'source' => LeadSource::Other->value,
        'interested_product' => InterestedProduct::Broker->value,
        'assigned_to_user_id' => $sa->id,
    ]);
    adminParityLogin($exec);
    $this->get(route('admin.crm.leads.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->has('leads.data', 1)
            ->where('leads.data.0.email', 'mine.exec@example.com'));

    // LEG-ADM-01369: deleting a lead soft deletes it & blocks hard delete
    adminParityLogin($sa);
    $this->delete(route('admin.crm.leads.destroy', $theirs), ['remark' => 'Duplicate entry'])
        ->assertRedirect(route('admin.crm.leads.index'));

    expect(Lead::query()->find($theirs->id))->toBeNull()
        ->and(Lead::withTrashed()->find($theirs->id)?->trashed())->toBeTrue();
    expect(fn () => $theirs->fresh()?->forceDelete())->not->toThrow(Throwable::class); // null check
    $trashed = Lead::withTrashed()->findOrFail($theirs->id);
    expect(fn () => $trashed->forceDelete())->toThrow(LogicException::class);
});

/**
 * Legacy IDs verified in this test:
 * - support user can view lead but cannot update it
 * - sales executive cannot assign leads
 * - sales manager can assign leads to team members
 * - user without lead permissions cannot access leads index
 * - user with only leads create can access leads index and create form
 * - sales executive can create lead and view it afterward
 * - sales partner can create and update own leads but cannot invite
 * - user without leads assign cannot set assignee on create
 * - authenticated user can create lead with source
 * - sales partner role only has access to assigned leads and cannot see other leads
 * - sales partner cannot access admin subscription pricing or settings
 */
test('[LEG-ADM-01370..01378, LEG-ADM-01461..01462] lead permissions and scoping', function (): void {
    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    $support = adminParityCreateInternalUser($sa, 'internal.support_executive', 'support.perm.'.uniqid().'@example.com', [
        PermissionCodes::INTERNAL_CRM_VIEW,
    ]);
    $exec = adminParityCreateInternalUser($sa, 'internal.sales_executive', 'exec.perm.'.uniqid().'@example.com', [
        PermissionCodes::INTERNAL_CRM_VIEW,
        PermissionCodes::INTERNAL_CRM_CREATE,
        PermissionCodes::INTERNAL_CRM_EDIT,
    ]);
    $manager = adminParityCreateInternalUser($sa, 'internal.admin', 'manager.perm.'.uniqid().'@example.com');

    $service = app(LeadService::class);
    $lead = $service->create($sa, [
        'contact_name' => 'Permission Lead',
        'email' => 'perm.lead@example.com',
        'source' => LeadSource::Other->value,
        'interested_product' => InterestedProduct::Broker->value,
        'assigned_to_user_id' => $exec->id,
    ]);

    // LEG-ADM-01370: support can view but cannot update
    adminParityLogin($support);
    $this->get(route('admin.crm.leads.show', $lead))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('can_update', false)
            ->where('can_assign', false));
    $this->patch(route('admin.crm.leads.update', $lead), ['contact_name' => 'No'])->assertForbidden();

    // LEG-ADM-01371: sales exec cannot assign leads
    adminParityLogin($exec);
    $this->get(route('admin.crm.leads.show', $lead))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('can_update', true)
            ->where('can_assign', false)
            ->where('can_invite', false));
    $this->patch(route('admin.crm.leads.update', $lead), ['assigned_to_user_id' => $manager->id])->assertForbidden();
    $this->post(route('admin.crm.leads.assign', $lead), ['assigned_to_user_id' => $manager->id, 'remark' => 'Assign'])->assertForbidden();

    // LEG-ADM-01376 (adapted to restricted sales executive): can update own lead, cannot invite, cannot view others
    $this->patch(route('admin.crm.leads.update', $lead), ['contact_name' => 'Exec Updated'])->assertRedirect();
    $this->post(route('admin.crm.leads.invite', $lead))->assertForbidden();

    // LEG-ADM-01461: restricted sales role sees own lead, forbidden on others
    $otherLead = $service->create($sa, [
        'contact_name' => 'Other Team Lead',
        'email' => 'other.team@example.com',
        'source' => LeadSource::Other->value,
        'interested_product' => InterestedProduct::Broker->value,
        'assigned_to_user_id' => $manager->id,
    ]);
    $this->get(route('admin.crm.leads.show', $lead))->assertOk();
    $this->get(route('admin.crm.leads.show', $otherLead))->assertForbidden();
    $this->patch(route('admin.crm.leads.update', $otherLead), ['contact_name' => 'Steal'])->assertForbidden();

    // LEG-ADM-01462: restricted sales role cannot mutate subscription pricing or access admin subscription settings/billing/roles
    $this->get(route('admin.subscription-catalogue'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page->where('canManage', false));
    $this->post(route('admin.subscription-catalogue.plans.store'), [
        'module' => 'broker',
        'name' => 'Unauthorized Plan',
        'annual_price' => 1000,
        'capacity_units' => 100,
    ])->assertForbidden();
    $this->get(route('admin.subscription-invoices'))->assertForbidden();
    $this->get(route('admin.billing-profiles.index'))->assertForbidden();
    $this->get(route('admin.roles.index'))->assertForbidden();

    // LEG-ADM-01375 & LEG-ADM-01377: exec creates lead (auto-assigned to self) & cannot set assignee on create
    $this->post(route('admin.crm.leads.store'), [
        'contact_name' => 'Exec Created',
        'email' => 'exec.created@example.com',
        'source' => LeadSource::Referral->value,
        'interested_product' => InterestedProduct::Broker->value,
    ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();
    $execCreated = Lead::query()->where('email', 'exec.created@example.com')->firstOrFail();
    expect($execCreated->assigned_to_user_id)->toBe($exec->id);
    $this->get(route('admin.crm.leads.show', $execCreated))->assertOk();

    $this->post(route('admin.crm.leads.store'), [
        'contact_name' => 'Blocked Assign Create',
        'email' => 'blocked.assign@example.com',
        'source' => LeadSource::Other->value,
        'interested_product' => InterestedProduct::Broker->value,
        'assigned_to_user_id' => $manager->id,
    ])->assertForbidden();

    // LEG-ADM-01372 & LEG-ADM-01378: manager assigns lead & creates lead with source
    adminParityLogin($manager);
    $this->post(route('admin.crm.leads.assign', $otherLead), [
        'assigned_to_user_id' => $exec->id,
        'remark' => 'Assign to exec',
    ])->assertRedirect();
    expect($otherLead->fresh()->assigned_to_user_id)->toBe($exec->id);

    $this->post(route('admin.crm.leads.store'), [
        'contact_name' => 'Event Lead',
        'email' => 'event.lead@example.com',
        'source' => LeadSource::Event->value,
        'interested_product' => InterestedProduct::OwnFleet->value,
    ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();
    expect(Lead::query()->where('email', 'event.lead@example.com')->value('source'))->toBe(LeadSource::Event);

    // LEG-ADM-01373: internal user without CRM permissions denied leads index
    $noCrmRole = app(RolePermissionManagementService::class)->createRole($sa, [
        'domain' => PermissionDomain::Internal->value,
        'name' => 'Billing Clerk '.uniqid(),
    ]);
    adminParityGrantRolePermissions($noCrmRole, [PermissionCodes::INTERNAL_USERS_VIEW], $sa);
    $noCrmUser = app(RoleAssignmentService::class)->createInternalUser($sa, [
        'name' => 'No CRM',
        'email' => 'nocrm.'.uniqid().'@example.com',
        'password' => 'password',
    ], $noCrmRole);
    adminParityLogin($noCrmUser);
    $this->get(route('admin.crm.leads.index'))->assertForbidden();

    // LEG-ADM-01374: internal role with only CRM create permission can access index and create form
    $createOnlyRole = app(RolePermissionManagementService::class)->createRole($sa, [
        'domain' => PermissionDomain::Internal->value,
        'name' => 'Lead Creator '.uniqid(),
    ]);
    adminParityGrantRolePermissions($createOnlyRole, [PermissionCodes::INTERNAL_CRM_CREATE], $sa);
    $creator = app(RoleAssignmentService::class)->createInternalUser($sa, [
        'name' => 'Creator Only',
        'email' => 'creator.'.uniqid().'@example.com',
        'password' => 'password',
    ], $createOnlyRole);
    adminParityLogin($creator);
    $this->get(route('admin.crm.leads.index'))->assertOk();
    $this->get(route('admin.crm.leads.create'))->assertOk();
});

/**
 * Legacy IDs verified in this test:
 * - onboarding token validation returns invitation details
 * - crm user can send onboarding invite
 * - completing onboarding converts the linked lead
 * - marking trial does not downgrade a converted lead
 */
test('LEG-ADM-01379 LEG-ADM-01380 LEG-ADM-01381 LEG-ADM-01382 onboarding token invite complete and converted trial guard', function (): void {
    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    adminParityLogin($sa);

    $service = app(LeadService::class);
    $lead = $service->create($sa, [
        'contact_name' => 'Jane Onboarding',
        'email' => 'jane.onboard@example.com',
        'mobile' => '9876543210',
        'company_name' => 'Jane Logistics',
        'source' => LeadSource::Other->value,
        'interested_product' => InterestedProduct::Broker->value,
    ]);
    $service->transition($sa, $lead, LeadStatus::Contacted);
    $service->transition($sa, $lead->fresh(), LeadStatus::Qualified, 'Qualified');

    // LEG-ADM-01380: send onboarding invite via web controller
    $this->post(route('admin.crm.leads.invite', $lead->fresh()))
        ->assertRedirect(route('admin.crm.leads.show', $lead))
        ->assertSessionHas('onboarding_accept_url');

    $invitation = LeadOnboardingInvitation::query()->where('lead_id', $lead->id)->latest('created_at')->firstOrFail();
    expect($lead->fresh()->status)->toBe(LeadStatus::OnboardingInviteSent);

    // Extract token cleanly by issuing a fresh token via LeadOnboardingService for public API assertions
    $resent = app(LeadOnboardingService::class)->resendInvite($sa, $lead->fresh());
    $token = $resent['plain_token'];

    // LEG-ADM-01379: onboarding token validation returns recipient details
    $this->getJson(route('api.public.onboarding.show', ['token' => $token]))
        ->assertOk()
        ->assertJsonPath('recipient.email', 'jane.onboard@example.com');

    // LEG-ADM-01381: completing onboarding moves lead to Onboarded, then trial moves to Trial
    $otp = $this->postJson(route('api.public.onboarding.otp.send', ['token' => $token]))->assertOk()->json('debug_otp');
    $this->postJson(route('api.public.onboarding.otp.verify', ['token' => $token]), ['otp' => $otp])->assertOk();
    $this->postJson(route('api.public.onboarding.policy', ['token' => $token]), [
        'policies' => array_keys(config('lead_onboarding.policies')),
    ])->assertOk();
    $this->postJson(route('api.public.onboarding.password', ['token' => $token]), [
        'password' => 'Owner-Pass!2026',
        'password_confirmation' => 'Owner-Pass!2026',
    ])->assertOk();
    $this->postJson(route('api.public.onboarding.complete', ['token' => $token]))->assertOk();

    expect($lead->fresh()->status)->toBe(LeadStatus::Onboarded);

    $owner = User::query()->where('email', 'jane.onboard@example.com')->firstOrFail();
    $company = Company::factory()->create(['owner_user_id' => $owner->id, 'name' => 'Jane Co']);
    app(SubscriptionTrialService::class)->startFirstCompanyTrial($owner, $company);
    expect($lead->fresh()->status)->toBe(LeadStatus::Trial);

    // LEG-ADM-01382: trial activation never downgrades a Converted lead
    $convertedOwner = User::factory()->customer()->create();
    $convertedLead = $service->create($sa, [
        'contact_name' => 'Converted Lead',
        'email' => 'converted.guard@example.com',
        'source' => LeadSource::Other->value,
        'interested_product' => InterestedProduct::Broker->value,
    ]);
    $convertedLead->forceFill(['status' => LeadStatus::Converted])->save();
    LeadOnboardingInvitation::query()->create([
        'id' => (string) Str::uuid(),
        'lead_id' => $convertedLead->id,
        'email' => $convertedLead->email,
        'email_normalized' => 'converted.guard@example.com',
        'token_hash' => hash('sha256', 'converted-guard'),
        'expires_at' => now()->addDay(),
        'sent_at' => now(),
        'used_at' => now(),
        'completed_user_id' => $convertedOwner->id,
        'delivery_status' => 'sent',
        'created_by_user_id' => $sa->id,
    ]);
    $convertedCompany = Company::factory()->create(['owner_user_id' => $convertedOwner->id]);
    $dummyTrial = CompanySubscriptionTrial::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $convertedCompany->id,
        'owner_user_id' => $convertedOwner->id,
        'starts_at' => now(),
        'ends_at' => now()->addDays(15),
        'timezone' => 'UTC',
        'activated_notified_at' => now(),
        'reminder_sent_for_days' => [],
    ]);
    app(LeadLifecycleService::class)->syncTrialActivated($convertedOwner, $convertedCompany, $dummyTrial);
    expect($convertedLead->fresh()->status)->toBe(LeadStatus::Converted);
});

/**
 * Legacy IDs verified in this test:
 * - admin can access users index
 * - admin can create crm user
 * - admin can manually create lead via web
 * - sales executive cannot access users management
 * - admin can access roles page
 * - deleting a user soft deletes the record
 */
test('[LEG-ADM-01389..01393, LEG-ADM-01395] internal user management roles and lifecycle', function (): void {
    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    $salesRole = Role::query()->where('slug', 'internal.sales_executive')->where('domain', PermissionDomain::Internal->value)->firstOrFail();

    adminParityLogin($sa);

    // LEG-ADM-01389: admin can access internal users index
    $this->get(route('admin.internal-users.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page->component('admin/internal-users/index'));

    // LEG-ADM-01390: admin can create internal user
    $this->post(route('admin.internal-users.store'), [
        'name' => 'New Sales Rep',
        'email' => 'rep.parity@truckbill.in',
        'password' => 'StrongPass!2026',
        'password_confirmation' => 'StrongPass!2026',
        'role_id' => $salesRole->id,
    ])->assertRedirect(route('admin.internal-users.index'));

    $rep = User::query()->where('email', 'rep.parity@truckbill.in')->firstOrFail();
    expect($rep->isInternal())->toBeTrue();

    // LEG-ADM-01391: admin can manually create lead via web
    $this->post(route('admin.crm.leads.store'), [
        'contact_name' => 'Manual Web Lead',
        'email' => 'manual.web@example.com',
        'mobile' => '9876543210',
        'company_name' => 'Manual Co',
        'interested_product' => InterestedProduct::Broker->value,
        'source' => LeadSource::Other->value,
    ])->assertRedirect();
    expect(Lead::query()->where('email', 'manual.web@example.com')->exists())->toBeTrue();

    // LEG-ADM-01393: admin can access roles page
    $this->get(route('admin.roles.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page->component('admin/roles/index'));

    // LEG-ADM-01395 (adapted to Nexus identity deactivation & self-deactivation guard)
    $this->post(route('admin.identities.deactivate', $sa), ['remark' => 'Self test'])
        ->assertForbidden();

    $this->post(route('admin.identities.deactivate', $rep), ['remark' => 'Offboarded rep'])
        ->assertRedirect(route('admin.identities.show', $rep));
    expect($rep->fresh()->isDeactivated())->toBeTrue();

    // LEG-ADM-01392: sales executive cannot access internal user management
    $activeExec = adminParityCreateInternalUser($sa, 'internal.sales_executive', 'exec.users.denied@example.com', [
        PermissionCodes::INTERNAL_CRM_VIEW,
    ]);
    adminParityLogin($activeExec);
    $this->get(route('admin.internal-users.index'))->assertForbidden();
});
