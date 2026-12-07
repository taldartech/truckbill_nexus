<?php

declare(strict_types=1);

require_once __DIR__.'/../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../Support/RbacPersonaHelpers.php';

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Rbac\RoleAssignmentService;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Support\SubscriptionClock;
use App\Domains\Support\Enums\SupportMessageVisibility;
use App\Domains\Support\Enums\SupportTicketSource;
use App\Domains\Support\Enums\SupportTicketStatus;
use App\Domains\Support\SupportTicketAccess;
use App\Domains\Support\SupportTicketService;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\Role;
use App\Models\Support\SupportCategory;
use App\Models\Support\SupportTicket;
use App\Models\Support\SupportTicketMessage;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\SupportCategorySeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    app()->forgetInstance(SubscriptionClock::class);
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new SupportCategorySeeder)->run();
    $this->withoutMiddleware(ValidateCsrfToken::class);

    tripGrantMany('customer.admin', [
        PermissionCodes::SUPPORT_VIEW,
        PermissionCodes::SUPPORT_CREATE,
        PermissionCodes::SUPPORT_REPLY,
    ]);
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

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

test('owner can create a platform support ticket from the owner panel', function (): void {
    $ctx = platformSupportIsolatedCompany();
    $this->actingAs($ctx['owner']);

    $response = $this->post(route('owner.support.tickets.store'), [
        'customer_company' => $ctx['company']->id,
        'category_id' => platformSupportCategory()->id,
        'subject' => 'Owner panel support request',
        'description' => 'Need help from Owner Panel without branch session.',
        'priority' => 'normal',
    ]);

    $ticket = SupportTicket::query()->where('subject', 'Owner panel support request')->firstOrFail();
    $response->assertRedirect(route('owner.support.tickets.show', $ticket));
    expect($ticket->source)->toBe(SupportTicketSource::Owner)
        ->and($ticket->ticket_number)->toMatch('/^TB-SUP-\d{6}$/');
});

test('branch user can create a platform support ticket with numbered reference', function (): void {
    $ctx = platformSupportIsolatedCompany();
    rbacHttpAs($ctx['owner'], ['company' => $ctx['company'], 'branch' => $ctx['branch']]);

    $response = $this->post(route('branch.support.tickets.store'), [
        'category_id' => platformSupportCategory()->id,
        'subject' => 'Cannot export trial balance',
        'description' => 'Export fails after latest update.',
        'priority' => 'high',
    ]);

    $response->assertRedirect();
    $ticket = SupportTicket::query()->where('subject', 'Cannot export trial balance')->firstOrFail();
    expect($ticket->ticket_number)->toMatch('/^TB-SUP-\d{6}$/')
        ->and($ticket->source)->toBe(SupportTicketSource::Branch)
        ->and($ticket->company_id)->toBe($ctx['company']->id);
});

test('internal notes are hidden from customer ticket views', function (): void {
    $ctx = platformSupportIsolatedCompany();
    $manager = platformSupportInternalManager();

    $ticket = app(SupportTicketService::class)->createCustomerTicket(
        $ctx['owner'],
        $ctx['company'],
        $ctx['branch'],
        SupportTicketSource::Branch,
        [
            'category_id' => platformSupportCategory()->id,
            'subject' => 'Isolation ticket',
            'description' => 'Customer-visible body',
            'priority' => 'normal',
        ],
    );

    app(SupportTicketService::class)->addInternalNote($manager, $ticket, 'Finance escalation context');

    rbacHttpAs($ctx['owner'], ['company' => $ctx['company'], 'branch' => $ctx['branch']]);
    $this->get(route('branch.support.tickets.show', $ticket))
        ->assertOk()
        ->assertDontSee('Finance escalation context');

    $visibleCount = app(SupportTicketAccess::class)
        ->customerVisibleMessagesQuery($ticket->fresh(), false)
        ->count();
    expect($visibleCount)->toBe(1)
        ->and(SupportTicketMessage::query()->where('ticket_id', $ticket->id)->where('visibility', SupportMessageVisibility::Internal)->exists())->toBeTrue();
});

test('platform support tickets are tenant isolated between companies', function (): void {
    $alpha = platformSupportIsolatedCompany();
    $beta = platformSupportIsolatedCompany();

    $ticket = app(SupportTicketService::class)->createCustomerTicket(
        $alpha['owner'],
        $alpha['company'],
        $alpha['branch'],
        SupportTicketSource::Branch,
        [
            'category_id' => platformSupportCategory()->id,
            'subject' => 'Alpha-only ticket',
            'description' => 'Tenant A',
            'priority' => 'normal',
        ],
    );

    rbacHttpAs($beta['owner'], ['company' => $beta['company'], 'branch' => $beta['branch']]);
    $this->get(route('branch.support.tickets.show', $ticket))->assertNotFound();
});

test('expired subscription still allows raising a branch support ticket', function (): void {
    $clock = app(SubscriptionClock::class);
    $clock->freeze(CarbonImmutable::parse('2026-05-01 10:00:00', 'UTC'));

    $owner = User::factory()->customer()->create(['password' => Hash::make('platform-support-secret')]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Expired Support Co');
    $branch = $company->branches()->firstOrFail();
    platformSupportGrantBranchAdmin($owner, $company, $branch, $owner);

    $clock->freeze(CarbonImmutable::parse('2026-05-20 10:00:00', 'UTC'));
    CompanyCapabilityResolver::invalidate($company);

    $resolver = app(CompanyCapabilityResolver::class);
    expect($resolver->allowsMutate($company, CompanyCapabilities::OWNFLEET_VEHICLE_DRIVERS))->toBeFalse()
        ->and($resolver->allowsMutate($company, CompanyCapabilities::PLATFORM_SUPPORT))->toBeTrue();

    rbacHttpAs($owner, ['company' => $company, 'branch' => $branch]);
    $this->post(route('branch.support.tickets.store'), [
        'category_id' => platformSupportCategory()->id,
        'subject' => 'Renewal blocked',
        'description' => 'Need help renewing after trial expiry.',
        'priority' => 'urgent',
    ])->assertRedirect();

    expect(SupportTicket::query()->where('company_id', $company->id)->count())->toBe(1);
});

test('internal team can create a ticket on behalf of a customer with internal source', function (): void {
    $ctx = platformSupportIsolatedCompany();
    $manager = platformSupportInternalManager();

    $ticket = app(SupportTicketService::class)->createInternalTicket(
        $manager,
        $ctx['company'],
        $ctx['branch'],
        [
            'category_id' => platformSupportCategory()->id,
            'subject' => 'Phone call follow-up',
            'description' => 'Customer called about invoice numbering.',
            'priority' => 'normal',
            'requester_user_id' => $ctx['owner']->id,
        ],
    );

    expect($ticket->source)->toBe(SupportTicketSource::Internal)
        ->and($ticket->created_by_user_id)->toBe($manager->id)
        ->and($ticket->requester_user_id)->toBe($ctx['owner']->id)
        ->and($ticket->ticket_number)->toMatch('/^TB-SUP-\d{6}$/');
});

test('internal manager can assign and reopen a platform support ticket', function (): void {
    $ctx = platformSupportIsolatedCompany();
    $manager = platformSupportInternalManager();
    $executive = User::factory()->internal()->create();

    $ticket = app(SupportTicketService::class)->createCustomerTicket(
        $ctx['owner'],
        $ctx['company'],
        $ctx['branch'],
        SupportTicketSource::Branch,
        [
            'category_id' => platformSupportCategory()->id,
            'subject' => 'Assignment ticket',
            'description' => 'Please assist',
            'priority' => 'normal',
        ],
    );

    $assigned = app(SupportTicketService::class)->assign($manager, $ticket, $executive, 'Primary queue');
    expect($assigned->assigned_to_user_id)->toBe($executive->id);

    app(SupportTicketService::class)->resolve($manager, $assigned->fresh(), 'Fixed in config');
    $reopened = app(SupportTicketService::class)->reopen(
        $manager,
        $assigned->fresh(),
        'Customer reports regression',
    );

    expect($reopened->status)->toBe(SupportTicketStatus::Reopened);
});
