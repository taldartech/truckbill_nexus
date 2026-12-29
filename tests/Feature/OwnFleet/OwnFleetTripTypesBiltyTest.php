<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Consignment\Enums\FreightRateSemantics;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptOperationalStatusService;
use App\Domains\CustomerInvoice\Ftl\Exceptions\FtlInvoiceConflictException;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceService;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\OwnFleet\Trip\TripExpenseService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Rbac\RoleAssignmentService;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\BrokerInvoice;
use App\Models\CustomerWebSession;
use App\Models\DriverAdvanceEntry;
use App\Models\LorryReceipt;
use App\Models\OwnerCatalogueItem;
use App\Models\Party;
use App\Models\Role;
use App\Models\Station;
use App\Models\Trip;
use App\Models\TripDrop;
use App\Models\TripDropPickupAllocation;
use App\Models\TripExpense;
use App\Models\TripPickup;
use App\Models\TripRouteLeg;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;

require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../../Support/BrokerLorryHireHelpers.php';

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function () {
    TenantContextHolder::clear();
});

function ownFleetHttpAs(User $user, array $ctx): void
{
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $user->id)->delete();
    test()->actingAs($user);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);
}

function ownFleetMidStation(array $ctx, string $name = 'Mid Junction'): Station
{
    return Station::factory()->create([
        'owner_user_id' => $ctx['owner']->id,
        'name' => $name,
        'is_active' => true,
    ]);
}

function ownFleetNoFreightViewer(array $ctx): User
{
    $workspace = app(CompanyWorkspaceService::class);
    $rbac = app(RoleAssignmentService::class);

    $viewer = User::factory()->customer()->create(['password' => Hash::make('no-freight-secret')]);
    $membership = $workspace->addMembership($ctx['company'], $viewer, 'Join no freight');
    $assignment = $workspace->assignBranch($membership, $ctx['branch'], 'Assign no freight');
    $rbac->assignCustomerBranchRole(
        $ctx['owner'],
        $membership,
        $ctx['branch'],
        $assignment,
        Role::query()->where('slug', 'customer.viewer_no_freight')->where('domain', PermissionDomain::Customer->value)->firstOrFail(),
        'Grant no-freight viewer',
    );

    foreach ([
        PermissionCodes::LR_VIEW,
        PermissionCodes::TRIP_VIEW,
    ] as $code) {
        tripGrant('customer.viewer_no_freight', $code);
    }

    return $viewer;
}

test('one way ownfleet bilty creates and edits trip atomically without posting financial estimates', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $customer = tripCreateBillingCustomer($ctx, 'AACCP1001A');

    ownFleetHttpAs($ctx['member'], $ctx);
    $this->post(route('branch.lorry-receipts.store'), [
        'form_mode' => 'truck',
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'billing_customer_party_id' => $customer->id,
        'lr_date' => tripCompanyToday($ctx),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'trip_type' => 'one_way',
        'start_at' => now()->format('Y-m-d\TH:i'),
        'expected_end_at' => now()->addDay()->format('Y-m-d\TH:i'),
        'planned_starting_odometer' => '10200.0',
        'expected_distance' => '450.0',
        'planned_mileage_km_per_liter' => '4.50',
        'planned_diesel_liters' => '100.00',
        'diesel_rate_per_liter' => '95.00',
        'diesel_budget' => '9500.00',
        'planned_driver_advance' => '2500.00',
        'planning_notes' => 'One way highway plan',
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'One way steel plates',
            'package_count' => 10,
            'actual_weight' => '5000.000',
            'charged_weight' => '5500.000',
            'freight_rate_type' => FreightRateType::PerChargedWeight->value,
            'rate_semantics' => FreightRateSemantics::WeightMt->value,
            'freight_rate' => '3000.00',
            'goods_value' => '250000.00',
        ]],
    ])->assertRedirect();

    $lr = LorryReceipt::query()
        ->where('company_id', $ctx['company']->id)
        ->latest('created_at')
        ->firstOrFail();
    $trip = Trip::query()->where('id', $lr->trip_id)->firstOrFail();

    expect($lr->workflow_context)->toBe(LrWorkflowContext::OwnFleet)
        ->and($lr->freight_total)->toBe('16500.00')
        ->and($trip->trip_type)->toBe('one_way')
        ->and($trip->status)->toBe(TripStatus::Pending)
        ->and($trip->start_at)->not->toBeNull()
        ->and($trip->start_at?->timezone((string) ($ctx['company']->timezone ?? 'Asia/Kolkata'))->toDateString())->toBe($lr->lr_date?->toDateString())
        ->and($trip->diesel_budget)->toBe('9500.00')
        ->and($trip->planned_driver_advance)->toBe('2500.00')
        ->and(TripExpense::query()->where('trip_id', $trip->id)->count())->toBe(0)
        ->and(DriverAdvanceEntry::query()->where('trip_id', $trip->id)->count())->toBe(0);

    // Edit with temporary substitute driver keeps vehicle primary driver untouched.
    ownFleetHttpAs($ctx['member'], $ctx);
    $this->patch(route('branch.lorry-receipts.update', [$lr]), [
        'form_mode' => 'truck',
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['substituteDriver']->id,
        'use_substitute_driver' => '1',
        'substitute_driver_party_id' => $ctx['substituteDriver']->id,
        'billing_customer_party_id' => $customer->id,
        'lr_date' => tripCompanyToday($ctx),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'trip_type' => 'one_way',
        'expected_distance' => '480.0',
        'diesel_budget' => '10000.00',
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'One way steel plates updated',
            'package_count' => 10,
            'actual_weight' => '5000.000',
            'charged_weight' => '6000.000',
            'freight_rate_type' => FreightRateType::PerChargedWeight->value,
            'rate_semantics' => FreightRateSemantics::WeightMt->value,
            'freight_rate' => '3000.00',
        ]],
    ])->assertRedirect();

    $lr->refresh();
    $trip->refresh();
    $ctx['vehicle']->refresh();

    expect($lr->freight_total)->toBe('18000.00')
        ->and($trip->driver_party_id)->toBe($ctx['substituteDriver']->id)
        ->and($trip->substitute_driver_party_id)->toBe($ctx['substituteDriver']->id)
        ->and($ctx['vehicle']->primary_driver_party_id)->toBe($ctx['primaryDriver']->id)
        ->and($trip->diesel_budget)->toBe('10000.00');
});

test('one way bilty stays whole-lr when the posted leg customer matches the receipt customer', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $customer = tripCreateBillingCustomer($ctx, 'AACCP1099Z');

    ownFleetHttpAs($ctx['member'], $ctx);
    $this->post(route('branch.lorry-receipts.store'), [
        'form_mode' => 'truck',
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'billing_customer_party_id' => $customer->id,
        'lr_date' => tripCompanyToday($ctx),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'trip_type' => 'one_way',
        'route_legs' => [[
            'from_station_id' => $ctx['fromStation']->id,
            'to_station_id' => $ctx['toStation']->id,
            'billing_customer_party_id' => $customer->id,
            'is_empty_leg' => false,
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'One way copied receipt customer',
            'package_count' => 4,
            'actual_weight' => '2000.000',
            'charged_weight' => '2000.000',
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => '8000',
        ]],
    ])->assertRedirect();

    $lr = LorryReceipt::query()
        ->where('company_id', $ctx['company']->id)
        ->latest('created_at')
        ->firstOrFail();

    expect($lr->billing_scope)->toBe('whole_lr');
});

test('one way bilty is leg-wise when a loaded leg bills a different customer', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $customer = tripCreateBillingCustomer($ctx, 'AACCP1088Y');
    $otherCustomer = tripCreateBillingCustomer($ctx, 'AACCP1077X');

    ownFleetHttpAs($ctx['member'], $ctx);
    $this->post(route('branch.lorry-receipts.store'), [
        'form_mode' => 'truck',
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'billing_customer_party_id' => $customer->id,
        'lr_date' => tripCompanyToday($ctx),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'trip_type' => 'one_way',
        'route_legs' => [[
            'from_station_id' => $ctx['fromStation']->id,
            'to_station_id' => $ctx['toStation']->id,
            'billing_customer_party_id' => $otherCustomer->id,
            'is_empty_leg' => false,
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'One way stop-wise customer',
            'package_count' => 4,
            'actual_weight' => '2000.000',
            'charged_weight' => '2000.000',
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => '8000',
        ]],
    ])->assertRedirect();

    $lr = LorryReceipt::query()
        ->where('company_id', $ctx['company']->id)
        ->latest('created_at')
        ->firstOrFail();

    expect($lr->billing_scope)->toBe('leg_wise');
});

test('round trip ownfleet validates closed sequential legs, supports empty and loaded return, and edits cleanly', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $customer = tripCreateBillingCustomer($ctx, 'AACCP1002B');
    $mid = ownFleetMidStation($ctx);

    // Reject unclosed loop (Leg 2 goes to Mid instead of Origin).
    ownFleetHttpAs($ctx['member'], $ctx);
    $this->post(route('branch.lorry-receipts.store'), [
        'form_mode' => 'truck',
        'vehicle_id' => $ctx['vehicle']->id,
        'billing_customer_party_id' => $customer->id,
        'trip_type' => 'round_trip',
        'route_legs' => [
            [
                'from_station_id' => $ctx['fromStation']->id,
                'to_station_id' => $ctx['toStation']->id,
                'is_empty_leg' => false,
                'actual_weight' => '4000.000',
                'charged_weight' => '4000.000',
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'freight_rate' => '15000',
            ],
            [
                'from_station_id' => $ctx['toStation']->id,
                'to_station_id' => $mid->id,
                'is_empty_leg' => true,
            ],
        ],
    ])->assertSessionHasErrors('route_legs.1.to_station_id');

    expect(LorryReceipt::query()->where('company_id', $ctx['company']->id)->count())->toBe(0);

    // Reject non-sequential legs (Leg 2 starts at Mid instead of ToStation).
    ownFleetHttpAs($ctx['member'], $ctx);
    $this->post(route('branch.lorry-receipts.store'), [
        'form_mode' => 'truck',
        'vehicle_id' => $ctx['vehicle']->id,
        'billing_customer_party_id' => $customer->id,
        'trip_type' => 'round_trip',
        'route_legs' => [
            [
                'from_station_id' => $ctx['fromStation']->id,
                'to_station_id' => $ctx['toStation']->id,
                'is_empty_leg' => false,
                'actual_weight' => '4000.000',
                'charged_weight' => '4000.000',
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'freight_rate' => '15000',
            ],
            [
                'from_station_id' => $mid->id,
                'to_station_id' => $ctx['fromStation']->id,
                'is_empty_leg' => true,
            ],
        ],
    ])->assertSessionHasErrors('route_legs.1.from_station_id');

    // Valid Round Trip with Empty Return derives distance & saves 2 legs.
    ownFleetHttpAs($ctx['member'], $ctx);
    $this->post(route('branch.lorry-receipts.store'), [
        'form_mode' => 'truck',
        'vehicle_id' => $ctx['vehicle']->id,
        'billing_customer_party_id' => $customer->id,
        'lr_date' => tripCompanyToday($ctx),
        'trip_type' => 'round_trip',
        'route_legs' => [
            [
                'from_station_id' => $ctx['fromStation']->id,
                'to_station_id' => $ctx['toStation']->id,
                'goods_type_id' => $ctx['goodsType']->id,
                'package_type_id' => $ctx['packageType']->id,
                'goods_description' => 'Outward turbines',
                'package_count' => 4,
                'actual_weight' => '4000.000',
                'charged_weight' => '4000.000',
                'freight_rate_type' => FreightRateType::PerChargedWeight->value,
                'rate_semantics' => FreightRateSemantics::WeightMt->value,
                'freight_rate' => '4000',
                'distance_km' => '210',
                'is_return_leg' => false,
                'is_empty_leg' => false,
            ],
            [
                'from_station_id' => $ctx['toStation']->id,
                'to_station_id' => $ctx['fromStation']->id,
                'distance_km' => '215',
                'is_return_leg' => true,
                'is_empty_leg' => true,
            ],
        ],
    ])->assertRedirect();

    $lr = LorryReceipt::query()->where('company_id', $ctx['company']->id)->latest('created_at')->firstOrFail();
    $trip = Trip::query()->where('id', $lr->trip_id)->firstOrFail();
    $legs = TripRouteLeg::query()->where('trip_id', $trip->id)->orderBy('sequence_no')->get();

    expect($trip->trip_type)->toBe('round_trip')
        ->and($trip->expected_distance)->toBe('425.0')
        ->and($lr->freight_total)->toBe('16000.00')
        ->and($legs)->toHaveCount(2)
        ->and($legs[0]->is_empty_leg)->toBeFalse()
        ->and($legs[1]->is_empty_leg)->toBeTrue();

    // Edit Pending Round Trip into 3-leg closed loop (Origin -> Mid -> To -> Origin) with loaded return.
    ownFleetHttpAs($ctx['member'], $ctx);
    $this->patch(route('branch.lorry-receipts.update', [$lr]), [
        'form_mode' => 'truck',
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'billing_customer_party_id' => $customer->id,
        'lr_date' => tripCompanyToday($ctx),
        'trip_type' => 'round_trip',
        'route_legs' => [
            [
                'from_station_id' => $ctx['fromStation']->id,
                'to_station_id' => $mid->id,
                'goods_description' => 'Outward Leg 1',
                'actual_weight' => '3000.000',
                'charged_weight' => '3000.000',
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'rate_semantics' => FreightRateSemantics::WeightMt->value,
                'freight_rate' => '10000',
                'distance_km' => '120',
                'is_return_leg' => false,
                'is_empty_leg' => false,
            ],
            [
                'from_station_id' => $mid->id,
                'to_station_id' => $ctx['toStation']->id,
                'is_return_leg' => false,
                'is_empty_leg' => true,
                'distance_km' => '140',
            ],
            [
                'from_station_id' => $ctx['toStation']->id,
                'to_station_id' => $ctx['fromStation']->id,
                'goods_description' => 'Loaded Return Leg',
                'actual_weight' => '2500.000',
                'charged_weight' => '2500.000',
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'rate_semantics' => FreightRateSemantics::WeightMt->value,
                'freight_rate' => '8500',
                'distance_km' => '250',
                'is_return_leg' => true,
                'is_empty_leg' => false,
            ],
        ],
    ])->assertRedirect();

    $lr->refresh();
    $updatedLegs = TripRouteLeg::query()->where('trip_id', $trip->id)->whereNull('deleted_at')->orderBy('sequence_no')->get();
    $activeLrs = LorryReceipt::query()->where('trip_id', $trip->id)->whereNull('deleted_at')->get();

    // PO-P4-ROUND-TRIP-CUSTOMER: each loaded segment is its own sibling Bilty.
    $activeLrs = $activeLrs->sortBy('trip_sequence_no')->values();
    expect($activeLrs)->toHaveCount(2)
        ->and($activeLrs[0]->id)->toBe($lr->id)
        ->and($activeLrs[0]->freight_total)->toBe('10000.00')
        ->and($activeLrs[1]->freight_total)->toBe('8500.00')
        ->and($lr->billing_customer_party_id)->toBe($customer->id)
        ->and($updatedLegs)->toHaveCount(3)
        ->and($updatedLegs[0]->lorry_receipt_id)->toBe($lr->id)
        ->and($updatedLegs[1]->lorry_receipt_id)->toBeNull()
        ->and($updatedLegs[2]->is_return_leg)->toBeTrue()
        ->and($updatedLegs[2]->lorry_receipt_id)->toBe($activeLrs[1]->id)
        ->and($updatedLegs[2]->freight_amount)->toBe('8500.00');
});

test('multi-point supports 1-to-N, N-to-1, N-to-N, enforces weight balance, and manages sibling bilties atomically', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $customer = tripCreateBillingCustomer($ctx, 'AACCP1003C');
    $mid = ownFleetMidStation($ctx, 'Transfer Point');

    // Reject imbalanced weights (Pickup 5000 KG vs Drop allocation 4000 KG).
    ownFleetHttpAs($ctx['member'], $ctx);
    $this->post(route('branch.lorry-receipts.store'), [
        'form_mode' => 'truck',
        'vehicle_id' => $ctx['vehicle']->id,
        'billing_customer_party_id' => $customer->id,
        'trip_type' => 'multi_point',
        'multi_point_mode' => 'builder',
        'multi_point_pickups' => [[
            'pickup_code' => 'P001',
            'station_id' => $ctx['fromStation']->id,
            'weight' => '5000.000',
            'pickup_date' => tripCompanyToday($ctx),
        ]],
        'multi_point_drops' => [[
            'drop_code' => 'D001',
            'station_id' => $ctx['toStation']->id,
            'allocations' => [[
                'pickup_index' => 0,
                'actual_weight' => '4000.000',
                'charged_weight' => '4000.000',
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'rate_semantics' => FreightRateSemantics::WeightMt->value,
                'freight_rate' => '12000',
            ]],
        ]],
    ])->assertSessionHasErrors('multi_point_drops');

    expect(LorryReceipt::query()->where('company_id', $ctx['company']->id)->count())->toBe(0)
        ->and(Trip::query()->where('company_id', $ctx['company']->id)->count())->toBe(0);

    // Reject duplicate pickup allocation inside same drop.
    ownFleetHttpAs($ctx['member'], $ctx);
    $this->post(route('branch.lorry-receipts.store'), [
        'form_mode' => 'truck',
        'vehicle_id' => $ctx['vehicle']->id,
        'billing_customer_party_id' => $customer->id,
        'trip_type' => 'multi_point',
        'multi_point_mode' => 'builder',
        'multi_point_pickups' => [[
            'pickup_code' => 'P001',
            'station_id' => $ctx['fromStation']->id,
            'weight' => '5000.000',
            'pickup_date' => tripCompanyToday($ctx),
        ]],
        'multi_point_drops' => [[
            'drop_code' => 'D001',
            'station_id' => $ctx['toStation']->id,
            'allocations' => [
                [
                    'pickup_index' => 0,
                    'actual_weight' => '2500.000',
                    'charged_weight' => '2500.000',
                    'freight_rate_type' => FreightRateType::FixedAmount->value,
                    'freight_rate' => '6000',
                ],
                [
                    'pickup_index' => 0,
                    'actual_weight' => '2500.000',
                    'charged_weight' => '2500.000',
                    'freight_rate_type' => FreightRateType::FixedAmount->value,
                    'freight_rate' => '6000',
                ],
            ],
        ]],
    ])->assertSessionHasErrors('multi_point_drops.0.allocations.1.pickup_index');

    // Valid N->N (2 Pickups -> 2 Drops generating 3 sibling Bilties on 1 shared Trip).
    ownFleetHttpAs($ctx['member'], $ctx);
    $this->post(route('branch.lorry-receipts.store'), [
        'form_mode' => 'truck',
        'vehicle_id' => $ctx['vehicle']->id,
        'billing_customer_party_id' => $customer->id,
        'lr_date' => tripCompanyToday($ctx),
        'lr_number' => 'MP-TEST-01',
        'trip_type' => 'multi_point',
        'multi_point_mode' => 'builder',
        'multi_point_pickups' => [
            [
                'pickup_code' => 'P001',
                'station_id' => $ctx['fromStation']->id,
                'weight' => '5000.000',
                'pickup_date' => tripCompanyToday($ctx),
                'goods_description' => 'Coils A',
            ],
            [
                'pickup_code' => 'P002',
                'station_id' => $mid->id,
                'weight' => '3000.000',
                'pickup_date' => tripCompanyToday($ctx),
                'goods_description' => 'Drums B',
            ],
        ],
        'multi_point_drops' => [
            [
                'drop_code' => 'D001',
                'station_id' => $ctx['toStation']->id,
                'allocations' => [
                    [
                        'pickup_index' => 0,
                        'actual_weight' => '3000.000',
                        'charged_weight' => '3000.000',
                        'freight_rate_type' => FreightRateType::PerChargedWeight->value,
                        'rate_semantics' => FreightRateSemantics::WeightMt->value,
                        'freight_rate' => '2000',
                        'distance' => '300',
                    ],
                    [
                        'pickup_index' => 1,
                        'actual_weight' => '3000.000',
                        'charged_weight' => '3000.000',
                        'freight_rate_type' => FreightRateType::FixedAmount->value,
                        'rate_semantics' => FreightRateSemantics::WeightMt->value,
                        'freight_rate' => '7500',
                        'distance' => '150',
                    ],
                ],
            ],
            [
                'drop_code' => 'D002',
                'station_id' => $mid->id,
                'allocations' => [
                    [
                        'pickup_index' => 0,
                        'actual_weight' => '2000.000',
                        'charged_weight' => '2000.000',
                        'freight_rate_type' => FreightRateType::FixedAmount->value,
                        'rate_semantics' => FreightRateSemantics::WeightMt->value,
                        'freight_rate' => '4500',
                        'distance' => '120',
                    ],
                ],
            ],
        ],
    ])->assertRedirect();

    $trip = Trip::query()->where('company_id', $ctx['company']->id)->whereNull('deleted_at')->firstOrFail();
    $bilties = LorryReceipt::query()
        ->where('trip_id', $trip->id)
        ->whereNull('deleted_at')
        ->orderBy('trip_sequence_no')
        ->get();

    expect($trip->trip_type)->toBe('multi_point')
        ->and($trip->expected_distance)->toBe('570.0')
        ->and($bilties)->toHaveCount(1)
        ->and($bilties[0]->lr_number)->toBe('MP-TEST-01-1')
        ->and($bilties[0]->billing_customer_party_id)->toBe($customer->id)
        ->and($bilties[0]->freight_total)->toBe('18000.00')
        ->and(TripPickup::query()->where('trip_id', $trip->id)->whereNull('deleted_at')->count())->toBe(2)
        ->and(TripDrop::query()->where('trip_id', $trip->id)->whereNull('deleted_at')->count())->toBe(2)
        ->and(TripDropPickupAllocation::query()->where('trip_id', $trip->id)->whereNull('deleted_at')->count())->toBe(3);

    // Edit Pending Multi-Point into N->1 (2 pickups consolidated into 1 drop):
    // verifies single Bilty ID is preserved and allocations are updated cleanly.
    ownFleetHttpAs($ctx['member'], $ctx);
    $this->patch(route('branch.lorry-receipts.update', [$bilties[0]]), [
        'form_mode' => 'truck',
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'billing_customer_party_id' => $customer->id,
        'lr_date' => tripCompanyToday($ctx),
        'trip_type' => 'multi_point',
        'multi_point_mode' => 'builder',
        'multi_point_pickups' => [
            [
                'pickup_code' => 'P001',
                'station_id' => $ctx['fromStation']->id,
                'weight' => '5000.000',
                'pickup_date' => tripCompanyToday($ctx),
            ],
            [
                'pickup_code' => 'P002',
                'station_id' => $mid->id,
                'weight' => '3000.000',
                'pickup_date' => tripCompanyToday($ctx),
            ],
        ],
        'multi_point_drops' => [[
            'drop_code' => 'D001',
            'station_id' => $ctx['toStation']->id,
            'allocations' => [
                [
                    'pickup_index' => 0,
                    'actual_weight' => '5000.000',
                    'charged_weight' => '5000.000',
                    'freight_rate_type' => FreightRateType::FixedAmount->value,
                    'rate_semantics' => FreightRateSemantics::WeightMt->value,
                    'freight_rate' => '11000',
                ],
                [
                    'pickup_index' => 1,
                    'actual_weight' => '3000.000',
                    'charged_weight' => '3000.000',
                    'freight_rate_type' => FreightRateType::FixedAmount->value,
                    'rate_semantics' => FreightRateSemantics::WeightMt->value,
                    'freight_rate' => '8000',
                ],
            ],
        ]],
    ])->assertRedirect();

    $remaining = LorryReceipt::query()->where('trip_id', $trip->id)->whereNull('deleted_at')->get();
    $allocations = TripDropPickupAllocation::query()->where('trip_id', $trip->id)->whereNull('deleted_at')->get();

    expect($remaining)->toHaveCount(1)
        ->and($remaining[0]->id)->toBe($bilties[0]->id)
        ->and($remaining[0]->freight_total)->toBe('19000.00')
        ->and($allocations)->toHaveCount(2);
});

test('trip type switching clears incompatible route structures and structural locks block changes after expenses', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $customer = tripCreateBillingCustomer($ctx, 'AACCP1004D');
    $mid = ownFleetMidStation($ctx);

    // Start as 1->N Multi-Point (2 sibling Bilties).
    ownFleetHttpAs($ctx['member'], $ctx);
    $this->post(route('branch.lorry-receipts.store'), [
        'form_mode' => 'truck',
        'vehicle_id' => $ctx['vehicle']->id,
        'billing_customer_party_id' => $customer->id,
        'lr_date' => tripCompanyToday($ctx),
        'trip_type' => 'multi_point',
        'multi_point_mode' => 'builder',
        'multi_point_pickups' => [[
            'pickup_code' => 'P001',
            'station_id' => $ctx['fromStation']->id,
            'weight' => '4000.000',
            'pickup_date' => tripCompanyToday($ctx),
        ]],
        'multi_point_drops' => [
            [
                'drop_code' => 'D001',
                'station_id' => $mid->id,
                'allocations' => [[
                    'pickup_index' => 0,
                    'actual_weight' => '1500.000',
                    'charged_weight' => '1500.000',
                    'freight_rate_type' => FreightRateType::FixedAmount->value,
                    'freight_rate' => '5000',
                ]],
            ],
            [
                'drop_code' => 'D002',
                'station_id' => $ctx['toStation']->id,
                'allocations' => [[
                    'pickup_index' => 0,
                    'actual_weight' => '2500.000',
                    'charged_weight' => '2500.000',
                    'freight_rate_type' => FreightRateType::FixedAmount->value,
                    'freight_rate' => '9000',
                ]],
            ],
        ],
    ])->assertRedirect();

    $trip = Trip::query()->where('company_id', $ctx['company']->id)->whereNull('deleted_at')->firstOrFail();
    $leadLr = LorryReceipt::query()->where('trip_id', $trip->id)->where('trip_sequence_no', 1)->firstOrFail();

    // Switch Multi-Point -> One Way on Pending Bilty.
    ownFleetHttpAs($ctx['member'], $ctx);
    $this->patch(route('branch.lorry-receipts.update', [$leadLr]), [
        'form_mode' => 'truck',
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'billing_customer_party_id' => $customer->id,
        'lr_date' => tripCompanyToday($ctx),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'trip_type' => 'one_way',
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Switched back to One Way',
            'package_count' => 8,
            'actual_weight' => '4000.000',
            'charged_weight' => '4000.000',
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'rate_semantics' => FreightRateSemantics::WeightMt->value,
            'freight_rate' => '14000',
        ]],
    ])->assertRedirect();

    $trip->refresh();
    $leadLr->refresh();
    expect($trip->trip_type)->toBe('one_way')
        ->and($leadLr->trip_pickup_code)->toBeNull()
        ->and($leadLr->trip_drop_code)->toBeNull()
        ->and(LorryReceipt::query()->where('trip_id', $trip->id)->whereNull('deleted_at')->count())->toBe(1)
        ->and(TripPickup::query()->where('trip_id', $trip->id)->whereNull('deleted_at')->count())->toBe(0)
        ->and(TripDrop::query()->where('trip_id', $trip->id)->whereNull('deleted_at')->count())->toBe(0)
        ->and(TripDropPickupAllocation::query()->where('trip_id', $trip->id)->whereNull('deleted_at')->count())->toBe(0);

    // Record an expense on the Pending Trip -> structural Trip Type switch must now be locked!
    $toll = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $ctx['owner']->id,
        'catalogue_type' => OwnerCatalogueType::ExpenseCategory->value,
        'name' => 'Toll Gate',
        'code' => 'TOLLG',
        'is_active' => true,
    ]);
    app(TripExpenseService::class)->add($trip, $ctx['member'], [
        'expense_category_id' => $toll->id,
        'expense_date' => tripCompanyToday($ctx),
        'amount' => '650',
    ]);

    ownFleetHttpAs($ctx['member'], $ctx);
    $this->patch(route('branch.lorry-receipts.update', [$leadLr]), [
        'form_mode' => 'truck',
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'billing_customer_party_id' => $customer->id,
        'lr_date' => tripCompanyToday($ctx),
        'trip_type' => 'round_trip',
        'route_legs' => [
            [
                'from_station_id' => $ctx['fromStation']->id,
                'to_station_id' => $ctx['toStation']->id,
                'actual_weight' => '4000.000',
                'charged_weight' => '4000.000',
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'freight_rate' => '14000',
            ],
            [
                'from_station_id' => $ctx['toStation']->id,
                'to_station_id' => $ctx['fromStation']->id,
                'is_empty_leg' => true,
            ],
        ],
    ])->assertSessionHasErrors('trip_type');
});

test('active vehicle trip overlap is rejected atomically and no-freight users never receive route or budget amounts', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $customer = tripCreateBillingCustomer($ctx, 'AACCP1005E');

    ownFleetHttpAs($ctx['member'], $ctx);
    $this->post(route('branch.lorry-receipts.store'), [
        'form_mode' => 'truck',
        'vehicle_id' => $ctx['vehicle']->id,
        'billing_customer_party_id' => $customer->id,
        'lr_date' => tripCompanyToday($ctx),
        'trip_type' => 'round_trip',
        'diesel_budget' => '7500.00',
        'planned_driver_advance' => '2000.00',
        'route_legs' => [
            [
                'from_station_id' => $ctx['fromStation']->id,
                'to_station_id' => $ctx['toStation']->id,
                'goods_description' => 'First active round trip',
                'actual_weight' => '3000.000',
                'charged_weight' => '3000.000',
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'freight_rate' => '11000',
            ],
            [
                'from_station_id' => $ctx['toStation']->id,
                'to_station_id' => $ctx['fromStation']->id,
                'is_empty_leg' => true,
            ],
        ],
    ])->assertRedirect();

    $existingLr = LorryReceipt::query()->where('company_id', $ctx['company']->id)->firstOrFail();

    // Second creation on the SAME vehicle with an active Pending Trip must fail & roll back LR completely.
    ownFleetHttpAs($ctx['member'], $ctx);
    $this->post(route('branch.lorry-receipts.store'), [
        'form_mode' => 'truck',
        'vehicle_id' => $ctx['vehicle']->id,
        'billing_customer_party_id' => $customer->id,
        'lr_date' => tripCompanyToday($ctx),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'trip_type' => 'one_way',
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'actual_weight' => '1000.000',
            'charged_weight' => '1000.000',
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => '5000',
        ]],
    ])->assertSessionHasErrors('vehicle_id');

    expect(LorryReceipt::query()->where('company_id', $ctx['company']->id)->whereNull('deleted_at')->count())->toBe(1)
        ->and(Trip::query()->where('company_id', $ctx['company']->id)->whereNull('deleted_at')->count())->toBe(1);

    // No-Freight-View user receives redacted leg freight and planning budget amounts on Bilty Show & Print.
    $viewer = ownFleetNoFreightViewer($ctx);
    ownFleetHttpAs($viewer, $ctx);
    $this->get(route('branch.lorry-receipts.show', [$existingLr]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('permissions.can_view_freight', false)
            ->where('lorryReceipt.freight_total', null)
            ->where('linkedTrip.route_legs.0.freight_amount', null)
            ->where('linkedTrip.diesel_budget', null)
            ->where('linkedTrip.planned_driver_advance', null));

    ownFleetHttpAs($viewer, $ctx);
    $this->get(route('branch.lorry-receipts.print', [$existingLr]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('lorryReceipt.freight_total', null)
            ->where('lorryReceipt.trip_planning.route_legs.0.freight_amount', null));
});

test('cross-tenant isolation denies access to another company ownfleet round trip bilty', function () {
    $ctxA = tripWorkspace();
    tripActivate($ctxA['company'], $ctxA['branch']);
    $customerA = tripCreateBillingCustomer($ctxA, 'AACCP1006F');

    ownFleetHttpAs($ctxA['member'], $ctxA);
    $this->post(route('branch.lorry-receipts.store'), [
        'form_mode' => 'truck',
        'vehicle_id' => $ctxA['vehicle']->id,
        'billing_customer_party_id' => $customerA->id,
        'from_station_id' => $ctxA['fromStation']->id,
        'to_station_id' => $ctxA['toStation']->id,
        'trip_type' => 'one_way',
        'goods' => [[
            'goods_type_id' => $ctxA['goodsType']->id,
            'package_type_id' => $ctxA['packageType']->id,
            'actual_weight' => '1500.000',
            'charged_weight' => '1500.000',
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => '9500',
        ]],
    ])->assertRedirect();

    $lrA = LorryReceipt::query()->where('company_id', $ctxA['company']->id)->firstOrFail();

    $ctxB = tripWorkspace();
    ownFleetHttpAs($ctxB['member'], $ctxB);
    $this->get(route('branch.lorry-receipts.show', [$lrA]))->assertNotFound();
    ownFleetHttpAs($ctxB['member'], $ctxB);
    $this->get(route('branch.lorry-receipts.edit', [$lrA]))->assertNotFound();
    ownFleetHttpAs($ctxB['member'], $ctxB);
    $this->patch(route('branch.lorry-receipts.update', [$lrA]), ['trip_type' => 'one_way'])->assertNotFound();
});

function roundTripSecondCustomer(array $ctx, string $name = 'Return Leg Customer', string $pan = 'AACCR2001R'): Party
{
    tripActivate($ctx['company'], $ctx['branch']);

    return app(PartyService::class)->create(
        actor: $ctx['member'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => $name,
            'contact_number' => '9800050001',
            'state' => 'MH',
            'city' => 'Nashik',
            'pan' => $pan,
            'is_gst_applicable' => true,
        ],
        roles: [['role' => PartyRoleType::Customer->value, 'attributes' => []]],
        remark: 'Round Trip return leg billing customer',
    );
}

/**
 * @return array<string, mixed>
 */
function roundTripCustomerPayload(
    array $ctx,
    Party $outwardCustomer,
    ?string $returnCustomerId,
    bool $returnLoaded = true,
    string $returnFreight = '8500',
): array {
    $returnLeg = $returnLoaded
        ? [
            'from_station_id' => $ctx['toStation']->id,
            'to_station_id' => $ctx['fromStation']->id,
            'billing_customer_party_id' => $returnCustomerId,
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Return cement',
            'actual_weight' => '3000.000',
            'charged_weight' => '3000.000',
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'rate_semantics' => FreightRateSemantics::WeightMt->value,
            'freight_rate' => $returnFreight,
            'distance_km' => '210',
            'is_empty_leg' => false,
        ]
        : [
            'from_station_id' => $ctx['toStation']->id,
            'to_station_id' => $ctx['fromStation']->id,
            'distance_km' => '210',
            'is_empty_leg' => true,
        ];

    return [
        'form_mode' => 'truck',
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'billing_customer_party_id' => $outwardCustomer->id,
        'lr_date' => tripCompanyToday($ctx),
        'trip_type' => 'round_trip',
        'additional_charges' => [['description' => 'Loading', 'amount' => '500']],
        'route_legs' => [
            [
                'from_station_id' => $ctx['fromStation']->id,
                'to_station_id' => $ctx['toStation']->id,
                'goods_type_id' => $ctx['goodsType']->id,
                'package_type_id' => $ctx['packageType']->id,
                'goods_description' => 'Outward coils',
                'actual_weight' => '4000.000',
                'charged_weight' => '4000.000',
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'rate_semantics' => FreightRateSemantics::WeightMt->value,
                'freight_rate' => '10000',
                'distance_km' => '200',
                'is_empty_leg' => false,
            ],
            $returnLeg,
        ],
    ];
}

/**
 * @return Collection<int, LorryReceipt>
 */
function roundTripActiveBilties(Trip $trip): Collection
{
    return LorryReceipt::query()
        ->where('trip_id', $trip->id)
        ->whereNull('deleted_at')
        ->orderBy('trip_sequence_no')
        ->get();
}

function roundTripCompanyTrip(array $ctx): Trip
{
    return Trip::query()->where('company_id', $ctx['company']->id)->whereNull('deleted_at')->firstOrFail();
}

test('round trip loaded return leg bills its own customer on a sibling bilty of the same trip', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $outward = tripCreateBillingCustomer($ctx, 'AACCP1101A');
    $returnCustomer = roundTripSecondCustomer($ctx);

    ownFleetHttpAs($ctx['member'], $ctx);
    $this->post(route('branch.lorry-receipts.store'), roundTripCustomerPayload($ctx, $outward, $returnCustomer->id))
        ->assertRedirect();

    $trip = roundTripCompanyTrip($ctx);
    $bilties = roundTripActiveBilties($trip);
    $lead = $bilties[0];
    $returnBilty = $bilties[1];
    $legs = TripRouteLeg::query()->where('trip_id', $trip->id)->whereNull('deleted_at')->orderBy('sequence_no')->get();

    expect($bilties)->toHaveCount(2)
        ->and($trip->lorry_receipt_id)->toBe($lead->id)
        ->and($lead->trip_sequence_no)->toBe(1)
        ->and($returnBilty->trip_sequence_no)->toBe(2)
        ->and($lead->billing_customer_party_id)->toBe($outward->id)
        ->and($returnBilty->billing_customer_party_id)->toBe($returnCustomer->id)
        ->and($lead->billing_scope)->toBe('whole_lr')
        ->and($returnBilty->billing_scope)->toBe('whole_lr')
        ->and($lead->freight_total)->toBe('10000.00')
        ->and($returnBilty->freight_total)->toBe('8500.00')
        ->and($lead->additional_charges_total)->toBe('500.00')
        ->and($returnBilty->additional_charges_total)->toBe('0.00')
        ->and($lead->goodsRows()->count())->toBe(1)
        ->and($returnBilty->goodsRows()->count())->toBe(1)
        ->and($trip->expected_distance)->toBe('410.0')
        ->and($legs[0]->lorry_receipt_id)->toBe($lead->id)
        ->and($legs[1]->lorry_receipt_id)->toBe($returnBilty->id)
        ->and($legs[1]->billing_customer_party_id)->toBe($returnCustomer->id);

    ownFleetHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.lorry-receipts.show', [$lead]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('linkedTrip.route_legs.0.billing_customer_name', 'Invoice Customer')
            ->where('linkedTrip.route_legs.1.billing_customer_name', 'Return Leg Customer')
            ->where('linkedTrip.route_legs.1.lr_number', $returnBilty->lr_number));
});

test('round trip return leg defaults to the outward customer and emptying it removes the sibling bilty', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $outward = tripCreateBillingCustomer($ctx, 'AACCP1102B');

    ownFleetHttpAs($ctx['member'], $ctx);
    $this->post(route('branch.lorry-receipts.store'), roundTripCustomerPayload($ctx, $outward, null))->assertRedirect();

    $trip = roundTripCompanyTrip($ctx);
    $bilties = roundTripActiveBilties($trip);
    $lead = $bilties[0];
    $legs = TripRouteLeg::query()->where('trip_id', $trip->id)->whereNull('deleted_at')->orderBy('sequence_no')->get();
    expect($bilties)->toHaveCount(2)
        ->and($bilties[1]->billing_customer_party_id)->toBe($outward->id)
        ->and($legs[1]->billing_customer_party_id)->toBeNull();

    ownFleetHttpAs($ctx['member'], $ctx);
    $this->patch(route('branch.lorry-receipts.update', [$lead]), roundTripCustomerPayload($ctx, $outward, null, returnLoaded: false))
        ->assertRedirect();

    $legs = TripRouteLeg::query()->where('trip_id', $trip->id)->whereNull('deleted_at')->orderBy('sequence_no')->get();
    expect(roundTripActiveBilties($trip)->modelKeys())->toBe([$lead->id])
        ->and($lead->fresh()->freight_total)->toBe('10000.00')
        ->and($legs[1]->is_empty_leg)->toBeTrue()
        ->and($legs[1]->lorry_receipt_id)->toBeNull();
});

test('editing a round trip reuses the lead bilty, creates the return sibling once, and never duplicates it', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $outward = tripCreateBillingCustomer($ctx, 'AACCP1103C');
    $returnCustomer = roundTripSecondCustomer($ctx);

    ownFleetHttpAs($ctx['member'], $ctx);
    $this->post(route('branch.lorry-receipts.store'), roundTripCustomerPayload($ctx, $outward, null))->assertRedirect();
    $trip = roundTripCompanyTrip($ctx);
    $lead = roundTripActiveBilties($trip)->first();

    foreach (range(1, 2) as $attempt) {
        ownFleetHttpAs($ctx['member'], $ctx);
        $this->patch(
            route('branch.lorry-receipts.update', [$lead]),
            roundTripCustomerPayload($ctx, $outward, $returnCustomer->id, returnFreight: '9000'),
        )->assertRedirect();
    }

    $bilties = roundTripActiveBilties($trip);
    $legs = TripRouteLeg::query()->where('trip_id', $trip->id)->whereNull('deleted_at')->orderBy('sequence_no')->get();
    expect($bilties)->toHaveCount(2)
        ->and($bilties[0]->id)->toBe($lead->id)
        ->and($bilties[0]->freight_total)->toBe('10000.00')
        ->and($bilties[1]->freight_total)->toBe('9000.00')
        ->and($bilties[1]->billing_customer_party_id)->toBe($returnCustomer->id)
        ->and($legs[1]->billing_customer_party_id)->toBe($returnCustomer->id)
        ->and(LorryReceipt::withTrashed()->where('company_id', $ctx['company']->id)->whereNull('deleted_at')->count())->toBe(2);

    ownFleetHttpAs($ctx['member'], $ctx);
    $this->patch(route('branch.lorry-receipts.update', [$lead]), roundTripCustomerPayload($ctx, $outward, null, returnLoaded: false))
        ->assertRedirect();
    ownFleetHttpAs($ctx['member'], $ctx);
    $this->patch(route('branch.lorry-receipts.update', [$lead]), roundTripCustomerPayload($ctx, $outward, $returnCustomer->id))
        ->assertRedirect();

    $reloaded = roundTripActiveBilties($trip);
    expect($reloaded)->toHaveCount(2)
        ->and($reloaded[0]->id)->toBe($lead->id)
        ->and(TripRouteLeg::query()->where('trip_id', $trip->id)->whereNull('deleted_at')->where('is_return_leg', true)->value('lorry_receipt_id'))
        ->toBe($reloaded[1]->id);
});

test('round trip segment customer must be an active customer of the company and the route must close the loop', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $outward = tripCreateBillingCustomer($ctx, 'AACCP1104D');
    $nonCustomer = app(PartyService::class)->create(
        actor: $ctx['member'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Transporter Not Customer',
            'contact_number' => '9800050002',
            'state' => 'MH',
            'city' => 'Pune',
            'pan' => 'AABCT1104D',
            'is_gst_applicable' => false,
        ],
        roles: [[
            'role' => PartyRoleType::Transporter->value,
            'attributes' => [
                'pan' => 'AABCT1104D',
                'pan_status' => 'active',
                'declaration' => true,
                'goods_vehicles_count' => 1,
            ],
        ]],
        remark: 'Non-customer party',
    );
    $other = tripWorkspace();
    $foreignCustomer = tripCreateBillingCustomer($other, 'AACCP1199Z');

    foreach ([$foreignCustomer->id, $nonCustomer->id] as $invalidCustomerId) {
        ownFleetHttpAs($ctx['member'], $ctx);
        $this->post(route('branch.lorry-receipts.store'), roundTripCustomerPayload($ctx, $outward, $invalidCustomerId))
            ->assertSessionHasErrors('route_legs.1.billing_customer_party_id');
    }

    $openLoop = roundTripCustomerPayload($ctx, $outward, null);
    $openLoop['route_legs'][1]['to_station_id'] = ownFleetMidStation($ctx, 'Elsewhere')->id;
    ownFleetHttpAs($ctx['member'], $ctx);
    $this->post(route('branch.lorry-receipts.store'), $openLoop)
        ->assertSessionHasErrors('route_legs.1.to_station_id');

    expect(LorryReceipt::query()->where('company_id', $ctx['company']->id)->count())->toBe(0)
        ->and(Trip::query()->where('company_id', $ctx['company']->id)->count())->toBe(0);
});

test('round trip legs and the return customer are locked once the trip is dispatched', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $outward = tripCreateBillingCustomer($ctx, 'AACCP1105E');
    $returnCustomer = roundTripSecondCustomer($ctx);

    ownFleetHttpAs($ctx['member'], $ctx);
    $this->post(route('branch.lorry-receipts.store'), roundTripCustomerPayload($ctx, $outward, $returnCustomer->id))->assertRedirect();
    $trip = roundTripCompanyTrip($ctx);
    $lead = roundTripActiveBilties($trip)->first();

    tripActivate($ctx['company'], $ctx['branch']);
    app(LorryReceiptOperationalStatusService::class)->changeStatus($lead, $ctx['member'], [
        'status' => LrStatus::InProgress->value,
        'starting_odometer' => '1000',
    ]);

    ownFleetHttpAs($ctx['member'], $ctx);
    $this->patch(route('branch.lorry-receipts.update', [$lead]), roundTripCustomerPayload($ctx, $outward, $outward->id, returnFreight: '1'))
        ->assertSessionHasErrors('route_legs');

    $lead->refresh();
    $returnLeg = TripRouteLeg::query()->where('trip_id', $trip->id)->where('is_return_leg', true)->firstOrFail();
    expect($lead->status)->toBe(LrStatus::InProgress)
        ->and($returnLeg->billing_customer_party_id)->toBe($returnCustomer->id)
        ->and($returnLeg->freight_amount)->toBe('8500.00');
});

test('no-freight viewers see each leg customer but no leg or sibling freight', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $outward = tripCreateBillingCustomer($ctx, 'AACCP1106F');
    $returnCustomer = roundTripSecondCustomer($ctx);

    ownFleetHttpAs($ctx['member'], $ctx);
    $this->post(route('branch.lorry-receipts.store'), roundTripCustomerPayload($ctx, $outward, $returnCustomer->id))->assertRedirect();
    $lead = roundTripActiveBilties(roundTripCompanyTrip($ctx))->first();

    $viewer = ownFleetNoFreightViewer($ctx);
    ownFleetHttpAs($viewer, $ctx);
    $this->get(route('branch.lorry-receipts.show', [$lead]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('lorryReceipt.freight_total', null)
            ->where('linkedTrip.route_legs.0.freight_amount', null)
            ->where('linkedTrip.route_legs.1.freight_amount', null)
            ->where('linkedTrip.route_legs.1.billing_customer_name', 'Return Leg Customer'));
});

test('each customer invoices only its own delivered round trip leg from the unified ftl invoice', function () {
    $ctx = tripWorkspace([SubscriptionModule::Broker->value, SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    brokerGrantInvoicePermissions();
    $outward = tripCreateBillingCustomer($ctx, 'AACCP1107G');
    $returnCustomer = roundTripSecondCustomer($ctx);

    ownFleetHttpAs($ctx['member'], $ctx);
    $this->post(route('branch.lorry-receipts.store'), roundTripCustomerPayload($ctx, $outward, $returnCustomer->id))->assertRedirect();
    $trip = roundTripCompanyTrip($ctx);
    $bilties = roundTripActiveBilties($trip);
    $lead = $bilties[0];
    $returnBilty = $bilties[1];
    $legs = TripRouteLeg::query()->where('trip_id', $trip->id)->whereNull('deleted_at')->orderBy('sequence_no')->get();

    tripActivate($ctx['company'], $ctx['branch']);
    $status = app(LorryReceiptOperationalStatusService::class);
    foreach ([$lead, $returnBilty] as $bilty) {
        $status->changeStatus($bilty->fresh(), $ctx['member'], ['status' => LrStatus::InProgress->value, 'starting_odometer' => '1000']);
        $status->changeStatus($bilty->fresh(), $ctx['member'], ['status' => LrStatus::Delivered->value, 'ending_odometer' => '1420']);
    }
    // Sibling Round Trip Bilties invoice as whole_lr receipts once their Trip is completed.
    $trip->forceFill(['status' => TripStatus::Completed->value])->save();

    $ftl = app(FtlInvoiceService::class);
    expect($ftl->eligibleReceipts($ctx['member'], $ctx['company'], $ctx['branch'], $outward)->modelKeys())->toBe([$lead->id])
        ->and($ftl->eligibleReceipts($ctx['member'], $ctx['company'], $ctx['branch'], $returnCustomer)->modelKeys())->toBe([$returnBilty->id]);

    $invoiceFor = function (Party $customer, LorryReceipt $bilty) use ($ctx, $ftl): BrokerInvoice {
        $suggested = $ftl->suggestedInvoiceNumber($ctx['company']);

        return $ftl->create($ctx['member'], $ctx['company'], $ctx['branch'], [
            'billing_customer_party_id' => $customer->id,
            'lorry_receipt_ids' => [$bilty->id],
            'invoice_date' => tripCompanyToday($ctx),
            'due_date' => null,
            'invoice_number' => $suggested,
            'suggested_invoice_number' => $suggested,
            'remark' => null,
        ]);
    };

    expect(fn () => $invoiceFor($outward, $returnBilty))->toThrow(FtlInvoiceConflictException::class);

    $outwardInvoice = $invoiceFor($outward, $lead);
    expect($lead->fresh()->status)->toBe(LrStatus::Invoiced);

    $returnInvoice = $invoiceFor($returnCustomer, $returnBilty);

    expect($outwardInvoice->lines()->pluck('lorry_receipt_id')->all())->toBe([$lead->id])
        ->and($outwardInvoice->lines()->value('freight_amount'))->toBe('10000.00')
        ->and($returnInvoice->billing_customer_party_id)->toBe($returnCustomer->id)
        ->and($returnInvoice->lines()->pluck('lorry_receipt_id')->all())->toBe([$returnBilty->id])
        ->and($returnInvoice->lines()->value('freight_amount'))->toBe('8500.00')
        // Lead freight 10000 + lead charges 500 + return freight 8500.
        ->and(bcadd((string) $outwardInvoice->taxable_total, (string) $returnInvoice->taxable_total, 2))->toBe('19000.00')
        ->and($returnBilty->fresh()->status)->toBe(LrStatus::Invoiced);
});

test('one way with intermediate stops keeps a single bilty and open route', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $customer = tripCreateBillingCustomer($ctx, 'AACCP1201A');
    $mid = ownFleetMidStation($ctx, 'One Way Mid');

    ownFleetHttpAs($ctx['member'], $ctx);
    $response = $this->post(route('branch.lorry-receipts.store'), [
        'form_mode' => 'truck',
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'billing_customer_party_id' => $customer->id,
        'lr_date' => tripCompanyToday($ctx),
        'trip_type' => 'one_way',
        'expected_end_at' => now()->addDays(2)->toDateString(),
        'route_legs' => [
            [
                'from_station_id' => $ctx['fromStation']->id,
                'to_station_id' => $mid->id,
                'goods_type_id' => $ctx['goodsType']->id,
                'package_type_id' => $ctx['packageType']->id,
                'goods_description' => 'Leg 1 cargo',
                'actual_weight' => '2000.000',
                'charged_weight' => '2000.000',
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'rate_semantics' => FreightRateSemantics::WeightMt->value,
                'freight_rate' => '4000',
                'distance_km' => '100',
                'is_empty_leg' => false,
            ],
            [
                'from_station_id' => $mid->id,
                'to_station_id' => $ctx['toStation']->id,
                'goods_type_id' => $ctx['goodsType']->id,
                'package_type_id' => $ctx['packageType']->id,
                'goods_description' => 'Leg 2 cargo',
                'actual_weight' => '1500.000',
                'charged_weight' => '1500.000',
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'rate_semantics' => FreightRateSemantics::WeightMt->value,
                'freight_rate' => '3500',
                'distance_km' => '120',
                'is_empty_leg' => false,
            ],
        ],
    ]);
    if ($response->exception !== null) {
        throw $response->exception;
    }
    $response->assertRedirect()->assertSessionHasNoErrors();

    $trip = Trip::query()->where('company_id', $ctx['company']->id)->whereNull('deleted_at')->firstOrFail();
    $bilties = LorryReceipt::query()->where('trip_id', $trip->id)->whereNull('deleted_at')->get();
    $legs = TripRouteLeg::query()->where('trip_id', $trip->id)->whereNull('deleted_at')->orderBy('sequence_no')->get();

    expect($bilties)->toHaveCount(1)
        ->and($trip->trip_type)->toBe('one_way')
        ->and($bilties[0]->from_station_id)->toBe($ctx['fromStation']->id)
        ->and($bilties[0]->to_station_id)->toBe($ctx['toStation']->id)
        ->and($bilties[0]->freight_total)->toBe('7500.00')
        ->and($bilties[0]->goodsRows()->count())->toBe(2)
        ->and($legs)->toHaveCount(2)
        ->and($legs->every(fn (TripRouteLeg $leg): bool => $leg->lorry_receipt_id === $bilties[0]->id))->toBeTrue()
        ->and($legs->last()->to_station_id)->not->toBe($legs->first()->from_station_id);
});

test('round trip with three loaded segments creates three sibling bilties and per-segment customers', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $outward = tripCreateBillingCustomer($ctx, 'AACCP1202B');
    $midCustomer = roundTripSecondCustomer($ctx, 'Mid Segment Customer', 'AACCM1202M');
    $returnCustomer = roundTripSecondCustomer($ctx, 'Return Segment Customer', 'AACCR1202R');
    $mid = ownFleetMidStation($ctx, 'RT Mid Hub');

    ownFleetHttpAs($ctx['member'], $ctx);
    $this->post(route('branch.lorry-receipts.store'), [
        'form_mode' => 'truck',
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'billing_customer_party_id' => $outward->id,
        'lr_date' => tripCompanyToday($ctx),
        'trip_type' => 'round_trip',
        'expected_end_at' => now()->addDay()->toDateString(),
        'additional_charges' => [['description' => 'Loading', 'amount' => '250']],
        'route_legs' => [
            [
                'from_station_id' => $ctx['fromStation']->id,
                'to_station_id' => $mid->id,
                'billing_customer_party_id' => $outward->id,
                'goods_type_id' => $ctx['goodsType']->id,
                'package_type_id' => $ctx['packageType']->id,
                'goods_description' => 'Segment 1',
                'actual_weight' => '2000.000',
                'charged_weight' => '2000.000',
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'rate_semantics' => FreightRateSemantics::WeightMt->value,
                'freight_rate' => '5000',
                'distance_km' => '80',
                'is_empty_leg' => false,
            ],
            [
                'from_station_id' => $mid->id,
                'to_station_id' => $ctx['toStation']->id,
                'billing_customer_party_id' => $midCustomer->id,
                'goods_type_id' => $ctx['goodsType']->id,
                'package_type_id' => $ctx['packageType']->id,
                'goods_description' => 'Segment 2',
                'actual_weight' => '1800.000',
                'charged_weight' => '1800.000',
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'rate_semantics' => FreightRateSemantics::WeightMt->value,
                'freight_rate' => '4500',
                'distance_km' => '90',
                'is_empty_leg' => false,
            ],
            [
                'from_station_id' => $ctx['toStation']->id,
                'to_station_id' => $ctx['fromStation']->id,
                'billing_customer_party_id' => $returnCustomer->id,
                'goods_type_id' => $ctx['goodsType']->id,
                'package_type_id' => $ctx['packageType']->id,
                'goods_description' => 'Segment 3 return',
                'actual_weight' => '1600.000',
                'charged_weight' => '1600.000',
                'freight_rate_type' => FreightRateType::FixedAmount->value,
                'rate_semantics' => FreightRateSemantics::WeightMt->value,
                'freight_rate' => '4000',
                'distance_km' => '170',
                'is_empty_leg' => false,
            ],
        ],
    ])->assertRedirect();

    $trip = roundTripCompanyTrip($ctx);
    $bilties = roundTripActiveBilties($trip);
    $legs = TripRouteLeg::query()->where('trip_id', $trip->id)->whereNull('deleted_at')->orderBy('sequence_no')->get();

    expect($bilties)->toHaveCount(3)
        ->and($bilties[0]->additional_charges_total)->toBe('250.00')
        ->and($bilties->pluck('billing_customer_party_id')->all())->toBe([
            $outward->id,
            $midCustomer->id,
            $returnCustomer->id,
        ])
        ->and($legs)->toHaveCount(3)
        ->and($legs->pluck('billing_customer_party_id')->all())->toBe([
            $outward->id,
            $midCustomer->id,
            $returnCustomer->id,
        ])
        ->and($legs[0]->lorry_receipt_id)->toBe($bilties[0]->id)
        ->and($legs[1]->lorry_receipt_id)->toBe($bilties[1]->id)
        ->and($legs[2]->lorry_receipt_id)->toBe($bilties[2]->id)
        ->and($legs->last()->to_station_id)->toBe($legs->first()->from_station_id);
});

test('the route leg bilty backfill keeps historical round trips on their single customer', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $outward = tripCreateBillingCustomer($ctx, 'AACCP1108H');

    $historical = roundTripCustomerPayload($ctx, $outward, null, returnLoaded: false);
    ownFleetHttpAs($ctx['member'], $ctx);
    $this->post(route('branch.lorry-receipts.store'), $historical)->assertRedirect();
    $trip = roundTripCompanyTrip($ctx);

    // Pre-decision Round Trips kept every loaded leg on the single primary Bilty.
    TripRouteLeg::query()->where('trip_id', $trip->id)->update(['lorry_receipt_id' => null]);
    TripRouteLeg::query()->where('trip_id', $trip->id)->where('sequence_no', 2)->update(['is_empty_leg' => false]);
    TripRouteLeg::query()->create([
        'company_id' => $trip->company_id,
        'trip_id' => $trip->id,
        'sequence_no' => 3,
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['fromStation']->id,
        'is_return_leg' => false,
        'is_empty_leg' => true,
    ]);

    $migration = require database_path('migrations/2026_12_01_120000_link_round_trip_route_legs_to_bilties.php');
    $migration->down();
    $migration->up();

    $legs = TripRouteLeg::query()->where('trip_id', $trip->id)->orderBy('sequence_no')->get();
    expect($legs[0]->lorry_receipt_id)->toBe($trip->lorry_receipt_id)
        ->and($legs[1]->lorry_receipt_id)->toBe($trip->lorry_receipt_id)
        ->and($legs[2]->lorry_receipt_id)->toBeNull()
        ->and(LorryReceipt::query()->find($trip->lorry_receipt_id)?->billing_customer_party_id)->toBe($outward->id);
});

test('ownfleet bilty create and edit persist optional client invoice number without affecting freight', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $customer = tripCreateBillingCustomer($ctx, 'AACCP1001H');

    ownFleetHttpAs($ctx['member'], $ctx);
    $this->post(route('branch.lorry-receipts.store'), [
        'form_mode' => 'truck',
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'billing_customer_party_id' => $customer->id,
        'lr_date' => tripCompanyToday($ctx),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'trip_type' => 'one_way',
        'client_invoice_number' => 'OF-CINV-1001',
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Invoice number cargo',
            'package_count' => 5,
            'actual_weight' => '2000.000',
            'charged_weight' => '2000.000',
            'freight_rate_type' => FreightRateType::PerChargedWeight->value,
            'rate_semantics' => FreightRateSemantics::WeightMt->value,
            'freight_rate' => '2500.00',
            'goods_value' => '50000.00',
        ]],
    ])->assertRedirect();

    $lr = LorryReceipt::query()
        ->where('company_id', $ctx['company']->id)
        ->latest('created_at')
        ->firstOrFail();

    expect($lr->workflow_context)->toBe(LrWorkflowContext::OwnFleet)
        ->and($lr->client_invoice_number)->toBe('OF-CINV-1001')
        ->and($lr->freight_total)->toBe('5000.00');

    ownFleetHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.lorry-receipts.show', [$lr]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('lorryReceipt.client_invoice_number', 'OF-CINV-1001')
            ->where('lorryReceipt.billing_customer_name', $customer->name));

    ownFleetHttpAs($ctx['member'], $ctx);
    $this->patch(route('branch.lorry-receipts.update', [$lr]), [
        'form_mode' => 'truck',
        'vehicle_id' => $ctx['vehicle']->id,
        'driver_party_id' => $ctx['primaryDriver']->id,
        'billing_customer_party_id' => $customer->id,
        'lr_date' => tripCompanyToday($ctx),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'trip_type' => 'one_way',
        'client_invoice_number' => 'OF-CINV-1001-UPD',
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Invoice number cargo',
            'package_count' => 5,
            'actual_weight' => '2000.000',
            'charged_weight' => '2000.000',
            'freight_rate_type' => FreightRateType::PerChargedWeight->value,
            'rate_semantics' => FreightRateSemantics::WeightMt->value,
            'freight_rate' => '2500.00',
        ]],
    ])->assertRedirect();

    $lr->refresh();
    expect($lr->client_invoice_number)->toBe('OF-CINV-1001-UPD')
        ->and($lr->freight_total)->toBe('5000.00');
});
