<?php

declare(strict_types=1);

use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\Invoice\Enums\BrokerInvoicePaymentStatus;
use App\Domains\Company\BranchDashboardService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Company\DashboardPeriod;
use App\Domains\Company\OwnerDashboardService;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Rbac\RoleAssignmentService;
use App\Domains\Subscription\Entitlement\CoreModuleEntitlementResolver;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\BrokerInvoice;
use App\Models\BrokerInvoicePayment;
use App\Models\CompanySubscriptionTrial;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use App\Support\Workspace\WorkspaceSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

require_once dirname(__DIR__).'/Support/OwnFleetTripHelpers.php';
require_once dirname(__DIR__).'/Support/BrokerLorryHireHelpers.php';
require_once dirname(__DIR__).'/Support/PartloadHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

function dashboardPeriod(string $key = 'this_month'): DashboardPeriod
{
    return DashboardPeriod::fromRequest(Request::create('/dashboard', 'GET', ['period' => $key]));
}

test('owner dashboard consolidates owned companies and stays on the owner panel', function () {
    $ctx = tripWorkspace();
    tripCreateOwnFleetLr($ctx);

    $this->actingAs($ctx['owner'])
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/home')
            ->where('workspace.panel', 'owner')
            ->where('insights.overview.active_users', fn ($count) => $count >= 1)
            ->where('insights.performance.bilties', 1)
            ->where('insights.performance.booked_freight', '12000.00')
            ->has('insights.companies', 1)
            ->where('insights.companies.0.name', $ctx['company']->name)
            ->missing('insights.companies.0.create_bilty'));
});

test('owner dashboard excludes another owner company totals', function () {
    $ctx = tripWorkspace();
    tripCreateOwnFleetLr($ctx);

    $otherOwner = User::factory()->customer()->create();
    app(CompanyWorkspaceService::class)->createCompany($otherOwner, 'Other Owner Co');

    $this->actingAs($otherOwner)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/home')
            ->where('insights.performance.bilties', 0)
            ->where('insights.performance.booked_freight', '0.00'));
});

test('dashboard rejects client tenant identifiers', function () {
    $ctx = tripWorkspace();

    $this->actingAs($ctx['owner'])
        ->get('/dashboard?company_id='.$ctx['company']->id)
        ->assertForbidden();
});

test('entering a branch opens the branch dashboard for the session branch', function () {
    $ctx = tripWorkspace();
    tripCreateOwnFleetLr($ctx);

    $this->actingAs($ctx['owner']);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/dashboard')
            ->where('branch.id', $ctx['branch']->id)
            ->where('insights.common.bilties', 1)
            ->where('insights.ownFleet.entitled', true)
            ->where('insights.broker', null)
            ->where('insights.partload', null)
            ->where('links.create_bilty', route('branch.lorry-receipts.create', absolute: false)));

    expect(session(WorkspaceSession::BRANCH_KEY))->toBe($ctx['branch']->id);
});

test('branch dashboard counts only the active branch', function () {
    $ctx = tripWorkspace();
    tripCreateOwnFleetLr($ctx);

    $this->actingAs($ctx['owner']);
    $otherBranch = app(CompanyWorkspaceService::class)->createBranch($ctx['company'], 'Second Branch');

    $payload = app(BranchDashboardService::class)->forBranch(
        $ctx['company'],
        $otherBranch,
        $ctx['owner'],
        dashboardPeriod(),
    );

    expect($payload['common']['bilties'])->toBe(0)
        ->and($payload)->not->toHaveKey('recent');
});

test('ownfleet dashboard reports vehicle availability from active trips', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);

    $payload = app(BranchDashboardService::class)->forBranch(
        $ctx['company'],
        $ctx['branch'],
        $ctx['owner'],
        dashboardPeriod(),
    );

    expect($payload['ownFleet']['metrics']['own_vehicles'])->toBe(1)
        ->and($payload['ownFleet']['metrics']['available_vehicles'])->toBe(1)
        ->and($payload['ownFleet']['metrics']['vehicles_on_trip'])->toBe(0);
});

test('broker dashboard hides hire financials without the hire add-on', function () {
    $ctx = brokerWorkspaceBase();
    tripActivate($ctx['company'], $ctx['branch']);
    brokerCreateBrokerLr($ctx);

    $payload = app(BranchDashboardService::class)->forBranch(
        $ctx['company'],
        $ctx['branch'],
        $ctx['owner'],
        dashboardPeriod(),
    );

    expect($payload['broker']['entitled'])->toBeTrue()
        ->and($payload['broker']['can_view_hires'])->toBeFalse()
        ->and($payload['broker']['financials']['lorry_hire_expenses'])->toBeNull()
        ->and($payload['common']['outstanding_payables'])->toBeNull()
        ->and($payload['common']['booked_freight'])->toBe('7500.00');
});

test('broker dashboard exposes hire metrics when the add-on and permission are present', function () {
    $ctx = brokerWorkspaceWithHire();
    tripActivate($ctx['company'], $ctx['branch']);
    brokerCreateBrokerLr($ctx);

    $payload = app(BranchDashboardService::class)->forBranch(
        $ctx['company'],
        $ctx['branch'],
        $ctx['owner'],
        dashboardPeriod(),
    );

    expect($payload['broker']['can_view_hires'])->toBeTrue()
        ->and($payload['broker']['financials']['lorry_hire_expenses'])->not->toBeNull()
        ->and($payload['common']['outstanding_payables'])->not->toBeNull();
});

test('partload dashboard is shown only for entitled partload companies', function () {
    $ctx = partloadWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);

    $payload = app(BranchDashboardService::class)->forBranch(
        $ctx['company'],
        $ctx['branch'],
        $ctx['owner'],
        dashboardPeriod(),
    );

    expect($payload['partload']['entitled'])->toBeTrue()
        ->and($payload['ownFleet'])->toBeNull()
        ->and($payload['broker'])->toBeNull()
        ->and($payload['partload']['metrics']['total_bilties'])->toBe(0);
});

test('users without freight visibility do not receive financial amounts', function () {
    $ctx = tripWorkspace();
    tripCreateOwnFleetLr($ctx);
    tripActivate($ctx['company'], $ctx['branch']);

    $viewer = User::factory()->customer()->create(['password' => Hash::make('no-freight-secret')]);
    $membership = app(CompanyWorkspaceService::class)->addMembership($ctx['company'], $viewer, 'Join');
    $assignment = app(CompanyWorkspaceService::class)->assignBranch($membership, $ctx['branch'], 'Assign');
    app(RoleAssignmentService::class)->assignCustomerBranchRole(
        $ctx['owner'],
        $membership,
        $ctx['branch'],
        $assignment,
        Role::query()->where('slug', 'customer.viewer_no_freight')->where('domain', PermissionDomain::Customer->value)->firstOrFail(),
        'Grant no-freight viewer',
    );
    tripGrant('customer.viewer_no_freight', PermissionCodes::LR_VIEW);
    tripGrant('customer.viewer_no_freight', PermissionCodes::TRIP_VIEW);
    tripGrant('customer.viewer_no_freight', PermissionCodes::INVOICE_VIEW);

    $payload = app(BranchDashboardService::class)->forBranch(
        $ctx['company'],
        $ctx['branch'],
        $viewer,
        dashboardPeriod(),
    );

    expect($payload['can_view_freight'])->toBeFalse()
        ->and($payload['common']['booked_freight'])->toBeNull()
        ->and($payload['common']['invoiced_revenue'])->toBeNull()
        ->and($payload['common']['gross_profit'])->toBeNull()
        ->and($payload['ownFleet']['financials'])->toBeNull()
        ->and($payload['performance']['booked_freight'])->toBeNull()
        ->and($payload['financial']['invoiced_amount'])->toBeNull()
        ->and($payload['trend'][0]['invoiced'])->toBeNull();
});

test('cancelled and soft-deleted bilties are excluded from dashboard counts', function () {
    $ctx = tripWorkspace();
    $kept = tripCreateOwnFleetLr($ctx);
    $cancelled = tripCreateOwnFleetLr($ctx);
    $deleted = tripCreateOwnFleetLr($ctx);

    $cancelled->forceFill(['status' => LrStatus::Cancelled->value])->save();
    $deleted->delete();

    $payload = app(BranchDashboardService::class)->forBranch(
        $ctx['company'],
        $ctx['branch'],
        $ctx['owner'],
        dashboardPeriod(),
    );

    expect($payload['common']['bilties'])->toBe(1)
        ->and($payload['common']['booked_freight'])->toBe('12000.00')
        ->and($kept->fresh())->not->toBeNull();
});

test('date-range filters keep period figures inside the selected window', function () {
    $ctx = tripWorkspace();
    $lastMonth = now(tripCompanyTimezone($ctx['company']))->subMonthNoOverflow()->startOfMonth()->toDateString();
    tripCreateOwnFleetLr($ctx, $lastMonth);
    tripCreateOwnFleetLr($ctx);

    $thisMonth = app(BranchDashboardService::class)->forBranch(
        $ctx['company'],
        $ctx['branch'],
        $ctx['owner'],
        dashboardPeriod('this_month'),
    );
    $previous = app(BranchDashboardService::class)->forBranch(
        $ctx['company'],
        $ctx['branch'],
        $ctx['owner'],
        dashboardPeriod('last_month'),
    );

    expect($thisMonth['common']['bilties'])->toBe(1)
        ->and($previous['common']['bilties'])->toBe(1);
});

test('empty branch dashboards return zero operational totals', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);

    $payload = app(BranchDashboardService::class)->forBranch(
        $ctx['company'],
        $ctx['branch'],
        $ctx['owner'],
        dashboardPeriod(),
    );

    expect($payload['common']['bilties'])->toBe(0)
        ->and($payload['common']['booked_freight'])->toBe('0.00')
        ->and($payload)->not->toHaveKey('recent');
});

test('paid subscription activation does not restore historical trial modules on the branch dashboard', function () {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);

    CompanySubscriptionTrial::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ctx['company']->id,
        'owner_user_id' => $ctx['owner']->id,
        'trialed_modules' => [SubscriptionModule::Broker->value, SubscriptionModule::OwnFleet->value],
        'starts_at' => now()->subDays(20),
        'ends_at' => now()->addDays(5),
        'timezone' => 'Asia/Kolkata',
    ]);

    $resolver = app(CoreModuleEntitlementResolver::class);
    $historical = array_map(
        static fn (SubscriptionModule $module): string => $module->value,
        $resolver->historicalModules($ctx['company']->fresh()),
    );

    $payload = app(BranchDashboardService::class)->forBranch(
        $ctx['company']->fresh(),
        $ctx['branch'],
        $ctx['owner'],
        dashboardPeriod(),
    );

    expect($historical)->not->toContain(SubscriptionModule::Broker->value)
        ->and($payload['ownFleet']['entitled'])->toBeTrue()
        ->and($payload['broker'])->toBeNull();
});

test('branch members cannot open the owner dashboard', function () {
    $ctx = tripWorkspace();

    $this->actingAs($ctx['member']);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $this->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('branch/dashboard')
            ->where('branch.id', $ctx['branch']->id));
});

test('branch members without a branch session cannot open the owner dashboard', function () {
    $ctx = tripWorkspace();

    $response = $this->actingAs($ctx['member'])->get(route('dashboard'));

    $response->assertRedirect();
    expect($response->headers->get('Location'))->not->toContain('/owner');
});

test('owner consolidation excludes unentitled workflow bilties', function () {
    $ctx = tripWorkspace();
    $kept = tripCreateOwnFleetLr($ctx);
    $leaked = $kept->replicate();
    $leaked->id = (string) Str::uuid();
    $leaked->lr_number = 'LEAK-BROKER-1';
    $leaked->workflow_context = LrWorkflowContext::Broker;
    $leaked->save();

    $payload = app(OwnerDashboardService::class)->forOwner($ctx['owner'], dashboardPeriod());

    expect($payload['performance']['bilties'])->toBe(1)
        ->and($payload['performance']['booked_freight'])->toBe('12000.00');
});

test('broker dashboard hides hire financials without hire view permission', function () {
    $ctx = brokerWorkspaceWithHire();
    tripActivate($ctx['company'], $ctx['branch']);
    brokerCreateBrokerLr($ctx);

    $viewerRole = Role::query()
        ->where('slug', 'customer.viewer')
        ->where('domain', PermissionDomain::Customer->value)
        ->firstOrFail();
    $hireView = Permission::query()->where('code', PermissionCodes::BROKER_LORRY_HIRE_VIEW)->firstOrFail();
    RolePermission::query()
        ->where('role_id', $viewerRole->id)
        ->where('permission_id', $hireView->id)
        ->delete();

    $viewer = User::factory()->customer()->create(['password' => Hash::make('viewer-secret')]);
    $membership = app(CompanyWorkspaceService::class)->addMembership($ctx['company'], $viewer, 'Join');
    $assignment = app(CompanyWorkspaceService::class)->assignBranch($membership, $ctx['branch'], 'Assign');
    app(RoleAssignmentService::class)->assignCustomerBranchRole(
        $ctx['owner'],
        $membership,
        $ctx['branch'],
        $assignment,
        $viewerRole,
        'Grant viewer without hire',
    );
    tripGrant('customer.viewer', PermissionCodes::LR_VIEW);

    $payload = app(BranchDashboardService::class)->forBranch(
        $ctx['company'],
        $ctx['branch'],
        $viewer,
        dashboardPeriod(),
    );

    expect($payload['broker']['entitled'])->toBeTrue()
        ->and($payload['broker']['can_view_hires'])->toBeFalse()
        ->and($payload['broker']['financials']['lorry_hire_expenses'])->toBeNull()
        ->and($payload['common']['outstanding_payables'])->toBeNull();
});

test('dashboard invoice totals reconcile issued invoices collections and outstanding balances', function () {
    $ctx = brokerWorkspaceWithInvoice();
    tripActivate($ctx['company'], $ctx['branch']);
    $customer = tripCreateBillingCustomer($ctx);

    $issued = BrokerInvoice::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'billing_customer_party_id' => $customer->id,
        'invoice_number' => 'DASH-INV-1',
        'status' => BrokerInvoiceStatus::Issued,
        'payment_status' => BrokerInvoicePaymentStatus::Partial->value,
        'custom_invoice_type' => 'rate_difference',
        'invoice_date' => now()->toDateString(),
        'taxable_total' => '1000.00',
        'gst_amount' => '0.00',
        'invoice_total' => '1000.00',
        'amount_received' => '200.00',
        'customer_tds_amount' => '0.00',
        'balance_due' => '800.00',
        'created_by_user_id' => $ctx['member']->id,
    ]);

    BrokerInvoice::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'billing_customer_party_id' => $customer->id,
        'invoice_number' => 'DASH-INV-CANCELLED',
        'status' => BrokerInvoiceStatus::Cancelled,
        'payment_status' => BrokerInvoicePaymentStatus::Unpaid->value,
        'custom_invoice_type' => 'rate_difference',
        'invoice_date' => now()->toDateString(),
        'taxable_total' => '500.00',
        'gst_amount' => '0.00',
        'invoice_total' => '500.00',
        'amount_received' => '0.00',
        'customer_tds_amount' => '0.00',
        'balance_due' => '500.00',
        'created_by_user_id' => $ctx['member']->id,
    ]);

    BrokerInvoicePayment::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ctx['company']->id,
        'broker_invoice_id' => $issued->id,
        'receipt_number' => 'DASH-RCPT-1',
        'amount_received' => '200.00',
        'tds_amount' => '50.00',
        'deduction_amount' => '25.00',
        'payment_date' => now()->toDateString(),
        'created_by_user_id' => $ctx['member']->id,
    ]);

    $payload = app(BranchDashboardService::class)->forBranch(
        $ctx['company'],
        $ctx['branch'],
        $ctx['owner'],
        dashboardPeriod(),
    );

    expect($payload['common']['invoiced_revenue'])->toBe('1000.00')
        ->and($payload['common']['outstanding_receivables'])->toBe('800.00')
        ->and($payload['common']['pending_invoices'])->toBe(1)
        ->and($payload['common']['collected'])->toBe('275.00');
});

test('partload dashboard includes delivery receipt counts', function () {
    $ctx = partloadWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);

    $payload = app(BranchDashboardService::class)->forBranch(
        $ctx['company'],
        $ctx['branch'],
        $ctx['owner'],
        dashboardPeriod(),
    );

    expect($payload['partload']['metrics'])->toHaveKey('delivery_receipts')
        ->and($payload['partload']['metrics']['delivery_receipts'])->toBe(0);
});
