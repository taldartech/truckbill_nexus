<?php

declare(strict_types=1);

use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\Invoice\Enums\BrokerInvoicePaymentStatus;
use App\Domains\Company\BranchDashboardService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Company\OwnerGlobalPanelService;
use App\Domains\Company\UnifiedDashboardService;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\Partload\PartloadOperationalOverview;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\BrokerInvoice;
use App\Models\BrokerInvoicePayment;
use App\Models\LorryReceipt;
use App\Models\Trip;
use App\Models\TripExpense;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Tenant\TenantContextHolder;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

require_once dirname(__DIR__).'/Support/OwnFleetTripHelpers.php';
require_once dirname(__DIR__).'/Support/PartloadHelpers.php';

beforeEach(function () {
    TenantContextHolder::clear();
});

afterEach(function () {
    TenantContextHolder::clear();
});

function makeDashboardLr(array $ctx, LrWorkflowContext $context, string $lrDate, float $freight, ?string $branchId = 'default', ?string $tripId = null): LorryReceipt
{
    $resolvedBranchId = $branchId === 'default' ? $ctx['branch']->id : $branchId;

    return LorryReceipt::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ctx['company']->id,
        'branch_id' => $resolvedBranchId,
        'workflow_context' => $context->value,
        'lr_number' => 'LR-'.Str::upper(Str::random(6)),
        'lr_date' => $lrDate,
        'status' => LrStatus::Pending->value,
        'freight_total' => $freight,
        'additional_charges_total' => 0,
        'trip_id' => $tripId,
        'consignor_party_id' => $ctx['consignor']->id ?? null,
        'consignee_party_id' => $ctx['consignee']->id ?? null,
        'billing_party_id' => $ctx['customer']->id ?? $ctx['consignor']->id ?? null,
        'created_by_user_id' => $ctx['owner']->id,
    ]);
}

function makeDashboardInvoice(array $ctx, LorryReceipt $lr, array $overrides = []): BrokerInvoice
{
    $total = (float) ($overrides['invoice_total'] ?? 10000);
    $balance = (float) ($overrides['balance_due'] ?? $total);
    $received = (float) ($overrides['amount_received'] ?? ($total - $balance));

    return BrokerInvoice::query()->create(array_merge([
        'id' => (string) Str::uuid(),
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'lorry_receipt_id' => $lr->id,
        'billing_customer_party_id' => $lr->billing_party_id,
        'invoice_number' => 'INV-'.Str::upper(Str::random(6)),
        'status' => BrokerInvoiceStatus::Issued->value,
        'payment_status' => $balance <= 0
            ? BrokerInvoicePaymentStatus::Paid->value
            : ($received > 0 ? BrokerInvoicePaymentStatus::Partial->value : BrokerInvoicePaymentStatus::Unpaid->value),
        'invoice_date' => now()->toDateString(),
        'due_date' => now()->addDays(15)->toDateString(),
        'taxable_total' => $total,
        'additional_charges_total' => 0,
        'invoice_deductions_total' => 0,
        'gst_amount' => 0,
        'invoice_total' => $total,
        'amount_received' => $received,
        'customer_tds_amount' => 0,
        'balance_due' => $balance,
        'created_by_user_id' => $ctx['owner']->id,
    ], $overrides));
}

test('all 7 purchased model combinations expose only entitled modules with zero leakage', function (array $modules, bool $expectOwnFleet, bool $expectBroker, bool $expectPartload) {
    $addons = [];
    if ($expectBroker) {
        $addons[] = 'invoice';
        $addons[] = 'lorry_hire_voucher';
    }
    if ($expectPartload) {
        $addons[] = 'challan_main_challan';
        $addons[] = 'inward_dr';
    }

    $ctx = tripWorkspace($modules, $addons);
    $unified = app(UnifiedDashboardService::class);
    $period = $unified->resolvePeriod($ctx['company'], 'this_month');

    $companyPayload = $unified->forCompany($ctx['company'], $ctx['owner'], $period);

    expect($companyPayload['scope'])->toBe('company')
        ->and($companyPayload['modules']['ownfleet'] !== null)->toBe($expectOwnFleet)
        ->and($companyPayload['modules']['broker'] !== null)->toBe($expectBroker)
        ->and($companyPayload['modules']['partload'] !== null)->toBe($expectPartload)
        ->and($companyPayload['profit_availability']['partload_profit'])->toBeNull()
        ->and($companyPayload['profit_availability']['consolidated_net_profit'])->toBeNull();
})->with([
    'ownfleet only' => [[SubscriptionModule::OwnFleet->value], true, false, false],
    'broker only' => [[SubscriptionModule::Broker->value], false, true, false],
    'partload only' => [[SubscriptionModule::Partload->value], false, false, true],
    'ownfleet + broker' => [[SubscriptionModule::OwnFleet->value, SubscriptionModule::Broker->value], true, true, false],
    'ownfleet + partload' => [[SubscriptionModule::OwnFleet->value, SubscriptionModule::Partload->value], true, false, true],
    'broker + partload' => [[SubscriptionModule::Broker->value, SubscriptionModule::Partload->value], false, true, true],
    'all three models' => [[SubscriptionModule::OwnFleet->value, SubscriptionModule::Broker->value, SubscriptionModule::Partload->value], true, true, true],
]);

test('draft and cancelled invoices are excluded everywhere and effectiveDueDate reconciles KPIs ageing and top overdue', function () {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    $today = CompanyBusinessClock::now($ctx['company'])->startOfDay();
    $lr = makeDashboardLr($ctx, LrWorkflowContext::OwnFleet, $today->toDateString(), 50000);

    // 1. Draft invoice — MUST be excluded everywhere
    makeDashboardInvoice($ctx, $lr, [
        'status' => BrokerInvoiceStatus::Draft->value,
        'payment_status' => BrokerInvoicePaymentStatus::Unpaid->value,
        'invoice_total' => 99999,
        'balance_due' => 99999,
        'invoice_date' => $today->toDateString(),
        'due_date' => $today->subDays(45)->toDateString(),
    ]);

    // 2. Cancelled invoice — MUST be excluded everywhere
    makeDashboardInvoice($ctx, $lr, [
        'status' => BrokerInvoiceStatus::Cancelled->value,
        'payment_status' => BrokerInvoicePaymentStatus::Unpaid->value,
        'invoice_total' => 88888,
        'balance_due' => 88888,
        'invoice_date' => $today->toDateString(),
        'due_date' => $today->subDays(20)->toDateString(),
    ]);

    // 3. Issued invoice with NULL due_date but invoice_date 40 days ago => effectiveDueDate is 10 days ago (1-30 d overdue!)
    makeDashboardInvoice($ctx, $lr, [
        'status' => BrokerInvoiceStatus::Issued->value,
        'payment_status' => BrokerInvoicePaymentStatus::Partial->value,
        'invoice_total' => 10000,
        'amount_received' => 4000,
        'balance_due' => 6000,
        'invoice_date' => $today->subDays(40)->toDateString(),
        'due_date' => null,
    ]);

    // 4. Issued not-due invoice
    makeDashboardInvoice($ctx, $lr, [
        'status' => BrokerInvoiceStatus::Issued->value,
        'payment_status' => BrokerInvoicePaymentStatus::Unpaid->value,
        'invoice_total' => 5000,
        'amount_received' => 0,
        'balance_due' => 5000,
        'invoice_date' => $today->toDateString(),
        'due_date' => $today->addDays(10)->toDateString(),
    ]);

    // 5. Overpaid invoice (negative balance_due) — MUST NOT reduce outstanding below zero
    makeDashboardInvoice($ctx, $lr, [
        'status' => BrokerInvoiceStatus::Issued->value,
        'payment_status' => BrokerInvoicePaymentStatus::Partial->value,
        'invoice_total' => 2000,
        'amount_received' => 2500,
        'balance_due' => -500,
        'invoice_date' => $today->toDateString(),
        'due_date' => $today->subDays(5)->toDateString(),
    ]);

    $unified = app(UnifiedDashboardService::class);
    $rec = $unified->receivablesSummary($ctx['company'], $ctx['branch'], $ctx['owner']);

    expect($rec)->not->toBeNull()
        ->and($rec['open_count'])->toBe(2)
        ->and($rec['total_outstanding'])->toBe('11000.00')
        ->and($rec['overdue_count'])->toBe(1)
        ->and($rec['overdue_amount'])->toBe('6000.00');

    // Ageing sum must equal total_outstanding exactly
    $ageingSum = array_sum(array_column($rec['ageing'], 'amount'));
    expect(round($ageingSum, 2))->toBe(11000.0);

    // Overdue bucket sum must equal overdue_amount AND top_overdue_customers sum
    $overdueBuckets = array_sum(array_column(array_slice($rec['ageing'], 1), 'amount'));
    $topOverdueSum = array_sum(array_column($rec['top_overdue_customers'], 'amount'));
    expect(round($overdueBuckets, 2))->toBe(6000.0)
        ->and(round($topOverdueSum, 2))->toBe(6000.0);
});

test('invoice_vs_collection attributes payments by payment_date including TDS and deductions', function () {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    $now = CompanyBusinessClock::now($ctx['company'])->startOfDay();
    $prevMonth = $now->subMonthNoOverflow()->startOfMonth()->addDays(4);
    $thisMonth = $now->startOfMonth()->addDays(1);

    $lr = makeDashboardLr($ctx, LrWorkflowContext::OwnFleet, $prevMonth->toDateString(), 10000);
    $inv = makeDashboardInvoice($ctx, $lr, [
        'status' => BrokerInvoiceStatus::Issued->value,
        'payment_status' => BrokerInvoicePaymentStatus::Partial->value,
        'invoice_total' => 10000,
        'amount_received' => 5000,
        'balance_due' => 4500,
        'invoice_date' => $prevMonth->toDateString(),
        'due_date' => $thisMonth->toDateString(),
    ]);

    BrokerInvoicePayment::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ctx['company']->id,
        'broker_invoice_id' => $inv->id,
        'receipt_number' => 'RCP-TEST-1',
        'amount_received' => 5000,
        'tds_amount' => 300,
        'deduction_amount' => 200,
        'payment_date' => $thisMonth->toDateString(),
        'payment_mode' => 'bank',
        'created_by_user_id' => $ctx['owner']->id,
    ]);

    $unified = app(UnifiedDashboardService::class);
    $buckets = $unified->monthBuckets($now);
    $trend = $unified->invoiceVsCollectionTrend(
        $ctx['company'],
        $ctx['branch'],
        $ctx['owner'],
        $buckets,
        $now->subMonthsNoOverflow(5)->startOfMonth()->toDateString(),
        $now->toDateString(),
    );

    $byLabel = collect($trend)->keyBy('month');
    $prevRow = $byLabel->get($prevMonth->format('M y'));
    $currRow = $byLabel->get($thisMonth->format('M y'));

    // Invoiced in previous month, collected (5000 + 300 TDS + 200 deduction = 5500) in current month
    expect($prevRow['invoiced'])->toBe(10000.0)
        ->and($prevRow['collected'])->toBe(0.0)
        ->and($currRow['invoiced'])->toBe(0.0)
        ->and($currRow['collected'])->toBe(5500.0);
});

test('company total equals sum of branches plus unallocated company-level records', function () {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    $branchB = app(CompanyWorkspaceService::class)->createBranch($ctx['company'], 'Branch Beta', 'Test branch B');
    $today = CompanyBusinessClock::now($ctx['company'])->toDateString();

    $lrA = makeDashboardLr($ctx, LrWorkflowContext::OwnFleet, $today, 1000, $ctx['branch']->id);
    $lrB = makeDashboardLr($ctx, LrWorkflowContext::OwnFleet, $today, 2000, $branchB->id);

    makeDashboardInvoice($ctx, $lrA, ['branch_id' => $ctx['branch']->id, 'invoice_total' => 1000, 'balance_due' => 1000, 'invoice_date' => $today]);
    makeDashboardInvoice($ctx, $lrB, ['branch_id' => $branchB->id, 'invoice_total' => 2000, 'balance_due' => 1500, 'amount_received' => 500, 'invoice_date' => $today]);

    $unified = app(UnifiedDashboardService::class);
    $period = $unified->resolvePeriod($ctx['company'], 'this_month');
    $companyData = $unified->forCompany($ctx['company'], $ctx['owner'], $period);

    $sumBranchLrs = array_sum(array_column($companyData['branches'], 'lrs_in_period'));
    $sumBranchInvoiced = array_sum(array_map('floatval', array_column($companyData['branches'], 'invoiced')));
    $sumBranchOutstanding = array_sum(array_map('floatval', array_column($companyData['branches'], 'customer_outstanding')));

    expect($companyData['unallocated']['is_unallocated'])->toBeTrue()
        ->and($companyData['kpis']['lrs_in_period'])->toBe($sumBranchLrs + $companyData['unallocated']['lrs_in_period'])
        ->and((float) $companyData['kpis']['invoiced'])->toBe($sumBranchInvoiced + (float) $companyData['unallocated']['invoiced'])
        ->and((float) $companyData['kpis']['customer_outstanding'])->toBe($sumBranchOutstanding + (float) $companyData['unallocated']['customer_outstanding']);
});

test('shared vehicle running in branch B is not reported idle in branch A', function () {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    $branchB = app(CompanyWorkspaceService::class)->createBranch($ctx['company'], 'Branch Beta', 'Test branch B');

    $sharedVehicle = Vehicle::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ctx['company']->id,
        'branch_id' => null, // company-level shared vehicle
        'registration_number' => 'MH12SH9999',
        'ownership' => VehicleOwnership::Own->value,
        'is_active' => true,
        'created_at' => now()->subDays(10),
    ]);

    $lrB = makeDashboardLr($ctx, LrWorkflowContext::OwnFleet, now()->subDay()->toDateString(), 5000, $branchB->id);

    Trip::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ctx['company']->id,
        'branch_id' => $branchB->id,
        'vehicle_id' => $sharedVehicle->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_id' => $lrB->id,
        'trip_number' => 'TRIP-SHARED-1',
        'status' => TripStatus::InProgress->value,
        'start_at' => now()->subDay(),
        'created_by_user_id' => $ctx['owner']->id,
    ]);

    $analytics = app(BranchDashboardService::class)->buildAnalytics(
        $ctx['company'],
        $ctx['branch'], // Branch A
        $ctx['owner'],
    );

    $idleIds = array_column($analytics['fleet_utilization']['idle_trucks'] ?? [], 'id');
    expect($idleIds)->not->toContain($sharedVehicle->id);
});

test('cross-month LR linked to two trips is deduplicated into a single canonical month', function () {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    $now = CompanyBusinessClock::now($ctx['company'])->startOfDay();
    $prevMonthStart = $now->subMonthNoOverflow()->startOfMonth()->addDays(2);
    $thisMonthStart = $now->startOfMonth()->addDays(1);

    $lr = makeDashboardLr($ctx, LrWorkflowContext::OwnFleet, $prevMonthStart->toDateString(), 12500, $ctx['branch']->id);
    $lrOther = makeDashboardLr($ctx, LrWorkflowContext::OwnFleet, $thisMonthStart->toDateString(), 0, $ctx['branch']->id);

    $tripPrev = Trip::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_id' => $lr->id,
        'trip_number' => 'TRIP-DEDUP-1',
        'status' => TripStatus::Completed->value,
        'start_at' => $prevMonthStart,
        'created_by_user_id' => $ctx['owner']->id,
    ]);

    $tripCurr = Trip::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_id' => $lrOther->id,
        'trip_number' => 'TRIP-DEDUP-2',
        'status' => TripStatus::Completed->value,
        'start_at' => $thisMonthStart,
        'created_by_user_id' => $ctx['owner']->id,
    ]);

    // Cross-link $lr.trip_id to $tripCurr while $tripPrev.lorry_receipt_id = $lr.id
    // to exercise the OR join deduplication across months without violating DB unique constraints.
    $lr->forceFill(['trip_id' => $tripCurr->id])->save();

    $unified = app(UnifiedDashboardService::class);
    $byYm = $unified->ownFleetDeduplicatedFreightByMonth(
        $ctx['company'],
        $ctx['branch'],
        $now->subMonthsNoOverflow(5)->startOfMonth(),
        $now->endOfDay(),
    );

    // Total across all months must be 12500 ONCE (never double-counted across both months).
    expect(array_sum($byYm))->toBe(12500.0)
        ->and($byYm[$thisMonthStart->format('Y-m')] ?? 0.0)->toBe(12500.0)
        ->and($byYm[$prevMonthStart->format('Y-m')] ?? 0.0)->toBe(0.0);
});

test('owner home and company dashboard routes enforce ownership and return unified contracts', function () {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    $ctx['owner']->forceFill(['password' => Hash::make('owner-secret'), 'email_verified_at' => now()])->save();

    $otherOwner = User::factory()->customer()->create([
        'password' => Hash::make('other-secret'),
        'email_verified_at' => now(),
    ]);
    $otherCompany = app(CompanyWorkspaceService::class)->createCompany($otherOwner, 'Foreign Dashboard Co');

    $loginResponse = $this->post(route('login.store'), [
        'email' => $ctx['owner']->email,
        'password' => 'owner-secret',
    ]);
    $loginResponse->assertRedirect();
    foreach ($loginResponse->headers->getCookies() as $cookie) {
        $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    }

    $this->get(route('owner.home'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/home')
            ->where('scope', 'all_companies')
            ->has('period')
            ->has('kpis')
            ->has('module_breakdown')
            ->has('portfolio.0.dashboard_url'));

    $this->get(route('owner.companies.dashboard', ['company' => $ctx['company']->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/company-dashboard', shouldExist: false)
            ->where('scope', 'company')
            ->where('company.id', $ctx['company']->id)
            ->has('kpis')
            ->has('branches')
            ->has('unallocated')
            ->where('profit_availability.partload_profit', null));

    // Foreign company dashboard must return 403
    $this->get(route('owner.companies.dashboard', ['company' => $otherCompany->id]))
        ->assertForbidden();
});

test('partload inward_pending is null when user lacks either inward or delivery permission', function () {
    $ctx = partloadWorkspace();

    // Grant owner inward view only by testing with a restricted user having no DR view
    $staff = User::factory()->customer()->create(['email_verified_at' => now()]);
    $overview = app(PartloadOperationalOverview::class)->forBranch(
        $ctx['company'],
        $ctx['branch'],
        $staff,
    );

    expect($overview)->not->toBeNull()
        ->and($overview['can_view_inwards'])->toBeFalse()
        ->and($overview['can_view_deliveries'])->toBeFalse()
        ->and($overview['metrics']['inward_pending'])->toBeNull();
});
