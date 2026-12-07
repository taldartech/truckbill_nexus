<?php

declare(strict_types=1);

require_once __DIR__.'/../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../Support/RbacPersonaHelpers.php';

use App\Domains\Communications\CommunicationCreditService;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\Enums\CommunicationCreditEntryType;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Rbac\RoleAssignmentService;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Support\SubscriptionClock;
use App\Domains\Support\Enums\SupportTicketPriority;
use App\Domains\Support\Enums\SupportTicketSource;
use App\Domains\Support\Enums\SupportTicketStatus;
use App\Domains\Support\Exceptions\SupportDomainException;
use App\Domains\Support\SupportTicketAccess;
use App\Domains\Support\SupportTicketService;
use App\Models\Branch;
use App\Models\CommunicationCreditLedgerEntry;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\Role;
use App\Models\Support\SupportCategory;
use App\Models\Support\SupportSetting;
use App\Models\Support\SupportSlaRule;
use App\Models\Support\SupportTicket;
use App\Models\User;
use App\Support\Outbox\OutboxMessage;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\SupportCategorySeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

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

function securitySupportCategory(): SupportCategory
{
    return SupportCategory::query()->where('slug', 'billing-subscription')->firstOrFail();
}

function securitySupportCompanyContext(): array
{
    $owner = User::factory()->customer()->create(['password' => Hash::make('security-support-secret')]);
    $workspace = app(CompanyWorkspaceService::class);
    $company = $workspace->createCompany($owner, 'Security Support Co '.uniqid('', true));
    $branch = $company->branches()->firstOrFail();

    securitySupportGrantBranchAdmin($owner, $company, $branch, $owner);

    return compact('owner', 'company', 'branch');
}

function securitySupportGrantBranchAdmin(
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
        ?? app(CompanyWorkspaceService::class)->assignBranch($membership, $branch, 'Security support test branch');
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
        'Security support test role',
    );
}

function securitySupportInternalManager(): User
{
    $sa = User::factory()->superAdmin()->create();

    $user = User::factory()->internal()->create([
        'password' => Hash::make('internal-manager-secret'),
    ]);
    $role = Role::query()
        ->where('domain', PermissionDomain::Internal->value)
        ->where('slug', 'internal.support_manager')
        ->firstOrFail();
    app(RoleAssignmentService::class)->assignInternalRole($sa, $user, $role, 'Security support manager');

    return $user;
}

function securitySupportInternalExecutive(): User
{
    $sa = User::factory()->superAdmin()->create();

    $user = User::factory()->internal()->create([
        'password' => Hash::make('internal-exec-secret'),
    ]);
    $role = Role::query()
        ->where('domain', PermissionDomain::Internal->value)
        ->where('slug', 'internal.support_executive')
        ->firstOrFail();
    app(RoleAssignmentService::class)->assignInternalRole($sa, $user, $role, 'Security support executive');

    return $user;
}

function securitySupportCreateTicket(array $ctx): SupportTicket
{
    return app(SupportTicketService::class)->createCustomerTicket(
        $ctx['owner'],
        $ctx['company'],
        $ctx['branch'],
        SupportTicketSource::Branch,
        [
            'category_id' => securitySupportCategory()->id,
            'subject' => 'Security ticket '.uniqid('', true),
            'description' => 'Customer-visible opening message',
            'priority' => 'normal',
        ],
    );
}

test('cross-company branch user cannot reply to another company support ticket', function (): void {
    $alpha = securitySupportCompanyContext();
    $beta = securitySupportCompanyContext();
    $ticket = securitySupportCreateTicket($alpha);

    rbacHttpAs($beta['owner'], ['company' => $beta['company'], 'branch' => $beta['branch']]);

    $this->post(route('branch.support.tickets.reply', $ticket), [
        'body' => 'Cross-tenant reply attempt',
    ])->assertNotFound();
});

test('customer without support reply permission cannot reply', function (): void {
    $ctx = securitySupportCompanyContext();
    $ticket = securitySupportCreateTicket($ctx);
    $viewer = rbacCustomBranchPersona(
        $ctx,
        'customer.support_viewer_'.uniqid('', true),
        'Support viewer only',
        [PermissionCodes::SUPPORT_VIEW],
    );

    rbacHttpAs($viewer, ['company' => $ctx['company'], 'branch' => $ctx['branch']]);

    $response = $this->post(route('branch.support.tickets.reply', $ticket), [
        'body' => 'Should not send',
    ]);

    rbacExpectHttpDenied($response);
    $response->assertSessionHasErrors('body');
});

test('branch customer cannot change ticket status on internal admin routes', function (): void {
    $ctx = securitySupportCompanyContext();
    $ticket = securitySupportCreateTicket($ctx);

    rbacHttpAs($ctx['owner'], ['company' => $ctx['company'], 'branch' => $ctx['branch']]);

    $this->post(route('admin.support.tickets.transition', $ticket), [
        'status' => SupportTicketStatus::Resolved->value,
        'remark' => 'Unauthorized',
    ])->assertForbidden();
});

test('support executive cannot open reports without reports permission', function (): void {
    $executive = securitySupportInternalExecutive();

    $this->actingAs($executive)
        ->get(route('admin.support.reports.index'))
        ->assertForbidden();
});

test('branch ticket show inertia props omit internal notes and message counts', function (): void {
    $ctx = securitySupportCompanyContext();
    $manager = securitySupportInternalManager();
    $ticket = securitySupportCreateTicket($ctx);

    app(SupportTicketService::class)->addInternalNote($manager, $ticket, 'Secret escalation note');

    rbacHttpAs($ctx['owner'], ['company' => $ctx['company'], 'branch' => $ctx['branch']]);

    $this->get(route('branch.support.tickets.show', $ticket))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('messages', 1)
            ->where('messages.0.body', 'Customer-visible opening message')
            ->missing('messages.1')
        );
});

test('crm create rejects invalid related company references', function (): void {
    $sa = User::factory()->superAdmin()->create();

    $this->actingAs($sa)->post(route('admin.crm.tickets.store'), [
        'subject' => 'Bad related company',
        'description' => 'Should fail validation',
        'category' => 'system',
        'priority' => 'medium',
        'related_company_id' => (string) Str::uuid(),
    ])->assertSessionHasErrors('related_company_id');
});

test('expired subscription still allows branch support reply while blocking operational mutate', function (): void {
    $clock = app(SubscriptionClock::class);
    $clock->freeze(CarbonImmutable::parse('2026-05-01 10:00:00', 'UTC'));

    $owner = User::factory()->customer()->create(['password' => Hash::make('expired-reply-secret')]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Expired Reply Support Co');
    $branch = $company->branches()->firstOrFail();
    securitySupportGrantBranchAdmin($owner, $company, $branch, $owner);

    $ticket = app(SupportTicketService::class)->createCustomerTicket(
        $owner,
        $company,
        $branch,
        SupportTicketSource::Branch,
        [
            'category_id' => securitySupportCategory()->id,
            'subject' => 'Need renewal help',
            'description' => 'Initial message',
            'priority' => 'normal',
        ],
    );

    $clock->freeze(CarbonImmutable::parse('2026-05-20 10:00:00', 'UTC'));
    CompanyCapabilityResolver::invalidate($company);

    $resolver = app(CompanyCapabilityResolver::class);
    expect($resolver->allowsMutate($company, CompanyCapabilities::OWNFLEET_VEHICLE_DRIVERS))->toBeFalse()
        ->and($resolver->allowsMutate($company, CompanyCapabilities::PLATFORM_SUPPORT))->toBeTrue();

    rbacHttpAs($owner, ['company' => $company, 'branch' => $branch]);

    $this->post(route('branch.support.tickets.reply', $ticket), [
        'body' => 'Follow-up after expiry',
    ])->assertRedirect();

    expect(
        $ticket->messages()->where('body', 'Follow-up after expiry')->exists(),
    )->toBeTrue();
});

test('first response timestamp is recorded only for customer-visible human replies', function (): void {
    $ctx = securitySupportCompanyContext();
    $manager = securitySupportInternalManager();
    $executive = User::factory()->internal()->create();
    $ticket = securitySupportCreateTicket($ctx);

    app(SupportTicketService::class)->addInternalNote($manager, $ticket, 'Internal triage');
    expect($ticket->fresh()->first_responded_at)->toBeNull();

    app(SupportTicketService::class)->assign($manager, $ticket->fresh(), $executive, 'Queue hand-off');
    expect($ticket->fresh()->first_responded_at)->toBeNull();

    app(SupportTicketService::class)->replyInternal(
        $manager,
        $ticket->fresh(),
        'Hidden from customer',
        customerVisible: false,
    );
    expect($ticket->fresh()->first_responded_at)->toBeNull();

    app(SupportTicketService::class)->replyInternal(
        $manager,
        $ticket->fresh(),
        'Hello from support',
        customerVisible: true,
    );

    expect($ticket->fresh()->first_responded_at)->not->toBeNull();
});

test('sla due dates are omitted while global sla tracking is disabled', function (): void {
    SupportSlaRule::query()->create([
        'name' => 'Normal SLA',
        'priority' => SupportTicketPriority::Normal->value,
        'first_response_minutes' => 60,
        'resolution_minutes' => 480,
        'is_active' => true,
    ]);

    $settings = SupportSetting::query()->firstOrFail();
    $settings->forceFill(['sla_enabled' => false])->save();

    $ctx = securitySupportCompanyContext();
    $ticket = securitySupportCreateTicket($ctx);

    expect($ticket->first_response_due_at)->toBeNull()
        ->and($ticket->resolution_due_at)->toBeNull()
        ->and($ticket->sla_rule_id)->toBeNull();
});

test('sla due dates are stamped when global sla tracking is enabled', function (): void {
    SupportSlaRule::query()->create([
        'name' => 'Normal SLA enabled',
        'priority' => SupportTicketPriority::Normal->value,
        'first_response_minutes' => 30,
        'resolution_minutes' => 240,
        'is_active' => true,
    ]);

    $settings = SupportSetting::query()->firstOrFail();
    $settings->forceFill(['sla_enabled' => true])->save();

    $ctx = securitySupportCompanyContext();
    $ticket = securitySupportCreateTicket($ctx);

    expect($ticket->first_response_due_at)->not->toBeNull()
        ->and($ticket->resolution_due_at)->not->toBeNull()
        ->and($ticket->sla_rule_id)->not->toBeNull();
});

test('failed support ticket create does not enqueue outbox or consume communication credits', function (): void {
    $ctx = securitySupportCompanyContext();
    $credits = app(CommunicationCreditService::class);
    $credits->record($ctx['company'], CommunicationChannel::Sms, CommunicationCreditEntryType::Included, 50);

    $outboxBefore = OutboxMessage::query()->where('event_type', 'support.ticket.created')->count();
    $ledgerBefore = CommunicationCreditLedgerEntry::query()->where('company_id', $ctx['company']->id)->count();

    rbacHttpAs($ctx['owner'], ['company' => $ctx['company'], 'branch' => $ctx['branch']]);

    $this->post(route('branch.support.tickets.store'), [
        'category_id' => (string) Str::uuid(),
        'subject' => 'Broken create',
        'description' => 'Missing category',
        'priority' => 'normal',
    ])->assertSessionHasErrors('category_id');

    expect(OutboxMessage::query()->where('event_type', 'support.ticket.created')->count())->toBe($outboxBefore)
        ->and(CommunicationCreditLedgerEntry::query()->where('company_id', $ctx['company']->id)->count())->toBe($ledgerBefore);
});

test('successful support ticket create enqueues outbox without charging communication credits', function (): void {
    $ctx = securitySupportCompanyContext();
    $credits = app(CommunicationCreditService::class);
    $credits->record($ctx['company'], CommunicationChannel::Sms, CommunicationCreditEntryType::Included, 50);

    $outboxBefore = OutboxMessage::query()->where('event_type', 'support.ticket.created')->count();
    $ledgerBefore = CommunicationCreditLedgerEntry::query()->where('company_id', $ctx['company']->id)->count();

    rbacHttpAs($ctx['owner'], ['company' => $ctx['company'], 'branch' => $ctx['branch']]);

    $this->post(route('branch.support.tickets.store'), [
        'category_id' => securitySupportCategory()->id,
        'subject' => 'Credit-safe support ticket',
        'description' => 'Opening message',
        'priority' => 'normal',
    ])->assertRedirect();

    expect(OutboxMessage::query()->where('event_type', 'support.ticket.created')->count())->toBe($outboxBefore + 1)
        ->and(CommunicationCreditLedgerEntry::query()->where('company_id', $ctx['company']->id)->count())->toBe($ledgerBefore);
});

test('support executive cannot change ticket status without manage permission', function (): void {
    $ctx = securitySupportCompanyContext();
    $executive = securitySupportInternalExecutive();
    $ticket = securitySupportCreateTicket($ctx);

    expect(fn () => app(SupportTicketService::class)->transition(
        $executive,
        $ticket,
        SupportTicketStatus::Resolved,
        'Should be denied',
    ))->toThrow(SupportDomainException::class, 'Internal support management is not permitted.');
});

test('customer visible message query never returns internal notes', function (): void {
    $ctx = securitySupportCompanyContext();
    $manager = securitySupportInternalManager();
    $ticket = securitySupportCreateTicket($ctx);

    app(SupportTicketService::class)->addInternalNote($manager, $ticket, 'Not for customers');

    $visible = app(SupportTicketAccess::class)
        ->customerVisibleMessagesQuery($ticket->fresh(), false)
        ->pluck('body')
        ->all();

    expect($visible)->toBe(['Customer-visible opening message']);
});
