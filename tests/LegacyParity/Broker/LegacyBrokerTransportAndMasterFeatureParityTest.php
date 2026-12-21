<?php

/**
 * Legacy parity coverage for Broker Transport & Driver Masters:
 * - legacy/truckbill_broker/tests/Feature/Drivers/DriverTest.php (LEG-BRO-00077 .. LEG-BRO-00082)
 * - legacy/truckbill_broker/tests/Feature/Transport/TransporterOwnerTest.php (LEG-BRO-00083 .. LEG-BRO-00102)
 * - legacy/truckbill_broker/tests/Feature/Transport/TruckTest.php (LEG-BRO-00103 .. LEG-BRO-00110)
 */

use App\Domains\Accounting\AccountingWorkspaceService;
use App\Domains\Auth\WebSessionService;
use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Broker\Enums\VoucherPaymentType;
use App\Domains\Broker\Enums\VoucherStatus;
use App\Domains\Broker\LorryHire\LorryHireService;
use App\Domains\Broker\Voucher\TransporterVoucherService;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Rbac\PermissionCodes;
use App\Models\AccountingPostingLink;
use App\Models\BankCashAccount;
use App\Models\City;
use App\Models\CustomerWebSession;
use App\Models\LorryHireRevision;
use App\Models\LorryHireTdsSnapshot;
use App\Models\LorryReceipt;
use App\Models\Party;
use App\Models\State;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Audit\AuditEntry;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/BrokerLorryHireHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
    tripGrant('customer.admin', PermissionCodes::PLATFORM_DELETE);
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
    TenantContextHolder::clear();
});

/**
 * @param  array<string, mixed>  $ctx
 */
function transportParityActAs(array $ctx, string|User $user = 'member'): User
{
    $actor = is_string($user) ? $ctx[$user] : $user;
    test()->withoutMiddleware(PreventRequestForgery::class);
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $actor->id)->delete();
    test()->actingAs($actor);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);

    return $actor;
}

/**
 * @return array{state_id: string, city_id: string}
 */
function transportParityGeo(): array
{
    $state = State::query()->firstOrCreate(
        ['code' => 'GJ'],
        [
            'id' => (string) Str::uuid(),
            'name' => 'Gujarat',
            'gst_code' => '24',
            'country_code' => 'IN',
            'is_active' => true,
        ],
    );

    $city = City::query()->firstOrCreate(
        ['state_id' => $state->id, 'name' => 'Ahmedabad'],
        [
            'id' => (string) Str::uuid(),
            'is_active' => true,
        ],
    );

    return ['state_id' => $state->id, 'city_id' => $city->id];
}

/**
 * Create a Broker LR whose intended payee is explicitly set to the given Transporter Party.
 *
 * @param  array<string, mixed>  $ctx
 */
function transportParityBrokerLrForPayee(array $ctx, Party $transporter): LorryReceipt
{
    ensureTruckOwnerRole($transporter);

    $vehicle = Vehicle::query()->create([
        'company_id' => $ctx['company']->id,
        'registration_number' => validVehicleRegistration('trn'.(string) microtime(true)),
        'is_active' => true,
        'ownership' => VehicleOwnership::Market->value,
        'owner_party_id' => $transporter->id,
    ]);

    $consignor = app(PartyService::class)->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'TP Consignor '.Str::random(4),
        'contact_number' => '9800055002',
        'state' => 'MH',
        'city' => 'Mumbai',
        'is_gst_applicable' => false,
    ], [['role' => PartyRoleType::Customer->value]], 'Consignor');

    $consignee = app(PartyService::class)->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'TP Consignee '.Str::random(4),
        'contact_number' => '9800055003',
        'state' => 'MH',
        'city' => 'Pune',
        'is_gst_applicable' => false,
    ], [['role' => PartyRoleType::Customer->value]], 'Consignee');

    $customer = app(PartyService::class)->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'TP Customer '.Str::random(4),
        'contact_number' => '9800055010',
        'state' => 'MH',
        'city' => 'Mumbai',
        'is_gst_applicable' => false,
    ], [['role' => PartyRoleType::Customer->value]], 'Customer');

    return app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'workflow_context' => LrWorkflowContext::Broker->value,
        'vehicle_id' => $vehicle->id,
        'number_mode' => 'auto',
        'lr_date' => now()->toDateString(),
        'from_text' => 'Mumbai',
        'to_text' => 'Pune',
        'consignor_party_id' => $consignor->id,
        'consignee_party_id' => $consignee->id,
        'billing_customer_party_id' => $customer->id,
        'intended_payee_type' => 'owner',
        'intended_payee_party_id' => $transporter->id,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Broker cargo',
            'package_count' => 10,
            'actual_weight' => 100,
            'charged_weight' => 100,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 7500,
        ]],
    ]);
}

// ---------------------------------------------------------------------------
// DriverTest (LEG-BRO-00077 .. LEG-BRO-00082)
// ---------------------------------------------------------------------------

test('[LEG-BRO-00077] index returns drivers inertia view', function () {
    $ctx = brokerWorkspace();
    transportParityActAs($ctx, 'member');

    $this->get(route('branch.drivers.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('branch/masters/drivers/index'));
});

test('[LEG-BRO-00078] store creates driver party with company scope', function () {
    $ctx = brokerWorkspace();
    $geo = transportParityGeo();
    transportParityActAs($ctx, 'member');

    $this->post(route('branch.parties.store'), [
        'name' => 'John Driver',
        'contact_number' => '9876543210',
        'address' => '123 Street',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
        'return_to' => 'drivers',
        'roles' => [[
            'role' => PartyRoleType::Driver->value,
            'attributes' => [
                'driver_type' => 'temporary',
                'license_number' => 'LIC12345',
            ],
        ]],
    ])->assertRedirect();

    $driver = Party::query()
        ->where('company_id', $ctx['company']->id)
        ->where('name', 'John Driver')
        ->with('roles')
        ->first();

    expect($driver)->not->toBeNull()
        ->and($driver->contact_number)->toBe('9876543210')
        ->and($driver->address)->toBe('123 Street');

    $role = $driver->roles->firstWhere('role', PartyRoleType::Driver->value);
    expect($role)->not->toBeNull()
        ->and($role->role_attributes['license_number'] ?? null)->toBe('LIC12345');
});

test('[LEG-BRO-00079] [SUPERSEDED_APPROVED NX-01] duplicate mobile is permitted on driver parties under unified party rules', function () {
    $ctx = brokerWorkspace();
    $geo = transportParityGeo();
    app(PartyService::class)->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Existing Driver',
        'contact_number' => '9876543210',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
    ], [['role' => PartyRoleType::Driver->value, 'attributes' => ['driver_type' => 'temporary']]], 'Existing');

    transportParityActAs($ctx, 'member');

    // Nexus Rules.md §62 intentionally drops uniqueness across GST/PAN/mobile/email.
    $this->post(route('branch.parties.store'), [
        'name' => 'New Driver',
        'contact_number' => '9876543210',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
        'return_to' => 'drivers',
        'roles' => [['role' => PartyRoleType::Driver->value, 'attributes' => ['driver_type' => 'temporary']]],
    ])->assertRedirect();

    expect(Party::query()->where('company_id', $ctx['company']->id)->where('contact_number', '9876543210')->count())->toBe(2);
});

test('[LEG-BRO-00080] update changes driver name mobile licence number and address', function () {
    $ctx = brokerWorkspace();
    $geo = transportParityGeo();
    $driver = app(PartyService::class)->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Old Name',
        'contact_number' => '9876543210',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
    ], [[
        'role' => PartyRoleType::Driver->value,
        'attributes' => ['driver_type' => 'temporary', 'license_number' => 'LIC123'],
    ]], 'Init driver');

    transportParityActAs($ctx, 'member');

    $this->patch(route('branch.parties.update', [$driver]), [
        'name' => 'New Name',
        'contact_number' => '9998887776',
        'address' => 'New Address',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
        'return_to' => 'drivers',
        'remark' => 'Updated driver details',
        'roles' => [[
            'role' => PartyRoleType::Driver->value,
            'attributes' => ['driver_type' => 'temporary', 'license_number' => 'LIC999'],
        ]],
    ])->assertRedirect(route('branch.drivers.show', [$driver], false));

    $driver->refresh();
    $driver->load('roles');
    $role = $driver->roles->firstWhere('role', PartyRoleType::Driver->value);

    expect($driver->name)->toBe('New Name')
        ->and($driver->contact_number)->toBe('9998887776')
        ->and($driver->address)->toBe('New Address')
        ->and($role?->role_attributes['license_number'] ?? null)->toBe('LIC999');
});

test('[LEG-BRO-00081] destroy soft deletes driver with audit remark', function () {
    $ctx = brokerWorkspace();
    $geo = transportParityGeo();
    $driver = app(PartyService::class)->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Delete Me Driver',
        'contact_number' => '9990001111',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
    ], [['role' => PartyRoleType::Driver->value, 'attributes' => ['driver_type' => 'temporary']]], 'Init driver');

    transportParityActAs($ctx, 'member');

    $this->delete(route('branch.parties.destroy', [$driver]), [
        'remark' => 'Driver left',
        'return_to' => 'drivers',
    ])->assertRedirect(route('branch.drivers.index', false));

    expect(Party::query()->whereKey($driver->id)->exists())->toBeFalse()
        ->and(Party::withTrashed()->whereKey($driver->id)->exists())->toBeTrue()
        ->and(AuditEntry::query()->where('subject_type', Party::class)->where('subject_id', $driver->id)->where('remark', 'Driver left')->exists())->toBeTrue();
});

test('[LEG-BRO-00082] drivers options api returns company scoped list without cross company leaks', function () {
    $ctxA = brokerWorkspace();
    $ctxB = brokerWorkspace();
    $geo = transportParityGeo();

    app(PartyService::class)->create($ctxA['owner'], $ctxA['company'], null, [
        'name' => 'In Company Driver',
        'contact_number' => '9000000001',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
    ], [['role' => PartyRoleType::Driver->value, 'attributes' => ['driver_type' => 'temporary']]], 'In co');

    app(PartyService::class)->create($ctxB['owner'], $ctxB['company'], null, [
        'name' => 'Other Company Driver',
        'contact_number' => '9000000002',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
    ], [['role' => PartyRoleType::Driver->value, 'attributes' => ['driver_type' => 'temporary']]], 'Other co');

    transportParityActAs($ctxA, 'member');

    $response = $this->getJson(route('branch.parties.options', ['role' => PartyRoleType::Driver->value]))
        ->assertOk();

    $names = collect($response->json('data'))->pluck('name');
    expect($names->contains('In Company Driver'))->toBeTrue()
        ->and($names->contains('Other Company Driver'))->toBeFalse();
});

// ---------------------------------------------------------------------------
// TransporterOwnerTest (LEG-BRO-00083 .. LEG-BRO-00102)
// ---------------------------------------------------------------------------

test('[LEG-BRO-00083] transporter index loads unified party master inertia view', function () {
    $ctx = brokerWorkspace();
    transportParityActAs($ctx, 'member');

    $this->get(route('branch.parties.index', ['role' => PartyRoleType::Transporter->value]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('branch/masters/parties/index'));
});

test('[LEG-BRO-00084] transporter store without email keeps email null', function () {
    $ctx = brokerWorkspace();
    $geo = transportParityGeo();
    transportParityActAs($ctx, 'member');

    $this->post(route('branch.parties.store'), [
        'name' => 'No Email Logistics',
        'gstin' => '24AABCF1234E1Z5',
        'pan' => 'AABCF1234E',
        'address' => '123 Street',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
        'contact_number' => '9876543210',
        'roles' => [[
            'role' => PartyRoleType::Transporter->value,
            'attributes' => [
                'pan_status' => 'active',
                'declaration' => '0',
                'goods_vehicles_count' => 0,
            ],
        ]],
    ])->assertRedirect();

    $party = Party::query()->where('company_id', $ctx['company']->id)->where('name', 'No Email Logistics')->firstOrFail();
    expect($party->pan)->toBe('AABCF1234E')
        ->and($party->email)->toBeNull();
});

test('[LEG-BRO-00085] transporter store with email creates no login and sends no mail', function () {
    Mail::fake();
    $ctx = brokerWorkspace();
    $geo = transportParityGeo();
    $usersBefore = User::query()->count();
    transportParityActAs($ctx, 'member');

    $this->post(route('branch.parties.store'), [
        'name' => 'Email Logistics',
        'email' => 'ops@emaillogistics.test',
        'gstin' => '24AABCF1234E1Z5',
        'pan' => 'AABCF1234E',
        'address' => '123 Street',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
        'contact_number' => '9876543210',
        'roles' => [[
            'role' => PartyRoleType::Transporter->value,
            'attributes' => [
                'pan_status' => 'active',
                'declaration' => '0',
                'goods_vehicles_count' => 0,
            ],
        ]],
    ])->assertRedirect();

    expect(Party::query()->where('company_id', $ctx['company']->id)->where('email', 'ops@emaillogistics.test')->exists())->toBeTrue()
        ->and(User::query()->count())->toBe($usersBefore)
        ->and(User::query()->where('email', 'ops@emaillogistics.test')->exists())->toBeFalse();

    Mail::assertNothingSent();
    Mail::assertNothingQueued();
});

test('[LEG-BRO-00086] transporter store creates unified transporter party with contact and short name', function () {
    $ctx = brokerWorkspace();
    $geo = transportParityGeo();
    transportParityActAs($ctx, 'member');

    $this->post(route('branch.parties.store'), [
        'name' => 'Fast Logistics',
        'short_name' => 'FAST',
        'contact_person' => 'John Doe',
        'email' => 'fast@example.com',
        'gstin' => '24AABCF1234E1Z5',
        'pan' => 'AABCF1234E',
        'address' => '123 Street',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
        'contact_number' => '9876543210',
        'roles' => [[
            'role' => PartyRoleType::Transporter->value,
            'attributes' => [
                'pan_status' => 'active',
                'declaration' => '0',
                'goods_vehicles_count' => 0,
            ],
        ]],
    ])->assertRedirect();

    $party = Party::query()->where('company_id', $ctx['company']->id)->where('name', 'Fast Logistics')->with('roles')->firstOrFail();
    $role = $party->roles->firstWhere('role', PartyRoleType::Transporter->value);

    expect($party->short_name)->toBe('FAST')
        ->and($party->contact_person)->toBe('John Doe')
        ->and($party->pan)->toBe('AABCF1234E')
        ->and($role)->not->toBeNull()
        ->and((float) ($role->role_attributes['applicable_tds_rate'] ?? -1))->toBe(2.0);
});

test('[LEG-BRO-00087] [SUPERSEDED_APPROVED NX-01] duplicate pan is permitted across transporter parties in same company', function () {
    $ctx = brokerWorkspace();
    $geo = transportParityGeo();
    app(PartyService::class)->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Existing Transporter',
        'pan' => 'AABCF1234E',
        'contact_number' => '9999999999',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
    ], [[
        'role' => PartyRoleType::Transporter->value,
        'attributes' => ['pan_status' => 'active', 'declaration' => false],
    ]], 'Existing');

    transportParityActAs($ctx, 'member');

    // Nexus Rules.md §62 intentionally permits duplicate PAN across parties.
    $this->post(route('branch.parties.store'), [
        'name' => 'New One Transporter',
        'pan' => 'AABCF1234E',
        'contact_number' => '8888888888',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
        'roles' => [[
            'role' => PartyRoleType::Transporter->value,
            'attributes' => ['pan_status' => 'active', 'declaration' => '0'],
        ]],
    ])->assertRedirect();

    expect(Party::query()->where('company_id', $ctx['company']->id)->where('pan', 'AABCF1234E')->count())->toBe(2);
});

test('[LEG-BRO-00088] truck owner unified transporter register loads via party master', function () {
    $ctx = brokerWorkspace();
    transportParityActAs($ctx, 'member');

    $this->get(route('branch.parties.index', ['role' => PartyRoleType::Transporter->value]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('branch/masters/parties/index'));
});

test('[LEG-BRO-00089] transporter with individual active pan and no declaration calculates 1 percent tds', function () {
    $ctx = brokerWorkspace();
    $geo = transportParityGeo();
    transportParityActAs($ctx, 'member');

    $this->post(route('branch.parties.store'), [
        'name' => 'Owner One',
        'pan' => 'ABCPD1234Q',
        'contact_number' => '7777777777',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
        'roles' => [[
            'role' => PartyRoleType::Transporter->value,
            'attributes' => [
                'pan_status' => 'active',
                'declaration' => '0',
                'goods_vehicles_count' => 5,
            ],
        ]],
    ])->assertRedirect();

    $party = Party::query()->where('company_id', $ctx['company']->id)->where('name', 'Owner One')->with('roles')->firstOrFail();
    $role = $party->roles->firstWhere('role', PartyRoleType::Transporter->value);

    expect($party->pan)->toBe('ABCPD1234Q')
        ->and($party->email)->toBeNull()
        ->and((float) ($role->role_attributes['applicable_tds_rate'] ?? -1))->toBe(1.0)
        ->and((int) ($role->role_attributes['goods_vehicles_count'] ?? 0))->toBe(5);
});

test('[LEG-BRO-00090] creating lorry hire with existing transporter party snapshots stored tds rate', function () {
    $ctx = brokerWorkspace();
    $geo = transportParityGeo();
    brokerGrantLorryHirePermissions();

    $transporter = app(PartyService::class)->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Existing Owner Master',
        'pan' => 'ABCPD5678R',
        'contact_number' => '9876543210',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
    ], [[
        'role' => PartyRoleType::Transporter->value,
        'attributes' => ['pan_status' => 'active', 'declaration' => false, 'goods_vehicles_count' => 2],
    ]], 'Transporter');

    $role = $transporter->roles()->firstWhere('role', PartyRoleType::Transporter->value);
    expect((float) ($role->role_attributes['applicable_tds_rate'] ?? 0))->toBe(1.0);

    $lr = transportParityBrokerLrForPayee($ctx, $transporter);
    $hire = app(LorryHireService::class)->createFromLorryReceipt($lr, $ctx['member'], [
        'goods_lines' => brokerGoodsPayloadFromLr($lr, [['rate' => 10000]]),
    ]);

    expect((float) $hire->tds_percent)->toBe(1.0)
        ->and((float) $hire->tds_amount)->toBe(100.0);
});

test('[LEG-BRO-00091] transporter update does not mutate tds on settled lorry hire', function () {
    $ctx = brokerWorkspace();
    $geo = transportParityGeo();
    brokerGrantLorryHirePermissions();

    $transporter = app(PartyService::class)->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Paid Owner',
        'pan' => 'ABCPD1234Q',
        'contact_number' => '7777777777',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
    ], [[
        'role' => PartyRoleType::Transporter->value,
        'attributes' => ['pan_status' => 'active', 'declaration' => false, 'goods_vehicles_count' => 2],
    ]], 'Paid Owner');

    $lr = transportParityBrokerLrForPayee($ctx, $transporter);
    $hire = app(LorryHireService::class)->createFromLorryReceipt($lr, $ctx['member'], [
        'goods_lines' => brokerGoodsPayloadFromLr($lr, [['rate' => 1000]]),
    ]);

    $bank = BankCashAccount::query()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'name' => 'Paid Owner Cash',
        'account_kind' => 'cash',
        'is_active' => true,
    ]);
    brokerGrantVoucherPermissions();
    $voucherService = app(TransporterVoucherService::class);
    $voucher = $voucherService->createForLorryHire($hire, $ctx['member'], [
        'voucher_date' => now()->toDateString(),
        'payment_type' => VoucherPaymentType::Final->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
        'bank_cash_account_id' => $bank->id,
        'amount' => '990.00',
    ]);
    $voucherService->transitionStatus($voucher, $ctx['member'], VoucherStatus::Paid, [
        'bank_cash_account_id' => $bank->id,
    ]);

    $originalTds = (float) $hire->fresh()->tds_amount;

    transportParityActAs($ctx, 'member');
    $this->patch(route('branch.parties.update', [$transporter]), [
        'contact_person' => 'Updated Name',
        'contact_number' => '7777777777',
        'remark' => 'Updated declaration',
        'roles' => [
            [
                'role' => PartyRoleType::TruckOwner->value,
                'attributes' => ['pan_status' => 'active', 'declaration' => '1', 'goods_vehicles_count' => 2],
            ],
            [
                'role' => PartyRoleType::Transporter->value,
                'attributes' => ['pan_status' => 'active', 'declaration' => '1', 'goods_vehicles_count' => 2],
            ],
        ],
    ])->assertRedirect(route('branch.parties.show', [$transporter], false));

    expect((float) $hire->fresh()->tds_amount)->toBe($originalTds);
});

test('[LEG-BRO-00092] transporter store requires remark when tds overridden', function () {
    $ctx = brokerWorkspace();
    $geo = transportParityGeo();
    transportParityActAs($ctx, 'member');

    $this->from(route('branch.parties.create'))
        ->post(route('branch.parties.store'), [
            'name' => 'Owner Two',
            'pan' => 'ABCPD1234Q',
            'contact_number' => '7666666666',
            'state_id' => $geo['state_id'],
            'city_id' => $geo['city_id'],
            'roles' => [[
                'role' => PartyRoleType::Transporter->value,
                'attributes' => [
                    'pan_status' => 'active',
                    'declaration' => '0',
                    'goods_vehicles_count' => 1,
                    'tds_override' => '1',
                    'tds_percentage' => 5,
                ],
            ]],
        ])
        ->assertSessionHasErrors('roles.attributes.tds_adjustment_remark');
});

test('[LEG-BRO-00093] transporter store accepts declaration and evaluates zero tds', function () {
    $ctx = brokerWorkspace();
    $geo = transportParityGeo();
    transportParityActAs($ctx, 'member');

    $this->post(route('branch.parties.store'), [
        'name' => 'Declared Agency',
        'email' => 'declared@example.com',
        'gstin' => '24AABCF1234E1Z5',
        'pan' => 'AABCF1234E',
        'address' => 'Addr',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
        'contact_number' => '7555555555',
        'roles' => [[
            'role' => PartyRoleType::Transporter->value,
            'attributes' => [
                'pan_status' => 'active',
                'declaration' => '1',
                'goods_vehicles_count' => 5,
            ],
        ]],
    ])->assertRedirect();

    $party = Party::query()->where('company_id', $ctx['company']->id)->where('name', 'Declared Agency')->with('roles')->firstOrFail();
    $role = $party->roles->firstWhere('role', PartyRoleType::Transporter->value);

    expect((bool) ($role->role_attributes['declaration'] ?? false))->toBeTrue()
        ->and((float) ($role->role_attributes['applicable_tds_rate'] ?? -1))->toBe(0.0);
});

test('[LEG-BRO-00094] transporter declaration defaults zero tds and persists override and remark on agency', function () {
    $ctx = brokerWorkspace();
    $geo = transportParityGeo();
    transportParityActAs($ctx, 'member');

    $this->post(route('branch.parties.store'), [
        'name' => 'Declared Override Agency',
        'pan' => 'AABCF1234E',
        'address' => 'Addr',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
        'contact_number' => '7555555000',
        'roles' => [[
            'role' => PartyRoleType::Transporter->value,
            'attributes' => [
                'pan_status' => 'active',
                'declaration' => '1',
                'goods_vehicles_count' => 2,
                'tds_override' => '1',
                'tds_percentage' => 5,
                'tds_adjustment_remark' => 'Agency override remark',
            ],
        ]],
    ])->assertRedirect();

    $party = Party::query()->where('company_id', $ctx['company']->id)->where('name', 'Declared Override Agency')->with('roles')->firstOrFail();
    $role = $party->roles->firstWhere('role', PartyRoleType::Transporter->value);

    expect((float) ($role->role_attributes['calculated_tds_rate'] ?? -1))->toBe(0.0)
        ->and((float) ($role->role_attributes['applicable_tds_rate'] ?? -1))->toBe(5.0)
        ->and($role->role_attributes['tds_adjustment_remark'] ?? null)->toBe('Agency override remark');

    transportParityActAs($ctx, 'member');
    $this->patch(route('branch.parties.update', [$party]), [
        'remark' => 'Adjust override',
        'roles' => [[
            'role' => PartyRoleType::Transporter->value,
            'attributes' => [
                'pan_status' => 'active',
                'declaration' => '1',
                'goods_vehicles_count' => 2,
                'tds_override' => '1',
                'tds_percentage' => 2.5,
                'tds_adjustment_remark' => 'Agency override updated',
            ],
        ]],
    ])->assertRedirect(route('branch.parties.show', [$party], false));

    $role->refresh();
    expect((float) ($role->role_attributes['applicable_tds_rate'] ?? -1))->toBe(2.5)
        ->and($role->role_attributes['tds_adjustment_remark'] ?? null)->toBe('Agency override updated');
});

test('[LEG-BRO-00095] transporter declaration defaults zero tds and persists override and remark on owner', function () {
    $ctx = brokerWorkspace();
    $geo = transportParityGeo();
    transportParityActAs($ctx, 'member');

    $this->post(route('branch.parties.store'), [
        'name' => 'Declared Override Owner',
        'pan' => 'ABCPD1234Q',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
        'contact_number' => '7555555010',
        'roles' => [[
            'role' => PartyRoleType::Transporter->value,
            'attributes' => [
                'pan_status' => 'active',
                'declaration' => '1',
                'goods_vehicles_count' => 2,
                'tds_override' => '1',
                'tds_percentage' => 5,
                'tds_adjustment_remark' => 'Owner override remark',
            ],
        ]],
    ])->assertRedirect();

    $party = Party::query()->where('company_id', $ctx['company']->id)->where('name', 'Declared Override Owner')->with('roles')->firstOrFail();
    $role = $party->roles->firstWhere('role', PartyRoleType::Transporter->value);

    expect((float) ($role->role_attributes['calculated_tds_rate'] ?? -1))->toBe(0.0)
        ->and((float) ($role->role_attributes['applicable_tds_rate'] ?? -1))->toBe(5.0)
        ->and($role->role_attributes['tds_adjustment_remark'] ?? null)->toBe('Owner override remark');

    transportParityActAs($ctx, 'member');
    $this->patch(route('branch.parties.update', [$party]), [
        'remark' => 'Adjust owner override',
        'roles' => [[
            'role' => PartyRoleType::Transporter->value,
            'attributes' => [
                'pan_status' => 'active',
                'declaration' => '1',
                'goods_vehicles_count' => 2,
                'tds_override' => '1',
                'tds_percentage' => 2.5,
                'tds_adjustment_remark' => 'Owner override updated',
            ],
        ]],
    ])->assertRedirect(route('branch.parties.show', [$party], false));

    $role->refresh();
    expect((float) ($role->role_attributes['applicable_tds_rate'] ?? -1))->toBe(2.5)
        ->and($role->role_attributes['tds_adjustment_remark'] ?? null)->toBe('Owner override updated');
});

test('[LEG-BRO-00096] multiple agency transporters with same pan persist independent overrides and remarks', function () {
    $ctx = brokerWorkspace();
    $geo = transportParityGeo();

    foreach ([
        ['name' => 'Shared PAN Agency 1', 'mobile' => '7555555001', 'remark' => 'Agency remark 1'],
        ['name' => 'Shared PAN Agency 2', 'mobile' => '7555555002', 'remark' => 'Agency remark 2'],
    ] as $row) {
        transportParityActAs($ctx, 'member');
        $this->post(route('branch.parties.store'), [
            'name' => $row['name'],
            'pan' => 'AABCF1234E',
            'state_id' => $geo['state_id'],
            'city_id' => $geo['city_id'],
            'contact_number' => $row['mobile'],
            'roles' => [[
                'role' => PartyRoleType::Transporter->value,
                'attributes' => [
                    'pan_status' => 'active',
                    'declaration' => '1',
                    'goods_vehicles_count' => 1,
                    'tds_override' => '1',
                    'tds_percentage' => 5,
                    'tds_adjustment_remark' => $row['remark'],
                ],
            ]],
        ])->assertRedirect();
    }

    $p1 = Party::query()->where('company_id', $ctx['company']->id)->where('contact_number', '7555555001')->with('roles')->firstOrFail();
    $p2 = Party::query()->where('company_id', $ctx['company']->id)->where('contact_number', '7555555002')->with('roles')->firstOrFail();

    expect($p1->id)->not->toBe($p2->id)
        ->and($p1->roles->first()->role_attributes['tds_adjustment_remark'] ?? null)->toBe('Agency remark 1')
        ->and($p2->roles->first()->role_attributes['tds_adjustment_remark'] ?? null)->toBe('Agency remark 2');
});

test('[LEG-BRO-00097] multiple owner transporters with same pan persist independent overrides and remarks', function () {
    $ctx = brokerWorkspace();
    $geo = transportParityGeo();

    foreach ([
        ['name' => 'Shared PAN Owner 1', 'mobile' => '7555555011', 'vehicles' => 2, 'remark' => 'Owner remark 1'],
        ['name' => 'Shared PAN Owner 2', 'mobile' => '7555555012', 'vehicles' => 3, 'remark' => 'Owner remark 2'],
    ] as $row) {
        transportParityActAs($ctx, 'member');
        $this->post(route('branch.parties.store'), [
            'name' => $row['name'],
            'pan' => 'ABCPD1234Q',
            'state_id' => $geo['state_id'],
            'city_id' => $geo['city_id'],
            'contact_number' => $row['mobile'],
            'roles' => [[
                'role' => PartyRoleType::Transporter->value,
                'attributes' => [
                    'pan_status' => 'active',
                    'declaration' => '1',
                    'goods_vehicles_count' => $row['vehicles'],
                    'tds_override' => '1',
                    'tds_percentage' => 5,
                    'tds_adjustment_remark' => $row['remark'],
                ],
            ]],
        ])->assertRedirect();
    }

    $p1 = Party::query()->where('company_id', $ctx['company']->id)->where('contact_number', '7555555011')->with('roles')->firstOrFail();
    $p2 = Party::query()->where('company_id', $ctx['company']->id)->where('contact_number', '7555555012')->with('roles')->firstOrFail();

    expect($p1->id)->not->toBe($p2->id)
        ->and($p1->roles->first()->role_attributes['tds_adjustment_remark'] ?? null)->toBe('Owner remark 1')
        ->and($p2->roles->first()->role_attributes['tds_adjustment_remark'] ?? null)->toBe('Owner remark 2');
});

test('[LEG-BRO-00098] transporter edit exposes tds refresh when stored rate mismatches rules', function () {
    $ctx = brokerWorkspace();
    $geo = transportParityGeo();

    $transporter = app(PartyService::class)->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Mismatch Transporter',
        'pan' => 'ABCPD1234Q',
        'contact_number' => '9876543210',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
    ], [[
        'role' => PartyRoleType::Transporter->value,
        'attributes' => [
            'pan_status' => 'inactive',
            'declaration' => false,
            'tds_override' => true,
            'tds_percentage' => 1,
            'tds_adjustment_remark' => 'Stale override',
        ],
    ]], 'Init');

    transportParityActAs($ctx, 'member');

    $this->get(route('branch.parties.edit', [$transporter]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('branch/masters/parties/form')
            ->where('tdsRefresh.has_mismatch', true)
            ->where('tdsRefresh.stored_rate', '1.000')
            ->where('tdsRefresh.calculated_rate', '20.000')
            ->where('links.refresh_tds', route('branch.parties.refresh-tds', [$transporter], false)));
});

test('[LEG-BRO-00099] transporter refresh tds updates stored percentage and clears override', function () {
    $ctx = brokerWorkspace();
    $geo = transportParityGeo();

    $transporter = app(PartyService::class)->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Refresh Agency',
        'pan' => 'ABCPD1234Q',
        'contact_number' => '9876543210',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
    ], [[
        'role' => PartyRoleType::Transporter->value,
        'attributes' => [
            'pan_status' => 'inactive',
            'declaration' => false,
            'tds_override' => true,
            'tds_percentage' => 1,
            'tds_adjustment_remark' => 'Manual override',
        ],
    ]], 'Init');

    transportParityActAs($ctx, 'member');

    $this->post(route('branch.parties.refresh-tds', [$transporter]))
        ->assertRedirect(route('branch.parties.edit', [$transporter]))
        ->assertSessionHas('success');

    $role = $transporter->roles()->where('role', PartyRoleType::Transporter->value)->firstOrFail();
    expect((float) ($role->role_attributes['applicable_tds_rate'] ?? 0))->toBe(20.0)
        ->and($role->role_attributes['tds_adjustment_remark'] ?? null)->toBeNull()
        ->and($role->role_attributes['tds_override'] ?? null)->toBeNull();
});

test('[LEG-BRO-00100] owner transporter refresh tds updates stored percentage', function () {
    $ctx = brokerWorkspace();
    $geo = transportParityGeo();

    $ownerTransporter = app(PartyService::class)->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Refresh Owner',
        'pan' => 'ABCPD1234Q',
        'contact_number' => '7777777777',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
    ], [[
        'role' => PartyRoleType::Transporter->value,
        'attributes' => [
            'pan_status' => 'inactive',
            'declaration' => false,
            'goods_vehicles_count' => 1,
            'tds_override' => true,
            'tds_percentage' => 1,
            'tds_adjustment_remark' => 'Outdated',
        ],
    ]], 'Init');

    transportParityActAs($ctx, 'member');

    $this->post(route('branch.parties.refresh-tds', [$ownerTransporter]))
        ->assertRedirect(route('branch.parties.edit', [$ownerTransporter]))
        ->assertSessionHas('success');

    $role = $ownerTransporter->roles()->where('role', PartyRoleType::Transporter->value)->firstOrFail();
    expect((float) ($role->role_attributes['applicable_tds_rate'] ?? 0))->toBe(20.0);
});

test('[LEG-BRO-00101] transporter refresh tds rejects when no mismatch exists', function () {
    $ctx = brokerWorkspace();
    $geo = transportParityGeo();

    $transporter = app(PartyService::class)->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Matching Transporter',
        'pan' => 'ABCPD1234Q',
        'contact_number' => '9876543210',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
    ], [[
        'role' => PartyRoleType::Transporter->value,
        'attributes' => [
            'pan_status' => 'inactive',
            'declaration' => false,
        ],
    ]], 'Init');

    transportParityActAs($ctx, 'member');

    $this->from(route('branch.parties.edit', [$transporter]))
        ->post(route('branch.parties.refresh-tds', [$transporter]))
        ->assertRedirect(route('branch.parties.edit', [$transporter]))
        ->assertSessionHas('error');

    $role = $transporter->roles()->where('role', PartyRoleType::Transporter->value)->firstOrFail();
    expect((float) ($role->role_attributes['applicable_tds_rate'] ?? 0))->toBe(20.0);
});

test('[LEG-BRO-00102] transporter refresh tds syncs eligible open lorry hire and accounting delta', function () {
    $ctx = brokerWorkspace(['accounting']);
    $geo = transportParityGeo();
    brokerGrantLorryHirePermissions();
    brokerGrantVoucherPermissions();

    app(AccountingWorkspaceService::class)->bootstrap($ctx['company']);

    $transporter = app(PartyService::class)->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Sync Hire Transporter',
        'pan' => 'ABCPD1234Q',
        'contact_number' => '7777777777',
        'state_id' => $geo['state_id'],
        'city_id' => $geo['city_id'],
    ], [[
        'role' => PartyRoleType::Transporter->value,
        'attributes' => [
            'pan_status' => 'inactive',
            'declaration' => false,
            'goods_vehicles_count' => 1,
            'tds_override' => true,
            'tds_percentage' => 1,
            'tds_adjustment_remark' => 'Legacy 1%',
        ],
    ]], 'Init');

    $lr = transportParityBrokerLrForPayee($ctx, $transporter);
    $hire = app(LorryHireService::class)->createFromLorryReceipt($lr, $ctx['member'], [
        'goods_lines' => brokerGoodsPayloadFromLr($lr, [['rate' => 1000]]),
        'tds_override_rate' => '1',
        'tds_override_remark' => 'Legacy 1%',
    ]);

    $bank = BankCashAccount::query()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'name' => 'Sync Advance Cash',
        'account_kind' => 'cash',
        'is_active' => true,
    ]);
    $voucherService = app(TransporterVoucherService::class);
    $voucher = $voucherService->createForLorryHire($hire, $ctx['member'], [
        'voucher_date' => now()->toDateString(),
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
        'bank_cash_account_id' => $bank->id,
        'amount' => '200.00',
    ]);
    $voucherService->transitionStatus($voucher, $ctx['member'], VoucherStatus::Paid, [
        'bank_cash_account_id' => $bank->id,
    ]);

    transportParityActAs($ctx, 'member');

    $this->post(route('branch.parties.refresh-tds', [$transporter]))
        ->assertRedirect(route('branch.parties.edit', [$transporter]))
        ->assertSessionHas('success');

    $hire->refresh();
    $snapshot = LorryHireTdsSnapshot::query()->where('lorry_hire_id', $hire->id)->first();
    $revision = LorryHireRevision::query()->where('lorry_hire_id', $hire->id)->latest('created_at')->first();
    $postingLink = AccountingPostingLink::query()
        ->where('company_id', $ctx['company']->id)
        ->where('source_type', LorryHireRevision::class)
        ->where('source_id', $revision?->id)
        ->with('voucher.lines')
        ->first();
    $deltaAccounting = $postingLink?->voucher;

    expect((float) $hire->tds_percent)->toBe(20.0)
        ->and((float) $hire->tds_amount)->toBe(200.0)
        ->and((float) $hire->outstanding_amount)->toBe(600.0)
        ->and($snapshot?->applicable_rate)->toBe('20.000')
        ->and($revision?->tds_delta)->toBe('190.00')
        ->and($deltaAccounting)->not->toBeNull()
        ->and((float) $deltaAccounting->lines->sum('debit_amount'))->toBe((float) $deltaAccounting->lines->sum('credit_amount'));
});

// ---------------------------------------------------------------------------
// TruckTest (LEG-BRO-00103 .. LEG-BRO-00110)
// ---------------------------------------------------------------------------

test('[LEG-BRO-00103] vehicle index loads inertia view', function () {
    $ctx = brokerWorkspace();
    transportParityActAs($ctx, 'member');

    $this->get(route('branch.vehicles.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('branch/masters/vehicles/index'));
});

test('[LEG-BRO-00104] store creates vehicle with unique registration number per company', function () {
    $ctx = brokerWorkspace();
    $transporter = brokerCreateTransporterAndMarketVehicle($ctx)['transporter'];
    transportParityActAs($ctx, 'member');

    $this->post(route('branch.vehicles.store'), [
        'ownership' => VehicleOwnership::Market->value,
        'owner_party_id' => $transporter->id,
        'registration_number' => 'GJ01AB1234',
        'registration_date' => now()->toDateString(),
    ])->assertRedirect();

    $vehicle = Vehicle::query()->where('company_id', $ctx['company']->id)->where('registration_number', 'GJ01AB1234')->first();
    expect($vehicle)->not->toBeNull()
        ->and($vehicle->owner_party_id)->toBe($transporter->id);
});

test('[LEG-BRO-00105] json store returns quick add payload', function () {
    $ctx = brokerWorkspace();
    $transporter = brokerCreateTransporterAndMarketVehicle($ctx)['transporter'];
    transportParityActAs($ctx, 'member');

    $this->postJson(route('branch.vehicles.store'), [
        'ownership' => VehicleOwnership::Market->value,
        'owner_party_id' => $transporter->id,
        'registration_number' => 'GJ01AX1234',
        'registration_date' => now()->toDateString(),
    ])
        ->assertCreated()
        ->assertJsonPath('data.registration_number', 'GJ01AX1234')
        ->assertJsonPath('data.owner_party_id', $transporter->id);

    expect(Vehicle::query()->where('company_id', $ctx['company']->id)->where('registration_number', 'GJ01AX1234')->exists())->toBeTrue();
});

test('[LEG-BRO-00106] json store rejects duplicate vehicle number with 422 errors', function () {
    $ctx = brokerWorkspace();
    $transporter = brokerCreateTransporterAndMarketVehicle($ctx)['transporter'];
    transportParityActAs($ctx, 'member');

    $this->postJson(route('branch.vehicles.store'), [
        'ownership' => VehicleOwnership::Market->value,
        'owner_party_id' => $transporter->id,
        'registration_number' => 'GJ01DP1234',
    ])->assertCreated();

    transportParityActAs($ctx, 'member');
    $this->postJson(route('branch.vehicles.store'), [
        'ownership' => VehicleOwnership::Market->value,
        'owner_party_id' => $transporter->id,
        'registration_number' => 'GJ01DP1234',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['registration_number']);
});

test('[LEG-BRO-00107] store rejects duplicate vehicle number in same company', function () {
    $ctx = brokerWorkspace();
    $transporter = brokerCreateTransporterAndMarketVehicle($ctx)['transporter'];
    transportParityActAs($ctx, 'member');

    $this->post(route('branch.vehicles.store'), [
        'ownership' => VehicleOwnership::Market->value,
        'owner_party_id' => $transporter->id,
        'registration_number' => 'GJ01AB1234',
    ])->assertRedirect();

    transportParityActAs($ctx, 'member');
    $this->from(route('branch.vehicles.create'))
        ->post(route('branch.vehicles.store'), [
            'ownership' => VehicleOwnership::Market->value,
            'owner_party_id' => $transporter->id,
            'registration_number' => 'GJ01AB1234',
        ])
        ->assertSessionHasErrors(['registration_number']);
});

test('[LEG-BRO-00108] store allows creating market vehicle without owner party', function () {
    $ctx = brokerWorkspace();
    transportParityActAs($ctx, 'member');

    $this->post(route('branch.vehicles.store'), [
        'ownership' => VehicleOwnership::Market->value,
        'owner_party_id' => null,
        'registration_number' => 'GJ02CD5678',
        'registration_date' => now()->toDateString(),
    ])->assertRedirect();

    $vehicle = Vehicle::query()->where('company_id', $ctx['company']->id)->where('registration_number', 'GJ02CD5678')->first();
    expect($vehicle)->not->toBeNull()
        ->and($vehicle->owner_party_id)->toBeNull();
});

test('[LEG-BRO-00109] update changes vehicle and enforces company uniqueness', function () {
    $ctx = brokerWorkspace();
    $transporter = brokerCreateTransporterAndMarketVehicle($ctx)['transporter'];

    transportParityActAs($ctx, 'member');
    $this->post(route('branch.vehicles.store'), [
        'ownership' => VehicleOwnership::Market->value,
        'owner_party_id' => $transporter->id,
        'registration_number' => 'GJ01AB1234',
    ])->assertRedirect();

    transportParityActAs($ctx, 'member');
    $this->post(route('branch.vehicles.store'), [
        'ownership' => VehicleOwnership::Market->value,
        'owner_party_id' => $transporter->id,
        'registration_number' => 'GJ01AB5555',
    ])->assertRedirect();

    $vehicle = Vehicle::query()->where('company_id', $ctx['company']->id)->where('registration_number', 'GJ01AB1234')->firstOrFail();

    transportParityActAs($ctx, 'owner');
    $this->from(route('branch.vehicles.edit', [$vehicle]))
        ->patch(route('branch.vehicles.update', [$vehicle]), [
            'ownership' => VehicleOwnership::Market->value,
            'owner_party_id' => $transporter->id,
            'registration_number' => 'GJ01AB5555',
            'remark' => 'Duplicate check',
        ])
        ->assertSessionHasErrors(['registration_number']);

    transportParityActAs($ctx, 'owner');
    $this->patch(route('branch.vehicles.update', [$vehicle]), [
        'ownership' => VehicleOwnership::Market->value,
        'owner_party_id' => $transporter->id,
        'registration_number' => 'GJ01XY9999',
        'remark' => 'Re-registered number',
    ])->assertRedirect(route('branch.vehicles.show', [$vehicle], false));

    expect($vehicle->fresh()->registration_number)->toBe('GJ01XY9999');
});

test('[LEG-BRO-00110] vehicles options endpoint detects existing registration number company scoped', function () {
    $ctxA = brokerWorkspace();
    $ctxB = brokerWorkspace();
    $transporterA = brokerCreateTransporterAndMarketVehicle($ctxA)['transporter'];
    $transporterB = brokerCreateTransporterAndMarketVehicle($ctxB)['transporter'];

    transportParityActAs($ctxB, 'member');
    $this->post(route('branch.vehicles.store'), [
        'ownership' => VehicleOwnership::Market->value,
        'owner_party_id' => $transporterB->id,
        'registration_number' => 'GJ01ZZ7777',
    ])->assertRedirect();

    transportParityActAs($ctxA, 'member');
    $this->post(route('branch.vehicles.store'), [
        'ownership' => VehicleOwnership::Market->value,
        'owner_party_id' => $transporterA->id,
        'registration_number' => 'GJ01AB1234',
    ])->assertRedirect();

    transportParityActAs($ctxA, 'member');
    $this->getJson(route('branch.vehicles.options', ['q' => 'GJ01AB1234']))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.registration_number', 'GJ01AB1234');

    transportParityActAs($ctxA, 'member');
    $this->getJson(route('branch.vehicles.options', ['q' => 'GJ01ZZ7777']))
        ->assertOk()
        ->assertJsonCount(0, 'data');
});
