<?php

declare(strict_types=1);

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Entitlement\CoreModuleEntitlementResolver;
use App\Domains\Subscription\Enums\SubscriptionLifecycleStatus;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\AccountingPeriod;
use App\Models\AccountingVoucher;
use App\Models\BankCashAccount;
use App\Models\BranchAssignment;
use App\Models\BranchRoleAssignment;
use App\Models\BrokerInvoice;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\CompanySubscription;
use App\Models\DocumentNumberConfiguration;
use App\Models\Enquiry;
use App\Models\GeneralExpense;
use App\Models\GlLedger;
use App\Models\LorryHire;
use App\Models\LorryReceipt;
use App\Models\OwnerCatalogueItem;
use App\Models\PartloadChallan;
use App\Models\PartloadDeliveryReceipt;
use App\Models\PartloadInwardRegister;
use App\Models\Party;
use App\Models\PrintTemplateConfiguration;
use App\Models\Station;
use App\Models\SubscriptionInvoice;
use App\Models\TransporterVoucher;
use App\Models\Trip;
use App\Models\TripExpense;
use App\Models\Tyre;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\WorkflowDemoCompanySeeder;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

beforeEach(function (): void {
    TenantContextHolder::clear();
    Mail::fake();
    Http::fake();
});

afterEach(function (): void {
    TenantContextHolder::clear();
    config([
        'local_demo.password' => null,
        'local_demo.allow_workflow_seed' => false,
    ]);
});

function workflowDemoPassword(): string
{
    return 'workflow-demo-password-not-for-production';
}

function runWorkflowDemoSeeder(): void
{
    config(['local_demo.password' => workflowDemoPassword()]);
    (new WorkflowDemoCompanySeeder)->run();
}

function loginWorkflowDemoOwner(User $owner): void
{
    $response = test()->post(route('login.store'), [
        'email' => $owner->email,
        'password' => workflowDemoPassword(),
    ]);
    $response->assertRedirect();
    foreach ($response->headers->getCookies() as $cookie) {
        test()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    }
}

/**
 * @return array{owner: User, broker: Company, partload: Company, ownfleet: Company}
 */
function workflowDemoCompanies(): array
{
    $owner = User::query()->where('email', WorkflowDemoCompanySeeder::FALLBACK_OWNER_EMAIL)->first()
        ?? User::query()->where('email', WorkflowDemoCompanySeeder::OWNER_EMAIL)->firstOrFail();

    return [
        'owner' => $owner,
        'broker' => Company::query()->where('owner_user_id', $owner->id)->where('name', WorkflowDemoCompanySeeder::COMPANY_BROKER)->firstOrFail(),
        'partload' => Company::query()->where('owner_user_id', $owner->id)->where('name', WorkflowDemoCompanySeeder::COMPANY_PARTLOAD)->firstOrFail(),
        'ownfleet' => Company::query()->where('owner_user_id', $owner->id)->where('name', WorkflowDemoCompanySeeder::COMPANY_OWNFLEET)->firstOrFail(),
    ];
}

test('workflow demo seeder refuses production environment', function (): void {
    App::detectEnvironment(fn () => 'production');

    expect(fn () => (new WorkflowDemoCompanySeeder)->run())
        ->toThrow(RuntimeException::class, 'production');
})->after(function (): void {
    App::detectEnvironment(fn () => 'testing');
});

test('workflow demo seeder refuses unapproved non-local environments', function (): void {
    App::detectEnvironment(fn () => 'staging');
    config(['local_demo.allow_workflow_seed' => false]);

    expect(fn () => (new WorkflowDemoCompanySeeder)->run())
        ->toThrow(RuntimeException::class, 'WORKFLOW_DEMO_SEED_ALLOWED');
})->after(function (): void {
    App::detectEnvironment(fn () => 'testing');
});

test('workflow demo seeder creates three isolated business companies with operations idempotently', function (): void {
    $existingOwner = User::factory()->customer()->create([
        'name' => 'Existing Demo Owner',
        'email' => 'existing.owner@demo.test',
        'password' => Hash::make(workflowDemoPassword()),
        'email_verified_at' => now(),
    ]);
    $unaffected = app(CompanyWorkspaceService::class)
        ->createCompany($existingOwner, 'Unaffected Existing Company', 'Head Office');

    runWorkflowDemoSeeder();

    ['owner' => $owner, 'broker' => $broker, 'partload' => $partload, 'ownfleet' => $ownfleet] = workflowDemoCompanies();

    expect(Hash::check(workflowDemoPassword(), $owner->password))->toBeTrue()
        ->and($broker->gstin)->not->toBeNull()
        ->and($partload->email)->toBe('partload.demo@demo.test')
        ->and($ownfleet->branches()->where('name', 'Head Office')->where('is_head_office', true)->exists())->toBeTrue()
        ->and(BankCashAccount::query()->where('company_id', $broker->id)->count())->toBe(3)
        ->and(GlLedger::query()->where('company_id', $ownfleet->id)->count())->toBeGreaterThan(0)
        ->and(AccountingPeriod::query()->where('company_id', $broker->id)->exists())->toBeTrue()
        ->and(DocumentNumberConfiguration::query()->where('company_id', $partload->id)->where('document_type', 'lorry_receipt')->exists())->toBeTrue()
        ->and(PrintTemplateConfiguration::query()->where('company_id', $ownfleet->id)->where('document_type', 'ownfleet_bilty')->exists())->toBeTrue()
        ->and(Station::query()->where('owner_user_id', $owner->id)->count())->toBe(15)
        ->and(OwnerCatalogueItem::query()->where('owner_user_id', $owner->id)->where('catalogue_type', 'goods_type')->count())->toBeGreaterThanOrEqual(8)
        ->and(OwnerCatalogueItem::query()->where('owner_user_id', $owner->id)->where('catalogue_type', 'package_type')->count())->toBeGreaterThanOrEqual(2)
        ->and(Party::query()->where('company_id', $broker->id)->where('name', 'like', '% Customer %')->count())->toBe(10)
        ->and(Party::query()->where('company_id', $partload->id)->where('name', 'like', '% Transporter %')->count())->toBe(5)
        ->and(Party::query()->where('company_id', $ownfleet->id)->whereHas('roles', fn ($query) => $query->where('role', 'pump_vendor'))->count())->toBe(3)
        ->and(Vehicle::query()->where('company_id', $ownfleet->id)->where('ownership', 'own')->count())->toBe(5)
        ->and(Vehicle::query()->where('company_id', $broker->id)->where('ownership', 'market')->count())->toBe(8)
        ->and(Vehicle::query()->where('company_id', $partload->id)->where('ownership', 'market')->count())->toBe(8)
        ->and(Enquiry::query()->where('company_id', $broker->id)->count())->toBe(5)
        ->and(LorryReceipt::query()->where('company_id', $broker->id)->count())->toBe(12)
        ->and(LorryHire::query()->where('company_id', $broker->id)->count())->toBe(10)
        ->and(LorryReceipt::query()->where('company_id', $partload->id)->count())->toBe(20)
        ->and(PartloadChallan::query()->where('company_id', $partload->id)->count())->toBe(5)
        ->and(PartloadInwardRegister::query()->where('company_id', $partload->id)->count())->toBe(3)
        ->and(Trip::query()->where('company_id', $ownfleet->id)->count())->toBe(12)
        ->and(BrokerInvoice::query()->where('company_id', $broker->id)->count())->toBe(4)
        ->and(BrokerInvoice::query()->where('company_id', $partload->id)->count())->toBe(4)
        ->and(BrokerInvoice::query()->where('company_id', $ownfleet->id)->count())->toBe(4)
        ->and(TransporterVoucher::query()->where('company_id', $broker->id)->count())->toBe(8)
        ->and(PartloadDeliveryReceipt::query()->where('company_id', $partload->id)->count())->toBe(5)
        ->and(TripExpense::query()->where('company_id', $ownfleet->id)->count())->toBe(20)
        ->and(GeneralExpense::query()->where('company_id', $ownfleet->id)->count())->toBe(5)
        ->and(GeneralExpense::query()->whereIn('company_id', [$broker->id, $partload->id])->count())->toBe(0)
        ->and(Tyre::query()->where('company_id', $ownfleet->id)->count())->toBe(4)
        ->and(AccountingVoucher::query()->where('company_id', $broker->id)->count())->toBeGreaterThan(0)
        ->and(AccountingVoucher::query()->where('company_id', $partload->id)->count())->toBeGreaterThan(0)
        ->and(AccountingVoucher::query()->where('company_id', $ownfleet->id)->count())->toBeGreaterThan(0)
        ->and(LorryReceipt::query()->where('company_id', $partload->id)->where('workflow_context', 'broker')->count())->toBe(0)
        ->and(SubscriptionInvoice::query()->whereIn('company_id', [$broker->id, $partload->id, $ownfleet->id])->count())->toBe(0)
        ->and(Company::query()->whereKey($unaffected->id)->exists())->toBeTrue()
        ->and($unaffected->fresh()->name)->toBe('Unaffected Existing Company');

    Mail::assertNothingSent();
    Http::assertNothingSent();

    $resolver = app(CoreModuleEntitlementResolver::class);
    $capabilities = app(CompanyCapabilityResolver::class);

    foreach ([
        [$broker, SubscriptionModule::Broker, 10000, 'branch.lorry-receipts.index', ['branch.partload.bilties.index', 'branch.ownfleet.reports.index'], 'branch.broker.lorry-hires.index'],
        [$partload, SubscriptionModule::Partload, 18000, 'branch.partload.bilties.index', ['branch.lorry-receipts.index', 'branch.ownfleet.reports.index'], 'branch.partload.challans.index'],
        [$ownfleet, SubscriptionModule::OwnFleet, 100, 'branch.lorry-receipts.index', ['branch.partload.bilties.index', 'branch.broker.reports.index'], 'branch.fleet.tyres.index'],
    ] as [$company, $module, $capacity, $allowedRoute, $deniedRoutes, $addonRoute]) {
        $subscription = CompanySubscription::query()
            ->where('company_id', $company->id)
            ->where('status', 'active')
            ->firstOrFail();
        $membership = CompanyMembership::query()
            ->where('company_id', $company->id)
            ->where('user_id', $owner->id)
            ->whereNull('deactivated_at')
            ->firstOrFail();
        $head = $company->branches()->where('name', 'Head Office')->firstOrFail();

        expect($resolver->entitledModules($company))->toBe([$module])
            ->and($capabilities->resolve($company)['lifecycle_status'])->toBe(SubscriptionLifecycleStatus::Active->value)
            ->and($subscription->tenure)->toBe('yearly')
            ->and($subscription->items()->where('item_type', 'plan')->where('code', 'business')->where('module', $module->value)->exists())->toBeTrue()
            ->and($subscription->items()->where('item_type', 'plan')->count())->toBe(1)
            ->and($subscription->items()->where('item_type', 'addon')->where('code', 'accounting')->exists())->toBeTrue()
            ->and((int) $subscription->items()->where('item_type', 'plan')->value('capacity_units_snapshot'))->toBe($capacity)
            ->and($subscription->paid_through_date?->toDateString())->toBe(now('Asia/Kolkata')->addYear()->toDateString())
            ->and(BranchAssignment::query()->where('company_membership_id', $membership->id)->where('branch_id', $head->id)->whereNull('deactivated_at')->exists())->toBeTrue()
            ->and(BranchRoleAssignment::query()->where('company_membership_id', $membership->id)->where('branch_id', $head->id)->whereNull('deactivated_at')->exists())->toBeTrue();

        loginWorkflowDemoOwner($owner);
        enterBranchWorkspace($company, $head)->assertRedirect();
        $this->get(route($allowedRoute))->assertOk();
        $this->get(route($addonRoute))->assertOk();
        $this->get(route('branch.accounting.reports.trial-balance'))->assertOk();
        foreach ($deniedRoutes as $deniedRoute) {
            $this->get(route($deniedRoute))->assertForbidden();
        }
        $this->post(route('workspace.context.leave-branch'))->assertRedirect();
    }

    loginWorkflowDemoOwner($owner);
    $ownerCompanies = $this->get(route('owner.companies.index'));
    $ownerCompanies->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/companies/index')
            ->has('companies.data', 3));
    expect(Company::query()->where('owner_user_id', $owner->id)->orderBy('name')->pluck('name')->all())->toBe([
        WorkflowDemoCompanySeeder::COMPANY_BROKER,
        WorkflowDemoCompanySeeder::COMPANY_OWNFLEET,
        WorkflowDemoCompanySeeder::COMPANY_PARTLOAD,
    ]);

    $companyCount = Company::query()->where('owner_user_id', $owner->id)->count();
    $partyCount = Party::query()->whereIn('company_id', [$broker->id, $partload->id, $ownfleet->id])->count();
    $receiptCount = LorryReceipt::query()->whereIn('company_id', [$broker->id, $partload->id, $ownfleet->id])->count();
    $invoiceCount = BrokerInvoice::query()->whereIn('company_id', [$broker->id, $partload->id, $ownfleet->id])->count();
    $voucherCount = AccountingVoucher::query()->whereIn('company_id', [$broker->id, $partload->id, $ownfleet->id])->count();
    $subscriptionDates = CompanySubscription::query()
        ->whereIn('company_id', [$broker->id, $partload->id, $ownfleet->id])
        ->orderBy('id')
        ->get()
        ->map(fn (CompanySubscription $subscription): ?string => $subscription->paid_through_date?->toDateString())
        ->all();

    runWorkflowDemoSeeder();

    expect(Company::query()->where('owner_user_id', $owner->id)->count())->toBe($companyCount)
        ->and(Party::query()->whereIn('company_id', [$broker->id, $partload->id, $ownfleet->id])->count())->toBe($partyCount)
        ->and(LorryReceipt::query()->whereIn('company_id', [$broker->id, $partload->id, $ownfleet->id])->count())->toBe($receiptCount)
        ->and(BrokerInvoice::query()->whereIn('company_id', [$broker->id, $partload->id, $ownfleet->id])->count())->toBe($invoiceCount)
        ->and(AccountingVoucher::query()->whereIn('company_id', [$broker->id, $partload->id, $ownfleet->id])->count())->toBe($voucherCount)
        ->and(CompanySubscription::query()->whereIn('company_id', [$broker->id, $partload->id, $ownfleet->id])->where('status', 'active')->count())->toBe(3)
        ->and(CompanySubscription::query()->whereIn('company_id', [$broker->id, $partload->id, $ownfleet->id])->orderBy('id')->get()->map(fn (CompanySubscription $subscription): ?string => $subscription->paid_through_date?->toDateString())->all())->toBe($subscriptionDates)
        ->and(User::query()->where('email', WorkflowDemoCompanySeeder::FALLBACK_OWNER_EMAIL)->count())->toBe(1);
});

test('workflow demo seeder reuses the existing demo owner without resetting the password', function (): void {
    $owner = User::factory()->customer()->create([
        'name' => 'Demo Alpha Owner',
        'email' => WorkflowDemoCompanySeeder::OWNER_EMAIL,
        'password' => Hash::make('existing-owner-password'),
        'email_verified_at' => now(),
    ]);

    config(['local_demo.password' => workflowDemoPassword()]);
    (new WorkflowDemoCompanySeeder)->run();

    expect(User::query()->where('email', WorkflowDemoCompanySeeder::OWNER_EMAIL)->count())->toBe(1)
        ->and(Hash::check('existing-owner-password', $owner->fresh()->password))->toBeTrue()
        ->and(Company::query()->where('owner_user_id', $owner->id)->whereIn('name', [
            WorkflowDemoCompanySeeder::COMPANY_BROKER,
            WorkflowDemoCompanySeeder::COMPANY_PARTLOAD,
            WorkflowDemoCompanySeeder::COMPANY_OWNFLEET,
        ])->count())->toBe(3)
        ->and(User::query()->where('email', WorkflowDemoCompanySeeder::FALLBACK_OWNER_EMAIL)->exists())->toBeFalse();
});
