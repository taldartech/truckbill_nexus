<?php

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Crm\Enums\InterestedProduct;
use App\Domains\Crm\Enums\LeadSource;
use App\Domains\Crm\Enums\LeadStatus;
use App\Domains\Crm\Exceptions\CrmDomainException;
use App\Domains\Crm\LeadService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\RoleAssignmentService;
use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\Crm\Lead;
use App\Models\Role;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    TenantContextHolder::clear();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

function crmConvertedLogin(User $user, string $password = 'password'): TestResponse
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

function crmConvertedInternal(User $sa, string $slug, string $email): User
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

/**
 * @return array{lead: Lead, company: Company, subscription: CompanySubscription, owner: User}
 */
function crmConvertedLead(User $sa, ?User $assignee = null): array
{
    $owner = User::factory()->customer()->create([
        'email' => 'converted.owner.'.uniqid().'@example.com',
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Converted Logistics '.uniqid());
    $plan = SubscriptionPlan::query()->where('is_active', true)->orderBy('module')->firstOrFail();
    $subscription = CompanySubscription::factory()->create([
        'company_id' => $company->id,
        'catalogue_version_id' => $plan->catalogue_version_id,
        'status' => 'active',
    ]);

    $lead = app(LeadService::class)->create($sa, [
        'contact_name' => 'Converted Lead',
        'email' => 'converted.lead.'.uniqid().'@example.com',
        'source' => LeadSource::Referral->value,
        'interested_product' => InterestedProduct::Broker->value,
        'assigned_to_user_id' => $assignee?->id ?? $sa->id,
    ]);
    $lead->forceFill([
        'status' => LeadStatus::Converted,
        'converted_company_id' => $company->id,
        'converted_user_id' => $owner->id,
    ])->save();

    return [
        'lead' => $lead->fresh(),
        'company' => $company->fresh(),
        'subscription' => $subscription->fresh(),
        'owner' => $owner,
    ];
}

test('authorized users can assign a previously unassigned converted lead', function (): void {
    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    $sales = crmConvertedInternal($sa, 'internal.sales_executive', 'converted.assign.'.uniqid().'@example.com');
    $fixture = crmConvertedLead($sa);
    $fixture['lead']->forceFill(['assigned_to_user_id' => null])->save();

    crmConvertedLogin($sa);
    $this->post(route('admin.crm.leads.assign', $fixture['lead']), [
        'assigned_to_user_id' => $sales->id,
        'remark' => 'Assign converted customer owner',
    ])->assertRedirect(route('admin.crm.leads.show', $fixture['lead']));

    $lead = $fixture['lead']->fresh();
    expect($lead->assigned_to_user_id)->toBe($sales->id)
        ->and($lead->status)->toBe(LeadStatus::Converted)
        ->and($lead->converted_company_id)->toBe($fixture['company']->id)
        ->and($lead->converted_user_id)->toBe($fixture['owner']->id)
        ->and($lead->activities()->where('activity_type', 'assigned')->exists())->toBeTrue();
});

test('authorized users can reassign a converted lead without changing customer records', function (): void {
    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    $admin = crmConvertedInternal($sa, 'internal.admin', 'converted.admin.'.uniqid().'@example.com');
    $salesA = crmConvertedInternal($sa, 'internal.sales_executive', 'converted.a.'.uniqid().'@example.com');
    $salesB = crmConvertedInternal($sa, 'internal.sales_executive', 'converted.b.'.uniqid().'@example.com');
    $fixture = crmConvertedLead($sa, $salesA);
    $companyDeactivatedAt = $fixture['company']->deactivated_at;
    $subscriptionStatus = $fixture['subscription']->status;

    crmConvertedLogin($admin);
    $this->get(route('admin.crm.leads.show', $fixture['lead']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('can_assign', true)
            ->where('can_schedule_follow_up', false)
            ->where('lead.status', 'converted'));

    $this->post(route('admin.crm.leads.assign', $fixture['lead']), [
        'assigned_to_user_id' => $salesB->id,
        'remark' => 'Handover converted account',
    ])->assertRedirect(route('admin.crm.leads.show', $fixture['lead']));

    $lead = $fixture['lead']->fresh();
    expect($lead->assigned_to_user_id)->toBe($salesB->id)
        ->and($lead->status)->toBe(LeadStatus::Converted)
        ->and($lead->converted_company_id)->toBe($fixture['company']->id)
        ->and($fixture['company']->fresh()->deactivated_at)->toEqual($companyDeactivatedAt)
        ->and($fixture['subscription']->fresh()->status)->toBe($subscriptionStatus)
        ->and($fixture['subscription']->fresh()->company_id)->toBe($fixture['company']->id);

    crmConvertedLogin($salesA);
    $this->get(route('admin.crm.leads.show', $lead))->assertForbidden();

    crmConvertedLogin($salesB);
    $this->get(route('admin.crm.leads.show', $lead))->assertOk();
});

test('lost and disqualified leads cannot be reassigned', function (): void {
    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    $sales = crmConvertedInternal($sa, 'internal.sales_executive', 'closed.assign.'.uniqid().'@example.com');
    $service = app(LeadService::class);

    $lost = $service->create($sa, [
        'contact_name' => 'Lost Lead',
        'email' => 'lost.lead.'.uniqid().'@example.com',
        'source' => LeadSource::Other->value,
        'interested_product' => InterestedProduct::Broker->value,
    ]);
    $service->transition($sa, $lost, LeadStatus::Lost, 'Closed lost');

    $disqualified = $service->create($sa, [
        'contact_name' => 'Disqualified Lead',
        'email' => 'dq.lead.'.uniqid().'@example.com',
        'source' => LeadSource::Other->value,
        'interested_product' => InterestedProduct::Broker->value,
    ]);
    $service->transition($sa, $disqualified, LeadStatus::Disqualified, 'Not a fit');

    expect(fn () => $service->assign($sa, $lost->fresh(), $sales, 'Should fail'))
        ->toThrow(CrmDomainException::class, 'Lost and disqualified leads cannot be reassigned.');
    expect(fn () => $service->assign($sa, $disqualified->fresh(), $sales, 'Should fail'))
        ->toThrow(CrmDomainException::class, 'Lost and disqualified leads cannot be reassigned.');

    crmConvertedLogin($sa);
    $this->get(route('admin.crm.leads.show', $lost->fresh()))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('can_assign', false)
            ->where('can_schedule_follow_up', false));
    $this->post(route('admin.crm.leads.assign', $lost->fresh()), [
        'assigned_to_user_id' => $sales->id,
        'remark' => 'Should fail',
    ])->assertSessionHasErrors('assigned_to_user_id');
});

test('sales executive cannot assign a converted lead', function (): void {
    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    $salesA = crmConvertedInternal($sa, 'internal.sales_executive', 'converted.deny.a.'.uniqid().'@example.com');
    $salesB = crmConvertedInternal($sa, 'internal.sales_executive', 'converted.deny.b.'.uniqid().'@example.com');
    $fixture = crmConvertedLead($sa, $salesA);

    crmConvertedLogin($salesA);
    $this->post(route('admin.crm.leads.assign', $fixture['lead']), [
        'assigned_to_user_id' => $salesB->id,
        'remark' => 'Not allowed',
    ])->assertForbidden();

    expect($fixture['lead']->fresh()->assigned_to_user_id)->toBe($salesA->id);
});

test('converted lead assignment still requires a remark', function (): void {
    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    $sales = crmConvertedInternal($sa, 'internal.sales_executive', 'converted.remark.'.uniqid().'@example.com');
    $fixture = crmConvertedLead($sa);

    crmConvertedLogin($sa);
    $this->from(route('admin.crm.leads.show', $fixture['lead']))
        ->post(route('admin.crm.leads.assign', $fixture['lead']), [
            'assigned_to_user_id' => $sales->id,
            'remark' => '',
        ])
        ->assertRedirect(route('admin.crm.leads.show', $fixture['lead']))
        ->assertSessionHasErrors('remark');

    expect($fixture['lead']->fresh()->assigned_to_user_id)->toBe($sa->id);
});
