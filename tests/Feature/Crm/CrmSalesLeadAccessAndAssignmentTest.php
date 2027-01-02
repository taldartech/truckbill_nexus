<?php

use App\Domains\Crm\CrmLeadAssignmentSettings;
use App\Domains\Crm\Enums\InterestedProduct;
use App\Domains\Crm\Enums\LeadSource;
use App\Domains\Crm\LeadService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\RoleAssignmentService;
use App\Models\Crm\Lead;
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

function crmAccessLogin(User $user, string $password = 'password'): TestResponse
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

function crmAccessSales(User $sa, string $email): User
{
    $role = Role::query()
        ->where('domain', PermissionDomain::Internal->value)
        ->where('slug', 'internal.sales_executive')
        ->firstOrFail();

    return app(RoleAssignmentService::class)->createInternalUser($sa, [
        'name' => explode('@', $email)[0],
        'email' => $email,
        'password' => 'password',
    ], $role);
}

test('sales executive sees only assigned leads and cannot open another executive lead', function (): void {
    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    $salesA = crmAccessSales($sa, 'sales.a.'.uniqid().'@example.com');
    $salesB = crmAccessSales($sa, 'sales.b.'.uniqid().'@example.com');

    $mine = Lead::factory()->create([
        'email' => 'mine.'.uniqid().'@example.com',
        'assigned_to_user_id' => $salesA->id,
        'created_by_user_id' => $sa->id,
    ]);
    $theirs = Lead::factory()->create([
        'email' => 'theirs.'.uniqid().'@example.com',
        'assigned_to_user_id' => $salesB->id,
        'created_by_user_id' => $sa->id,
    ]);
    Lead::factory()->create([
        'email' => 'unassigned.'.uniqid().'@example.com',
        'assigned_to_user_id' => null,
        'created_by_user_id' => $sa->id,
    ]);

    crmAccessLogin($salesA);
    $this->get(route('admin.crm.leads.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('leads.data', 1)
            ->where('leads.data.0.id', $mine->id));

    $this->get(route('admin.crm.leads.show', $theirs))->assertForbidden();
    $this->post(route('admin.crm.leads.notes.store', $theirs), ['body' => 'Should be denied'])
        ->assertForbidden();
    $this->get(route('admin.crm.dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('metrics.leads_total', 1));
});

test('reassigned lead is immediately hidden from the previous sales executive', function (): void {
    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    $salesA = crmAccessSales($sa, 'reassign.a.'.uniqid().'@example.com');
    $salesB = crmAccessSales($sa, 'reassign.b.'.uniqid().'@example.com');
    $lead = Lead::factory()->create([
        'assigned_to_user_id' => $salesA->id,
        'created_by_user_id' => $sa->id,
    ]);

    app(LeadService::class)->assign($sa, $lead, $salesB, 'Move to executive B');

    crmAccessLogin($salesA);
    $this->get(route('admin.crm.leads.show', $lead))->assertForbidden();

    crmAccessLogin($salesB);
    $this->get(route('admin.crm.leads.show', $lead))->assertOk();
});

test('internal admin cannot delete leads and sales executive cannot assign', function (): void {
    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    $adminRole = Role::query()->where('slug', 'internal.admin')->where('domain', PermissionDomain::Internal->value)->firstOrFail();
    $admin = app(RoleAssignmentService::class)->createInternalUser($sa, [
        'name' => 'Internal Admin',
        'email' => 'crm.admin.'.uniqid().'@example.com',
        'password' => 'password',
    ], $adminRole);
    $sales = crmAccessSales($sa, 'crm.sales.'.uniqid().'@example.com');
    $lead = Lead::factory()->create([
        'assigned_to_user_id' => $sales->id,
        'created_by_user_id' => $sa->id,
    ]);

    crmAccessLogin($admin);
    $this->delete(route('admin.crm.leads.destroy', $lead), ['remark' => 'Admin delete attempt'])
        ->assertForbidden();

    crmAccessLogin($sales);
    $this->post(route('admin.crm.leads.assign', $lead), [
        'assigned_to_user_id' => $sales->id,
        'remark' => 'Self assign',
    ])->assertForbidden();
    $this->get(route('admin.crm.settings.edit'))->assertForbidden();
});

test('automatic assignment assigns new website leads and leaves them unassigned when disabled or assignee inactive', function (): void {
    $sa = User::factory()->superAdmin()->create();
    $sales = crmAccessSales($sa, 'auto.assign.'.uniqid().'@example.com');
    $settings = app(CrmLeadAssignmentSettings::class);
    $service = app(LeadService::class);

    $settings->update($sa, false, $sales->id);
    $disabled = $service->captureFromWebsite([
        'contact_name' => 'Disabled Auto',
        'email' => 'disabled.auto.'.uniqid().'@example.com',
        'interested_product' => InterestedProduct::Broker->value,
    ])['lead'];
    expect($disabled->assigned_to_user_id)->toBeNull();

    $settings->update($sa, true, $sales->id);
    $enabled = $service->captureFromWebsite([
        'contact_name' => 'Enabled Auto',
        'email' => 'enabled.auto.'.uniqid().'@example.com',
        'interested_product' => InterestedProduct::Broker->value,
    ])['lead'];
    expect($enabled->assigned_to_user_id)->toBe($sales->id)
        ->and($enabled->activities()->where('activity_type', 'assigned')->exists())->toBeTrue();

    $explicit = $service->create($sa, [
        'contact_name' => 'Explicit Assign',
        'email' => 'explicit.auto.'.uniqid().'@example.com',
        'source' => LeadSource::Website->value,
        'interested_product' => InterestedProduct::Broker->value,
        'assigned_to_user_id' => $sa->id,
    ]);
    expect($explicit->assigned_to_user_id)->toBe($sa->id);

    $manual = $service->create($sa, [
        'contact_name' => 'Manual Self',
        'email' => 'manual.self.'.uniqid().'@example.com',
        'source' => LeadSource::Referral->value,
        'interested_product' => InterestedProduct::Broker->value,
    ]);
    expect($manual->assigned_to_user_id)->toBe($sa->id);

    $sales->forceFill(['deactivated_at' => now()])->save();
    expect($settings->snapshot()['warning'])->not->toBeNull();

    $inactiveDefault = $service->captureFromWebsite([
        'contact_name' => 'Inactive Default',
        'email' => 'inactive.auto.'.uniqid().'@example.com',
        'interested_product' => InterestedProduct::Broker->value,
    ])['lead'];
    expect($inactiveDefault->assigned_to_user_id)->toBeNull();
});

test('sales executive lead creation stays assigned to the creator', function (): void {
    $sa = User::factory()->superAdmin()->create();
    $sales = crmAccessSales($sa, 'self.assign.'.uniqid().'@example.com');

    $lead = app(LeadService::class)->create($sales, [
        'contact_name' => 'Self Assigned',
        'email' => 'self.assign.'.uniqid().'@example.com',
        'source' => LeadSource::UlipMca->value,
        'interested_product' => InterestedProduct::Broker->value,
    ]);

    expect($lead->assigned_to_user_id)->toBe($sales->id);
});

test('duplicate detection does not disclose another executive lead to a sales executive', function (): void {
    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    $salesA = crmAccessSales($sa, 'dup.a.'.uniqid().'@example.com');
    $salesB = crmAccessSales($sa, 'dup.b.'.uniqid().'@example.com');
    $email = 'shared.dup.'.uniqid().'@example.com';

    Lead::factory()->create([
        'contact_name' => 'Secret Other Lead',
        'email' => $email,
        'email_normalized' => $email,
        'interested_product' => InterestedProduct::Broker,
        'assigned_to_user_id' => $salesB->id,
        'created_by_user_id' => $sa->id,
    ]);

    crmAccessLogin($salesA);
    $response = $this->from(route('admin.crm.leads.create'))->post(route('admin.crm.leads.store'), [
        'contact_name' => 'Attempt Duplicate',
        'email' => $email,
        'source' => LeadSource::Other->value,
        'interested_product' => InterestedProduct::Broker->value,
    ]);

    $response->assertSessionHasErrors('email');
    expect(session('errors')->first('email'))->not->toContain('Secret Other Lead');
});
