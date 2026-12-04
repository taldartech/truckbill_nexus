<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Master\Party\Enums\DriverType;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Models\AccountingVoucher;
use App\Models\BankCashAccount;
use App\Models\CustomerWebSession;
use App\Models\DriverAdvanceEntry;
use App\Models\LorryReceipt;
use App\Models\Party;
use App\Models\PartyRole;
use App\Models\Trip;
use App\Models\TripExpense;
use App\Models\Vehicle;
use App\Support\Presentation\FreightAmountPresentation;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../Support/BrokerLorryHireHelpers.php';

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
});

afterEach(function () {
    TenantContextHolder::clear();
});

function biltyHttpAs($user, array $ctx): void
{
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $user->id)->delete();
    test()->actingAs($user);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);
}

test('broker bilty accepts temporary driver, rejects permanent driver, and formats rate to 2 decimals', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $market = brokerCreateTransporterAndMarketVehicle($ctx);

    $partyService = app(PartyService::class);
    $tempDriver = $partyService->create($ctx['member'], $ctx['company'], $ctx['branch'], [
        'name' => 'Temp Broker Driver',
        'contact_number' => '9822001122',
    ], [[
        'role' => PartyRoleType::Driver->value,
        'attributes' => ['driver_type' => DriverType::Temporary->value],
    ]]);
    // Simulate an existing Permanent Driver in the branch (e.g. from OwnFleet).
    $permDriver = Party::query()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'name' => 'Perm Fleet Driver',
        'contact_number' => '9822001133',
        'is_active' => true,
    ]);
    PartyRole::query()->create([
        'company_id' => $ctx['company']->id,
        'party_id' => $permDriver->id,
        'role' => PartyRoleType::Driver->value,
        'attributes' => ['driver_type' => DriverType::Permanent->value],
    ]);
    $consignor = $partyService->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Bilty Consignor',
        'contact_number' => '9822001144',
        'state' => 'MH',
        'city' => 'Mumbai',
        'is_gst_applicable' => false,
    ], [['role' => PartyRoleType::Consignor->value]]);
    $consignee = $partyService->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Bilty Consignee',
        'contact_number' => '9822001155',
        'state' => 'MH',
        'city' => 'Pune',
        'is_gst_applicable' => false,
    ], [['role' => PartyRoleType::Consignee->value]]);
    $customer = $partyService->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Bilty Customer',
        'contact_number' => '9822001166',
        'state' => 'MH',
        'city' => 'Pune',
        'is_gst_applicable' => false,
    ], [['role' => PartyRoleType::Customer->value]]);

    biltyHttpAs($ctx['member'], $ctx);

    // Permanent driver must be rejected for Broker LR.
    $this->post(route('branch.lorry-receipts.store'), [
        'form_mode' => 'truck',
        'vehicle_id' => $market['vehicle']->id,
        'driver_party_id' => $permDriver->id,
        'intended_payee_type' => 'owner',
        'intended_payee_party_id' => $market['transporter']->id,
        'billing_customer_party_id' => $customer->id,
        'consignor_party_id' => $consignor->id,
        'consignee_party_id' => $consignee->id,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'actual_weight' => 5000,
            'charged_weight' => 5000,
            'freight_rate_type' => FreightRateType::PerChargedWeight->value,
            'freight_rate' => 1200,
        ]],
    ])->assertSessionHasErrors('driver_party_id');

    // Forged OwnFleet context with a Market vehicle must be rejected.
    biltyHttpAs($ctx['member'], $ctx);
    $this->post(route('branch.lorry-receipts.store'), [
        'form_mode' => 'truck',
        'workflow_context' => LrWorkflowContext::OwnFleet->value,
        'vehicle_id' => $market['vehicle']->id,
        'billing_customer_party_id' => $customer->id,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'actual_weight' => 5000,
            'charged_weight' => 5000,
            'freight_rate_type' => FreightRateType::PerChargedWeight->value,
            'freight_rate' => 1200,
        ]],
    ])->assertSessionHasErrors('workflow_context');

    // Valid Broker LR with Temporary driver succeeds and presents 2-decimal rate.
    biltyHttpAs($ctx['member'], $ctx);
    $this->post(route('branch.lorry-receipts.store'), [
        'form_mode' => 'truck',
        'vehicle_id' => $market['vehicle']->id,
        'driver_party_id' => $tempDriver->id,
        'intended_payee_type' => 'owner',
        'intended_payee_party_id' => $market['transporter']->id,
        'billing_customer_party_id' => $customer->id,
        'consignor_party_id' => $consignor->id,
        'consignee_party_id' => $consignee->id,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Steel Bars',
            'actual_weight' => 5000,
            'charged_weight' => 5000,
            'freight_rate_type' => FreightRateType::PerChargedWeight->value,
            'freight_rate' => 1200,
        ]],
    ])->assertSessionHasNoErrors()->assertRedirect();

    $lr = LorryReceipt::query()->where('company_id', $ctx['company']->id)->latest('created_at')->firstOrFail();
    expect($lr->driver_party_id)->toBe($tempDriver->id)
        ->and($lr->intended_payee_party_id)->toBe($market['transporter']->id)
        ->and(app(FreightAmountPresentation::class)->presentRate($lr->goodsRows()->firstOrFail()->freight_rate, true))->toBe('1200.00');

    biltyHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.lorry-receipts.edit', [$lr]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('lorryReceipt.driver_party_id', $tempDriver->id)
            ->where('lorryReceipt.goods.0.freight_rate', '1200.00')
            ->where('lorryReceipt.intended_payee_party_name', $market['transporter']->name));
});

test('broker market bilty edit keeps Pay To valid against the persisted vehicle', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $market = brokerCreateTransporterAndMarketVehicle($ctx);
    $partyService = app(PartyService::class);
    $parties = [];
    foreach ([PartyRoleType::Consignor, PartyRoleType::Consignee, PartyRoleType::Customer] as $index => $role) {
        $parties[$role->value] = $partyService->create($ctx['owner'], $ctx['company'], null, [
            'name' => 'Edit Bilty '.$role->value,
            'contact_number' => '982200220'.$index,
            'state' => 'MH',
            'city' => 'Pune',
            'is_gst_applicable' => false,
        ], [['role' => $role->value]]);
    }
    $payload = [
        'form_mode' => 'truck',
        'intended_payee_type' => 'owner',
        'intended_payee_party_id' => $market['transporter']->id,
        'billing_customer_party_id' => $parties[PartyRoleType::Customer->value]->id,
        'consignor_party_id' => $parties[PartyRoleType::Consignor->value]->id,
        'consignee_party_id' => $parties[PartyRoleType::Consignee->value]->id,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Steel Bars',
            'actual_weight' => 5000,
            'charged_weight' => 5000,
            'freight_rate_type' => FreightRateType::PerChargedWeight->value,
            'freight_rate' => 1200,
        ]],
    ];

    biltyHttpAs($ctx['member'], $ctx);
    $this->post(route('branch.lorry-receipts.store'), [
        ...$payload,
        'vehicle_id' => $market['vehicle']->id,
    ])->assertSessionHasNoErrors()->assertRedirect();
    $lr = LorryReceipt::query()->where('company_id', $ctx['company']->id)->latest('created_at')->firstOrFail();

    // The edit form locks the Truck field, so browsers omit vehicle_id from the update.
    $payload['goods'][0]['goods_description'] = 'Steel Bars Revised';
    biltyHttpAs($ctx['member'], $ctx);
    $this->patch(route('branch.lorry-receipts.update', [$lr]), $payload)
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $lr->refresh();
    expect($lr->vehicle_id)->toBe($market['vehicle']->id)
        ->and($lr->intended_payee_party_id)->toBe($market['transporter']->id)
        ->and($lr->goodsRows()->firstOrFail()->goods_description)->toBe('Steel Bars Revised');
});

test('ownfleet bilty creates and edits atomic trip planning without planning-budget expenses or separate trip create', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $customer = tripCreateBillingCustomer($ctx, 'AACCP8888Z');
    $cashAccount = BankCashAccount::query()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'name' => 'Branch Petty Cash',
        'account_kind' => 'cash',
        'is_active' => true,
    ]);

    expect(Route::has('branch.trips.store-from-lr'))->toBeFalse();

    $today = tripCompanyToday($ctx);
    $nextDay = CarbonImmutable::parse($today)->addDay()->toDateString();

    biltyHttpAs($ctx['member'], $ctx);
    $response = $this->post(route('branch.lorry-receipts.store'), [
        'form_mode' => 'truck',
        'vehicle_id' => $ctx['vehicle']->id,
        'lr_date' => $today,
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'billing_customer_party_id' => $customer->id,
        'trip_type' => 'multi_point',
        'start_at' => "{$today} 08:30:00",
        'expected_end_at' => "{$nextDay} 18:00:00",
        'planned_starting_odometer' => '15420.5',
        'expected_distance' => '320.0',
        'planned_diesel_liters' => '80.00',
        'diesel_rate_per_liter' => '95.50',
        'planned_mileage_km_per_liter' => '4.00',
        'planned_driver_advance' => '2500.00',
        'planning_notes' => 'Deliver before evening gate closure',
        'multi_point_pickups' => [[
            'station_id' => $ctx['fromStation']->id,
            'weight' => '1000',
            'pickup_date' => $today,
        ]],
        'multi_point_drops' => [[
            'station_id' => $ctx['toStation']->id,
        ]],
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'OwnFleet planned cargo',
            'package_count' => 10,
            'actual_weight' => 4000,
            'charged_weight' => 4000,
            'freight_rate_type' => FreightRateType::PerChargedWeight->value,
            'freight_rate' => 3000,
        ]],
    ]);
    $response->assertSessionHasNoErrors()->assertRedirect();
    expect($response->headers->get('Location'))->toContain('/lorry-receipts/');

    $lr = LorryReceipt::query()->where('company_id', $ctx['company']->id)->latest('created_at')->firstOrFail();
    $trip = Trip::query()->where('lorry_receipt_id', $lr->id)->whereNull('deleted_at')->firstOrFail();

    expect($lr->driver_party_id)->toBe($ctx['primaryDriver']->id)
        ->and($trip->driver_party_id)->toBe($ctx['primaryDriver']->id)
        ->and($trip->trip_type)->toBe('multi_point')
        ->and((float) $trip->planned_starting_odometer)->toBe(15420.5)
        ->and($trip->starting_odometer)->toBeNull()
        ->and((float) $trip->diesel_budget)->toBe(7640.0)
        ->and((float) $trip->planned_driver_advance)->toBe(2500.0)
        ->and($trip->pickups()->count())->toBe(1)
        ->and($trip->drops()->count())->toBe(1)
        ->and(TripExpense::query()->where('trip_id', $trip->id)->count())->toBe(0)
        ->and(DriverAdvanceEntry::query()->where('trip_id', $trip->id)->count())->toBe(0)
        ->and(AccountingVoucher::query()->where('company_id', $ctx['company']->id)->count())->toBe(0);

    // Edit OwnFleet Bilty updates Pending Trip planning atomically + supports optional advance disbursement.
    biltyHttpAs($ctx['member'], $ctx);
    $this->patch(route('branch.lorry-receipts.update', [$lr]), [
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'billing_customer_party_id' => $customer->id,
        'use_substitute_driver' => '1',
        'substitute_driver_party_id' => $ctx['substituteDriver']->id,
        'trip_type' => 'round_trip',
        'planned_starting_odometer' => '15500.0',
        'expected_distance' => '640.0',
        'planned_diesel_liters' => '120.00',
        'diesel_rate_per_liter' => '95.00',
        'planned_driver_advance' => '2500.00',
        'driver_advance_payment_mode' => 'cash',
        'driver_advance_bank_cash_account_id' => $cashAccount->id,
        'planning_notes' => 'Updated to round trip with substitute',
        'goods' => [[
            'id' => $lr->goodsRows()->firstOrFail()->id,
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'OwnFleet planned cargo updated',
            'package_count' => 10,
            'actual_weight' => 4000,
            'charged_weight' => 4000,
            'freight_rate_type' => FreightRateType::PerChargedWeight->value,
            'freight_rate' => 3100,
        ]],
    ])->assertRedirect(route('branch.lorry-receipts.show', [$lr]));

    $lr->refresh();
    $trip->refresh();
    expect($lr->driver_party_id)->toBe($ctx['substituteDriver']->id)
        ->and($trip->driver_party_id)->toBe($ctx['substituteDriver']->id)
        ->and($trip->trip_type)->toBe('round_trip')
        ->and((float) $trip->diesel_budget)->toBe(11400.0)
        ->and(DriverAdvanceEntry::query()->where('trip_id', $trip->id)->count())->toBe(1);

    // Status transition Pending -> In Progress from Bilty Register falls back to planned_starting_odometer.
    biltyHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.lorry-receipts.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('lorryReceipts.data.0.primary_operation.default_starting_odometer', '15500.0'));

    biltyHttpAs($ctx['member'], $ctx);
    $this->from(route('branch.lorry-receipts.index'))
        ->post(route('branch.lorry-receipts.change-status', [$lr]), [
            'status' => LrStatus::InProgress->value,
        ])->assertRedirect(route('branch.lorry-receipts.index'));

    expect($lr->fresh()->status)->toBe(LrStatus::InProgress)
        ->and($trip->fresh()->status)->toBe(TripStatus::InProgress)
        ->and((float) $trip->fresh()->starting_odometer)->toBe(15500.0);
});

test('ownfleet bilty without vehicle primary driver requires explicit driver and allows either permanent or temporary', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $customer = tripCreateBillingCustomer($ctx, 'AADCP9999Z');

    $unassignedTruck = Vehicle::query()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => null,
        'registration_number' => 'MH12NOASSIGN01',
        'is_active' => true,
        'ownership' => VehicleOwnership::Own->value,
        'truck_type_id' => $ctx['vehicle']->truck_type_id,
        'tyre_layout_id' => $ctx['vehicle']->tyre_layout_id,
        'primary_driver_party_id' => null,
    ]);

    biltyHttpAs($ctx['member'], $ctx);
    $this->post(route('branch.lorry-receipts.store'), [
        'form_mode' => 'truck',
        'vehicle_id' => $unassignedTruck->id,
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'billing_customer_party_id' => $customer->id,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'actual_weight' => 2000,
            'charged_weight' => 2000,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 8000,
        ]],
    ])->assertSessionHasErrors('driver_party_id');

    biltyHttpAs($ctx['member'], $ctx);
    $resp = $this->post(route('branch.lorry-receipts.store'), [
        'form_mode' => 'truck',
        'vehicle_id' => $unassignedTruck->id,
        'driver_party_id' => $ctx['substituteDriver']->id,
        'lr_date' => tripCompanyToday($ctx),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'billing_customer_party_id' => $customer->id,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'actual_weight' => 2000,
            'charged_weight' => 2000,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 8000,
        ]],
    ]);
    $resp->assertSessionHasNoErrors()->assertRedirect();
    expect($resp->headers->get('Location'))->toContain('/lorry-receipts/');

    $lr = LorryReceipt::query()->where('vehicle_id', $unassignedTruck->id)->firstOrFail();
    expect($lr->driver_party_id)->toBe($ctx['substituteDriver']->id)
        ->and($lr->trip()->firstOrFail()->driver_party_id)->toBe($ctx['substituteDriver']->id);
});

test('ownfleet bilty rejects expected end date earlier than bilty date atomically without persisting partial records', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $customer = tripCreateBillingCustomer($ctx, 'AAECP7777Z');

    $today = tripCompanyToday($ctx);
    $earlierDate = CarbonImmutable::parse($today)->subDay()->toDateString();
    $earlierStart = CarbonImmutable::parse($today)->subDays(2)->toDateString();

    biltyHttpAs($ctx['member'], $ctx);
    $this->from(route('branch.lorry-receipts.create'))
        ->post(route('branch.lorry-receipts.store'), [
            'form_mode' => 'truck',
            'vehicle_id' => $ctx['vehicle']->id,
            'lr_date' => $today,
            'from_station_id' => $ctx['fromStation']->id,
            'to_station_id' => $ctx['toStation']->id,
            'billing_customer_party_id' => $customer->id,
            'trip_type' => 'one_way',
            'start_at' => "{$earlierStart} 08:30:00",
            'expected_end_at' => "{$earlierDate} 18:00:00",
            'goods' => [[
                'goods_type_id' => $ctx['goodsType']->id,
                'package_type_id' => $ctx['packageType']->id,
                'goods_description' => 'Atomic rollback cargo',
                'package_count' => 4,
                'actual_weight' => 2500,
                'charged_weight' => 2500,
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'freight_rate' => 9500,
            ]],
        ])
        ->assertRedirect(route('branch.lorry-receipts.create'))
        ->assertSessionHasErrors('expected_end_at');

    expect(LorryReceipt::query()->where('company_id', $ctx['company']->id)->count())->toBe(0)
        ->and(Trip::query()->where('company_id', $ctx['company']->id)->count())->toBe(0);
});

test('stage 2 unified bilty migration columns exist and down/up are reversible cleanly', function () {
    expect(Schema::hasColumn('lorry_receipts', 'driver_party_id'))->toBeTrue()
        ->and(Schema::hasColumns('trips', [
            'trip_type',
            'start_at',
            'planned_starting_odometer',
            'expected_distance',
            'planned_diesel_liters',
            'diesel_rate_per_liter',
            'diesel_budget',
            'planned_mileage_km_per_liter',
            'planned_driver_advance',
            'planning_notes',
        ]))->toBeTrue();

    $migration = require database_path('migrations/2026_11_30_140000_add_driver_and_ownfleet_planning_fields_for_unified_bilty.php');
    $migration->down();

    expect(Schema::hasColumn('lorry_receipts', 'driver_party_id'))->toBeFalse()
        ->and(Schema::hasColumn('trips', 'planned_starting_odometer'))->toBeFalse();

    $migration->up();

    expect(Schema::hasColumn('lorry_receipts', 'driver_party_id'))->toBeTrue()
        ->and(Schema::hasColumn('trips', 'planned_starting_odometer'))->toBeTrue();
});
