<?php

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Crm\Enums\InterestedProduct;
use App\Domains\Crm\Enums\LeadSource;
use App\Domains\Crm\LeadService;
use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\Crm\Lead;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
    (new SubscriptionCatalogueSeeder)->run();
});

function crmWorkspaceLogin(User $user, string $password = 'password'): void
{
    if (auth()->check()) {
        test()->post(route('logout'));
    }

    test()->post(route('login.store'), [
        'email' => $user->email,
        'password' => $password,
    ])->assertRedirect();
}

/**
 * @return array{admin: User, lead: Lead, company: Company}
 */
function crmWorkspaceFixture(): array
{
    $admin = User::factory()->superAdmin()->create([
        'password' => Hash::make('secret-123'),
    ]);
    $owner = User::factory()->customer()->create([
        'email' => 'workspace.owner@example.com',
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Workspace Logistics');
    $company->forceFill(['gstin' => '27AABCU9603R1ZM'])->save();

    $plan = SubscriptionPlan::query()->where('is_active', true)->orderBy('module')->firstOrFail();
    CompanySubscription::factory()->create([
        'company_id' => $company->id,
        'catalogue_version_id' => $plan->catalogue_version_id,
        'status' => 'active',
    ]);

    $lead = app(LeadService::class)->create($admin, [
        'contact_name' => 'Workspace Lead',
        'email' => 'workspace.lead@example.com',
        'mobile' => '9876543210',
        'company_name' => 'Prospect Name Pvt Ltd',
        'city' => 'Pune',
        'source' => LeadSource::Website->value,
        'interested_product' => InterestedProduct::Broker->value,
    ]);

    $lead->forceFill([
        'converted_company_id' => $company->id,
        'converted_user_id' => $owner->id,
    ])->save();

    return [
        'admin' => $admin,
        'lead' => $lead->fresh(),
        'company' => $company->fresh(),
    ];
}

test('crm lead index enriches rows with company and subscription summary', function () {
    $fixture = crmWorkspaceFixture();
    crmWorkspaceLogin($fixture['admin'], 'secret-123');

    $this->get(route('admin.crm.leads.index', ['q' => '27AABCU9603R1ZM']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/crm/leads/index')
            ->has('subscription_statuses')
            ->where('filters.subscription_status', 'all')
            ->has('leads.data', 1)
            ->where('leads.data.0.contact_name', 'Workspace Lead')
            ->where('leads.data.0.associated_company_name', 'Workspace Logistics')
            ->where('leads.data.0.subscription_status', fn ($value) => is_string($value) && $value !== '')
            ->where('leads.data.0.subscription_plan', fn ($value) => $value === null || is_string($value)));
});

test('crm lead show exposes unified workspace sections and direct payment url', function () {
    $fixture = crmWorkspaceFixture();
    crmWorkspaceLogin($fixture['admin'], 'secret-123');

    $expectedDirectPaymentUrl = route('admin.direct-payments.create', [
        'customer_company' => $fixture['company']->id,
        'crm_lead' => $fixture['lead']->id,
    ]);

    $this->get(route('admin.crm.leads.show', $fixture['lead']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/crm/leads/show')
            ->has('owner_workspace.companies', 1)
            ->where('owner_workspace.has_workspace', true)
            ->where('owner_workspace.companies.0.name', 'Workspace Logistics')
            ->where('owner_workspace.companies.0.direct_payment_url', $expectedDirectPaymentUrl)
            ->has('billing_summary.payments')
            ->has('billing_summary.invoices')
            ->has('billing_summary.invoice_first')
            ->where('urls.direct_payment', $expectedDirectPaymentUrl)
            ->where('can_record_direct_payment', true));
});
