<?php

/**
 * Legacy reference: legacy/truckbill_broker/tests/Feature/Invoice/CustomInvoiceTest.php
 *
 * Adapted parity coverage for CustomInvoiceTest scenarios (LEG-BRO-00404 .. LEG-BRO-00416).
 */

use App\Domains\Auth\WebSessionService;
use App\Domains\Company\Enums\GstRegistrationType;
use App\Domains\Company\Enums\TaxLiability;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Rbac\PermissionCodes;
use App\Models\BrokerInvoice;
use App\Models\BrokerInvoiceLine;
use App\Models\CustomerWebSession;
use App\Models\GstRate;
use App\Models\LorryReceipt;
use App\Models\Party;
use App\Models\State;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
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
    brokerGrantDeliveryAdjustmentPermissions();
    brokerGrantInvoicePermissions();
    tripGrant('customer.operator', PermissionCodes::BROKER_INVOICE_VIEW);
    tripGrant('customer.operator', PermissionCodes::BROKER_INVOICE_CREATE);
    tripGrant('customer.viewer', PermissionCodes::BROKER_INVOICE_VIEW);
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
    TenantContextHolder::clear();
});

/**
 * @param  array<string, mixed>  $ctx
 */
function customInvoiceActAs(array $ctx, string|User $user = 'member'): User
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
 * @return array{customer: Party, lr: LorryReceipt}
 */
function customInvoiceSeedLr(array $ctx, string $lrNumber = 'LR-CUSTOM-001'): array
{
    $state = State::query()->firstOrCreate(
        ['name' => 'Rajasthan'],
        ['code' => 'RJ', 'gst_state_code' => '08', 'is_active' => true],
    );
    $gstRate = GstRate::query()->firstOrCreate(
        ['rate_percent' => 5.000, 'version' => 1],
        [
            'id' => (string) Str::uuid(),
            'rate_percent' => '5.000',
            'effective_from' => '2020-01-01',
            'version' => 1,
            'is_active' => true,
        ],
    );
    $ctx['company']->forceFill([
        'gst_registration_type' => GstRegistrationType::Regular,
        'tax_liability' => TaxLiability::Fcm,
        'gstin' => '08AABCU9603R1ZM',
        'state_id' => $state->id,
        'state' => $state->name,
        'gst_rate_id' => $gstRate->id,
        'gst_rate_snapshot' => $gstRate->toSnapshot(),
    ])->save();

    $parties = app(PartyService::class);
    $customer = $parties->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Custom Invoice Customer '.Str::random(4),
            'contact_number' => '9811223344',
            'state_id' => $state->id,
            'state' => $state->name,
            'city' => 'Jaipur',
            'is_gst_applicable' => true,
        ],
        roles: [['role' => PartyRoleType::Customer->value]],
        remark: 'Custom invoice customer',
    );
    $consignor = $parties->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Custom Consignor',
            'contact_number' => '9811223345',
            'state' => 'Rajasthan',
            'city' => 'Jaipur',
            'is_gst_applicable' => false,
        ],
        roles: [['role' => PartyRoleType::Customer->value]],
        remark: 'Custom consignor',
    );
    $consignee = $parties->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Custom Consignee',
            'contact_number' => '9811223346',
            'state' => 'Rajasthan',
            'city' => 'Udaipur',
            'is_gst_applicable' => false,
        ],
        roles: [['role' => PartyRoleType::Customer->value]],
        remark: 'Custom consignee',
    );

    $market = brokerCreateTransporterAndMarketVehicle($ctx);
    tripActivate($ctx['company'], $ctx['branch']);

    $lr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'workflow_context' => LrWorkflowContext::Broker->value,
        'vehicle_id' => $market['vehicle']->id,
        'lr_number' => $lrNumber,
        'lr_date' => now()->toDateString(),
        'from_text' => 'Jaipur',
        'to_text' => 'Udaipur',
        'consignor_party_id' => $consignor->id,
        'consignee_party_id' => $consignee->id,
        'billing_customer_party_id' => $customer->id,
        'intended_payee_type' => 'owner',
        'intended_payee_party_id' => $market['transporter']->id,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Steel',
            'package_count' => 1,
            'actual_weight' => 10,
            'charged_weight' => 10,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 500,
        ]],
    ]);

    return ['customer' => $customer, 'lr' => $lr];
}

test('[LEG-BRO-00404] admin can access custom invoice create page', function () {
    $ctx = brokerWorkspace();
    customInvoiceActAs($ctx, 'member');

    $this->get(route('branch.broker.custom-invoices.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('broker/invoices/custom-create')
            ->has('typeOptions', 2));
});

test('[LEG-BRO-00405] custom invoice create page exposes remark label contract cleanly', function () {
    $ctx = brokerWorkspace();
    customInvoiceActAs($ctx, 'member');

    $this->get(route('branch.broker.custom-invoices.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('broker/invoices/custom-create')
            ->has('urls.store')
            ->has('urls.lr_lookup'));

    $pageSource = file_get_contents(resource_path('js/pages/broker/invoices/custom-create.tsx'));
    expect($pageSource)->toContain('<Label htmlFor="remark">Remark</Label>')
        ->and($pageSource)->not->toContain('Line remark');
});

test('[LEG-BRO-00406] operator can access custom invoice create page while viewer without create is forbidden', function () {
    $ctx = brokerWorkspace();
    $operator = rbacBranchPersona($ctx, 'customer.operator');

    customInvoiceActAs($ctx, $operator);
    $this->get(route('branch.broker.custom-invoices.create'))->assertOk();

    customInvoiceActAs($ctx, 'viewer');
    $this->get(route('branch.broker.custom-invoices.create'))->assertForbidden();
});

test('[LEG-BRO-00407] lr by number returns customer and lr details', function () {
    $ctx = brokerWorkspace();
    ['customer' => $customer, 'lr' => $lr] = customInvoiceSeedLr($ctx, 'LR-CUSTOM-001');
    customInvoiceActAs($ctx, 'member');

    $this->getJson(route('branch.broker.custom-invoices.lr-by-number', ['lr_number' => 'LR-CUSTOM-001']))
        ->assertOk()
        ->assertJson([
            'success' => true,
            'lr' => [
                'id' => $lr->id,
                'lr_number' => 'LR-CUSTOM-001',
            ],
            'customer' => [
                'id' => $customer->id,
                'name' => $customer->name,
            ],
        ]);
});

test('[LEG-BRO-00408] lr by number returns 404 when not found', function () {
    $ctx = brokerWorkspace();
    customInvoiceActAs($ctx, 'member');

    $this->getJson(route('branch.broker.custom-invoices.lr-by-number', ['lr_number' => 'LR-NOT-EXISTS']))
        ->assertStatus(404)
        ->assertJson(['success' => false]);
});

test('[LEG-BRO-00409] admin can store rate difference custom invoice', function () {
    $ctx = brokerWorkspace();
    ['customer' => $customer, 'lr' => $lr] = customInvoiceSeedLr($ctx, 'LR-CUSTOM-RD');
    customInvoiceActAs($ctx, 'member');

    $response = $this->post(route('branch.broker.custom-invoices.store'), [
        'custom_invoice_type' => 'rate_difference',
        'manual_invoice_number' => 'CINV-RD-001',
        'invoice_date' => now()->toDateString(),
        'billing_customer_party_id' => $customer->id,
        'lr_number' => 'LR-CUSTOM-RD',
        'amount' => '100.00',
        'portal_rate' => '45',
        'diff' => '5',
        'remark' => 'Rate diff',
    ]);

    $response->assertRedirect(route('branch.invoices.index', ['source' => 'broker']))
        ->assertSessionHas('success');

    $invoice = BrokerInvoice::query()->where('manual_invoice_number', 'CINV-RD-001')->firstOrFail();
    expect($invoice->custom_invoice_type)->toBe('rate_difference')
        ->and($invoice->company_id)->toBe($ctx['company']->id)
        ->and($invoice->invoice_number)->not->toBeEmpty()
        ->and((float) $invoice->taxable_total)->toBe(100.0)
        ->and((float) $invoice->gst_amount)->toBe(5.0)
        ->and((float) $invoice->invoice_total)->toBe(105.0)
        ->and((float) ($invoice->custom_invoice_details['portal_rate'] ?? 0))->toBe(45.0)
        ->and((float) ($invoice->custom_invoice_details['diff'] ?? 0))->toBe(5.0)
        ->and($lr->fresh()->status)->toBe(LrStatus::Pending);

    $line = BrokerInvoiceLine::query()->where('broker_invoice_id', $invoice->id)->firstOrFail();
    expect($line->lorry_receipt_id)->toBeNull();
});

test('[LEG-BRO-00410] invoice show displays custom invoice details with remark', function () {
    $ctx = brokerWorkspace();
    ['customer' => $customer] = customInvoiceSeedLr($ctx, 'LR-CUSTOM-SHOW');
    customInvoiceActAs($ctx, 'member');

    $this->post(route('branch.broker.custom-invoices.store'), [
        'custom_invoice_type' => 'rate_difference',
        'manual_invoice_number' => 'CINV-SHOW-001',
        'invoice_date' => now()->toDateString(),
        'billing_customer_party_id' => $customer->id,
        'lr_number' => 'LR-CUSTOM-SHOW',
        'amount' => '150',
        'portal_rate' => '40',
        'diff' => '10',
        'remark' => 'Rate difference note',
    ])->assertRedirect();

    $invoice = BrokerInvoice::query()->where('manual_invoice_number', 'CINV-SHOW-001')->firstOrFail();

    customInvoiceActAs($ctx, 'member');
    $this->get(route('branch.broker.invoices.show', [$invoice]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('broker/invoices/show')
            ->where('invoice.custom_invoice_type', 'rate_difference')
            ->where('invoice.custom_invoice_details.lr_number', 'LR-CUSTOM-SHOW')
            ->where('invoice.remark', 'Rate difference note'));
});

test('[LEG-BRO-00411] admin can store shortage damage custom invoice', function () {
    $ctx = brokerWorkspace();
    ['customer' => $customer] = customInvoiceSeedLr($ctx, 'LR-CUSTOM-SD');
    customInvoiceActAs($ctx, 'member');

    $this->post(route('branch.broker.custom-invoices.store'), [
        'custom_invoice_type' => 'shortage_damage',
        'manual_invoice_number' => 'CINV-SD-001',
        'invoice_date' => now()->toDateString(),
        'billing_customer_party_id' => $customer->id,
        'lr_number' => 'LR-CUSTOM-SD',
        'amount' => '200',
        'damage_qty' => '2',
        'damage_rate' => '50',
        'shortage_qty' => '1',
        'remark' => 'Shortage & damage claim',
    ])->assertRedirect(route('branch.invoices.index', ['source' => 'broker']));

    $invoice = BrokerInvoice::query()->where('manual_invoice_number', 'CINV-SD-001')->firstOrFail();
    expect($invoice->custom_invoice_type)->toBe('shortage_damage')
        ->and((float) ($invoice->custom_invoice_details['damage_qty'] ?? 0))->toBe(2.0)
        ->and((float) ($invoice->custom_invoice_details['damage_rate'] ?? 0))->toBe(50.0)
        ->and((float) ($invoice->custom_invoice_details['shortage_qty'] ?? 0))->toBe(1.0);
});

test('[LEG-BRO-00412] admin can store custom invoice without manual reference and gets auto invoice number', function () {
    $ctx = brokerWorkspace();
    ['customer' => $customer] = customInvoiceSeedLr($ctx, 'LR-CUSTOM-AUTO');
    customInvoiceActAs($ctx, 'member');

    $this->post(route('branch.broker.custom-invoices.store'), [
        'custom_invoice_type' => 'rate_difference',
        'invoice_date' => now()->toDateString(),
        'billing_customer_party_id' => $customer->id,
        'lr_number' => 'LR-CUSTOM-AUTO',
        'amount' => '100',
    ])->assertRedirect(route('branch.invoices.index', ['source' => 'broker']));

    $invoice = BrokerInvoice::query()
        ->where('company_id', $ctx['company']->id)
        ->where('custom_invoice_type', 'rate_difference')
        ->whereNull('manual_invoice_number')
        ->first();

    expect($invoice)->not->toBeNull()
        ->and($invoice->invoice_number)->not->toBeEmpty();
});

test('[LEG-BRO-00413] store rejects duplicate manual invoice number', function () {
    $ctx = brokerWorkspace();
    ['customer' => $customer] = customInvoiceSeedLr($ctx, 'LR-CUSTOM-DUP');
    customInvoiceActAs($ctx, 'member');

    $payload = [
        'custom_invoice_type' => 'rate_difference',
        'manual_invoice_number' => 'CINV-DUP',
        'invoice_date' => now()->toDateString(),
        'billing_customer_party_id' => $customer->id,
        'lr_number' => 'LR-CUSTOM-DUP',
        'amount' => '100',
    ];

    $this->post(route('branch.broker.custom-invoices.store'), $payload)->assertRedirect();

    customInvoiceActAs($ctx, 'member');
    $this->from(route('branch.broker.custom-invoices.create'))
        ->post(route('branch.broker.custom-invoices.store'), $payload)
        ->assertRedirect(route('branch.broker.custom-invoices.create'))
        ->assertSessionHasErrors('manual_invoice_number');
});

test('[LEG-BRO-00414] store rejects invalid lr number', function () {
    $ctx = brokerWorkspace();
    ['customer' => $customer] = customInvoiceSeedLr($ctx, 'LR-CUSTOM-REAL');
    customInvoiceActAs($ctx, 'member');

    $this->from(route('branch.broker.custom-invoices.create'))
        ->post(route('branch.broker.custom-invoices.store'), [
            'custom_invoice_type' => 'rate_difference',
            'manual_invoice_number' => 'CINV-BAD-LR',
            'invoice_date' => now()->toDateString(),
            'billing_customer_party_id' => $customer->id,
            'lr_number' => 'LR-DOES-NOT-EXIST',
            'amount' => '100',
        ])
        ->assertRedirect(route('branch.broker.custom-invoices.create'))
        ->assertSessionHasErrors('lr_number');
});

test('[LEG-BRO-00415] invoices index exposes create custom invoice url and permission', function () {
    $ctx = brokerWorkspace();
    customInvoiceActAs($ctx, 'member');

    $this->get(route('branch.invoices.index', ['source' => 'broker']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('branch/invoices/index')
            ->where('permissions.can_create_broker', true)
            ->where('urls.create_custom', route('branch.broker.custom-invoices.create', absolute: false)));
});

test('[LEG-BRO-00416] validation error flashes submitted old input for client state retention', function () {
    $ctx = brokerWorkspace();
    ['customer' => $customer] = customInvoiceSeedLr($ctx, 'LR-CUSTOM-OLD');
    customInvoiceActAs($ctx, 'member');

    $response = $this->from(route('branch.broker.custom-invoices.create'))
        ->post(route('branch.broker.custom-invoices.store'), [
            'custom_invoice_type' => 'rate_difference',
            'invoice_date' => now()->toDateString(),
            'billing_customer_party_id' => $customer->id,
            'lr_number' => 'LR-CUSTOM-OLD',
            'portal_rate' => '11.5',
            'diff' => '2.25',
            'remark' => 'Keep this remark after error',
        ]);

    $response->assertRedirect(route('branch.broker.custom-invoices.create'))
        ->assertSessionHasErrors('amount')
        ->assertSessionHas('_old_input.lr_number', 'LR-CUSTOM-OLD')
        ->assertSessionHas('_old_input.remark', 'Keep this remark after error')
        ->assertSessionHas('_old_input.portal_rate', '11.5')
        ->assertSessionHas('_old_input.diff', '2.25');
});
