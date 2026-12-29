<?php

/**
 * Legacy reference:
 * - legacy/truckbill_broker/tests/Feature/LR/LorryReceiptTest.php (LEG-BRO-00266 .. LEG-BRO-00282)
 * - legacy/truckbill_broker/tests/Feature/LR/LorryReceiptDeleteCascadeTest.php (LEG-BRO-00283 .. LEG-BRO-00287)
 */

use App\Domains\Auth\WebSessionService;
use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Broker\Enums\VoucherPaymentType;
use App\Domains\Broker\Enums\VoucherStatus;
use App\Domains\Broker\LorryHire\LorryHireCalculationService;
use App\Domains\Broker\LorryHire\LorryHireCancellationService;
use App\Domains\Broker\LorryHire\LorryHireRevisionService;
use App\Domains\Broker\LorryHire\LorryHireService;
use App\Domains\Broker\Voucher\TransporterVoucherService;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\Rbac\PermissionCodes;
use App\Models\CustomerWebSession;
use App\Models\LinkedBiltyGroup;
use App\Models\LinkedBiltyGroupMember;
use App\Models\LorryReceipt;
use App\Models\Party;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/BrokerLorryHireHelpers.php';
require_once __DIR__.'/../../Support/RbacPersonaHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
    brokerGrantLorryHirePermissions();
    brokerGrantVoucherPermissions();
    brokerGrantLinkedBiltyPermissions();
    foreach ([
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
        PermissionCodes::LR_EDIT,
        PermissionCodes::LR_DELETE,
        PermissionCodes::LR_CANCEL,
        PermissionCodes::BROKER_VOUCHER_VIEW,
        PermissionCodes::BROKER_VOUCHER_CREATE,
    ] as $code) {
        tripGrant('customer.admin', $code);
    }
    tripGrant('customer.operator', PermissionCodes::LR_VIEW);
    tripGrant('customer.viewer', PermissionCodes::LR_VIEW);
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
    TenantContextHolder::clear();
});

/**
 * @param  array<string, mixed>  $ctx
 */
function lrParityActAs(array $ctx, string|User $user = 'member'): User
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
 * @param  array<string, mixed>  $ctx
 * @return array{customer: Party, consignor: Party, consignee: Party, transporter: Party, vehicle: Vehicle}
 */
function lrParitySeedActors(array $ctx, bool $declaration = true, ?string $pan = 'ABCDE1234F'): array
{
    $parties = app(PartyService::class);
    $customer = $parties->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Customer '.Str::random(4),
        'contact_number' => '9811000001',
        'state' => 'Gujarat',
        'city' => 'Ahmedabad',
        'is_gst_applicable' => false,
    ], [['role' => PartyRoleType::Customer->value]], 'Customer');
    $consignor = $parties->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Consignor '.Str::random(4),
        'contact_number' => '9811000002',
        'state' => 'Gujarat',
        'city' => 'Ahmedabad',
        'is_gst_applicable' => false,
    ], [['role' => PartyRoleType::Customer->value]], 'Consignor');
    $consignee = $parties->create($ctx['owner'], $ctx['company'], null, [
        'name' => 'Consignee '.Str::random(4),
        'contact_number' => '9811000003',
        'state' => 'Maharashtra',
        'city' => 'Mumbai',
        'is_gst_applicable' => false,
    ], [['role' => PartyRoleType::Customer->value]], 'Consignee');

    $transporterAttrs = [
        'name' => 'Transporter '.Str::random(4),
        'contact_number' => '9811000004',
        'state' => 'Gujarat',
        'city' => 'Surat',
        'is_gst_applicable' => false,
    ];
    if ($pan !== null) {
        $transporterAttrs['pan'] = $pan;
    }

    $transporter = $parties->create($ctx['owner'], $ctx['company'], null, $transporterAttrs, payeeRolesFor([
        'pan' => $pan,
        'pan_status' => $pan !== null ? 'active' : 'missing',
        'declaration' => $declaration,
        'goods_vehicles_count' => $declaration ? 2 : 0,
    ]), 'Transporter');

    $vehicle = Vehicle::query()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => null,
        'registration_number' => 'GJ01'.strtoupper(Str::random(6)),
        'is_active' => true,
        'ownership' => VehicleOwnership::Market->value,
        'owner_party_id' => $transporter->id,
    ]);

    return compact('customer', 'consignor', 'consignee', 'transporter', 'vehicle');
}

/**
 * @param  array<string, mixed>  $ctx
 * @param  array<string, mixed>  $actors
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function lrParityPayload(array $ctx, array $actors, array $overrides = []): array
{
    return array_merge([
        'workflow_context' => LrWorkflowContext::Broker->value,
        'vehicle_id' => $actors['vehicle']->id,
        'number_mode' => 'manual',
        'lr_number' => 'LR-'.Str::upper(Str::random(6)),
        'external_gr_number' => 'GR-'.Str::upper(Str::random(6)),
        'client_invoice_number' => 'INV-001',
        'lr_date' => now()->toDateString(),
        'from_text' => 'Ahmedabad',
        'to_text' => 'Mumbai',
        'consignor_party_id' => $actors['consignor']->id,
        'consignee_party_id' => $actors['consignee']->id,
        'billing_customer_party_id' => $actors['customer']->id,
        'intended_payee_type' => 'owner',
        'intended_payee_party_id' => $actors['transporter']->id,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Cement',
            'package_count' => 1,
            'actual_weight' => 10,
            'charged_weight' => 10,
            'freight_rate_type' => FreightRateType::PerActualWeight->value,
            'rate_semantics' => 'weight_kg',
            'freight_rate' => 1000,
        ]],
    ], $overrides);
}

/**
 * Linked Bilty create payload: shared transport details plus one consignment card per LR number.
 *
 * @param  list<string>  $lrNumbers
 * @return array<string, mixed>
 */
function lrParityLinkedPayload(array $ctx, array $actors, array $lrNumbers): array
{
    return [
        'lr_date' => now()->toDateString(),
        'vehicle_id' => $actors['vehicle']->id,
        'intended_payee_type' => 'owner',
        'intended_payee_party_id' => $actors['transporter']->id,
        'lrs' => array_map(fn (string $lrNumber): array => Arr::only(lrParityPayload($ctx, $actors, ['lr_number' => $lrNumber]), [
            'lr_number', 'external_gr_number', 'client_invoice_number', 'from_text', 'to_text',
            'consignor_party_id', 'consignee_party_id', 'billing_customer_party_id', 'goods',
        ]), $lrNumbers),
    ];
}

test('[LEG-BRO-00266] store creates lorry receipt', function () {
    $ctx = brokerWorkspace();
    $actors = lrParitySeedActors($ctx);
    lrParityActAs($ctx, 'member');

    $payload = lrParityPayload($ctx, $actors, ['lr_number' => 'LR001']);
    $response = $this->post(route('branch.lorry-receipts.store'), $payload);

    $lr = LorryReceipt::query()->where('lr_number', 'LR001')->firstOrFail();
    $response->assertRedirect(route('branch.lorry-receipts.show', [$lr]));

    expect($lr->company_id)->toBe($ctx['company']->id)
        ->and($lr->billing_customer_party_id)->toBe($actors['customer']->id)
        ->and((float) $lr->freight_total)->toBe(10000.0);
});

test('[LEG-BRO-00267] store rejects duplicate manual lr number within company', function () {
    $ctx = brokerWorkspace();
    $actors = lrParitySeedActors($ctx);
    lrParityActAs($ctx, 'member');

    $payload = lrParityPayload($ctx, $actors, ['lr_number' => 'LR-DUP-001']);
    $this->post(route('branch.lorry-receipts.store'), $payload)->assertRedirect();

    lrParityActAs($ctx, 'member');
    $this->from(route('branch.lorry-receipts.create'))
        ->post(route('branch.lorry-receipts.store'), $payload)
        ->assertRedirect(route('branch.lorry-receipts.create'))
        ->assertSessionHasErrors('lr_number');
});

test('[LEG-BRO-00269] store rejects duplicate lr number while allowing duplicate client invoice number', function () {
    $ctx = brokerWorkspace();
    $actors = lrParitySeedActors($ctx);
    lrParityActAs($ctx, 'member');

    $this->post(route('branch.lorry-receipts.store'), lrParityPayload($ctx, $actors, [
        'lr_number' => 'LR-UNIQ-001',
        'client_invoice_number' => 'CINV-SHARED-001',
    ]))->assertRedirect();

    lrParityActAs($ctx, 'member');
    $this->post(route('branch.lorry-receipts.store'), lrParityPayload($ctx, $actors, [
        'lr_number' => 'LR-UNIQ-002',
        'client_invoice_number' => 'CINV-SHARED-001',
    ]))->assertRedirect()
        ->assertSessionHasNoErrors();

    lrParityActAs($ctx, 'member');
    $this->from(route('branch.lorry-receipts.create'))
        ->post(route('branch.lorry-receipts.store'), lrParityPayload($ctx, $actors, [
            'lr_number' => 'LR-UNIQ-001',
            'client_invoice_number' => 'CINV-SHARED-001',
        ]))->assertSessionHasErrors('lr_number');
});

test('[LEG-BRO-00270] store requires agency payee for market truck without owner', function () {
    $ctx = brokerWorkspace();
    $actors = lrParitySeedActors($ctx);
    $actors['vehicle']->forceFill(['owner_party_id' => null])->save();
    lrParityActAs($ctx, 'member');

    $this->from(route('branch.lorry-receipts.create'))
        ->post(route('branch.lorry-receipts.store'), lrParityPayload($ctx, $actors, [
            'lr_number' => 'LR-OWNERLESS-ERR',
            'intended_payee_type' => 'owner',
        ]))
        ->assertSessionHasErrors('intended_payee_party_id');

    lrParityActAs($ctx, 'member');
    $this->post(route('branch.lorry-receipts.store'), lrParityPayload($ctx, $actors, [
        'lr_number' => 'LR-AGENCY-001',
        'intended_payee_type' => 'agency',
        'intended_payee_party_id' => $actors['transporter']->id,
    ]))->assertRedirect();

    $lr = LorryReceipt::query()->where('lr_number', 'LR-AGENCY-001')->firstOrFail();
    expect($lr->intended_payee_type)->toBe('agency')
        ->and($lr->intended_payee_party_id)->toBe($actors['transporter']->id);
});

test('[LEG-BRO-00271] manual lr numbering enforces company uniqueness while permitting duplicate client invoice numbers', function () {
    $ctx = brokerWorkspace();
    $actors = lrParitySeedActors($ctx);
    lrParityActAs($ctx, 'member');

    $this->post(route('branch.lorry-receipts.store'), lrParityPayload($ctx, $actors, [
        'lr_number' => 'LR-CHK-001',
        'client_invoice_number' => 'INV-CHK-001',
    ]))->assertRedirect();

    lrParityActAs($ctx, 'member');
    $this->from(route('branch.lorry-receipts.create'))
        ->post(route('branch.lorry-receipts.store'), lrParityPayload($ctx, $actors, [
            'lr_number' => 'LR-CHK-001',
            'client_invoice_number' => 'INV-CHK-001',
        ]))->assertSessionHasErrors('lr_number');

    lrParityActAs($ctx, 'member');
    $this->post(route('branch.lorry-receipts.store'), lrParityPayload($ctx, $actors, [
        'lr_number' => 'LR-CHK-002',
        'client_invoice_number' => 'INV-CHK-001',
    ]))->assertRedirect()->assertSessionHasNoErrors();
});

test('[LEG-BRO-00272] linked bilty store creates group with shared group id across at least two lrs', function () {
    $ctx = brokerWorkspace();
    $actors = lrParitySeedActors($ctx);
    tripActivate($ctx['company'], $ctx['branch']);
    lrParityActAs($ctx, 'member');
    $this->post(route('branch.broker.linked-bilties.store'), lrParityLinkedPayload($ctx, $actors, ['LRB001', 'LRB002']))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $lr1 = LorryReceipt::query()->where('company_id', $ctx['company']->id)->where('lr_number', 'LRB001')->firstOrFail();
    $lr2 = LorryReceipt::query()->where('company_id', $ctx['company']->id)->where('lr_number', 'LRB002')->firstOrFail();

    $group = LinkedBiltyGroup::query()->where('company_id', $ctx['company']->id)->firstOrFail();
    expect(LinkedBiltyGroupMember::query()->where('linked_bilty_group_id', $group->id)->pluck('lorry_receipt_id')->all())
        ->toEqualCanonicalizing([$lr1->id, $lr2->id]);
});

test('[LEG-BRO-00273] linked bilty store rejects fewer than two lrs', function () {
    $ctx = brokerWorkspace();
    $actors = lrParitySeedActors($ctx);
    tripActivate($ctx['company'], $ctx['branch']);

    lrParityActAs($ctx, 'member');

    $this->from(route('branch.broker.linked-bilties.create'))
        ->post(route('branch.broker.linked-bilties.store'), lrParityLinkedPayload($ctx, $actors, ['LRB-SINGLE']))
        ->assertRedirect(route('branch.broker.linked-bilties.create'))
        ->assertSessionHasErrors('lrs');

    expect(LinkedBiltyGroup::query()->where('company_id', $ctx['company']->id)->count())->toBe(0)
        ->and(LorryReceipt::query()->where('company_id', $ctx['company']->id)->count())->toBe(0);
});

test('[LEG-BRO-00274] linked bilty show returns grouped member results', function () {
    $ctx = brokerWorkspace();
    $actors = lrParitySeedActors($ctx);
    tripActivate($ctx['company'], $ctx['branch']);
    lrParityActAs($ctx, 'member');
    $this->post(route('branch.broker.linked-bilties.store'), lrParityLinkedPayload($ctx, $actors, ['LRX1', 'LRX2']))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $lr1 = LorryReceipt::query()->where('company_id', $ctx['company']->id)->where('lr_number', 'LRX1')->firstOrFail();
    $lr2 = LorryReceipt::query()->where('company_id', $ctx['company']->id)->where('lr_number', 'LRX2')->firstOrFail();

    $group = LinkedBiltyGroup::query()->where('company_id', $ctx['company']->id)->firstOrFail();

    lrParityActAs($ctx, 'member');
    $this->get(route('branch.broker.linked-bilties.show', [$group]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('broker/linked-bilties/show')
            ->has('group.members', 2));
});

test('[LEG-BRO-00275] admin and operator can access lorry receipts index', function () {
    $ctx = brokerWorkspace();
    $operator = rbacBranchPersona($ctx, 'customer.operator');

    lrParityActAs($ctx, 'member');
    $this->get(route('branch.lorry-receipts.index'))->assertOk();

    lrParityActAs($ctx, $operator);
    $this->get(route('branch.lorry-receipts.index'))->assertOk();
});

test('[LEG-BRO-00276] admin can edit update and destroy while operator without permissions is forbidden', function () {
    $ctx = brokerWorkspace();
    $actors = lrParitySeedActors($ctx);
    $operator = rbacBranchPersona($ctx, 'customer.operator');

    lrParityActAs($ctx, 'member');
    $payload = lrParityPayload($ctx, $actors, ['lr_number' => 'LR-RBAC-001']);
    $this->post(route('branch.lorry-receipts.store'), $payload)->assertRedirect();
    $lr = LorryReceipt::query()->where('lr_number', 'LR-RBAC-001')->firstOrFail();

    lrParityActAs($ctx, 'member');
    $this->get(route('branch.lorry-receipts.edit', [$lr]))->assertOk();
    lrParityActAs($ctx, 'member');
    $this->patch(route('branch.lorry-receipts.update', [$lr]), lrParityPayload($ctx, $actors, [
        'lr_number' => 'LR-RBAC-001',
        'client_invoice_number' => 'INV-UPDATED',
    ]))->assertRedirect(route('branch.lorry-receipts.show', [$lr]));

    lrParityActAs($ctx, $operator);
    $this->get(route('branch.lorry-receipts.edit', [$lr]))->assertForbidden();
    lrParityActAs($ctx, $operator);
    $this->patch(route('branch.lorry-receipts.update', [$lr]), $payload)->assertForbidden();
    lrParityActAs($ctx, $operator);
    $this->delete(route('branch.lorry-receipts.destroy', [$lr]), ['remark' => 'Blocked'])->assertForbidden();

    lrParityActAs($ctx, 'member');
    $this->delete(route('branch.lorry-receipts.destroy', [$lr]), ['remark' => 'Admin cleanup'])
        ->assertRedirect(route('branch.lorry-receipts.index'));
    expect(LorryReceipt::query()->whereKey($lr->id)->exists())->toBeFalse();
});

test('[LEG-BRO-00277] blocks transporter change when tds is submitted', function () {
    CarbonImmutable::setTestNow('2026-02-15 12:00:00');
    $ctx = brokerWorkspace();
    $actors1 = lrParitySeedActors($ctx, declaration: false, pan: 'AAACA1234A');
    $actors2 = lrParitySeedActors($ctx, declaration: true, pan: 'AAAPA5678A');
    tripActivate($ctx['company'], $ctx['branch']);

    $lr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], lrParityPayload($ctx, $actors1, [
        'lr_date' => '2026-01-15',
        'lr_number' => 'LR-TDS-LOCK',
    ]));
    $hire = app(LorryHireService::class)->createFromLorryReceipt($lr, $ctx['member'], [
        'goods_lines' => [[
            'lr_goods_row_id' => $lr->goodsRows->first()->id,
            'rate_type' => FreightRateType::PerActualWeight->value,
            'rate' => '100',
        ]],
    ]);

    expect(app(LorryHireRevisionService::class)->tdsLockedReason($hire->fresh(), $ctx['company'], $hire->fresh()->outstanding_amount))
        ->not->toBeNull();

    lrParityActAs($ctx, 'member');
    $this->from(route('branch.lorry-receipts.edit', [$lr]))
        ->patch(route('branch.lorry-receipts.update', [$lr]), lrParityPayload($ctx, $actors2, [
            'lr_date' => '2026-01-15',
            'lr_number' => 'LR-TDS-LOCK',
            'vehicle_id' => $actors1['vehicle']->id,
            'intended_payee_type' => 'agency',
            'intended_payee_party_id' => $actors2['transporter']->id,
        ]))
        ->assertRedirect(route('branch.lorry-receipts.edit', [$lr]))
        ->assertSessionHasErrors();

    expect($lr->fresh()->intended_payee_party_id)->toBe($actors1['transporter']->id)
        ->and($hire->fresh()->transporter_party_id)->toBe($actors1['transporter']->id);
});

test('[LEG-BRO-00278] lorry hire edit recalculates freight and balance when unloading weight changes', function () {
    $ctx = brokerWorkspace();
    $actors = lrParitySeedActors($ctx, declaration: false, pan: 'AAACA1234A');
    tripActivate($ctx['company'], $ctx['branch']);

    $lr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], lrParityPayload($ctx, $actors, [
        'lr_number' => 'LR-SYNC-WT',
    ]));
    $hire = app(LorryHireService::class)->createFromLorryReceipt($lr, $ctx['member'], [
        'goods_lines' => [[
            'lr_goods_row_id' => $lr->goodsRows->first()->id,
            'rate_type' => FreightRateType::PerActualWeight->value,
            'rate' => '100.00',
        ]],
    ]);

    expect((float) $hire->fresh()->freight_total)->toBe(1000.0)
        ->and((float) $hire->fresh()->tds_amount)->toBe(20.0);

    brokerDeliverLr($lr, $ctx);

    lrParityActAs($ctx, 'member');
    $this->put(route('branch.broker.lorry-hires.update', [$hire]), [
        'goods_lines' => [[
            'lr_goods_row_id' => $lr->goodsRows->first()->id,
            'rate_type' => FreightRateType::PerActualWeight->value,
            'rate' => '100.00',
        ]],
        'fixed_adjustments' => [
            // Form field is MT; 10 kg load → 0.008 MT unloading.
            'unloading_weight' => '0.008',
        ],
        'edit_remark' => 'Weight reduction from 10 to 8',
    ])->assertRedirect(route('branch.broker.lorry-hires.show', [$hire]));

    $fresh = $hire->fresh();
    expect((float) $fresh->freight_total)->toBe(800.0)
        ->and((float) $fresh->tds_amount)->toBe(20.0)
        ->and((float) $fresh->outstanding_amount)->toBe(780.0);
});

test('[LEG-BRO-00279] lorry hire edit keeps tds locked and computes negative adjusted amount when advance exceeds revised net payable', function () {
    CarbonImmutable::setTestNow('2026-02-15 12:00:00');
    $ctx = brokerWorkspace();
    $actors = lrParitySeedActors($ctx, declaration: false, pan: 'AAACA1234A');
    tripActivate($ctx['company'], $ctx['branch']);

    $lr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], lrParityPayload($ctx, $actors, [
        'lr_date' => '2026-01-15',
        'lr_number' => 'LR-NEG-LOCK',
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Cement',
            'package_count' => 1,
            'actual_weight' => 42,
            'charged_weight' => 42,
            'freight_rate_type' => FreightRateType::PerActualWeight->value,
            'rate_semantics' => 'weight_kg',
            'freight_rate' => 1354,
        ]],
    ]));
    $hire = app(LorryHireService::class)->createFromLorryReceipt($lr, $ctx['member'], [
        'goods_lines' => [[
            'lr_goods_row_id' => $lr->goodsRows->first()->id,
            'rate_type' => FreightRateType::PerActualWeight->value,
            'rate' => '1354.00',
        ]],
    ]);

    $voucher = app(TransporterVoucherService::class)->createForLorryHire($hire->fresh(), $ctx['member'], [
        'amount' => '55730.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
    ]);
    app(TransporterVoucherService::class)->transitionStatus($voucher, $ctx['member'], VoucherStatus::Paid, [
        'bank_cash_account_id' => $voucher->bank_cash_account_id ?? brokerCashAccount($ctx)->id,
    ]);

    brokerDeliverLr($lr, $ctx);

    lrParityActAs($ctx, 'member');
    $this->put(route('branch.broker.lorry-hires.update', [$hire]), [
        'goods_lines' => [[
            'lr_goods_row_id' => $lr->goodsRows->first()->id,
            'rate_type' => FreightRateType::PerActualWeight->value,
            'rate' => '1354.00',
        ]],
        'fixed_adjustments' => [
            // Form field is MT; 40 kg unloading → 0.040 MT.
            'unloading_weight' => '0.040',
        ],
        'edit_remark' => 'Shortage weight revision under TDS lock',
    ])->assertRedirect(route('branch.broker.lorry-hires.show', [$hire]));

    $fresh = $hire->fresh();
    $summary = app(LorryHireCalculationService::class)->summarize($fresh);
    expect((float) $fresh->freight_total)->toBe(54160.0)
        ->and((float) $fresh->tds_amount)->toBe(1138.0)
        ->and((float) $fresh->outstanding_amount)->toBe(0.0)
        ->and($summary['negative_adjusted_amount'])->toBe('2708.00');
});

test('[LEG-BRO-00280] lorry receipt endpoints expose missing declaration warning metadata', function () {
    $ctx = brokerWorkspace();
    $actors = lrParitySeedActors($ctx, declaration: false, pan: 'AAACA1234A');
    tripActivate($ctx['company'], $ctx['branch']);
    $lr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], lrParityPayload($ctx, $actors, ['lr_number' => 'LR-DECL']));

    lrParityActAs($ctx, 'member');

    $this->getJson(route('branch.parties.tds-for-payee', ['party_id' => $actors['transporter']->id]))
        ->assertOk()
        ->assertJsonPath('declaration_received', false)
        ->assertJsonPath('payee.name', $actors['transporter']->name)
        ->assertJsonPath('payee.pan', 'AAACA1234A')
        ->assertJsonPath('payee.pan_status', 'active')
        ->assertJsonPath('payee.city', 'Surat')
        ->assertJsonPath('payee.state', 'Gujarat')
        ->assertJsonPath('payee.goods_vehicles_count', '0');

    lrParityActAs($ctx, 'member');
    $this->get(route('branch.lorry-receipts.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('branch/lorry-receipts/create')
            ->has('urls.parties_tds_for_payee'));

    lrParityActAs($ctx, 'member');
    $this->get(route('branch.lorry-receipts.edit', [$lr]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('branch/lorry-receipts/edit')
            ->has('urls.parties_tds_for_payee'));

    $lrFormSource = file_get_contents(resource_path('js/pages/branch/lorry-receipts/lr-form.tsx'));
    expect($lrFormSource)->toContain('declarationReceived')->toContain('LrfOwnerDeclarationWarning');
});

test('[LEG-BRO-00281] linked bilty group show displays members and supports member updates', function () {
    $ctx = brokerWorkspace();
    $actors = lrParitySeedActors($ctx);
    tripActivate($ctx['company'], $ctx['branch']);
    lrParityActAs($ctx, 'member');
    $this->post(route('branch.broker.linked-bilties.store'), lrParityLinkedPayload($ctx, $actors, ['LRB101', 'LRB102']))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $lr1 = LorryReceipt::query()->where('company_id', $ctx['company']->id)->where('lr_number', 'LRB101')->firstOrFail();
    $lr2 = LorryReceipt::query()->where('company_id', $ctx['company']->id)->where('lr_number', 'LRB102')->firstOrFail();

    $group = LinkedBiltyGroup::query()->where('company_id', $ctx['company']->id)->firstOrFail();

    lrParityActAs($ctx, 'member');
    $this->get(route('branch.broker.linked-bilties.show', [$group]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('broker/linked-bilties/show')
            ->where('group.group_number', $group->group_number)
            ->has('group.members', 2));

    lrParityActAs($ctx, 'member');
    $this->patch(route('branch.lorry-receipts.update', [$lr2]), lrParityPayload($ctx, $actors, [
        'lr_number' => 'LRB102',
        'client_invoice_number' => 'INVB102-UPDATED',
    ]))->assertRedirect(route('branch.lorry-receipts.show', [$lr2]));

    expect($lr2->fresh()->client_invoice_number)->toBe('INVB102-UPDATED');
});

test('[LEG-BRO-00282] super admin without branch session unauthorized role and guest access checks', function () {
    $ctx = brokerWorkspace();
    $noPermUser = rbacCustomBranchPersona($ctx, 'customer.no_lr_view', 'No LR View', []);

    // Guest redirected to login
    auth()->logout();
    test()->flushSession();
    $this->get('/lorry-receipts')->assertRedirect(route('login'));

    // Owner without active branch workspace redirected to workspace switcher
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $ctx['owner']->id)->delete();
    test()->actingAs($ctx['owner']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    $this->get('/lorry-receipts')->assertRedirect(route('dashboard'));

    // User without LR_VIEW permission is forbidden
    lrParityActAs($ctx, $noPermUser);
    $this->get(route('branch.lorry-receipts.index'))->assertForbidden();
});

test('[LEG-BRO-00283] deleting pending lr after hire cancellation soft deletes cancelled hire and preserves audit', function () {
    $ctx = brokerWorkspace();
    $actors = lrParitySeedActors($ctx);
    tripActivate($ctx['company'], $ctx['branch']);

    $lr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], lrParityPayload($ctx, $actors, ['lr_number' => 'LR-CASCADE-001']));
    $hire = app(LorryHireService::class)->createFromLorryReceipt($lr, $ctx['member'], [
        'transporter_party_id' => $actors['transporter']->id,
        'goods_lines' => brokerGoodsPayloadFromLr($lr),
    ]);
    $voucher = app(TransporterVoucherService::class)->createForLorryHire($hire->fresh(), $ctx['member'], [
        'amount' => '500.00',
        'payment_type' => 'advance',
        'payment_mode' => 'cash',
    ]);

    app(LorryHireCancellationService::class)->cancel($hire->fresh(), $ctx['member'], [
        'reason' => 'Cancel hire before LR deletion',
        'settle_outstanding' => false,
    ]);

    lrParityActAs($ctx, 'member');
    $this->delete(route('branch.lorry-receipts.destroy', [$lr]), ['remark' => 'Entered by mistake'])
        ->assertRedirect(route('branch.lorry-receipts.index'));

    expect($lr->fresh()?->trashed())->toBeTrue()
        ->and($hire->fresh()?->trashed())->toBeTrue()
        ->and($voucher->fresh()?->trashed())->toBeTrue();
});

test('[LEG-BRO-00284] cannot delete lorry receipt when status is not pending', function () {
    $ctx = brokerWorkspace();
    $actors = lrParitySeedActors($ctx);
    tripActivate($ctx['company'], $ctx['branch']);
    $lr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], lrParityPayload($ctx, $actors, ['lr_number' => 'LR-LOCK-DEL']));
    $lr->forceFill(['status' => LrStatus::InProgress])->save();

    lrParityActAs($ctx, 'member');
    $this->from(route('branch.lorry-receipts.index'))
        ->delete(route('branch.lorry-receipts.destroy', [$lr]), ['remark' => 'Attempt delete in progress'])
        ->assertRedirect(route('branch.lorry-receipts.index'))
        ->assertSessionHasErrors('delete');

    expect(LorryReceipt::query()->whereKey($lr->id)->whereNull('deleted_at')->exists())->toBeTrue();
});

test('[LEG-BRO-00285] deleting one pending linked lorry receipt deletes entire pending group', function () {
    $ctx = brokerWorkspace();
    $actors = lrParitySeedActors($ctx);
    tripActivate($ctx['company'], $ctx['branch']);
    lrParityActAs($ctx, 'member');
    $this->post(route('branch.broker.linked-bilties.store'), lrParityLinkedPayload($ctx, $actors, ['LR-LINK-DEL-001', 'LR-LINK-DEL-002']))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $lr1 = LorryReceipt::query()->where('company_id', $ctx['company']->id)->where('lr_number', 'LR-LINK-DEL-001')->firstOrFail();
    $lr2 = LorryReceipt::query()->where('company_id', $ctx['company']->id)->where('lr_number', 'LR-LINK-DEL-002')->firstOrFail();

    $group = LinkedBiltyGroup::query()->where('company_id', $ctx['company']->id)->firstOrFail();

    lrParityActAs($ctx, 'member');
    $this->delete(route('branch.lorry-receipts.destroy', [$lr1]), ['remark' => 'Entered by mistake'])
        ->assertRedirect(route('branch.lorry-receipts.index'));

    expect(LorryReceipt::query()->whereKey($lr1->id)->exists())->toBeFalse()
        ->and(LorryReceipt::query()->whereKey($lr2->id)->exists())->toBeFalse()
        ->and(LinkedBiltyGroup::query()->whereKey($group->id)->exists())->toBeFalse();
});

test('[LEG-BRO-00286] cannot delete linked group when any member is not pending', function () {
    $ctx = brokerWorkspace();
    $actors = lrParitySeedActors($ctx);
    tripActivate($ctx['company'], $ctx['branch']);
    lrParityActAs($ctx, 'member');
    $this->post(route('branch.broker.linked-bilties.store'), lrParityLinkedPayload($ctx, $actors, ['LR-LINK-BLK-001', 'LR-LINK-BLK-002']))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $lr1 = LorryReceipt::query()->where('company_id', $ctx['company']->id)->where('lr_number', 'LR-LINK-BLK-001')->firstOrFail();
    $lr2 = LorryReceipt::query()->where('company_id', $ctx['company']->id)->where('lr_number', 'LR-LINK-BLK-002')->firstOrFail();

    $lr2->forceFill(['status' => LrStatus::Delivered])->save();

    lrParityActAs($ctx, 'member');
    $this->from(route('branch.lorry-receipts.index'))
        ->delete(route('branch.lorry-receipts.destroy', [$lr1]), ['remark' => 'Attempt delete delivered group'])
        ->assertRedirect(route('branch.lorry-receipts.index'))
        ->assertSessionHasErrors('delete');

    expect(LorryReceipt::query()->whereKey($lr1->id)->whereNull('deleted_at')->exists())->toBeTrue()
        ->and(LorryReceipt::query()->whereKey($lr2->id)->whereNull('deleted_at')->exists())->toBeTrue();
});

test('[LEG-BRO-00287] lorry receipt print renders clean inertia print view without legacy mpdf', function () {
    $ctx = brokerWorkspace();
    $actors = lrParitySeedActors($ctx);
    tripActivate($ctx['company'], $ctx['branch']);
    $lr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], lrParityPayload($ctx, $actors, ['lr_number' => 'LR-PRINT-001']));

    lrParityActAs($ctx, 'member');
    $this->get(route('branch.lorry-receipts.print', [$lr]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('branch/lorry-receipts/print')
            ->where('lorryReceipt.lr_number', 'LR-PRINT-001'));
});
