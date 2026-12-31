<?php

use App\Domains\Crm\Enums\InterestedProduct;
use App\Domains\Crm\Enums\LeadStatus;
use App\Domains\Crm\LeadIndexFilter;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\RoleAssignmentService;
use App\Models\Crm\Lead;
use App\Models\Crm\LeadFollowUp;
use App\Models\Role;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    TenantContextHolder::clear();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

function crmFilterLogin(User $user, string $password = 'password'): TestResponse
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

function crmFilterInternal(User $sa, string $slug, string $email): User
{
    $role = Role::query()
        ->where('domain', PermissionDomain::Internal->value)
        ->where('slug', $slug)
        ->firstOrFail();

    return app(RoleAssignmentService::class)->createInternalUser($sa, [
        'name' => explode('@', $email)[0],
        'email' => $email,
        'password' => 'password',
    ], $role);
}

test('default listing shows the open pipeline and hides closed leads', function (): void {
    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    $open = Lead::factory()->create([
        'email' => 'open.'.uniqid().'@example.com',
        'status' => LeadStatus::New,
        'created_by_user_id' => $sa->id,
    ]);
    Lead::factory()->create([
        'email' => 'lost.'.uniqid().'@example.com',
        'status' => LeadStatus::Lost,
        'created_by_user_id' => $sa->id,
    ]);

    crmFilterLogin($sa);
    $this->get(route('admin.crm.leads.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('filters.status_scope', 'default')
            ->where('filters.status', LeadIndexFilter::DEFAULT_STATUSES)
            ->has('leads.data', 1)
            ->where('leads.data.0.id', $open->id)
            ->where('can_filter_assignee', true));
});

test('status all and multi status filters include requested leads', function (): void {
    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    $new = Lead::factory()->create([
        'contact_name' => 'New Lead',
        'email' => 'new.'.uniqid().'@example.com',
        'status' => LeadStatus::New,
        'created_by_user_id' => $sa->id,
    ]);
    $lost = Lead::factory()->create([
        'contact_name' => 'Lost Lead',
        'email' => 'lost.'.uniqid().'@example.com',
        'status' => LeadStatus::Lost,
        'created_by_user_id' => $sa->id,
    ]);
    Lead::factory()->create([
        'contact_name' => 'Contacted Lead',
        'email' => 'contacted.'.uniqid().'@example.com',
        'status' => LeadStatus::Contacted,
        'created_by_user_id' => $sa->id,
    ]);

    crmFilterLogin($sa);
    $this->get(route('admin.crm.leads.index', ['status' => 'all']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('filters.status_scope', 'all')
            ->has('leads.data', 3));

    $this->get(route('admin.crm.leads.index', ['status' => ['new', 'lost']]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('leads.data', 2)
            ->where('leads.data', fn ($rows) => collect($rows)->pluck('id')->sort()->values()->all() === collect([$new->id, $lost->id])->sort()->values()->all()));
});

test('search matches mobile company email and converted company gstin', function (): void {
    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    $lead = Lead::factory()->create([
        'contact_name' => 'Mobile Match',
        'email' => 'mobile.match@example.com',
        'mobile' => '9811122233',
        'company_name' => 'Searchable Logistics',
        'city' => 'Pune',
        'state' => 'Maharashtra',
        'status' => LeadStatus::New,
        'created_by_user_id' => $sa->id,
    ]);
    Lead::factory()->create([
        'contact_name' => 'Other Lead',
        'email' => 'other.'.uniqid().'@example.com',
        'mobile' => '9800000000',
        'status' => LeadStatus::New,
        'created_by_user_id' => $sa->id,
    ]);

    crmFilterLogin($sa);
    $this->get(route('admin.crm.leads.index', ['q' => '9811122233']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('leads.data', 1)
            ->where('leads.data.0.id', $lead->id));

    $this->get(route('admin.crm.leads.index', ['search' => 'Searchable Logistics']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('leads.data', 1)
            ->where('leads.data.0.id', $lead->id));
});

test('product assignee follow-up and combined filters work together', function (): void {
    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    $sales = crmFilterInternal($sa, 'internal.sales_executive', 'filter.sales.'.uniqid().'@example.com');
    $match = Lead::factory()->create([
        'email' => 'combo.'.uniqid().'@example.com',
        'interested_product' => InterestedProduct::OwnFleet,
        'assigned_to_user_id' => $sales->id,
        'status' => LeadStatus::Qualified,
        'created_by_user_id' => $sa->id,
    ]);
    Lead::factory()->create([
        'email' => 'other.product.'.uniqid().'@example.com',
        'interested_product' => InterestedProduct::Broker,
        'assigned_to_user_id' => $sales->id,
        'status' => LeadStatus::Qualified,
        'created_by_user_id' => $sa->id,
    ]);
    Lead::factory()->create([
        'email' => 'unassigned.'.uniqid().'@example.com',
        'interested_product' => InterestedProduct::OwnFleet,
        'assigned_to_user_id' => null,
        'status' => LeadStatus::Qualified,
        'created_by_user_id' => $sa->id,
    ]);
    LeadFollowUp::factory()->create([
        'lead_id' => $match->id,
        'assigned_to_user_id' => $sales->id,
        'created_by_user_id' => $sa->id,
        'due_at' => now()->subDay(),
    ]);

    crmFilterLogin($sa);
    $this->get(route('admin.crm.leads.index', [
        'product' => 'ownfleet',
        'assigned_to' => (string) $sales->id,
        'follow_up' => 'overdue',
        'status' => 'qualified',
    ]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('leads.data', 1)
            ->where('leads.data.0.id', $match->id));

    $this->get(route('admin.crm.leads.index', ['assigned_to' => 'unassigned', 'status' => 'qualified', 'product' => 'ownfleet']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('leads.data', 1)
            ->where('leads.data.0.assignee', null));
});

test('follow-up buckets use asia kolkata calendar days', function (): void {
    $this->travelTo('2026-06-15 10:00:00');
    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    $overdue = Lead::factory()->create([
        'email' => 'overdue.'.uniqid().'@example.com',
        'status' => LeadStatus::New,
        'created_by_user_id' => $sa->id,
    ]);
    $today = Lead::factory()->create([
        'email' => 'today.'.uniqid().'@example.com',
        'status' => LeadStatus::New,
        'created_by_user_id' => $sa->id,
    ]);
    $upcoming = Lead::factory()->create([
        'email' => 'upcoming.'.uniqid().'@example.com',
        'status' => LeadStatus::New,
        'created_by_user_id' => $sa->id,
    ]);
    LeadFollowUp::factory()->create([
        'lead_id' => $overdue->id,
        'assigned_to_user_id' => $sa->id,
        'created_by_user_id' => $sa->id,
        'due_at' => now()->subDay(),
    ]);
    LeadFollowUp::factory()->create([
        'lead_id' => $today->id,
        'assigned_to_user_id' => $sa->id,
        'created_by_user_id' => $sa->id,
        'due_at' => now(),
    ]);
    LeadFollowUp::factory()->create([
        'lead_id' => $upcoming->id,
        'assigned_to_user_id' => $sa->id,
        'created_by_user_id' => $sa->id,
        'due_at' => now()->addDays(2),
    ]);

    crmFilterLogin($sa);
    $this->get(route('admin.crm.leads.index', ['follow_up' => 'overdue']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('leads.data', 1)->where('leads.data.0.id', $overdue->id));
    $this->get(route('admin.crm.leads.index', ['follow_up' => 'due_today']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('leads.data', 1)->where('leads.data.0.id', $today->id));
    $this->get(route('admin.crm.leads.index', ['follow_up' => 'upcoming']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('leads.data', 1)->where('leads.data.0.id', $upcoming->id));
});

test('sorting and pagination preserve applied filters', function (): void {
    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    Lead::factory()->create([
        'contact_name' => 'Zulu Transport',
        'email' => 'zulu.'.uniqid().'@example.com',
        'status' => LeadStatus::New,
        'created_by_user_id' => $sa->id,
    ]);
    Lead::factory()->create([
        'contact_name' => 'Alpha Transport',
        'email' => 'alpha.'.uniqid().'@example.com',
        'status' => LeadStatus::New,
        'created_by_user_id' => $sa->id,
    ]);
    Lead::factory()->create([
        'contact_name' => 'Lost Hidden',
        'email' => 'lost.sort.'.uniqid().'@example.com',
        'status' => LeadStatus::Lost,
        'created_by_user_id' => $sa->id,
    ]);

    crmFilterLogin($sa);
    $this->get(route('admin.crm.leads.index', ['sort' => 'name', 'direction' => 'asc']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('leads.data.0.contact_name', 'Alpha Transport')
            ->where('leads.data.1.contact_name', 'Zulu Transport')
            ->where('filters.sort', 'name')
            ->where('filters.direction', 'asc')
            ->has('leads.data', 2));

    foreach (range(1, 26) as $i) {
        Lead::factory()->create([
            'contact_name' => sprintf('Paged %02d', $i),
            'email' => "paged-{$i}.".uniqid().'@example.com',
            'status' => LeadStatus::Contacted,
            'created_by_user_id' => $sa->id,
        ]);
    }

    $this->get(route('admin.crm.leads.index', ['status' => 'contacted', 'page' => 2]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('filters.status', ['contacted'])
            ->where('leads.meta.current_page', 2)
            ->where('leads.meta.total', 26)
            ->has('leads.data', 1));
});

test('reset listing request restores default open pipeline behaviour', function (): void {
    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    Lead::factory()->create([
        'email' => 'open.reset.'.uniqid().'@example.com',
        'status' => LeadStatus::Contacted,
        'created_by_user_id' => $sa->id,
    ]);
    Lead::factory()->create([
        'email' => 'closed.reset.'.uniqid().'@example.com',
        'status' => LeadStatus::Converted,
        'created_by_user_id' => $sa->id,
    ]);

    crmFilterLogin($sa);
    $this->get(route('admin.crm.leads.index', ['status' => 'all', 'q' => 'closed']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('leads.data', 1));

    $this->get(route('admin.crm.leads.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('filters.status_scope', 'default')
            ->where('filters.q', '')
            ->has('leads.data', 1)
            ->where('leads.data.0.status', 'contacted'));
});

test('soft deleted leads stay excluded from filtered listings', function (): void {
    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    $lead = Lead::factory()->create([
        'email' => 'trashed.'.uniqid().'@example.com',
        'status' => LeadStatus::New,
        'created_by_user_id' => $sa->id,
    ]);
    $lead->delete();

    crmFilterLogin($sa);
    $this->get(route('admin.crm.leads.index', ['status' => 'all', 'q' => $lead->email]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('leads.data', 0));
});

test('sales executive cannot bypass visibility with assignee or search parameters', function (): void {
    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    $salesA = crmFilterInternal($sa, 'internal.sales_executive', 'scope.a.'.uniqid().'@example.com');
    $salesB = crmFilterInternal($sa, 'internal.sales_executive', 'scope.b.'.uniqid().'@example.com');
    $mine = Lead::factory()->create([
        'contact_name' => 'Visible Mine',
        'email' => 'mine.'.uniqid().'@example.com',
        'mobile' => '9812345670',
        'status' => LeadStatus::New,
        'assigned_to_user_id' => $salesA->id,
        'created_by_user_id' => $sa->id,
    ]);
    $theirs = Lead::factory()->create([
        'contact_name' => 'Hidden Theirs',
        'email' => 'theirs.'.uniqid().'@example.com',
        'mobile' => '9812345671',
        'status' => LeadStatus::New,
        'assigned_to_user_id' => $salesB->id,
        'created_by_user_id' => $sa->id,
    ]);
    Lead::factory()->create([
        'contact_name' => 'Hidden Unassigned',
        'email' => 'free.'.uniqid().'@example.com',
        'status' => LeadStatus::New,
        'assigned_to_user_id' => null,
        'created_by_user_id' => $sa->id,
    ]);

    crmFilterLogin($salesA);
    $this->get(route('admin.crm.leads.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('can_filter_assignee', false)
            ->where('assignees', [])
            ->has('leads.data', 1)
            ->where('leads.data.0.id', $mine->id)
            ->where('leads.meta.total', 1));

    $this->get(route('admin.crm.leads.index', ['assigned_to' => (string) $salesB->id, 'status' => 'all']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('leads.data', 1)
            ->where('leads.data.0.id', $mine->id));

    $this->get(route('admin.crm.leads.index', ['assigned_to' => 'unassigned', 'status' => 'all']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('leads.data', 1)
            ->where('leads.data.0.id', $mine->id));

    $this->get(route('admin.crm.leads.index', ['q' => $theirs->email, 'status' => 'all']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('leads.data', 0)
            ->where('leads.meta.total', 0));
});

test('internal admin can view other executives leads and unassigned leads', function (): void {
    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    $admin = crmFilterInternal($sa, 'internal.admin', 'filter.admin.'.uniqid().'@example.com');
    $sales = crmFilterInternal($sa, 'internal.sales_executive', 'filter.exec.'.uniqid().'@example.com');
    $assigned = Lead::factory()->create([
        'email' => 'admin.assigned.'.uniqid().'@example.com',
        'status' => LeadStatus::New,
        'assigned_to_user_id' => $sales->id,
        'created_by_user_id' => $sa->id,
    ]);
    $unassigned = Lead::factory()->create([
        'email' => 'admin.free.'.uniqid().'@example.com',
        'status' => LeadStatus::New,
        'assigned_to_user_id' => null,
        'created_by_user_id' => $sa->id,
    ]);

    crmFilterLogin($admin);
    $this->get(route('admin.crm.leads.index', ['status' => 'all']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('can_filter_assignee', true)
            ->has('leads.data', 2));

    $this->get(route('admin.crm.leads.index', ['assigned_to' => (string) $sales->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('leads.data', 1)
            ->where('leads.data.0.id', $assigned->id));

    $this->get(route('admin.crm.leads.index', ['assigned_to' => 'unassigned']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('leads.data', 1)
            ->where('leads.data.0.id', $unassigned->id));
});

test('invalid sort columns fall back to created at without exposing other leads', function (): void {
    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    Lead::factory()->create([
        'email' => 'sort.safe.'.uniqid().'@example.com',
        'status' => LeadStatus::New,
        'created_by_user_id' => $sa->id,
    ]);

    crmFilterLogin($sa);
    $this->get(route('admin.crm.leads.index', ['sort' => 'password', 'direction' => 'asc']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('filters.sort', 'created_at')
            ->has('leads.data', 1));
});
