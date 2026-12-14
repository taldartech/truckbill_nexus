<?php

use App\Domains\Auth\WebSessionService;
use App\Domains\Partload\Challan\PartloadChallanService;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\Reports\PartloadOperationalReportService;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;

require_once dirname(__DIR__, 2).'/Support/PartloadHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    $this->seed(RbacSeeder::class);
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

it('defaults report filter from_date to the start of the current month', function (): void {
    $ctx = partloadWorkspace();
    test()->actingAs($ctx['member']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $this->get(route('branch.partload.reports.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/reports/index')
            ->where('filters.from_date', now()->startOfMonth()->toDateString())
            ->where('filters.to_date', now()->toDateString()));
});

it('bilty register includes truck number column aligned with legacy register', function (): void {
    $ctx = partloadWorkspace();
    $bilty = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToPay);
    $bilty->forceFill(['vehicle_id' => $ctx['vehicle']->id])->save();

    $dataset = app(PartloadOperationalReportService::class)->build(
        $ctx['company'],
        $ctx['branch'],
        'bilty_register',
        [
            'from_date' => now()->subDay()->toDateString(),
            'to_date' => now()->addDay()->toDateString(),
        ],
        maySeeFreight: true,
    );

    $columnKeys = collect($dataset['columns'])->pluck('key')->all();

    expect($columnKeys)->toContain('vehicle');

    $row = collect($dataset['rows'])->firstWhere('id', $bilty->id);

    expect($row)->not->toBeNull()
        ->and($row['vehicle'])->toBe($ctx['vehicle']->registration_number);
});

it('challan register uses truck freight advance and balance instead of bilty settlement totals', function (): void {
    $ctx = partloadWorkspace();
    $bilty = partloadCreateBilty($ctx, PartloadFreightPaymentTerm::ToPay);

    $challan = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$bilty->id],
        'truck_freight' => '1000.00',
        'cash_payment' => '250.00',
        'dispatch' => false,
    ]);

    $dataset = app(PartloadOperationalReportService::class)->build(
        $ctx['company'],
        $ctx['branch'],
        'challan_register',
        [
            'from_date' => now()->subDay()->toDateString(),
            'to_date' => now()->addDay()->toDateString(),
        ],
        maySeeFreight: true,
    );

    $columnKeys = collect($dataset['columns'])->pluck('key')->all();

    expect($columnKeys)->toContain('truck_freight', 'advance_amount', 'balance_amount')
        ->and($columnKeys)->not->toContain('to_pay_amount', 'paid_amount', 'total_amount');

    $row = collect($dataset['rows'])->firstWhere('id', $challan->id);

    expect($row)->not->toBeNull()
        ->and($row['truck_freight'])->toBe('1000.00')
        ->and($row['advance_amount'])->toBe('250.00')
        ->and($row['balance_amount'])->toBe('750.00');

    $summaryLabels = collect($dataset['summary'])->pluck('label')->all();

    expect($summaryLabels)->toContain('Truck Freight', 'Advance', 'Balance')
        ->and($summaryLabels)->not->toContain('To Pay', 'Challan TOTAL');
});
