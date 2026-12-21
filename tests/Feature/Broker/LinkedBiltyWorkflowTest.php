<?php

/**
 * Legacy reference: legacy/truckbill_broker LinkedBiltyController (create/store/edit/update) and
 * TransporterVoucherController::storeCombinedPayment.
 */

use App\Domains\Auth\WebSessionService;
use App\Domains\Broker\Enums\BookBalanceEntryType;
use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Broker\Enums\VoucherPaymentType;
use App\Domains\Broker\Enums\VoucherStatus;
use App\Domains\Broker\Exceptions\BrokerConflictException;
use App\Domains\Broker\LinkedBilty\LinkedBiltyGroupService;
use App\Domains\Broker\LorryHire\LorryHireCalculationService;
use App\Domains\Broker\LorryHire\LorryHireService;
use App\Domains\Broker\Voucher\TransporterBookBalanceService;
use App\Domains\Broker\Voucher\TransporterVoucherService;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Rbac\PermissionCodes;
use App\Models\CustomerWebSession;
use App\Models\LinkedBiltyGroup;
use App\Models\LinkedBiltyGroupPayment;
use App\Models\LorryHire;
use App\Models\LorryReceipt;
use App\Models\Party;
use App\Models\TransporterBookBalanceEntry;
use App\Models\TransporterVoucher;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditEntry;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/BrokerLorryHireHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
    brokerGrantLorryHirePermissions();
    brokerGrantVoucherPermissions();
    brokerGrantLinkedBiltyPermissions();
    tripGrantMany('customer.admin', [PermissionCodes::LR_VIEW, PermissionCodes::LR_CREATE, PermissionCodes::LR_EDIT]);
    tripGrantMany('customer.viewer', [PermissionCodes::LR_VIEW, PermissionCodes::BROKER_LINKED_BILTY_VIEW]);
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

/**
 * @param  array<string, mixed>  $ctx
 */
function lbwActAs(array $ctx, string $persona = 'member'): User
{
    $actor = $ctx[$persona];
    test()->withoutMiddleware(PreventRequestForgery::class);
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $actor->id)->delete();
    test()->actingAs($actor);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);

    return $actor;
}

/**
 * @param  array<string, mixed>  $ctx
 * @return array{customerA: Party, customerB: Party, consignor: Party, consignee: Party, transporter: Party, vehicle: Vehicle}
 */
function lbwActors(array $ctx): array
{
    $parties = app(PartyService::class);
    $party = fn (string $name, PartyRoleType $role, string $city): Party => $parties->create($ctx['owner'], $ctx['company'], null, [
        'name' => $name.' '.Str::random(4),
        'contact_number' => '98110'.random_int(10000, 99999),
        'state' => 'Gujarat',
        'city' => $city,
        'is_gst_applicable' => false,
    ], [['role' => $role->value]], $name);

    $transporter = $parties->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Linked Owner '.Str::random(4),
        'contact_number' => '9811000004',
        'pan' => 'ABCDE1234F',
        'state' => 'Gujarat',
        'city' => 'Surat',
        'is_gst_applicable' => false,
    ], payeeRolesFor(['pan' => 'ABCDE1234F', 'pan_status' => 'active', 'declaration' => true, 'goods_vehicles_count' => 2]), 'Transporter');

    return [
        'customerA' => $party('Customer A', PartyRoleType::Customer, 'Surat'),
        'customerB' => $party('Customer B', PartyRoleType::Customer, 'Surat'),
        'consignor' => $party('Consignor', PartyRoleType::Customer, 'Surat'),
        'consignee' => $party('Consignee', PartyRoleType::Customer, 'Surat'),
        'transporter' => $transporter,
        'vehicle' => Vehicle::query()->create([
            'company_id' => $ctx['company']->id,
            'registration_number' => 'GJ01'.strtoupper(Str::random(6)),
            'is_active' => true,
            'ownership' => VehicleOwnership::Market->value,
            'owner_party_id' => $transporter->id,
        ]),
    ];
}

/**
 * @param  array<string, mixed>  $ctx
 * @param  array<string, mixed>  $actors
 * @return array<string, mixed>
 */
function lbwCard(array $ctx, array $actors, Party $customer, string $freight, string $lrNumber = ''): array
{
    return [
        'lr_number' => $lrNumber,
        'external_gr_number' => 'GR-'.Str::upper(Str::random(5)),
        'client_invoice_number' => 'INV-'.Str::upper(Str::random(4)),
        'billing_customer_party_id' => $customer->id,
        'consignor_party_id' => $actors['consignor']->id,
        'consignee_party_id' => $actors['consignee']->id,
        'from_text' => 'Ahmedabad',
        'to_text' => 'Mumbai',
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'goods_description' => 'Linked goods',
            'package_count' => 10,
            'actual_weight' => 1000,
            'charged_weight' => 1000,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => $freight,
        ]],
    ];
}

/**
 * @param  array<string, mixed>  $ctx
 * @param  array<string, mixed>  $actors
 * @param  list<array<string, mixed>>  $cards
 * @return array<string, mixed>
 */
function lbwPayload(array $ctx, array $actors, array $cards, array $overrides = []): array
{
    return array_merge([
        'lr_date' => now()->toDateString(),
        'vehicle_id' => $actors['vehicle']->id,
        'intended_payee_type' => 'owner',
        'intended_payee_party_id' => $actors['transporter']->id,
        'driver_name' => 'Ramesh',
        'creation_idempotency_key' => (string) Str::uuid(),
        'lrs' => $cards,
    ], $overrides);
}

/**
 * Creates a two-Bilty Linked Bilty through HTTP (freights 6000 / 4000) and returns it with its Bilties.
 *
 * @param  array<string, mixed>  $ctx
 * @param  array<string, mixed>  $actors
 * @return array{group: LinkedBiltyGroup, receipts: list<LorryReceipt>}
 */
function lbwCreateGroup(array $ctx, array $actors, array $freights = ['6000', '4000']): array
{
    lbwActAs($ctx);
    $cards = array_map(fn (string $freight): array => lbwCard($ctx, $actors, $actors['customerA'], $freight), $freights);
    test()->post(route('branch.broker.linked-bilties.store'), lbwPayload($ctx, $actors, $cards))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $group = LinkedBiltyGroup::query()->where('company_id', $ctx['company']->id)->latest('created_at')->firstOrFail();
    $receipts = LorryReceipt::query()
        ->whereIn('id', $group->members()->pluck('lorry_receipt_id'))
        ->orderBy('lr_number')
        ->get()
        ->all();

    return ['group' => $group, 'receipts' => array_values($receipts)];
}

/**
 * @param  array<string, mixed>  $ctx
 */
function lbwHire(array $ctx, LorryReceipt $receipt): LorryHire
{
    return app(LorryHireService::class)->createFromLorryReceipt($receipt->fresh(), $ctx['member'], [
        'transporter_party_id' => $receipt->intended_payee_party_id,
        'goods_lines' => brokerGoodsPayloadFromLr($receipt->fresh()),
    ]);
}

/**
 * @return array<string, mixed>
 */
function lbwPayPayload(string $amount, array $overrides = []): array
{
    return array_merge([
        'amount' => $amount,
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
        'voucher_date' => now()->toDateString(),
        'idempotency_key' => (string) Str::uuid(),
    ], $overrides);
}

/**
 * Gives a hire a negative remaining balance (an excess paid earlier), as legacy negative Linked members have.
 *
 * @param  array<string, mixed>  $ctx
 */
function lbwMakeNegative(array $ctx, LorryHire $hire, string $excess): void
{
    $outstanding = app(LorryHireCalculationService::class)->summarize($hire->fresh())['outstanding_amount'];
    app(TransporterBookBalanceService::class)->createSignedEntry($ctx['company'], $ctx['branch'], $ctx['owner'], [
        'transporter_party_id' => $hire->transporter_party_id,
        'lorry_hire_id' => $hire->id,
        'amount' => bcmul(bcadd($outstanding, $excess, 2), '-1', 2),
        'entry_type' => BookBalanceEntryType::AuthorizedBalanceTransfer,
        'source_type' => 'test_excess_payment',
        'source_id' => (string) Str::uuid(),
        'remark' => 'Excess paid earlier',
    ]);
}

test('create page offers market vehicles and the two-card minimum', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $actors = lbwActors($ctx);
    lbwActAs($ctx);

    lbwActAs($ctx);
    $this->get(route('branch.broker.linked-bilties.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('broker/linked-bilties/create')
            ->where('mode', 'create')
            ->where('limits.min_members', 2)
            ->where('formOptions.vehicles', fn ($vehicles): bool => collect($vehicles)->pluck('id')->contains($actors['vehicle']->id)
                && collect($vehicles)->every(fn (array $vehicle): bool => $vehicle['ownership'] === VehicleOwnership::Market->value)));
});

test('store creates every Bilty with shared transport details and independent consignments atomically', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $actors = lbwActors($ctx);
    lbwActAs($ctx);

    $payload = lbwPayload($ctx, $actors, [
        lbwCard($ctx, $actors, $actors['customerA'], '6000', 'LNK-001'),
        lbwCard($ctx, $actors, $actors['customerB'], '4000', 'LNK-002'),
        lbwCard($ctx, $actors, $actors['customerA'], '2500', 'LNK-003'),
    ]);
    $response = $this->post(route('branch.broker.linked-bilties.store'), $payload);

    $group = LinkedBiltyGroup::query()->where('company_id', $ctx['company']->id)->sole();
    $response->assertRedirect(route('branch.broker.linked-bilties.show', [$group]))->assertSessionHas('success');

    $receipts = LorryReceipt::query()->whereIn('lr_number', ['LNK-001', 'LNK-002', 'LNK-003'])->orderBy('lr_number')->get();
    expect($receipts)->toHaveCount(3)
        ->and($group->members()->count())->toBe(3)
        ->and((float) $group->total_amount)->toBe(12500.0)
        ->and($group->payee_party_id)->toBe($actors['transporter']->id)
        ->and($receipts->pluck('vehicle_id')->unique()->all())->toBe([$actors['vehicle']->id])
        ->and($receipts->pluck('intended_payee_party_id')->unique()->all())->toBe([$actors['transporter']->id])
        ->and($receipts->pluck('workflow_context')->unique()->all())->toEqual([LrWorkflowContext::Broker])
        ->and($receipts->pluck('billing_customer_party_id')->all())
        ->toBe([$actors['customerA']->id, $actors['customerB']->id, $actors['customerA']->id])
        ->and(AuditEntry::query()->where('subject_type', LinkedBiltyGroup::class)->where('subject_id', $group->id)
            ->where('action', AuditAction::Created->value)->exists())->toBeTrue();
});

test('store allocates distinct automatic Bilty numbers when numbers are left blank', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $actors = lbwActors($ctx);

    ['receipts' => $receipts] = lbwCreateGroup($ctx, $actors);

    expect(collect($receipts)->pluck('lr_number')->filter()->unique())->toHaveCount(2);
});

test('store rejects duplicate Bilty numbers and rolls back every card', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $actors = lbwActors($ctx);
    lbwActAs($ctx);

    lbwActAs($ctx);
    $this->from(route('branch.broker.linked-bilties.create'))
        ->post(route('branch.broker.linked-bilties.store'), lbwPayload($ctx, $actors, [
            lbwCard($ctx, $actors, $actors['customerA'], '6000', 'DUP-1'),
            lbwCard($ctx, $actors, $actors['customerA'], '4000', 'DUP-1'),
        ]))
        ->assertRedirect(route('branch.broker.linked-bilties.create'))
        ->assertSessionHasErrors();

    lbwActAs($ctx);
    $this->post(route('branch.broker.linked-bilties.store'), lbwPayload($ctx, $actors, [
        lbwCard($ctx, $actors, $actors['customerA'], '6000', 'EXIST-1'),
        lbwCard($ctx, $actors, $actors['customerA'], '4000', 'EXIST-2'),
    ]))->assertSessionHasNoErrors();

    lbwActAs($ctx);
    $this->post(route('branch.broker.linked-bilties.store'), lbwPayload($ctx, $actors, [
        lbwCard($ctx, $actors, $actors['customerA'], '6000', 'FRESH-1'),
        lbwCard($ctx, $actors, $actors['customerA'], '4000', 'EXIST-2'),
    ]))->assertSessionHasErrors();

    expect(LorryReceipt::query()->where('lr_number', 'FRESH-1')->exists())->toBeFalse()
        ->and(LorryReceipt::query()->where('lr_number', 'DUP-1')->exists())->toBeFalse()
        ->and(LinkedBiltyGroup::query()->where('company_id', $ctx['company']->id)->count())->toBe(1);
});

test('store requires consignor and consignee on every card', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $actors = lbwActors($ctx);
    lbwActAs($ctx);

    $second = lbwCard($ctx, $actors, $actors['customerA'], '4000');
    $second['consignee_party_id'] = null;

    lbwActAs($ctx);
    $this->post(route('branch.broker.linked-bilties.store'), lbwPayload($ctx, $actors, [
        lbwCard($ctx, $actors, $actors['customerA'], '6000'),
        $second,
    ]))->assertSessionHasErrors('lrs.1.consignee_party_id');

    expect(LorryReceipt::query()->where('company_id', $ctx['company']->id)->count())->toBe(0);
});

test('Linked Bilty goods accept blank Units except for the Per Unit rate type', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $actors = lbwActors($ctx);

    $perUnit = lbwCard($ctx, $actors, $actors['customerA'], '40');
    $perUnit['goods'][0]['package_count'] = null;
    $perUnit['goods'][0]['freight_rate_type'] = FreightRateType::PerPackageUnit->value;

    lbwActAs($ctx);
    $this->post(route('branch.broker.linked-bilties.store'), lbwPayload($ctx, $actors, [
        lbwCard($ctx, $actors, $actors['customerA'], '6000'),
        $perUnit,
    ]))->assertSessionHasErrors('lrs.1.goods.0.package_count');

    $blankUnits = lbwCard($ctx, $actors, $actors['customerA'], '4000');
    $blankUnits['goods'][0]['package_count'] = null;

    lbwActAs($ctx);
    $this->post(route('branch.broker.linked-bilties.store'), lbwPayload($ctx, $actors, [
        lbwCard($ctx, $actors, $actors['customerA'], '6000'),
        $blankUnits,
    ]))->assertSessionHasNoErrors()->assertRedirect();

    $group = LinkedBiltyGroup::query()->where('company_id', $ctx['company']->id)->sole();
    expect((float) $group->total_amount)->toBe(10000.0);
});

test('a repeated create submission returns the same Linked Bilty', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $actors = lbwActors($ctx);
    $payload = lbwPayload($ctx, $actors, [
        lbwCard($ctx, $actors, $actors['customerA'], '6000'),
        lbwCard($ctx, $actors, $actors['customerA'], '4000'),
    ]);

    lbwActAs($ctx);
    $this->post(route('branch.broker.linked-bilties.store'), $payload)->assertSessionHasNoErrors();
    lbwActAs($ctx);
    $this->post(route('branch.broker.linked-bilties.store'), $payload)->assertSessionHasNoErrors();

    expect(LinkedBiltyGroup::query()->where('company_id', $ctx['company']->id)->count())->toBe(1)
        ->and(LorryReceipt::query()->where('company_id', $ctx['company']->id)->count())->toBe(2);
});

test('store rejects own fleet vehicles and viewers', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $actors = lbwActors($ctx);
    $own = Vehicle::query()->create([
        'company_id' => $ctx['company']->id,
        'registration_number' => 'GJ05'.strtoupper(Str::random(6)),
        'is_active' => true,
        'ownership' => VehicleOwnership::Own->value,
    ]);
    $cards = [lbwCard($ctx, $actors, $actors['customerA'], '6000'), lbwCard($ctx, $actors, $actors['customerA'], '4000')];

    lbwActAs($ctx);
    $this->post(route('branch.broker.linked-bilties.store'), lbwPayload($ctx, $actors, $cards, ['vehicle_id' => $own->id]))
        ->assertSessionHasErrors();

    lbwActAs($ctx, 'viewer');
    $this->post(route('branch.broker.linked-bilties.store'), lbwPayload($ctx, $actors, $cards))->assertForbidden();

    expect(LorryReceipt::query()->where('company_id', $ctx['company']->id)->count())->toBe(0);
});

test('Bilty edit of a linked member opens Linked edit with current values', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $actors = lbwActors($ctx);
    ['group' => $group, 'receipts' => $receipts] = lbwCreateGroup($ctx, $actors);

    lbwActAs($ctx);
    $this->get(route('branch.lorry-receipts.edit', [$receipts[0]]))
        ->assertRedirect(route('branch.broker.linked-bilties.edit', [$group]));

    lbwActAs($ctx);
    $this->get(route('branch.broker.linked-bilties.edit', [$group]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('broker/linked-bilties/edit')
            ->where('mode', 'edit')
            ->where('editBlockReason', null)
            ->has('values.lrs', 2)
            ->where('values.vehicle.id', $actors['vehicle']->id));
});

test('Linked edit applies shared details to every member, keeps identities and is audited', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $actors = lbwActors($ctx);
    ['group' => $group, 'receipts' => $receipts] = lbwCreateGroup($ctx, $actors);

    $cards = array_map(fn (LorryReceipt $receipt): array => array_merge(
        lbwCard($ctx, $actors, $actors['customerA'], '5000', $receipt->lr_number),
        ['lorry_receipt_id' => $receipt->id],
    ), $receipts);
    $cards[1]['billing_customer_party_id'] = $actors['customerB']->id;
    $newDate = now()->subDay()->toDateString();

    lbwActAs($ctx);
    $this->put(route('branch.broker.linked-bilties.update', [$group]), [
        ...lbwPayload($ctx, $actors, $cards, ['lr_date' => $newDate, 'driver_name' => 'Suresh']),
        'edit_remark' => '',
    ])->assertSessionHasErrors('edit_remark');

    lbwActAs($ctx);
    $this->put(route('branch.broker.linked-bilties.update', [$group]), [
        ...lbwPayload($ctx, $actors, $cards, ['lr_date' => $newDate, 'driver_name' => 'Suresh']),
        'edit_remark' => 'Customer correction',
    ])->assertSessionHasNoErrors()->assertRedirect(route('branch.broker.linked-bilties.show', [$group]));

    $fresh = collect($receipts)->map(fn (LorryReceipt $receipt): LorryReceipt => $receipt->fresh());
    expect($fresh->map(fn (LorryReceipt $receipt): string => (string) $receipt->lr_date?->toDateString())->unique()->all())->toBe([$newDate])
        ->and($fresh->pluck('lr_number')->all())->toBe(collect($receipts)->pluck('lr_number')->all())
        ->and($fresh[1]->billing_customer_party_id)->toBe($actors['customerB']->id)
        ->and((float) $group->fresh()->total_amount)->toBe(10000.0)
        ->and($group->fresh()->driver_name)->toBe('Suresh')
        ->and(AuditEntry::query()->where('subject_type', LinkedBiltyGroup::class)->where('subject_id', $group->id)
            ->where('action', AuditAction::Updated->value)->where('remark', 'like', '%Customer correction%')->exists())->toBeTrue();
});

test('Linked edit cannot add or remove members and is blocked once a member leaves Pending', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $actors = lbwActors($ctx);
    ['group' => $group, 'receipts' => $receipts] = lbwCreateGroup($ctx, $actors);
    $card = fn (LorryReceipt $receipt): array => array_merge(
        lbwCard($ctx, $actors, $actors['customerA'], '5000', $receipt->lr_number),
        ['lorry_receipt_id' => $receipt->id],
    );

    lbwActAs($ctx);
    $this->put(route('branch.broker.linked-bilties.update', [$group]), [
        ...lbwPayload($ctx, $actors, [$card($receipts[0]), $card($receipts[0])]),
        'edit_remark' => 'Remove one',
    ])->assertSessionHasErrors();

    LorryReceipt::query()->whereKey($receipts[1]->id)->update(['status' => LrStatus::Delivered->value]);

    lbwActAs($ctx);
    $this->put(route('branch.broker.linked-bilties.update', [$group]), [
        ...lbwPayload($ctx, $actors, [$card($receipts[0]), $card($receipts[1])]),
        'edit_remark' => 'After delivery',
    ])->assertSessionHasErrors('lrs');

    expect((float) $group->fresh()->total_amount)->toBe(10000.0);
});

test('individual Bilty edit cannot change shared Linked details', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $actors = lbwActors($ctx);
    ['receipts' => $receipts] = lbwCreateGroup($ctx, $actors);

    expect(fn () => app(LinkedBiltyGroupService::class)->assertMemberSharedFieldsUnchanged(
        $receipts[0],
        ['lr_date' => now()->subDays(3)->toDateString(), 'intended_payee_type' => 'owner', 'intended_payee_party_id' => $actors['transporter']->id],
    ))->toThrow(ValidationException::class, 'Linked Bilty Edit');
});

test('registers show the linked indicator, Add Linked Bilty and the Combined Payment action', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $actors = lbwActors($ctx);
    ['group' => $group, 'receipts' => $receipts] = lbwCreateGroup($ctx, $actors);
    lbwHire($ctx, $receipts[0]);
    lbwHire($ctx, $receipts[1]);

    lbwActAs($ctx);
    $this->get(route('branch.lorry-receipts.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('linkedCreateUrl', route('branch.broker.linked-bilties.create', absolute: false))
            ->has('lorryReceipts.data', 2)
            ->where('lorryReceipts.data.0.linked_group.id', $group->id));

    lbwActAs($ctx);
    $this->get(route('branch.broker.lorry-hires.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('lorryHires.data.0.linked_group.id', $group->id)
            ->where('lorryHires.data.0.payable', false)
            ->where('lorryHires.data.0.linked_group.combined_payment_url', fn (?string $url): bool => str_contains((string) $url, 'pay=1')));
});

test('linked member hires cannot be paid individually', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $actors = lbwActors($ctx);
    ['receipts' => $receipts] = lbwCreateGroup($ctx, $actors);
    $hire = lbwHire($ctx, $receipts[0]);

    expect(fn () => app(TransporterVoucherService::class)->createForLorryHire($hire, $ctx['member'], [
        'amount' => '100.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
    ]))->toThrow(BrokerConflictException::class, 'Combined Payment');
});

test('combined payment splits proportionally into vouchers linked by one payment record', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $actors = lbwActors($ctx);
    ['group' => $group, 'receipts' => $receipts] = lbwCreateGroup($ctx, $actors);
    $hireA = lbwHire($ctx, $receipts[0]);
    $hireB = lbwHire($ctx, $receipts[1]);

    lbwActAs($ctx);
    $this->getJson(route('branch.broker.linked-bilties.pay.context', [$group]))
        ->assertOk()
        ->assertJsonPath('group_payable', '10000.00')
        ->assertJsonCount(2, 'members')
        ->assertJsonFragment(['value' => VoucherPaymentMode::PaidToPump->value, 'initial_status_label' => VoucherStatus::Pending->label()])
        ->assertJsonFragment(['value' => VoucherPaymentMode::AdjustInAdvance->value, 'initial_status_label' => VoucherStatus::InProgress->label()]);

    lbwActAs($ctx);
    $this->postJson(route('branch.broker.linked-bilties.pay.preview', [$group]), ['amount' => '2500'])
        ->assertOk()
        ->assertJsonPath('payment_amount', '2500.00')
        ->assertJsonPath('offset_amount', '0.00');

    $key = (string) Str::uuid();
    lbwActAs($ctx);
    $this->post(route('branch.broker.linked-bilties.pay.store', [$group]), lbwPayPayload('2500', ['idempotency_key' => $key]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('branch.broker.linked-bilties.show', [$group]));
    lbwActAs($ctx);
    $this->post(route('branch.broker.linked-bilties.pay.store', [$group]), lbwPayPayload('2500', ['idempotency_key' => $key]))
        ->assertSessionHasNoErrors();

    $payment = LinkedBiltyGroupPayment::query()->where('linked_bilty_group_id', $group->id)->sole();
    $vouchers = TransporterVoucher::query()->where('linked_bilty_group_payment_id', $payment->id)->get()->keyBy('lorry_hire_id');

    expect($payment->amount)->toBe('2500.00')
        ->and($vouchers)->toHaveCount(2)
        ->and($vouchers[$hireA->id]->amount)->toBe('1500.00')
        ->and($vouchers[$hireB->id]->amount)->toBe('1000.00')
        ->and($vouchers->every(fn (TransporterVoucher $voucher): bool => $voucher->status === VoucherStatus::InProgress
            && $voucher->linked_bilty_group_id === $group->id))->toBeTrue();
});

test('a negative member is settled against its siblings and never becomes a negative voucher', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $actors = lbwActors($ctx);
    ['group' => $group, 'receipts' => $receipts] = lbwCreateGroup($ctx, $actors);
    $hireA = lbwHire($ctx, $receipts[0]);
    $hireB = lbwHire($ctx, $receipts[1]);
    lbwMakeNegative($ctx, $hireB, '1000.00');

    lbwActAs($ctx);
    $this->postJson(route('branch.broker.linked-bilties.pay.preview', [$group]), ['amount' => '2500'])
        ->assertOk()
        ->assertJsonPath('group_payable', '5000.00')
        ->assertJsonPath('offset_amount', '500.00');

    lbwActAs($ctx);
    $this->post(route('branch.broker.linked-bilties.pay.store', [$group]), lbwPayPayload('2500'))->assertSessionHasNoErrors();

    $payment = LinkedBiltyGroupPayment::query()->where('linked_bilty_group_id', $group->id)->sole();
    $vouchers = TransporterVoucher::query()->where('linked_bilty_group_payment_id', $payment->id)->get();
    $offsets = TransporterBookBalanceEntry::query()
        ->where('source_type', TransporterBookBalanceService::SOURCE_LINKED_OFFSET)
        ->get()
        ->keyBy('lorry_hire_id');
    $calculations = app(LorryHireCalculationService::class);

    expect($vouchers)->toHaveCount(1)
        ->and($vouchers->first()->lorry_hire_id)->toBe($hireA->id)
        ->and($vouchers->first()->amount)->toBe('2500.00')
        ->and($payment->offset_amount)->toBe('500.00')
        ->and($offsets[$hireA->id]->amount)->toBe('-500.00')
        ->and($offsets[$hireB->id]->amount)->toBe('500.00')
        ->and($calculations->summarize($hireA->fresh())['remaining_payable'])->toBe('3000.00')
        ->and($calculations->summarize($hireB->fresh())['outstanding_amount'])->toBe('-500.00');

    $settlement = $calculations->cancellationSettlement($hireB->fresh());
    expect($settlement['eligible_paid_voucher_settlement'])->toBe('0.00');
});

test('combined payment rejects over-payment, missing hires, mixed payees and missing bank account', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $actors = lbwActors($ctx);
    ['group' => $group, 'receipts' => $receipts] = lbwCreateGroup($ctx, $actors);
    $hireA = lbwHire($ctx, $receipts[0]);

    lbwActAs($ctx);
    $this->post(route('branch.broker.linked-bilties.pay.store', [$group]), lbwPayPayload('100'))
        ->assertSessionHasErrors(['amount' => 'Create the Lorry Hire for Bilty '.$receipts[1]->lr_number.' before Combined Payment.']);

    $hireB = lbwHire($ctx, $receipts[1]);
    lbwActAs($ctx);
    $this->post(route('branch.broker.linked-bilties.pay.store', [$group]), lbwPayPayload('10000.01'))
        ->assertSessionHasErrors('amount');
    // Pending Bank Combined Payments may omit Bank Account at create; Mark as Paid still requires it.
    lbwActAs($ctx);
    $this->post(
        route('branch.broker.linked-bilties.pay.store', [$group]),
        lbwPayPayload('100', [
            'payment_mode' => VoucherPaymentMode::Bank->value,
            'idempotency_key' => (string) Str::uuid(),
        ]),
    )->assertSessionHasNoErrors();
    $bankPayment = LinkedBiltyGroupPayment::query()->where('linked_bilty_group_id', $group->id)->sole();
    expect($bankPayment->bank_cash_account_id)->toBeNull()
        ->and($bankPayment->payment_mode)->toBe(VoucherPaymentMode::Bank);

    lbwActAs($ctx);
    $this->post(route('branch.broker.linked-bilties.payments.status', [$group, $bankPayment]), [
        'status' => VoucherStatus::InProgress->value,
    ])->assertSessionHasNoErrors();
    lbwActAs($ctx);
    $this->post(route('branch.broker.linked-bilties.payments.status', [$group, $bankPayment]), [
        'status' => VoucherStatus::Paid->value,
    ])->assertSessionHasErrors(['bank_cash_account_id' => 'Select the Bank Account used for this payment.']);

    $other = brokerCreateTransporterAndMarketVehicle($ctx)['transporter'];
    LorryHire::query()->whereKey($hireB->id)->update(['transporter_party_id' => $other->id]);
    lbwActAs($ctx);
    $this->post(route('branch.broker.linked-bilties.pay.store', [$group]), lbwPayPayload('100', [
        'idempotency_key' => (string) Str::uuid(),
    ]))->assertSessionHasErrors('amount');
});

test('another company cannot open or pay a Linked Bilty', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $actors = lbwActors($ctx);
    ['group' => $group, 'receipts' => $receipts] = lbwCreateGroup($ctx, $actors);
    lbwHire($ctx, $receipts[0]);
    lbwHire($ctx, $receipts[1]);

    TenantContextHolder::clear();
    $foreign = brokerWorkspace();
    tripActivate($foreign['company'], $foreign['branch']);

    lbwActAs($foreign);
    expect($this->get(route('branch.broker.linked-bilties.show', [$group]))->status())->toBeIn([403, 404]);
    lbwActAs($foreign);
    expect($this->post(route('branch.broker.linked-bilties.pay.store', [$group]), lbwPayPayload('100'))->status())->toBeIn([403, 404]);
    expect(LinkedBiltyGroupPayment::query()->count())->toBe(0);
});

test('combined payment status moves every voucher together and posts once', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $actors = lbwActors($ctx);
    ['group' => $group, 'receipts' => $receipts] = lbwCreateGroup($ctx, $actors);
    lbwHire($ctx, $receipts[0]);
    lbwHire($ctx, $receipts[1]);

    $cashAccount = brokerCashAccount($ctx, 'Linked Combined Cash');

    lbwActAs($ctx);
    $this->post(route('branch.broker.linked-bilties.pay.store', [$group]), lbwPayPayload('2500'))->assertSessionHasNoErrors();
    $payment = LinkedBiltyGroupPayment::query()->where('linked_bilty_group_id', $group->id)->sole();

    lbwActAs($ctx);
    $this->get(route('branch.broker.linked-bilties.show', [$group]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('broker/linked-bilties/show')
            ->has('group.members', 2)
            ->where('payments.0.id', $payment->id)
            ->where('payments.0.next_status', VoucherStatus::Paid->value));

    lbwActAs($ctx);
    $this->post(route('branch.broker.linked-bilties.payments.status', [$group, $payment]), [
        'status' => VoucherStatus::Paid->value,
        'bank_cash_account_id' => $cashAccount->id,
    ])->assertSessionHasNoErrors();

    expect(TransporterVoucher::query()->where('linked_bilty_group_payment_id', $payment->id)->pluck('status')->unique()->all())
        ->toEqual([VoucherStatus::Paid]);

    lbwActAs($ctx);
    $this->post(route('branch.broker.linked-bilties.payments.status', [$group, $payment]), [
        'status' => VoucherStatus::Paid->value,
        'bank_cash_account_id' => $cashAccount->id,
    ])->assertSessionHasErrors('status');
});
