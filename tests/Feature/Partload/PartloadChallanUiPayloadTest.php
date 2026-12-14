<?php

use App\Domains\Auth\WebSessionService;
use App\Domains\Partload\Challan\PartloadChallanService;
use App\Domains\Partload\Enums\PartloadInwardDisposition;
use App\Models\PartloadInwardLine;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Facades\Cache;

require_once __DIR__.'/../../Support/PartloadHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

function partloadChallanUiAuth(array $ctx): void
{
    test()->actingAs($ctx['member']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);
}

it('includes show url on each challan index row', function (): void {
    $ctx = partloadWorkspace();
    $lr = partloadCreateBilty($ctx);
    $challan = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lr->id],
        'remark' => 'Index parity remark',
    ]);
    partloadChallanUiAuth($ctx);

    $this->get(route('branch.partload.challans.index', [
        'search' => $challan->challan_number,
        'from_date' => now()->startOfMonth()->toDateString(),
        'to_date' => now()->endOfMonth()->toDateString(),
    ]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('partload/challans/index')
            ->has('challans.data', 1)
            ->where('challans.data.0.challan_number', $challan->challan_number)
            ->where(
                'challans.data.0.urls.show',
                route('branch.partload.challans.show', $challan, absolute: false),
            ));
});

it('show inertia includes remark and stored charge fields', function (): void {
    $ctx = partloadWorkspace();
    $lr = partloadCreateBilty($ctx);
    $challan = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lr->id],
        'truck_freight' => 100,
        'labour_charge' => 40,
        'kat' => 10,
        'home_delivery_charge' => 5,
        'cash_received' => 15,
        'cash_payment' => 20,
        'cartage_dalali_pf' => 30,
        'gst_amount' => 12,
        'remark' => 'Visible on show',
    ]);
    partloadChallanUiAuth($ctx);

    $this->get(route('branch.partload.challans.show', $challan))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('partload/challans/show')
            ->where('challan.remark', 'Visible on show')
            ->where('challan.truck_freight', '100.00')
            ->where('challan.labour_charge', '40.00')
            ->where('challan.cartage_dalali_pf', '30.00')
            ->where('challan.gst_amount', '12.00')
            ->where('challan.cash_received', '15.00')
            ->where('challan.cash_payment', '20.00'));
});

it('sets crossing_freight from external forward inward line freight on create', function (): void {
    $ctx = partloadWorkspace();
    $inward = partloadCreateExternalInward($ctx);

    $forwardLine = $inward->lines->first(
        static fn (PartloadInwardLine $line): bool => $line->disposition === PartloadInwardDisposition::Forward,
    );
    expect($forwardLine)->not->toBeNull();

    $challan = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['toStation']->id,
        'to_station_id' => $forwardLine->to_station_id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [],
        'partload_inward_line_ids' => [$forwardLine->id],
        'crossing_freight' => 0,
    ]);

    expect($challan->fresh()->crossing_freight)->toBe('1200.00');
});
