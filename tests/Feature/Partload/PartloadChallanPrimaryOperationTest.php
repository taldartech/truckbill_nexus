<?php

use App\Domains\Auth\WebSessionService;
use App\Domains\Partload\Challan\PartloadChallanService;
use App\Domains\Partload\MainChallan\PartloadMainChallanService;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/PartloadHelpers.php';

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function () {
    TenantContextHolder::clear();
});

function partloadChallanPrimaryOpAuth(array $ctx): void
{
    test()->actingAs($ctx['member']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);
}

it('does not force main challan as primary on a Created challan show', function (): void {
    $ctx = partloadWorkspace();
    $lr = partloadCreateBilty($ctx);
    $challan = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lr->id],
        'dispatch' => false,
    ]);

    partloadChallanPrimaryOpAuth($ctx);

    $this->get(route('branch.partload.challans.show', $challan))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/challans/show')
            ->where('primaryOperation', null)
            ->where('challan.main_challan', null));
});

it('preselects challan on main challan create when opened from challan primary operation', function (): void {
    $ctx = partloadWorkspace();
    $lr = partloadCreateBilty($ctx);
    $challan = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lr->id],
        'dispatch' => false,
    ]);

    partloadChallanPrimaryOpAuth($ctx);

    $this->get(route('branch.partload.main-challans.create', [
        'partload_challan_id' => $challan->id,
    ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/main-challans/create')
            ->where('selectedChallanIds', [$challan->id]));
});

it('surfaces the open main challan when a Created challan is consolidated', function (): void {
    $ctx = partloadWorkspace();
    $lr = partloadCreateBilty($ctx);
    $challan = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lr->id],
        'dispatch' => false,
    ]);
    $main = app(PartloadMainChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'partload_challan_ids' => [$challan->id],
        'truck_freight' => 1200,
    ]);

    partloadChallanPrimaryOpAuth($ctx);

    $expectedShowUrl = route('branch.partload.main-challans.show', [$main], absolute: false);

    $this->get(route('branch.partload.challans.show', $challan->fresh()))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/challans/show')
            ->where('primaryOperation.kind', 'open_main_challan')
            ->where('primaryOperation.url', $expectedShowUrl)
            ->where('challan.main_challan.number', $main->main_challan_number));
});

it('points bilty primary operation to the main challan when the child challan is consolidated', function (): void {
    $ctx = partloadWorkspace();
    $lr = partloadCreateBilty($ctx);
    $challan = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'lorry_receipt_ids' => [$lr->id],
        'dispatch' => false,
    ]);
    $main = app(PartloadMainChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'partload_challan_ids' => [$challan->id],
        'truck_freight' => 900,
    ]);

    partloadChallanPrimaryOpAuth($ctx);

    $expectedShowUrl = route('branch.partload.main-challans.show', [$main], absolute: false);

    $this->get(route('branch.partload.bilties.show', $lr))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('partload/bilties/show')
            ->where('primaryOperation.kind', 'open_main_challan')
            ->where('primaryOperation.url', $expectedShowUrl));
});
