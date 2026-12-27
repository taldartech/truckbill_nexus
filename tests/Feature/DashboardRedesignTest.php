<?php

declare(strict_types=1);

use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\Invoice\Enums\BrokerInvoicePaymentStatus;
use App\Domains\Company\BranchDashboardService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Company\DashboardFilter;
use App\Domains\Company\DashboardPeriod;
use App\Domains\Company\OwnerDashboardService;
use App\Domains\OwnFleetAssets\Documents\VehicleDocumentTypeService;
use App\Domains\OwnFleetAssets\Enums\VehicleOperationalStatus;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\RoleAssignmentService;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\Branch;
use App\Models\BrokerInvoice;
use App\Models\Role;
use App\Models\User;
use App\Models\VehicleDocument;
use App\Support\Tenant\TenantContextHolder;
use App\Support\Time\CompanyBusinessClock;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once dirname(__DIR__).'/Support/OwnFleetTripHelpers.php';
require_once dirname(__DIR__).'/Support/BrokerLorryHireHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

test('dashboard period supports yesterday and the financial year', function () {
    $yesterday = DashboardPeriod::fromRequest(Request::create('/dashboard', 'GET', ['period' => 'yesterday']));
    $year = DashboardPeriod::fromRequest(Request::create('/dashboard', 'GET', ['period' => 'financial_year']));

    expect($yesterday->key)->toBe('yesterday')
        ->and($yesterday->from)->toBe($yesterday->to)
        ->and($year->key)->toBe('financial_year')
        ->and($year->from)->toEndWith('-04-01');
});

test('owner dashboard rejects an unauthorized company filter', function () {
    $ctx = tripWorkspace();
    $other = tripWorkspace();

    $filter = DashboardFilter::fromRequest(
        Request::create('/dashboard', 'GET', ['filter_company' => $other['company']->id]),
        ownerPanel: true,
    );

    expect(fn () => app(OwnerDashboardService::class)->forOwner($ctx['owner'], $filter->period, $filter))
        ->toThrow(HttpException::class);
});

test('branch dashboard omits transaction registers and returns aggregate insights', function () {
    $ctx = tripWorkspace();
    tripCreateOwnFleetLr($ctx);

    $period = DashboardPeriod::fromRequest(Request::create('/dashboard'));
    $payload = app(BranchDashboardService::class)->forBranch(
        $ctx['company'],
        $ctx['branch'],
        $ctx['owner'],
        $period,
    );
    $days = (int) ((strtotime($period->to) - strtotime($period->from)) / 86400) + 1;

    expect($payload)->not->toHaveKey('recent')
        ->and($payload)->not->toHaveKey('modules')
        ->and($payload['performance']['bilties'])->toBe(1)
        ->and($payload['performance']['booked_freight'])->toBe('12000.00')
        ->and($payload['summary']['revenue'])->not->toBeNull()
        ->and($payload['summary']['comparison']['bilties'])->toHaveKeys(['previous', 'change_percent', 'direction', 'tone'])
        ->and($payload['chart_grain'])->toBe('day')
        ->and($payload['chart'])->toHaveCount($days)
        ->and($payload['chart'][0])->toHaveKeys(['month', 'revenue', 'expenses', 'profit', 'margin']);
});

test('product query no longer hides entitled totals on the branch dashboard', function () {
    $ctx = tripWorkspace();
    tripCreateOwnFleetLr($ctx);

    $filter = DashboardFilter::fromRequest(
        Request::create('/dashboard', 'GET', ['product' => 'broker']),
        $ctx['company'],
    );
    $payload = app(BranchDashboardService::class)->forBranch(
        $ctx['company'],
        $ctx['branch'],
        $ctx['owner'],
        $filter->period,
        $filter,
    );

    expect($filter->product)->toBe(DashboardFilter::PRODUCT_ALL)
        ->and($payload['performance']['bilties'])->toBe(1)
        ->and($payload)->not->toHaveKey('modules');
});

test('owner dashboard ignores a leftover product query and keeps unified totals', function () {
    $ctx = tripWorkspace();
    tripCreateOwnFleetLr($ctx);

    $filter = DashboardFilter::fromRequest(
        Request::create('/dashboard', 'GET', ['product' => 'broker']),
        ownerPanel: true,
    );
    $payload = app(OwnerDashboardService::class)->forOwner($ctx['owner'], $filter->period, $filter);

    expect($payload['products'])->toContain('ownfleet')
        ->and($payload['performance']['bilties'])->toBe(1)
        ->and($payload)->not->toHaveKey('recent')
        ->and($payload)->not->toHaveKey('modules');
});

test('owner company filter ignores unowned query identifiers used as tenant context', function () {
    $ctx = tripWorkspace();

    $this->actingAs($ctx['owner'])
        ->get('/dashboard?company_id='.$ctx['company']->id)
        ->assertForbidden();
});

test('branch dashboard document alerts exclude another branch', function () {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value], ['vehicle_documents']);
    tripActivate($ctx['company'], $ctx['branch']);
    $otherBranch = Branch::factory()->create(['company_id' => $ctx['company']->id]);
    $type = app(VehicleDocumentTypeService::class)
        ->listForCompany($ctx['owner'], $ctx['company'], $ctx['branch'])
        ->first();
    $yesterday = CompanyBusinessClock::now($ctx['company'])->subDay()->toDateString();

    foreach ([$ctx['branch']->id, $otherBranch->id] as $branchId) {
        VehicleDocument::query()->create([
            'id' => (string) Str::uuid(),
            'company_id' => $ctx['company']->id,
            'branch_id' => $branchId,
            'vehicle_id' => $ctx['vehicle']->id,
            'vehicle_document_type_id' => $type->id,
            'document_number' => 'DOC-'.$branchId,
            'expiry_date' => $yesterday,
            'paid_amount' => '0.00',
            'payment_status' => 'na',
            'version' => 1,
            'is_current' => true,
            'is_renewal_pending' => false,
            'created_by_user_id' => $ctx['owner']->id,
        ]);
    }

    $payload = app(BranchDashboardService::class)->forBranch(
        $ctx['company'],
        $ctx['branch'],
        $ctx['owner'],
        DashboardPeriod::fromRequest(Request::create('/dashboard')),
    );
    $expired = collect($payload['alerts'])->firstWhere('key', 'documents_expired');

    expect($expired['count'] ?? null)->toBe(1);
});

test('no-freight viewers can see bilty counts without freight amounts', function () {
    $ctx = tripWorkspace();
    tripCreateOwnFleetLr($ctx);
    tripActivate($ctx['company'], $ctx['branch']);

    $viewer = User::factory()->customer()->create();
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

    $payload = app(BranchDashboardService::class)->forBranch(
        $ctx['company'],
        $ctx['branch'],
        $viewer,
        DashboardPeriod::fromRequest(Request::create('/dashboard')),
    );

    expect($payload['can_view_freight'])->toBeFalse()
        ->and($payload['can_view_bilties'])->toBeTrue()
        ->and($payload['performance']['bilties'])->toBe(1)
        ->and($payload['performance']['booked_freight'])->toBeNull();
});

test('dashboard alerts omit zero counts and stay branch scoped', function () {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value], ['vehicle_documents']);
    tripActivate($ctx['company'], $ctx['branch']);

    $payload = app(BranchDashboardService::class)->forBranch(
        $ctx['company'],
        $ctx['branch'],
        $ctx['owner'],
        DashboardPeriod::fromRequest(Request::create('/dashboard')),
    );

    expect(collect($payload['alerts'])->every(fn (array $alert): bool => (int) $alert['count'] > 0))->toBeTrue()
        ->and($payload)->not->toHaveKey('charts')
        ->and($payload)->not->toHaveKey('companies');
});

test('owner quick branch access lists only owned active branches', function () {
    $ctx = tripWorkspace();
    $other = tripWorkspace();
    $inactive = Branch::factory()->create([
        'company_id' => $ctx['company']->id,
        'deactivated_at' => now(),
    ]);

    $access = app(OwnerDashboardService::class)->branchAccess($ctx['owner']);
    $branchIds = collect($access)->flatMap(fn (array $group) => collect($group['branches'])->pluck('id'));

    expect($access)->toHaveCount(1)
        ->and($branchIds)->toContain($ctx['branch']->id)
        ->and($branchIds)->not->toContain($inactive->id)
        ->and($branchIds)->not->toContain($other['branch']->id);
});

test('zero booked freight leaves contribution margin empty', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);

    $payload = app(BranchDashboardService::class)->forBranch(
        $ctx['company'],
        $ctx['branch'],
        $ctx['owner'],
        DashboardPeriod::fromRequest(Request::create('/dashboard')),
    );

    expect($payload['performance']['booked_freight'])->toBe('0.00')
        ->and($payload['performance']['contribution_margin'])->toBeNull();
});

test('previous equivalent period uses the same inclusive length', function () {
    $period = DashboardPeriod::fromRequest(Request::create('/dashboard', 'GET', [
        'period' => 'custom',
        'from_date' => '2026-12-01',
        'to_date' => '2026-12-10',
    ]));
    $previous = $period->previousEquivalent();

    expect($previous->from)->toBe('2026-11-21')
        ->and($previous->to)->toBe('2026-11-30');
});

test('financial year profitability groups by month', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $period = DashboardPeriod::fromRequest(Request::create('/dashboard', 'GET', ['period' => 'financial_year']));

    $payload = app(BranchDashboardService::class)->forBranch(
        $ctx['company'],
        $ctx['branch'],
        $ctx['owner'],
        $period,
    );

    expect($payload['chart_grain'])->toBe('month')
        ->and($payload['chart'][0]['month'])->toMatch('/^\d{4}-\d{2}$/');
});

test('recorded freight without direct costs does not present a complete profit', function () {
    $ctx = tripWorkspace();
    tripCreateOwnFleetLr($ctx);

    $payload = app(BranchDashboardService::class)->forBranch(
        $ctx['company'],
        $ctx['branch'],
        $ctx['owner'],
        DashboardPeriod::fromRequest(Request::create('/dashboard')),
    );

    expect($payload['summary']['revenue'])->toBe('12000.00')
        ->and($payload['summary']['profit_complete'])->toBeFalse()
        ->and($payload['summary']['profit'])->toBeNull()
        ->and($payload['summary']['profit_basis'])->toBe('operating');
});

test('fleet statuses stay exclusive when a vehicle is under maintenance', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripCreatePendingTrip($ctx);
    $ctx['vehicle']->forceFill([
        'operational_status' => VehicleOperationalStatus::UnderMaintenance->value,
    ])->save();

    $payload = app(BranchDashboardService::class)->forBranch(
        $ctx['company'],
        $ctx['branch'],
        $ctx['owner'],
        DashboardPeriod::fromRequest(Request::create('/dashboard')),
    );

    expect($payload['fleet']['own_vehicles'])->toBe(1)
        ->and($payload['fleet']['maintenance_vehicles'])->toBe(1)
        ->and($payload['fleet']['vehicles_on_trip'])->toBe(0)
        ->and($payload['fleet']['available_vehicles'])->toBe(0)
        ->and(
            $payload['fleet']['maintenance_vehicles']
            + $payload['fleet']['vehicles_on_trip']
            + $payload['fleet']['available_vehicles']
            + $payload['fleet']['unavailable_vehicles']
        )->toBe(1);
});

test('receivables ageing buckets outstanding invoices by effective due date', function () {
    $ctx = brokerWorkspaceWithInvoice();
    tripActivate($ctx['company'], $ctx['branch']);
    $customer = tripCreateBillingCustomer($ctx);
    $today = CompanyBusinessClock::today($ctx['company']);

    BrokerInvoice::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'billing_customer_party_id' => $customer->id,
        'invoice_number' => 'DASH-AGE-CURRENT',
        'status' => BrokerInvoiceStatus::Issued,
        'payment_status' => BrokerInvoicePaymentStatus::Unpaid->value,
        'custom_invoice_type' => 'rate_difference',
        'invoice_date' => $today,
        'due_date' => $today,
        'taxable_total' => '100.00',
        'gst_amount' => '0.00',
        'invoice_total' => '100.00',
        'amount_received' => '0.00',
        'customer_tds_amount' => '0.00',
        'balance_due' => '100.00',
        'created_by_user_id' => $ctx['member']->id,
    ]);
    BrokerInvoice::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'billing_customer_party_id' => $customer->id,
        'invoice_number' => 'DASH-AGE-RECENT',
        'status' => BrokerInvoiceStatus::Issued,
        'payment_status' => BrokerInvoicePaymentStatus::Unpaid->value,
        'custom_invoice_type' => 'rate_difference',
        'invoice_date' => CompanyBusinessClock::now($ctx['company'])->subDays(20)->toDateString(),
        'due_date' => CompanyBusinessClock::now($ctx['company'])->subDays(10)->toDateString(),
        'taxable_total' => '200.00',
        'gst_amount' => '0.00',
        'invoice_total' => '200.00',
        'amount_received' => '0.00',
        'customer_tds_amount' => '0.00',
        'balance_due' => '200.00',
        'created_by_user_id' => $ctx['member']->id,
    ]);
    BrokerInvoice::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'billing_customer_party_id' => $customer->id,
        'invoice_number' => 'DASH-AGE-OLD',
        'status' => BrokerInvoiceStatus::Issued,
        'payment_status' => BrokerInvoicePaymentStatus::Unpaid->value,
        'custom_invoice_type' => 'rate_difference',
        'invoice_date' => CompanyBusinessClock::now($ctx['company'])->subDays(50)->toDateString(),
        'due_date' => CompanyBusinessClock::now($ctx['company'])->subDays(40)->toDateString(),
        'taxable_total' => '300.00',
        'gst_amount' => '0.00',
        'invoice_total' => '300.00',
        'amount_received' => '0.00',
        'customer_tds_amount' => '0.00',
        'balance_due' => '300.00',
        'created_by_user_id' => $ctx['member']->id,
    ]);

    $payload = app(BranchDashboardService::class)->forBranch(
        $ctx['company'],
        $ctx['branch'],
        $ctx['owner'],
        DashboardPeriod::fromRequest(Request::create('/dashboard')),
    );

    expect($payload['financial']['ageing']['current'])->toBe('100.00')
        ->and($payload['financial']['ageing']['overdue_1_30'])->toBe('200.00')
        ->and($payload['financial']['ageing']['overdue_30_plus'])->toBe('300.00');
});
