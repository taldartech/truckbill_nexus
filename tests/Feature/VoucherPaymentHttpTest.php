<?php

use App\Domains\Auth\WebSessionService;
use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Broker\Enums\VoucherStatus;
use App\Domains\Broker\LorryHire\LorryHireService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\PermissionCodes;
use App\Models\CustomerWebSession;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\TransporterVoucher;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;

require_once __DIR__.'/../Support/BrokerLorryHireHelpers.php';
require_once __DIR__.'/../Support/OwnFleetTripHelpers.php';

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
    brokerGrantVoucherPermissions();
    $this->withoutMiddleware(PreventRequestForgery::class);
});

afterEach(function () {
    TenantContextHolder::clear();
});

function actAsVoucherOperator(array $ctx): void
{
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $ctx['member']->id)->delete();
    test()->actingAs($ctx['member']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);
}

test('standalone voucher create and bulk pages are removed in favour of the payment modal', function () {
    expect(Route::has('branch.broker.vouchers.create'))->toBeFalse()
        ->and(Route::has('branch.broker.vouchers.bulk.create'))->toBeFalse()
        ->and(Route::has('branch.broker.vouchers.bulk.store'))->toBeFalse()
        ->and(Route::has('branch.broker.vouchers.payment-context'))->toBeTrue();
});

test('payment context returns hire payable facts and the available book balance', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);
    actAsVoucherOperator($ctx);

    $this->getJson(route('branch.broker.vouchers.payment-context', ['hire_ids' => [$hire->id]]))
        ->assertOk()
        ->assertJsonPath('hires.0.id', $hire->id)
        ->assertJsonPath('hires.0.remaining_payable', (string) $hire->fresh()->outstanding_amount)
        ->assertJsonPath('book_balance', '0.00')
        ->assertJsonPath('payee.name', $hire->transporter->name)
        ->assertJsonStructure(['payment_type_options', 'payment_mode_options', 'bank_cash_accounts', 'previous_payments', 'today'])
        ->assertJsonFragment(['value' => VoucherPaymentMode::Cash->value, 'initial_status_label' => VoucherStatus::InProgress->label()])
        ->assertJsonFragment(['value' => VoucherPaymentMode::Bank->value, 'initial_status_label' => VoucherStatus::Pending->label()]);
});

test('voucher payment modal posts redirect back and record the voucher', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);
    actAsVoucherOperator($ctx);
    $register = route('branch.broker.lorry-hires.index', ['status' => 'active', 'page' => 2]);

    $this->from($register)
        ->post(route('branch.broker.vouchers.store'), [
            'lines' => [['lorry_hire_id' => $hire->id, 'amount' => '1000.00']],
            'payment_type' => 'advance',
            'payment_mode' => 'cash',
            'voucher_date' => now()->toDateString(),
        ])
        ->assertRedirect($register)
        ->assertSessionHas('success', 'Voucher payment recorded.');

    expect(TransporterVoucher::query()->where('lorry_hire_id', $hire->id)->count())->toBe(1);
});

test('adjust in advance above the book balance returns the row error and records nothing', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);
    actAsVoucherOperator($ctx);

    $this->post(route('branch.broker.vouchers.store'), [
        'lines' => [['lorry_hire_id' => $hire->id, 'amount' => '500.00']],
        'payment_type' => 'advance',
        'payment_mode' => 'adjust_in_advance',
        'voucher_date' => now()->toDateString(),
    ])->assertSessionHasErrors([
        'lines.0.amount' => 'Adjustment amount cannot exceed the available Book Balance of ₹0.00.',
    ]);

    expect(TransporterVoucher::query()->where('lorry_hire_id', $hire->id)->count())->toBe(0);
});

test('paid to pump requires the pump name', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);
    actAsVoucherOperator($ctx);

    $this->post(route('branch.broker.vouchers.store'), [
        'lines' => [['lorry_hire_id' => $hire->id, 'amount' => '500.00']],
        'payment_type' => 'advance',
        'payment_mode' => 'paid_to_pump',
        'voucher_date' => now()->toDateString(),
    ])->assertSessionHasErrors(['pump_vendor_party_id' => 'Select a Pump Vendor for Paid to Pump.']);
});

test('voucher index links payments to the good hires register', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    actAsVoucherOperator($ctx);

    $this->get(route('branch.broker.vouchers.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('broker/vouchers/index')
            ->where('urls.lorry_hires', route('branch.broker.lorry-hires.index', absolute: false))
            ->missing('urls.create')
            ->missing('urls.bulk'));
});

test('voucher store rejects blank, zero, or missing row amounts without silently filling outstanding', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);

    actAsVoucherOperator($ctx);
    $this->post(route('branch.broker.vouchers.store'), [
        'lines' => [['lorry_hire_id' => $hire->id, 'amount' => '']],
        'payment_type' => 'advance',
        'payment_mode' => 'cash',
        'voucher_date' => now()->toDateString(),
    ])->assertSessionHasErrors('lines.0.amount');

    actAsVoucherOperator($ctx);
    $this->post(route('branch.broker.vouchers.store'), [
        'lines' => [['lorry_hire_id' => $hire->id, 'amount' => '0']],
        'payment_type' => 'advance',
        'payment_mode' => 'cash',
        'voucher_date' => now()->toDateString(),
    ])->assertSessionHasErrors('lines.0.amount');

    expect(TransporterVoucher::query()->where('lorry_hire_id', $hire->id)->count())->toBe(0);
});

test('bulk voucher store rejects partial blank rows and creates zero vouchers', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hireOne = brokerCreateLorryHire($ctx);
    $lrTwo = brokerCreateBrokerLrOnVehicle($ctx, $hireOne->vehicle);
    $hireTwo = app(LorryHireService::class)->createFromLorryReceipt(
        $lrTwo,
        $ctx['member'],
        brokerHirePayloadFromLr($lrTwo),
    );

    actAsVoucherOperator($ctx);
    $this->post(route('branch.broker.vouchers.store'), [
        'lines' => [
            ['lorry_hire_id' => $hireOne->id, 'amount' => '500.00'],
            ['lorry_hire_id' => $hireTwo->id, 'amount' => ''],
        ],
        'payment_type' => 'advance',
        'payment_mode' => 'cash',
        'voucher_date' => now()->toDateString(),
    ])->assertSessionHasErrors('lines.1.amount');

    expect(TransporterVoucher::query()->whereIn('lorry_hire_id', [$hireOne->id, $hireTwo->id])->count())->toBe(0);
});

test('book balance store rejects empty or non-positive amounts', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    ['transporter' => $transporter] = brokerCreateTransporterAndMarketVehicle($ctx);

    actAsVoucherOperator($ctx);
    $this->post(route('branch.broker.transporter-balances.store'), [
        'transporter_party_id' => $transporter->id,
        'transaction_type' => 'advance',
        'amount' => '',
        'entry_date' => now()->toDateString(),
        'payment_mode' => 'cash',
    ])->assertSessionHasErrors('amount');
});

test('payment context returns pump vendor options and party quick-add urls', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);

    $pumpParty = app(PartyService::class)->create($ctx['owner'], $ctx['company'], $ctx['branch'], [
        'name' => 'Highway Fuel Station',
        'short_name' => 'HFS',
        'contact_person' => 'Pump Manager',
        'contact_number' => '9876543210',
    ], [['role' => PartyRoleType::PumpVendor->value, 'attributes' => []]]);

    actAsVoucherOperator($ctx);

    $response = $this->getJson(route('branch.broker.vouchers.payment-context', ['hire_ids' => [$hire->id]]))
        ->assertOk()
        ->assertJsonPath('parties_options_url', route('branch.parties.options', absolute: false))
        ->assertJsonPath('parties_store_url', route('branch.parties.store', absolute: false))
        ->assertJsonPath('permissions.can_create_party', true);

    $pumpIds = collect($response->json('pump_vendors'))->pluck('id')->all();
    expect($pumpIds)->toContain($pumpParty->id)
        ->and($pumpIds)->not->toContain($hire->transporter_party_id);
});

test('paid to pump stores pump_vendor_party_id and pump_reference from selected pump party', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);

    $pumpParty = app(PartyService::class)->create($ctx['owner'], $ctx['company'], $ctx['branch'], [
        'name' => 'IndianOil Highway Pump',
        'short_name' => 'IOHP',
        'contact_person' => 'Pump Manager',
        'contact_number' => '9876543211',
    ], [['role' => PartyRoleType::PumpVendor->value, 'attributes' => []]]);

    actAsVoucherOperator($ctx);

    $this->post(route('branch.broker.vouchers.store'), [
        'lines' => [['lorry_hire_id' => $hire->id, 'amount' => '500.00']],
        'payment_type' => 'advance',
        'payment_mode' => 'paid_to_pump',
        'voucher_date' => now()->toDateString(),
        'pump_vendor_party_id' => $pumpParty->id,
    ])->assertRedirect();

    $voucher = TransporterVoucher::query()->where('lorry_hire_id', $hire->id)->firstOrFail();
    expect($voucher->pump_vendor_party_id)->toBe($pumpParty->id)
        ->and($voucher->pump_reference)->toBe('IndianOil Highway Pump');
});

test('paid to pump rejects a party without pump_vendor role', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);
    actAsVoucherOperator($ctx);

    $this->post(route('branch.broker.vouchers.store'), [
        'lines' => [['lorry_hire_id' => $hire->id, 'amount' => '500.00']],
        'payment_type' => 'advance',
        'payment_mode' => 'paid_to_pump',
        'voucher_date' => now()->toDateString(),
        'pump_vendor_party_id' => $hire->transporter_party_id,
    ])->assertSessionHasErrors('pump_vendor_party_id');

    expect(TransporterVoucher::query()->where('lorry_hire_id', $hire->id)->count())->toBe(0);
});

test('voucher update stores pump_vendor_party_id and clears pump fields when mode changes', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $hire = brokerCreateLorryHire($ctx);

    $pumpParty = app(PartyService::class)->create($ctx['owner'], $ctx['company'], $ctx['branch'], [
        'name' => 'Bharat Fuel Center',
        'short_name' => 'BFC',
        'contact_person' => 'Pump Manager',
        'contact_number' => '9876543212',
    ], [['role' => PartyRoleType::PumpVendor->value, 'attributes' => []]]);

    actAsVoucherOperator($ctx);

    $this->post(route('branch.broker.vouchers.store'), [
        'lines' => [['lorry_hire_id' => $hire->id, 'amount' => '400.00']],
        'payment_type' => 'advance',
        'payment_mode' => 'cash',
        'voucher_date' => now()->toDateString(),
    ])->assertRedirect();

    $voucher = TransporterVoucher::query()->where('lorry_hire_id', $hire->id)->firstOrFail();

    actAsVoucherOperator($ctx);
    $this->get(route('branch.broker.vouchers.edit', [$voucher]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('broker/vouchers/edit')
            ->where('voucher.pump_vendor_party_id', '')
            ->where('urls.parties_options', route('branch.parties.options', absolute: false))
            ->where('urls.parties_store', route('branch.parties.store', absolute: false)));

    actAsVoucherOperator($ctx);
    $this->patch(route('branch.broker.vouchers.update', [$voucher]), [
        'amount' => '400.00',
        'payment_type' => 'advance',
        'payment_mode' => 'paid_to_pump',
        'voucher_date' => now()->toDateString(),
        'pump_vendor_party_id' => $pumpParty->id,
        'remark' => 'Switched to fuel pump',
    ])->assertRedirect();

    $voucher->refresh();
    expect($voucher->pump_vendor_party_id)->toBe($pumpParty->id)
        ->and($voucher->pump_reference)->toBe('Bharat Fuel Center');

    actAsVoucherOperator($ctx);
    $this->patch(route('branch.broker.vouchers.update', [$voucher]), [
        'amount' => '400.00',
        'payment_type' => 'advance',
        'payment_mode' => 'cash',
        'voucher_date' => now()->toDateString(),
        'remark' => 'Switched back to cash',
    ])->assertRedirect();

    $voucher->refresh();
    expect($voucher->pump_vendor_party_id)->toBeNull()
        ->and($voucher->pump_reference)->toBeNull();
});

test('paid_to_pump rejects free-text pump_reference without pump_vendor_party_id on new vouchers', function () {
    $ctx = brokerWorkspace();
    $hire = brokerCreateLorryHire($ctx);

    actAsVoucherOperator($ctx);

    $this->post(route('branch.broker.vouchers.store'), [
        'lines' => [['lorry_hire_id' => $hire->id, 'amount' => '300.00']],
        'payment_type' => 'advance',
        'payment_mode' => 'paid_to_pump',
        'voucher_date' => now()->toDateString(),
        'pump_reference' => 'Free Text Bypass Pump',
    ])->assertSessionHasErrors('pump_vendor_party_id');

    expect(TransporterVoucher::query()->where('lorry_hire_id', $hire->id)->count())->toBe(0);
});

test('paid_to_pump rejects cross-company, inactive-role, and soft-deleted pump vendor parties', function () {
    $ctx = brokerWorkspace();
    $hire = brokerCreateLorryHire($ctx);

    $otherCtx = brokerWorkspace();
    $otherCompanyPump = app(PartyService::class)->create($otherCtx['owner'], $otherCtx['company'], $otherCtx['branch'], [
        'name' => 'Other Company Pump',
        'short_name' => 'OCP',
        'contact_person' => 'Pump Manager',
        'contact_number' => '9876500001',
    ], [['role' => PartyRoleType::PumpVendor->value, 'attributes' => []]]);

    $inactiveRolePump = app(PartyService::class)->create($ctx['owner'], $ctx['company'], $ctx['branch'], [
        'name' => 'Inactive Role Pump',
        'short_name' => 'IRP',
        'contact_person' => 'Pump Manager',
        'contact_number' => '9876500002',
    ], [['role' => PartyRoleType::PumpVendor->value, 'attributes' => []]]);
    $inactiveRolePump->roles()->where('role', PartyRoleType::PumpVendor->value)->update(['deactivated_at' => now()]);

    $deletedPump = app(PartyService::class)->create($ctx['owner'], $ctx['company'], $ctx['branch'], [
        'name' => 'Deleted Pump',
        'short_name' => 'DP',
        'contact_person' => 'Pump Manager',
        'contact_number' => '9876500003',
    ], [['role' => PartyRoleType::PumpVendor->value, 'attributes' => []]]);
    $deletedPump->delete();

    foreach ([$otherCompanyPump->id, $inactiveRolePump->id, $deletedPump->id] as $invalidPartyId) {
        actAsVoucherOperator($ctx);

        $this->post(route('branch.broker.vouchers.store'), [
            'lines' => [['lorry_hire_id' => $hire->id, 'amount' => '250.00']],
            'payment_type' => 'advance',
            'payment_mode' => 'paid_to_pump',
            'voucher_date' => now()->toDateString(),
            'pump_vendor_party_id' => $invalidPartyId,
        ])->assertSessionHasErrors('pump_vendor_party_id');
    }

    expect(TransporterVoucher::query()->where('lorry_hire_id', $hire->id)->count())->toBe(0);
});

test('historical free-text paid_to_pump voucher is preserved on edit without fabricating party master association', function () {
    $ctx = brokerWorkspace();
    $hire = brokerCreateLorryHire($ctx);
    $pumpParty = app(PartyService::class)->create($ctx['owner'], $ctx['company'], $ctx['branch'], [
        'name' => 'Valid Pump',
        'short_name' => 'VP',
        'contact_person' => 'Pump Manager',
        'contact_number' => '9876500004',
    ], [['role' => PartyRoleType::PumpVendor->value, 'attributes' => []]]);

    actAsVoucherOperator($ctx);
    $this->post(route('branch.broker.vouchers.store'), [
        'lines' => [['lorry_hire_id' => $hire->id, 'amount' => '400.00']],
        'payment_type' => 'advance',
        'payment_mode' => 'paid_to_pump',
        'voucher_date' => now()->toDateString(),
        'pump_vendor_party_id' => $pumpParty->id,
    ])->assertRedirect();

    $voucher = TransporterVoucher::query()->where('lorry_hire_id', $hire->id)->firstOrFail();
    $voucher->forceFill([
        'pump_vendor_party_id' => null,
        'pump_reference' => 'Legacy Free Text Pump',
    ])->save();

    actAsVoucherOperator($ctx);
    $this->patch(route('branch.broker.vouchers.update', [$voucher]), [
        'amount' => '400.00',
        'payment_type' => 'advance',
        'payment_mode' => 'paid_to_pump',
        'voucher_date' => now()->toDateString(),
        'pump_reference' => 'Legacy Free Text Pump',
        'remark' => 'Updated remark only',
    ])->assertRedirect();

    $voucher->refresh();
    expect($voucher->pump_vendor_party_id)->toBeNull()
        ->and($voucher->pump_reference)->toBe('Legacy Free Text Pump')
        ->and($voucher->remark)->toBe('Updated remark only');
});

test('payment_context hides parties_store_url when actor lacks party create permission', function () {
    $ctx = brokerWorkspace();
    $hire = brokerCreateLorryHire($ctx);

    // Strip PLATFORM_CREATE while retaining voucher payment context access.
    $permission = Permission::query()
        ->where('code', PermissionCodes::PLATFORM_CREATE)
        ->firstOrFail();
    $role = Role::query()
        ->where('slug', 'customer.admin')
        ->where('domain', PermissionDomain::Customer->value)
        ->firstOrFail();
    RolePermission::query()
        ->where('role_id', $role->id)
        ->where('permission_id', $permission->id)
        ->update([
            'deactivated_at' => now(),
            'deleted_at' => now(),
        ]);
    Cache::flush();

    actAsVoucherOperator($ctx);

    $this->getJson(route('branch.broker.vouchers.payment-context', ['hire_ids' => [$hire->id]]))
        ->assertOk()
        ->assertJsonPath('parties_store_url', null)
        ->assertJsonPath('permissions.can_create_party', false);
});
