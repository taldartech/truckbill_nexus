<?php

use App\Domains\Crm\CrmLeadAssignmentSettings;
use App\Domains\Crm\Enums\InterestedProduct;
use App\Domains\Crm\Enums\LeadSource;
use App\Domains\Crm\LeadService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\RoleAssignmentService;
use App\Mail\LeadCapturedMail;
use App\Models\Crm\Lead;
use App\Models\InAppNotification;
use App\Models\Role;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    TenantContextHolder::clear();
    config([
        'public_leads.api_key' => 'test-website-lead-key',
        'public_leads.append_enquiry_on_open_duplicate' => true,
    ]);
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

function crmManualLogin(User $user, string $password = 'password'): TestResponse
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

function crmManualInternal(User $sa, string $slug, string $email): User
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

test('manual CRM lead creation sends no new-lead notification regardless of source or assignee', function (): void {
    Mail::fake();
    Notification::fake();
    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    $sales = crmManualInternal($sa, 'internal.sales_executive', 'manual.sales.'.uniqid().'@example.com');

    crmManualLogin($sa);
    $this->post(route('admin.crm.leads.store'), [
        'contact_name' => 'Manual Website Source',
        'email' => 'manual.website.'.uniqid().'@example.com',
        'source' => LeadSource::Website->value,
        'interested_product' => InterestedProduct::Broker->value,
        'assigned_to_user_id' => $sales->id,
    ])->assertRedirect();

    Mail::assertNothingOutgoing();
    Notification::assertNothingSent();
    expect(InAppNotification::query()->count())->toBe(0);
});

test('manual CRM create assigns the creator when no executive is selected', function (): void {
    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    $admin = crmManualInternal($sa, 'internal.admin', 'manual.admin.'.uniqid().'@example.com');
    $sales = crmManualInternal($sa, 'internal.sales_executive', 'manual.exec.'.uniqid().'@example.com');
    app(CrmLeadAssignmentSettings::class)->update($sa, true, $sales->id);

    crmManualLogin($sa);
    $this->post(route('admin.crm.leads.store'), [
        'contact_name' => 'SA Unassigned',
        'email' => 'sa.unassigned.'.uniqid().'@example.com',
        'source' => LeadSource::Referral->value,
        'interested_product' => InterestedProduct::Broker->value,
    ])->assertRedirect();
    expect(Lead::query()->where('contact_name', 'SA Unassigned')->firstOrFail()->assigned_to_user_id)->toBe($sa->id);

    crmManualLogin($admin);
    $this->post(route('admin.crm.leads.store'), [
        'contact_name' => 'Admin Unassigned',
        'email' => 'admin.unassigned.'.uniqid().'@example.com',
        'source' => LeadSource::Referral->value,
        'interested_product' => InterestedProduct::OwnFleet->value,
        'assigned_to_user_id' => '',
    ])->assertRedirect();
    expect(Lead::query()->where('contact_name', 'Admin Unassigned')->firstOrFail()->assigned_to_user_id)->toBe($admin->id);

    crmManualLogin($sales);
    $this->post(route('admin.crm.leads.store'), [
        'contact_name' => 'Sales Unassigned',
        'email' => 'sales.unassigned.'.uniqid().'@example.com',
        'source' => LeadSource::ColdCall->value,
        'interested_product' => InterestedProduct::Partload->value,
    ])->assertRedirect();
    expect(Lead::query()->where('contact_name', 'Sales Unassigned')->firstOrFail()->assigned_to_user_id)->toBe($sales->id);
});

test('authorized users can explicitly assign a manually created lead', function (): void {
    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    $sales = crmManualInternal($sa, 'internal.sales_executive', 'explicit.sales.'.uniqid().'@example.com');

    crmManualLogin($sa);
    $this->post(route('admin.crm.leads.store'), [
        'contact_name' => 'Explicit Assignee',
        'email' => 'explicit.assignee.'.uniqid().'@example.com',
        'source' => LeadSource::Referral->value,
        'interested_product' => InterestedProduct::Broker->value,
        'assigned_to_user_id' => $sales->id,
    ])->assertRedirect();

    expect(Lead::query()->where('contact_name', 'Explicit Assignee')->firstOrFail()->assigned_to_user_id)->toBe($sales->id);
});

test('sales executive cannot assign a new lead to another user', function (): void {
    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    $sales = crmManualInternal($sa, 'internal.sales_executive', 'deny.sales.'.uniqid().'@example.com');
    $other = crmManualInternal($sa, 'internal.sales_executive', 'deny.other.'.uniqid().'@example.com');

    crmManualLogin($sales);
    $this->post(route('admin.crm.leads.store'), [
        'contact_name' => 'Blocked Assign',
        'email' => 'blocked.assign.'.uniqid().'@example.com',
        'source' => LeadSource::Other->value,
        'interested_product' => InterestedProduct::Broker->value,
        'assigned_to_user_id' => $other->id,
    ])->assertForbidden();

    expect(Lead::query()->where('contact_name', 'Blocked Assign')->exists())->toBeFalse();
});

test('website webhook still notifies admins and uses configured automatic assignment', function (): void {
    Mail::fake();
    $sa = User::factory()->superAdmin()->create(['email' => 'sa.webhook.'.uniqid().'@example.com']);
    $admin = crmManualInternal($sa, 'internal.admin', 'webhook.admin.'.uniqid().'@example.com');
    $sales = crmManualInternal($sa, 'internal.sales_executive', 'webhook.sales.'.uniqid().'@example.com');
    app(CrmLeadAssignmentSettings::class)->update($sa, true, $sales->id);

    $this->postJson(route('api.public.leads.store'), [
        'name' => 'Website Visitor',
        'email' => 'visitor.'.uniqid().'@example.com',
        'mobile' => '9876543210',
        'product_interested_in' => 'broker',
        'source' => 'website_contact',
    ], [
        'Accept' => 'application/json',
        'X-Api-Key' => 'test-website-lead-key',
    ])->assertCreated();

    $lead = Lead::query()->where('contact_name', 'Website Visitor')->latest('created_at')->firstOrFail();
    expect($lead->assigned_to_user_id)->toBe($sales->id);
    Mail::assertQueuedCount(3);
    Mail::assertQueued(LeadCapturedMail::class, fn (LeadCapturedMail $mail) => $mail->hasTo($sa->email));
    Mail::assertQueued(LeadCapturedMail::class, fn (LeadCapturedMail $mail) => $mail->hasTo($admin->email));
    Mail::assertQueued(LeadCapturedMail::class, fn (LeadCapturedMail $mail) => $mail->hasTo($sales->email));
});

test('scheduling a follow-up does not send a new-lead capture notification', function (): void {
    Mail::fake();
    $sa = User::factory()->superAdmin()->create(['password' => Hash::make('password')]);
    $lead = app(LeadService::class)->create($sa, [
        'contact_name' => 'Follow Up Lead',
        'email' => 'followup.'.uniqid().'@example.com',
        'source' => LeadSource::Referral->value,
        'interested_product' => InterestedProduct::Broker->value,
    ]);

    app(LeadService::class)->scheduleFollowUp($sa, $lead, [
        'due_at' => now()->addDay()->toDateTimeString(),
        'notes' => 'Call tomorrow',
        'assigned_to_user_id' => $sa->id,
    ]);

    Mail::assertNothingOutgoing();
    expect($lead->fresh()->followUps()->count())->toBe(1);
});
