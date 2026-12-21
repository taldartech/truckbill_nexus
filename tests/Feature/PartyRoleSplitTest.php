<?php

use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Broker\Enums\VoucherPaymentType;
use App\Domains\Broker\LorryHire\LorryHireService;
use App\Domains\Broker\Voucher\TransporterBookBalanceService;
use App\Domains\Broker\Voucher\TransporterVoucherService;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Master\Vehicle\VehicleService;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\Party;
use App\Models\PartyRole;
use App\Models\Station;
use App\Models\StationDefaultTransporter;
use App\Models\Vehicle;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../Support/RbacPersonaHelpers.php';

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function () {
    TenantContextHolder::clear();
});

/**
 * @param  list<string>  $roles
 */
function splitPartyWithRoles(array $ctx, string $name, array $roles, string $pan): Party
{
    $attributes = ['pan' => $pan, 'pan_status' => 'active', 'declaration' => true, 'goods_vehicles_count' => 2];

    return app(PartyService::class)->create($ctx['owner'], $ctx['company'], null, [
        'name' => $name,
        'contact_number' => '98'.str_pad((string) abs(crc32($name)), 8, '0'),
        'pan' => $pan,
        'state' => 'MH',
        'city' => 'Pune',
        'is_gst_applicable' => false,
    ], array_map(fn (string $role): array => ['role' => $role, 'attributes' => $attributes], $roles), 'Create');
}

test('party options expose Truck Owner and Transporter as independent selector populations', function () {
    $ctx = tripWorkspace([SubscriptionModule::Broker->value]);
    tripActivate($ctx['company'], $ctx['branch']);

    splitPartyWithRoles($ctx, 'Only Owner Alpha', [PartyRoleType::TruckOwner->value], 'AABCO1111A');
    splitPartyWithRoles($ctx, 'Only Agency Beta', [PartyRoleType::Transporter->value], 'AABCT2222B');
    splitPartyWithRoles($ctx, 'Both Roles Gamma', [PartyRoleType::TruckOwner->value, PartyRoleType::Transporter->value], 'AABCG3333C');

    rbacHttpAs($ctx['owner'], $ctx);

    $ownerNames = collect($this->getJson(route('branch.parties.options', ['role' => PartyRoleType::TruckOwner->value, 'limit' => 50]))
        ->assertOk()
        ->json('data'))->pluck('name')->sort()->values()->all();
    rbacHttpAs($ctx['owner'], $ctx);
    $agencyNames = collect($this->getJson(route('branch.parties.options', ['role' => PartyRoleType::Transporter->value, 'limit' => 50]))
        ->assertOk()
        ->json('data'))->pluck('name')->sort()->values()->all();

    expect($ownerNames)->toBe(['Both Roles Gamma', 'Only Owner Alpha'])
        ->and($agencyNames)->toBe(['Both Roles Gamma', 'Only Agency Beta']);
});

test('a party holding both payee roles keeps identical TDS attributes on each role', function () {
    $ctx = tripWorkspace([SubscriptionModule::Broker->value]);
    tripActivate($ctx['company'], $ctx['branch']);

    $party = splitPartyWithRoles($ctx, 'Dual Role Party', [PartyRoleType::TruckOwner->value, PartyRoleType::Transporter->value], 'AABCD4444D');

    $roles = PartyRole::query()->where('party_id', $party->id)->orderBy('role')->get();

    expect($roles)->toHaveCount(2)
        ->and($roles[0]->role_attributes['pan'])->toBe($roles[1]->role_attributes['pan'])
        ->and($roles[0]->role_attributes['declaration'])->toBe($roles[1]->role_attributes['declaration']);
});

test('a Truck Owner role requires a PAN like a Transporter role', function () {
    $ctx = tripWorkspace([SubscriptionModule::Broker->value]);
    tripActivate($ctx['company'], $ctx['branch']);

    expect(fn () => app(PartyService::class)->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'No Pan Owner',
        'contact_number' => '9812345678',
        'state' => 'MH',
        'city' => 'Pune',
        'is_gst_applicable' => false,
    ], [['role' => PartyRoleType::TruckOwner->value, 'attributes' => ['pan_status' => 'active', 'declaration' => true]]], 'Create'))
        ->toThrow(ValidationException::class);
});

test('vehicle master accepts only Truck Owner parties as owners', function () {
    $ctx = tripWorkspace([SubscriptionModule::Broker->value]);
    tripActivate($ctx['company'], $ctx['branch']);

    $agencyOnly = splitPartyWithRoles($ctx, 'Agency Cannot Own', [PartyRoleType::Transporter->value], 'AABCA5555E');
    $owner = splitPartyWithRoles($ctx, 'Real Truck Owner', [PartyRoleType::TruckOwner->value], 'AABCR6666F');

    $create = fn (Party $party, string $registration) => app(VehicleService::class)->create(
        $ctx['owner'],
        $ctx['company'],
        null,
        [
            'registration_number' => $registration,
            'ownership' => VehicleOwnership::Market->value,
            'owner_party_id' => $party->id,
            'is_active' => true,
        ],
        'Create',
    );

    expect(fn () => $create($agencyOnly, validVehicleRegistration('agy')))->toThrow(ValidationException::class)
        ->and($create($owner, validVehicleRegistration('own'))->owner_party_id)->toBe($owner->id);
});

test('forward migration classifies roles from recorded evidence only and reports the rest', function () {
    $ctx = tripWorkspace();

    $ownerEvidence = Party::factory()->create(['company_id' => $ctx['company']->id, 'branch_id' => null]);
    $bothEvidence = Party::factory()->create(['company_id' => $ctx['company']->id, 'branch_id' => null]);
    $agencyEvidence = Party::factory()->create(['company_id' => $ctx['company']->id, 'branch_id' => null]);
    $noEvidence = Party::factory()->create(['company_id' => $ctx['company']->id, 'branch_id' => null]);

    foreach ([$ownerEvidence, $bothEvidence, $agencyEvidence, $noEvidence] as $party) {
        PartyRole::factory()->create([
            'party_id' => $party->id,
            'company_id' => $party->company_id,
            'role' => 'transporter',
            'role_attributes' => ['pan' => 'AABCP1234P', 'pan_status' => 'active', 'declaration' => true],
        ]);
    }

    Vehicle::factory()->market()->create(['company_id' => $ctx['company']->id, 'owner_party_id' => $ownerEvidence->id]);
    Vehicle::factory()->market()->create(['company_id' => $ctx['company']->id, 'owner_party_id' => $bothEvidence->id]);

    $station = Station::factory()->create();
    foreach ([$bothEvidence, $agencyEvidence] as $party) {
        StationDefaultTransporter::factory()->create([
            'station_id' => $station->id,
            'company_id' => $ctx['company']->id,
            'default_transporter_party_id' => $party->id,
        ]);
    }

    /** @var Migration $migration */
    $migration = require database_path('migrations/2026_11_30_100000_split_truck_owner_and_transporter_party_roles.php');
    $migration->up();

    $rolesOf = fn (Party $party): array => PartyRole::query()->where('party_id', $party->id)->orderBy('role')->pluck('role')
        ->map(fn ($role) => $role instanceof BackedEnum ? $role->value : (string) $role)->all();

    expect($rolesOf($ownerEvidence))->toBe(['truck_owner'])
        ->and($rolesOf($bothEvidence))->toBe(['transporter', 'truck_owner'])
        ->and($rolesOf($agencyEvidence))->toBe(['transporter'])
        ->and($rolesOf($noEvidence))->toBe(['transporter']);

    $copied = PartyRole::query()->where('party_id', $bothEvidence->id)->where('role', 'truck_owner')->firstOrFail();
    expect($copied->role_attributes)->toEqual(['pan' => 'AABCP1234P', 'pan_status' => 'active', 'declaration' => true]);

    $migration->up();
    expect($rolesOf($bothEvidence))->toBe(['transporter', 'truck_owner']);

    $migration->down();
    expect($rolesOf($ownerEvidence))->toBe(['transporter'])
        ->and($rolesOf($bothEvidence))->toBe(['transporter'])
        ->and($rolesOf($agencyEvidence))->toBe(['transporter'])
        ->and($rolesOf($noEvidence))->toBe(['transporter'])
        ->and(PartyRole::query()->where('party_id', $bothEvidence->id)->where('role', 'transporter')->firstOrFail()->role_attributes)
        ->toEqual(['pan' => 'AABCP1234P', 'pan_status' => 'active', 'declaration' => true])
        ->and(Vehicle::query()->where('owner_party_id', $ownerEvidence->id)->exists())->toBeTrue();
});

test('downstream Lorry Hire, TDS, Book Balance and Voucher work identically for Truck Owner and Transporter payees', function () {
    require_once __DIR__.'/../Support/BrokerLorryHireHelpers.php';
    (new TdsReferenceRulesSeeder)->run();

    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    brokerGrantLorryHirePermissions();
    brokerGrantVoucherPermissions();

    $ownerOnly = app(PartyService::class)->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Owner Only Payee',
        'contact_number' => '9811100011',
        'pan' => 'OWNER1234A',
        'state' => 'MH',
        'city' => 'Pune',
        'is_gst_applicable' => false,
        'bank_name' => 'HDFC',
        'bank_account_number' => '111122223333',
        'bank_ifsc' => 'HDFC0000123',
    ], [[
        'role' => PartyRoleType::TruckOwner->value,
        'attributes' => ['pan' => 'OWNER1234A', 'pan_status' => 'inactive', 'declaration' => false, 'goods_vehicles_count' => 2],
    ]], 'Owner only');

    $agencyOnly = app(PartyService::class)->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Agency Only Payee',
        'contact_number' => '9811100022',
        'pan' => 'AGNCY1234B',
        'state' => 'MH',
        'city' => 'Mumbai',
        'is_gst_applicable' => false,
        'bank_name' => 'ICICI',
        'bank_account_number' => '444455556666',
        'bank_ifsc' => 'ICIC0000123',
    ], [[
        'role' => PartyRoleType::Transporter->value,
        'attributes' => ['pan' => 'AGNCY1234B', 'pan_status' => 'inactive', 'declaration' => false, 'goods_vehicles_count' => 2],
    ]], 'Agency only');

    $vehicle = Vehicle::query()->create([
        'company_id' => $ctx['company']->id,
        'registration_number' => validVehicleRegistration('st1'),
        'is_active' => true,
        'ownership' => VehicleOwnership::Market->value,
        'owner_party_id' => $ownerOnly->id,
    ]);

    $consignor = app(PartyService::class)->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Stage1 Consignor', 'contact_number' => '9811100033', 'state' => 'MH', 'city' => 'Mumbai', 'is_gst_applicable' => false,
    ], [['role' => PartyRoleType::Customer->value]], 'c1');
    $consignee = app(PartyService::class)->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Stage1 Consignee', 'contact_number' => '9811100044', 'state' => 'MH', 'city' => 'Pune', 'is_gst_applicable' => false,
    ], [['role' => PartyRoleType::Customer->value]], 'c2');
    $customer = app(PartyService::class)->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Stage1 Customer', 'contact_number' => '9811100055', 'state' => 'MH', 'city' => 'Mumbai', 'is_gst_applicable' => false,
    ], [['role' => PartyRoleType::Customer->value]], 'c3');

    $lrOwner = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'workflow_context' => LrWorkflowContext::Broker->value,
        'vehicle_id' => $vehicle->id,
        'lr_date' => now()->toDateString(),
        'from_text' => 'Mumbai',
        'to_text' => 'Pune',
        'consignor_party_id' => $consignor->id,
        'consignee_party_id' => $consignee->id,
        'billing_customer_party_id' => $customer->id,
        'intended_payee_type' => 'owner',
        'intended_payee_party_id' => $ownerOnly->id,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Owner goods',
            'package_count' => 5,
            'actual_weight' => 100,
            'charged_weight' => 100,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 5000,
        ]],
    ]);

    $lrAgency = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'workflow_context' => LrWorkflowContext::Broker->value,
        'vehicle_id' => $vehicle->id,
        'lr_date' => now()->toDateString(),
        'from_text' => 'Mumbai',
        'to_text' => 'Pune',
        'consignor_party_id' => $consignor->id,
        'consignee_party_id' => $consignee->id,
        'billing_customer_party_id' => $customer->id,
        'intended_payee_type' => 'agency',
        'intended_payee_party_id' => $agencyOnly->id,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Agency goods',
            'package_count' => 5,
            'actual_weight' => 100,
            'charged_weight' => 100,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 5000,
        ]],
    ]);

    $hireService = app(LorryHireService::class);
    $hireOwner = $hireService->createFromLorryReceipt($lrOwner, $ctx['member'], [
        'goods_lines' => brokerGoodsPayloadFromLr($lrOwner, [['rate' => 4000]]),
    ]);
    $hireAgency = $hireService->createFromLorryReceipt($lrAgency, $ctx['member'], [
        'goods_lines' => brokerGoodsPayloadFromLr($lrAgency, [['rate' => 4000]]),
    ]);

    expect($hireOwner->transporter_party_id)->toBe($ownerOnly->id)
        ->and($hireAgency->transporter_party_id)->toBe($agencyOnly->id)
        ->and((float) $hireOwner->tds_percent)->toBe((float) $hireAgency->tds_percent)
        ->and((float) $hireOwner->tds_amount)->toBe((float) $hireAgency->tds_amount);

    $bookService = app(TransporterBookBalanceService::class);
    $bookService->recordTransaction($ctx['company'], $ctx['branch'], $ctx['member'], [
        'transporter_party_id' => $ownerOnly->id,
        'transaction_type' => 'advance',
        'payment_mode' => 'cash',
        'entry_date' => now()->toDateString(),
        'amount' => '500.00',
        'remark' => 'Owner opening advance',
    ]);
    $bookService->recordTransaction($ctx['company'], $ctx['branch'], $ctx['member'], [
        'transporter_party_id' => $agencyOnly->id,
        'transaction_type' => 'advance',
        'payment_mode' => 'cash',
        'entry_date' => now()->toDateString(),
        'amount' => '500.00',
        'remark' => 'Agency opening advance',
    ]);

    $voucherService = app(TransporterVoucherService::class);
    $v1 = $voucherService->createForLorryHire($hireOwner, $ctx['member'], [
        'amount' => '300.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::AdjustInAdvance->value,
    ]);
    $v2 = $voucherService->createForLorryHire($hireAgency, $ctx['member'], [
        'amount' => '300.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::AdjustInAdvance->value,
    ]);

    expect($v1->amount)->toBe('300.00')
        ->and($v2->amount)->toBe('300.00')
        ->and($bookService->availableBalance($ctx['company'], $ctx['branch'], $ownerOnly->id))->toBe('200.00')
        ->and($bookService->availableBalance($ctx['company'], $ctx['branch'], $agencyOnly->id))->toBe('200.00');
});
