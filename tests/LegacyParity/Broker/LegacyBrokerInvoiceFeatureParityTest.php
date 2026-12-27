<?php

/**
 * Legacy reference: legacy/truckbill_broker/tests/Feature/Invoice/InvoiceTest.php
 *
 * Complete adapted execution of all InvoiceTest scenarios (LEG-BRO-00379 .. LEG-BRO-00403)
 * against Nexus HTTP endpoints, Inertia pages, BrokerInvoiceService, and Accounting.
 */

use App\Domains\Accounting\Enums\AccountingPostingStatus;
use App\Domains\Accounting\Enums\AccountingVoucherStatus;
use App\Domains\Accounting\Enums\AccountingVoucherType;
use App\Domains\Auth\WebSessionService;
use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Broker\Invoice\Enums\BrokerInvoicePaymentStatus;
use App\Domains\Broker\LorryHire\LorryHireService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Company\Enums\GstRegistrationType;
use App\Domains\Company\Enums\TaxLiability;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Rbac\RoleAssignmentService;
use App\Models\AccountingPostingLink;
use App\Models\AccountingVoucher;
use App\Models\BrokerInvoice;
use App\Models\BrokerInvoicePayment;
use App\Models\CustomerWebSession;
use App\Models\GstRate;
use App\Models\LorryReceipt;
use App\Models\Party;
use App\Models\Role;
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

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
    brokerGrantLorryHirePermissions();
    brokerGrantDeliveryAdjustmentPermissions();
    brokerGrantInvoicePermissions();
    tripGrant('customer.viewer', PermissionCodes::BROKER_INVOICE_VIEW);
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
    TenantContextHolder::clear();
});

/**
 * @param  array<string, mixed>  $ctx
 */
function invoiceParityActAs(array $ctx, string|User $user = 'member'): User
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
 * Create a delivered Broker LR with an active hire and optional memo number.
 *
 * @param  array<string, mixed>  $ctx
 */
function invoiceParityDeliveredLr(
    array $ctx,
    Party $customer,
    float $freightAmount = 1000.0,
    ?string $memoNumber = null,
): LorryReceipt {
    $market = brokerCreateTransporterAndMarketVehicle($ctx);

    $consignor = app(PartyService::class)->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Consignor '.Str::random(5),
            'contact_number' => '9811100001',
            'state' => 'MH',
            'city' => 'Mumbai',
            'is_gst_applicable' => false,
        ],
        roles: [['role' => PartyRoleType::Customer->value]],
        remark: 'Invoice parity consignor',
    );

    $consignee = app(PartyService::class)->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Consignee '.Str::random(5),
            'contact_number' => '9811100002',
            'state' => 'MH',
            'city' => 'Pune',
            'is_gst_applicable' => false,
        ],
        roles: [['role' => PartyRoleType::Customer->value]],
        remark: 'Invoice parity consignee',
    );

    $lr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'workflow_context' => LrWorkflowContext::Broker->value,
        'vehicle_id' => $market['vehicle']->id,
        'number_mode' => 'auto',
        'lr_date' => now()->toDateString(),
        'from_text' => 'Mumbai',
        'to_text' => 'Pune',
        'consignor_party_id' => $consignor->id,
        'consignee_party_id' => $consignee->id,
        'billing_customer_party_id' => $customer->id,
        'intended_payee_type' => 'owner',
        'intended_payee_party_id' => $market['transporter']->id,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Steel',
            'package_count' => 10,
            'actual_weight' => 100,
            'charged_weight' => 100,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => $freightAmount,
        ]],
    ]);

    app(LorryHireService::class)->createFromLorryReceipt(
        $lr,
        $ctx['member'],
        brokerHirePayloadFromLr($lr),
    );

    return brokerDeliverLr($lr->fresh(), $ctx, $memoNumber);
}

/**
 * Create a Customer party scoped to the workspace.
 *
 * @param  array<string, mixed>  $ctx
 */
function invoiceParityCustomer(array $ctx, string $name = 'Invoice Customer', ?string $state = 'MH', ?string $stateId = null): Party
{
    return app(PartyService::class)->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => $name,
            'contact_number' => '9811100099',
            'state' => $state ?? 'MH',
            'state_id' => $stateId,
            'city' => 'Mumbai',
            'is_gst_applicable' => false,
        ],
        roles: [['role' => PartyRoleType::Customer->value]],
        remark: 'Invoice parity customer',
    );
}

/**
 * Enable regular intra-state 18% GST on the company and return a matching customer.
 *
 * @param  array<string, mixed>  $ctx
 */
function invoiceParityConfigureIntraStateGst(array $ctx): Party
{
    ensureIndiaGeography();
    $maharashtra = State::query()
        ->where('country_code', 'IN')
        ->where('name', 'Maharashtra')
        ->firstOrFail();

    $gstRate = GstRate::query()->firstOrCreate(
        ['rate_percent' => 18.000, 'version' => 1],
        [
            'id' => (string) Str::uuid(),
            'rate_percent' => 18.000,
            'effective_from' => '2026-04-01',
            'version' => 1,
            'is_active' => true,
        ],
    );

    $ctx['company']->forceFill([
        'gst_registration_type' => GstRegistrationType::Regular,
        'tax_liability' => TaxLiability::Fcm,
        'gstin' => '27AABCU9603R1ZM',
        'state_id' => $maharashtra->id,
        'state' => $maharashtra->name,
        'gst_rate_id' => $gstRate->id,
        'gst_rate_snapshot' => $gstRate->toSnapshot(),
    ])->save();

    return invoiceParityCustomer($ctx, 'IntraState Customer', $maharashtra->name, $maharashtra->id);
}

test('LEG-BRO-00379 admin member and viewer can access broker invoice register via inertia and json', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);

    $customer = invoiceParityCustomer($ctx, 'Register Customer');
    $lr = invoiceParityDeliveredLr($ctx, $customer, 1500.0);
    $invoice = app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$lr->id],
        'manual_invoice_number' => 'INV-REG-001',
    ]);

    foreach (['owner', 'member', 'viewer'] as $role) {
        invoiceParityActAs($ctx, $role);

        $this->get('/invoices?source=broker')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('branch/invoices/index')
                ->where('filters.source', 'broker')
                ->has('invoices.data', 1)
                ->where('invoices.data.0.id', $invoice->id)
                ->where('invoices.data.0.invoice_number', $invoice->invoice_number)
                ->where('invoices.data.0.manual_invoice_number', 'INV-REG-001'));

        invoiceParityActAs($ctx, $role);

        $this->getJson('/invoices?source=broker')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $invoice->id)
            ->assertJsonPath('data.0.manual_invoice_number', 'INV-REG-001');
    }
});

test('LEG-BRO-00380 internal user is forbidden and guest is redirected from customer invoices', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);

    $internal = User::factory()->internal()->create();
    invoiceParityActAs($ctx, $internal);

    $this->get('/invoices?source=broker')->assertForbidden();
    $this->getJson('/invoices?source=broker')->assertForbidden();

    $this->flushSession();
    auth()->logout();
    $this->get('/invoices?source=broker')->assertRedirect('/login');
});

test('LEG-BRO-00381 invoice create page loads without embedding all company customers', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);

    for ($i = 0; $i < 55; $i++) {
        invoiceParityCustomer($ctx, 'Bulk Invoice Create Customer '.$i);
    }

    invoiceParityActAs($ctx, 'member');
    $this->get(route('branch.ftl-invoices.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('branch/invoices/ftl/form')
            ->has('customerOptions', 50)
            ->where('urls.parties_options', route('branch.parties.options', absolute: false)));
});

test('LEG-BRO-00382 admin stores broker invoice marking lrs invoiced and posting accounting sales voucher', function () {
    $ctx = brokerWorkspace(['accounting']);
    tripActivate($ctx['company'], $ctx['branch']);

    $customer = invoiceParityCustomer($ctx, 'Billing Customer');
    $lr1 = invoiceParityDeliveredLr($ctx, $customer, 2500.0, 'MEMO-ST-1');
    $lr2 = invoiceParityDeliveredLr($ctx, $customer, 2500.0, 'MEMO-ST-2');

    invoiceParityActAs($ctx, 'member');
    $number = app(FtlInvoiceService::class)->suggestedInvoiceNumber($ctx['company']);

    $response = $this->post(route('branch.ftl-invoices.store'), [
        'billing_customer_party_id' => $customer->id,
        'invoice_number' => $number,
        'suggested_invoice_number' => $number,
        'invoice_date' => now()->toDateString(),
        'lorry_receipt_ids' => [$lr1->id, $lr2->id],
    ]);

    $invoice = BrokerInvoice::query()->where('invoice_number', $number)->firstOrFail();

    $response->assertRedirect(route('branch.broker.invoices.show', [$invoice]));
    expect($invoice->company_id)->toBe($ctx['company']->id)
        ->and($invoice->payment_status)->toBe(BrokerInvoicePaymentStatus::Unpaid)
        ->and($invoice->status)->toBe(BrokerInvoiceStatus::Issued)
        ->and((float) $invoice->invoice_total)->toBe(5000.0)
        ->and($lr1->fresh()->status)->toBe(LrStatus::Invoiced)
        ->and($lr2->fresh()->status)->toBe(LrStatus::Invoiced);

    $link = AccountingPostingLink::query()
        ->where('company_id', $ctx['company']->id)
        ->where('source_type', BrokerInvoice::class)
        ->where('source_id', $invoice->id)
        ->where('posting_purpose', 'invoice_issued')
        ->where('status', AccountingPostingStatus::Posted->value)
        ->first();

    expect($link)->not->toBeNull();
    $voucher = AccountingVoucher::query()->findOrFail($link->accounting_voucher_id);
    expect($voucher->voucher_type)->toBe(AccountingVoucherType::Sales)
        ->and($voucher->status)->toBe(AccountingVoucherStatus::Posted)
        ->and((float) $voucher->total_debit)->toBe(5000.0)
        ->and((float) $voucher->total_credit)->toBe(5000.0);
});

test('LEG-BRO-00383 admin can store broker invoice with optional explicit due date', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);

    $customer = invoiceParityCustomer($ctx);
    $lr = invoiceParityDeliveredLr($ctx, $customer, 1000.0, 'MEMO-DUE-1');
    $dueDate = now()->addDays(15)->toDateString();

    invoiceParityActAs($ctx, 'member');
    $number = app(FtlInvoiceService::class)->suggestedInvoiceNumber($ctx['company']);

    $this->post(route('branch.ftl-invoices.store'), [
        'billing_customer_party_id' => $customer->id,
        'invoice_number' => $number,
        'suggested_invoice_number' => $number,
        'invoice_date' => now()->toDateString(),
        'due_date' => $dueDate,
        'lorry_receipt_ids' => [$lr->id],
    ])->assertRedirect();

    $invoice = BrokerInvoice::query()->where('invoice_number', $number)->firstOrFail();

    expect($invoice->due_date?->toDateString())->toBe($dueDate)
        ->and($invoice->effectiveDueDate()?->toDateString())->toBe($dueDate);
});

test('LEG-BRO-00384 invoice without explicit due date defaults effective due date to credit period', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);

    $customer = invoiceParityCustomer($ctx);
    $lr = invoiceParityDeliveredLr($ctx, $customer, 1000.0);

    invoiceParityActAs($ctx, 'member');
    $number = app(FtlInvoiceService::class)->suggestedInvoiceNumber($ctx['company']);

    $this->post(route('branch.ftl-invoices.store'), [
        'billing_customer_party_id' => $customer->id,
        'invoice_number' => $number,
        'suggested_invoice_number' => $number,
        'invoice_date' => '2026-11-01',
        'lorry_receipt_ids' => [$lr->id],
    ])->assertRedirect();

    $invoice = BrokerInvoice::query()->where('invoice_number', $number)->firstOrFail();

    expect($invoice->due_date)->toBeNull()
        ->and($invoice->effectiveDueDate()?->toDateString())
        ->toBe(CarbonImmutable::parse('2026-11-01')->addDays(BrokerInvoice::DEFAULT_CREDIT_DAYS)->toDateString());
});

test('LEG-BRO-00385 store rejects due date earlier than invoice date', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);

    $customer = invoiceParityCustomer($ctx);
    $lr = invoiceParityDeliveredLr($ctx, $customer, 1000.0);

    invoiceParityActAs($ctx, 'member');
    $number = app(FtlInvoiceService::class)->suggestedInvoiceNumber($ctx['company']);

    $this->from(route('branch.ftl-invoices.create'))
        ->post(route('branch.ftl-invoices.store'), [
            'billing_customer_party_id' => $customer->id,
            'invoice_number' => $number,
            'suggested_invoice_number' => $number,
            'invoice_date' => now()->toDateString(),
            'due_date' => now()->subDay()->toDateString(),
            'lorry_receipt_ids' => [$lr->id],
        ])
        ->assertRedirect(route('branch.ftl-invoices.create'))
        ->assertSessionHasErrors('due_date');

    expect(BrokerInvoice::query()->where('invoice_number', $number)->exists())->toBeFalse()
        ->and($lr->fresh()->status)->toBe(LrStatus::Delivered);
});

test('LEG-BRO-00386 store rejects duplicate manual invoice number within company while allowing across companies', function () {
    $ctxA = brokerWorkspace();
    tripActivate($ctxA['company'], $ctxA['branch']);
    $customerA = invoiceParityCustomer($ctxA, 'Cust A');
    $lrA1 = invoiceParityDeliveredLr($ctxA, $customerA, 1000.0);
    $lrA2 = invoiceParityDeliveredLr($ctxA, $customerA, 1200.0);

    invoiceParityActAs($ctxA, 'member');
    $number = app(FtlInvoiceService::class)->suggestedInvoiceNumber($ctxA['company']);

    $this->post(route('branch.ftl-invoices.store'), [
        'billing_customer_party_id' => $customerA->id,
        'invoice_number' => $number,
        'suggested_invoice_number' => $number,
        'invoice_date' => now()->toDateString(),
        'lorry_receipt_ids' => [$lrA1->id],
    ])->assertRedirect();

    invoiceParityActAs($ctxA, 'member');
    $this->from(route('branch.ftl-invoices.create'))
        ->post(route('branch.ftl-invoices.store'), [
            'billing_customer_party_id' => $customerA->id,
            'invoice_number' => $number,
            'suggested_invoice_number' => $number,
            'invoice_date' => now()->toDateString(),
            'lorry_receipt_ids' => [$lrA2->id],
        ])
        ->assertRedirect(route('branch.ftl-invoices.create'))
        ->assertSessionHasErrors('invoice_number');

    expect(BrokerInvoice::query()->where('company_id', $ctxA['company']->id)->where('invoice_number', $number)->count())->toBe(1);

    // Same manual number in a different tenant company is allowed
    $ctxB = brokerWorkspace();
    tripActivate($ctxB['company'], $ctxB['branch']);
    $customerB = invoiceParityCustomer($ctxB, 'Cust B');
    $lrB1 = invoiceParityDeliveredLr($ctxB, $customerB, 1000.0);

    invoiceParityActAs($ctxB, 'member');

    $this->post(route('branch.ftl-invoices.store'), [
        'billing_customer_party_id' => $customerB->id,
        'invoice_number' => $number,
        'suggested_invoice_number' => $number,
        'invoice_date' => now()->toDateString(),
        'lorry_receipt_ids' => [$lrB1->id],
    ])->assertRedirect();

    expect(BrokerInvoice::query()->where('company_id', $ctxB['company']->id)->where('invoice_number', $number)->count())->toBe(1);
});

test('LEG-BRO-00387 admin can record partial invoice payment and update status', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $customer = invoiceParityCustomer($ctx);
    $lr = invoiceParityDeliveredLr($ctx, $customer, 1000.0);

    $invoice = app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$lr->id],
        'manual_invoice_number' => 'INV-M-003',
    ]);

    invoiceParityActAs($ctx, 'member');

    $this->withHeader('Accept', 'application/json')
        ->post(route('branch.broker.invoices.payments.store', [$invoice]), [
            'payment_mode' => 'cash',
            'amount_received' => 500,
            'payment_date' => now()->toDateString(),
        ])
        ->assertOk()
        ->assertJson([
            'success' => true,
            'paid_amount' => '500.00',
            'remaining_amount' => '500.00',
            'payment_status' => 'partial',
        ]);

    $invoice->refresh();
    expect(BrokerInvoicePayment::query()->where('broker_invoice_id', $invoice->id)->count())->toBe(1)
        ->and($invoice->payment_status)->toBe(BrokerInvoicePaymentStatus::Partial)
        ->and((float) $invoice->amount_received)->toBe(500.0)
        ->and((float) $invoice->balance_due)->toBe(500.0);
});

test('LEG-BRO-00388 store payment rejects direct overpayment without persisting records', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $customer = invoiceParityCustomer($ctx);
    $lr = invoiceParityDeliveredLr($ctx, $customer, 100.0);

    $invoice = app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$lr->id],
        'manual_invoice_number' => 'INV-M-004',
    ]);

    invoiceParityActAs($ctx, 'member');

    $this->withHeader('Accept', 'application/json')
        ->post(route('branch.broker.invoices.payments.store', [$invoice]), [
            'payment_mode' => 'cash',
            'amount_received' => 200,
            'payment_date' => now()->toDateString(),
        ])
        ->assertStatus(422)
        ->assertJson(['success' => false]);

    expect(BrokerInvoicePayment::query()->where('broker_invoice_id', $invoice->id)->count())->toBe(0)
        ->and((float) $invoice->fresh()->balance_due)->toBe(100.0);
});

test('LEG-BRO-00389 payment with tds and deduction settles invoice and posts balanced accounting voucher', function () {
    $ctx = brokerWorkspace(['accounting']);
    tripActivate($ctx['company'], $ctx['branch']);
    $customer = invoiceParityCustomer($ctx);
    $lr = invoiceParityDeliveredLr($ctx, $customer, 100000.0);

    $invoice = app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$lr->id],
        'manual_invoice_number' => 'INV-M-004B',
    ]);

    invoiceParityActAs($ctx, 'member');

    $this->withHeader('Accept', 'application/json')
        ->post(route('branch.broker.invoices.payments.store', [$invoice]), [
            'payment_mode' => 'bank',
            'amount_received' => 97000,
            'tds_amount' => 2000,
            'deduction_amount' => 1000,
            'deduction_reason' => 'Quality shortage',
            'remark' => 'Full settlement with TDS & deductions',
            'payment_date' => now()->toDateString(),
        ])
        ->assertOk()
        ->assertJson([
            'success' => true,
            'paid_amount' => '100000.00',
            'remaining_amount' => '0.00',
            'payment_status' => 'paid',
        ]);

    $invoice->refresh();
    $payment = BrokerInvoicePayment::query()->where('broker_invoice_id', $invoice->id)->firstOrFail();

    expect((float) $payment->amount_received)->toBe(97000.0)
        ->and((float) $payment->tds_amount)->toBe(2000.0)
        ->and((float) $payment->deduction_amount)->toBe(1000.0)
        ->and($payment->deduction_reason)->toBe('Quality shortage')
        ->and($invoice->settledTotal())->toBe('100000.00')
        ->and((float) $invoice->balance_due)->toBe(0.0)
        ->and($invoice->payment_status)->toBe(BrokerInvoicePaymentStatus::Paid)
        ->and($invoice->status)->toBe(BrokerInvoiceStatus::Paid);

    $link = AccountingPostingLink::query()
        ->where('company_id', $ctx['company']->id)
        ->where('source_type', BrokerInvoicePayment::class)
        ->where('source_id', $payment->id)
        ->where('posting_purpose', 'invoice_payment')
        ->where('status', AccountingPostingStatus::Posted->value)
        ->first();

    expect($link)->not->toBeNull();
    $voucher = AccountingVoucher::query()->with('lines')->findOrFail($link->accounting_voucher_id);
    expect($voucher->voucher_type)->toBe(AccountingVoucherType::Receipt)
        ->and((float) $voucher->total_debit)->toBe(100000.0)
        ->and((float) $voucher->total_credit)->toBe(100000.0)
        ->and(bccomp((string) $voucher->total_debit, (string) $voucher->total_credit, 2))->toBe(0);
});

test('LEG-BRO-00390 store payment rejects overpayment when received plus tds and deduction exceeds balance', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $customer = invoiceParityCustomer($ctx);
    $lr = invoiceParityDeliveredLr($ctx, $customer, 5000.0);

    $invoice = app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$lr->id],
        'manual_invoice_number' => 'INV-M-004C',
    ]);

    invoiceParityActAs($ctx, 'member');

    $this->withHeader('Accept', 'application/json')
        ->post(route('branch.broker.invoices.payments.store', [$invoice]), [
            'payment_mode' => 'bank',
            'amount_received' => 4800,
            'tds_amount' => 200,
            'deduction_amount' => 500,
            'deduction_reason' => 'Quality shortage',
            'payment_date' => now()->toDateString(),
        ])
        ->assertStatus(422)
        ->assertJson(['success' => false]);

    expect(BrokerInvoicePayment::query()->where('broker_invoice_id', $invoice->id)->count())->toBe(0)
        ->and((float) $invoice->fresh()->balance_due)->toBe(5000.0);
});

test('LEG-BRO-00391 invoice json payload includes full gst amount and rate breakup', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $customer = invoiceParityConfigureIntraStateGst($ctx);
    $lr = invoiceParityDeliveredLr($ctx, $customer, 1000.0);

    $invoice = app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$lr->id],
        'manual_invoice_number' => 'INV-GST-001',
    ]);

    invoiceParityActAs($ctx, 'member');

    $response = $this->withHeader('Accept', 'application/json')
        ->get(route('branch.broker.invoices.show', [$invoice]));

    $response->assertOk();
    $data = $response->json();

    expect((float) $data['taxable_total'])->toBe(1000.0)
        ->and((float) $data['invoice_total'])->toBe(1180.0)
        ->and((float) $data['cgst_amount'])->toBe(90.0)
        ->and((float) $data['sgst_amount'])->toBe(90.0)
        ->and((float) $data['igst_amount'])->toBe(0.0)
        ->and((float) $data['cgst_rate'])->toBe(9.0)
        ->and((float) $data['sgst_rate'])->toBe(9.0)
        ->and((float) $data['igst_rate'])->toBe(0.0)
        ->and((float) $data['gst_amount'])->toBe(180.0);
});

test('LEG-BRO-00392 invoice show page exposes full tax breakup in inertia payload', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $customer = invoiceParityConfigureIntraStateGst($ctx);
    $lr = invoiceParityDeliveredLr($ctx, $customer, 1000.0);

    $invoice = app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$lr->id],
        'manual_invoice_number' => 'INV-SHOW-001',
    ]);

    invoiceParityActAs($ctx, 'member');

    $this->get(route('branch.broker.invoices.show', [$invoice]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('broker/invoices/show')
            ->where('invoice.manual_invoice_number', 'INV-SHOW-001')
            ->where('invoice.supply_type', 'intra_state')
            ->where('invoice.taxable_total', '1000.00')
            ->where('invoice.cgst_amount', '90.00')
            ->where('invoice.sgst_amount', '90.00')
            ->where('invoice.igst_amount', '0.00')
            ->where('invoice.gst_amount', '180.00')
            ->where('invoice.invoice_total', '1180.00'));
});

test('LEG-BRO-00393 invoice edit page loads cleanly when invoice has zero lr lines', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $customer = invoiceParityCustomer($ctx);

    $invoice = BrokerInvoice::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'billing_customer_party_id' => $customer->id,
        'invoice_number' => 'BRK-INV-NULL-LR',
        'manual_invoice_number' => 'INV-NULL-LR',
        'status' => BrokerInvoiceStatus::Issued,
        'payment_status' => BrokerInvoicePaymentStatus::Unpaid->value,
        'custom_invoice_type' => 'rate_difference',
        'invoice_date' => now()->toDateString(),
        'taxable_total' => '1000.00',
        'gst_amount' => '0.00',
        'invoice_total' => '1000.00',
        'amount_received' => '0.00',
        'customer_tds_amount' => '0.00',
        'balance_due' => '1000.00',
        'created_by_user_id' => $ctx['member']->id,
    ]);

    invoiceParityActAs($ctx, 'member');

    $this->get(route('branch.broker.invoices.edit', [$invoice]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('broker/invoices/edit')
            ->where('invoice.id', $invoice->id));
});

test('LEG-BRO-00394 FTL update swaps Bilty selection releasing removed LRs and updating totals and accounting', function () {
    $ctx = brokerWorkspace(['accounting']);
    tripActivate($ctx['company'], $ctx['branch']);

    $customer = invoiceParityCustomer($ctx);
    $lr1 = invoiceParityDeliveredLr($ctx, $customer, 100.0, 'MEMO-ED-1');
    $lr2 = invoiceParityDeliveredLr($ctx, $customer, 100.0, 'MEMO-ED-2');
    $lr3 = invoiceParityDeliveredLr($ctx, $customer, 150.0, 'MEMO-ED-3');

    $invoice = app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$lr1->id, $lr2->id],
        'manual_invoice_number' => 'INV-MEMO-EDIT',
    ]);

    expect((float) $invoice->taxable_total)->toBe(200.0)
        ->and($lr1->fresh()->status)->toBe(LrStatus::Invoiced)
        ->and($lr2->fresh()->status)->toBe(LrStatus::Invoiced)
        ->and($lr3->fresh()->status)->toBe(LrStatus::Delivered);

    invoiceParityActAs($ctx, 'member');

    $this->put(route('branch.ftl-invoices.update', [$invoice]), [
        'invoice_date' => now()->toDateString(),
        'lorry_receipt_ids' => [$lr2->id, $lr3->id],
        'remark' => 'Swap LR1 for LR3',
        'edit_remark' => 'Parity memo selection swap via FTL edit',
    ])->assertRedirect(route('branch.broker.invoices.show', [$invoice]));

    $invoice->refresh()->load('lines');
    $lineLrIds = $invoice->lines->pluck('lorry_receipt_id')->all();

    expect($lineLrIds)->toEqualCanonicalizing([$lr2->id, $lr3->id])
        ->and($lr1->fresh()->status)->toBe(LrStatus::Delivered)
        ->and($lr2->fresh()->status)->toBe(LrStatus::Invoiced)
        ->and($lr3->fresh()->status)->toBe(LrStatus::Invoiced)
        ->and((float) $invoice->taxable_total)->toBe(250.0)
        ->and((float) $invoice->invoice_total)->toBe(250.0)
        ->and((float) $invoice->balance_due)->toBe(250.0);

    $activeLink = AccountingPostingLink::query()
        ->where('company_id', $ctx['company']->id)
        ->where('source_type', BrokerInvoice::class)
        ->where('source_id', $invoice->id)
        ->where('posting_purpose', 'invoice_issued')
        ->where('status', AccountingPostingStatus::Posted->value)
        ->firstOrFail();

    $activeVoucher = AccountingVoucher::query()->findOrFail($activeLink->accounting_voucher_id);
    expect((float) $activeVoucher->total_debit)->toBe(250.0)
        ->and((float) $activeVoucher->total_credit)->toBe(250.0);
});

test('LEG-BRO-00395 FTL edit preserves invoice number and customer while revising Bilties', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $customer = invoiceParityCustomer($ctx);
    $lr = invoiceParityDeliveredLr($ctx, $customer, 100.0);
    $lr2 = invoiceParityDeliveredLr($ctx, $customer, 150.0);

    $invoice = app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$lr->id],
        'manual_invoice_number' => 'INV-CLEAR-REF',
    ]);
    $systemNumber = $invoice->invoice_number;
    $customerId = $invoice->billing_customer_party_id;

    invoiceParityActAs($ctx, 'member');

    $this->put(route('branch.ftl-invoices.update', [$invoice]), [
        'invoice_date' => now()->toDateString(),
        'lorry_receipt_ids' => [$lr2->id],
        'edit_remark' => 'Preserve number while swapping Bilty',
    ])->assertRedirect(route('branch.broker.invoices.show', [$invoice]));

    $fresh = $invoice->fresh();
    expect($fresh->invoice_number)->toBe($systemNumber)
        ->and($fresh->manual_invoice_number)->toBe('INV-CLEAR-REF')
        ->and($fresh->billing_customer_party_id)->toBe($customerId)
        ->and($fresh->lines()->pluck('lorry_receipt_id')->all())->toEqualCanonicalizing([$lr2->id]);
});

test('LEG-BRO-00396 unauthorized operator and viewer cannot edit update cancel or delete invoice', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $customer = invoiceParityCustomer($ctx);
    $lr = invoiceParityDeliveredLr($ctx, $customer, 500.0);

    $workspace = app(CompanyWorkspaceService::class);
    $operator = User::factory()->customer()->create();
    $opMembership = $workspace->addMembership($ctx['company'], $operator, 'Join operator');
    $opAssignment = $workspace->assignBranch($opMembership, $ctx['branch'], 'Assign operator');
    app(RoleAssignmentService::class)->assignCustomerBranchRole(
        $ctx['owner'],
        $opMembership,
        $ctx['branch'],
        $opAssignment,
        Role::query()->where('slug', 'customer.operator')->where('domain', PermissionDomain::Customer->value)->firstOrFail(),
        'Grant operator',
    );
    $ctx['operator'] = $operator;

    $invoice = app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$lr->id],
        'manual_invoice_number' => 'INV-M-005',
    ]);

    foreach (['operator', 'viewer'] as $role) {
        invoiceParityActAs($ctx, $role);
        $this->get(route('branch.ftl-invoices.edit', [$invoice]))->assertForbidden();

        invoiceParityActAs($ctx, $role);
        $this->put(route('branch.ftl-invoices.update', [$invoice]), [
            'invoice_date' => now()->toDateString(),
            'lorry_receipt_ids' => [$lr->id],
            'edit_remark' => 'Not allowed',
        ])->assertForbidden();

        invoiceParityActAs($ctx, $role);
        $this->post(route('branch.broker.invoices.cancel', [$invoice]), [
            'cancellation_remark' => 'Not allowed',
        ])->assertForbidden();

        invoiceParityActAs($ctx, $role);
        $this->delete(route('branch.broker.invoices.destroy', [$invoice]), [
            'delete_remark' => 'Not allowed',
        ])->assertForbidden();
    }

    expect($invoice->fresh()->deleted_at)->toBeNull()
        ->and($invoice->fresh()->manual_invoice_number)->toBe('INV-M-005');
});

test('LEG-BRO-00397 admin cannot modify cancel or delete invoice after payment is recorded', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $customer = invoiceParityCustomer($ctx);
    $lr = invoiceParityDeliveredLr($ctx, $customer, 300.0);

    $service = app(BrokerInvoiceService::class);
    $invoice = $service->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$lr->id],
        'manual_invoice_number' => 'INV-M-006',
    ]);

    tripGrant('customer.admin', PermissionCodes::PLATFORM_DELETE);

    $service->recordPayment($invoice, $ctx['member'], [
        'amount_received' => '100.00',
        'payment_mode' => 'cash',
        'payment_date' => now()->toDateString(),
    ]);

    invoiceParityActAs($ctx, 'member');

    $this->from(route('branch.ftl-invoices.edit', [$invoice]))
        ->put(route('branch.ftl-invoices.update', [$invoice]), [
            'invoice_date' => now()->toDateString(),
            'lorry_receipt_ids' => [$lr->id],
            'edit_remark' => 'Should be blocked after payment',
        ])
        ->assertRedirect()
        ->assertSessionHasErrors('lorry_receipt_ids');

    invoiceParityActAs($ctx, 'member');
    $this->from('/invoices?source=broker')
        ->delete(route('branch.broker.invoices.destroy', [$invoice]), [
            'delete_remark' => 'Entered by mistake',
        ])
        ->assertRedirect('/invoices?source=broker')
        ->assertSessionHas('error');

    invoiceParityActAs($ctx, 'member');
    $this->from(route('branch.broker.invoices.show', [$invoice]))
        ->post(route('branch.broker.invoices.cancel', [$invoice]), [
            'cancellation_remark' => 'Should not cancel',
        ])
        ->assertRedirect()
        ->assertSessionHasErrors();

    expect($invoice->fresh()->manual_invoice_number)->toBe('INV-M-006')
        ->and($invoice->fresh()->deleted_at)->toBeNull()
        ->and($invoice->fresh()->status)->not->toBe(BrokerInvoiceStatus::Cancelled);
});

test('LEG-BRO-00398 destroy soft deletes regular unpaid invoice resets lrs to delivered and reverses accounting', function () {
    $ctx = brokerWorkspace(['accounting']);
    tripActivate($ctx['company'], $ctx['branch']);
    tripGrant('customer.admin', PermissionCodes::PLATFORM_DELETE);
    $customer = invoiceParityCustomer($ctx);
    $lr = invoiceParityDeliveredLr($ctx, $customer, 100.0);

    $invoice = app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$lr->id],
        'manual_invoice_number' => 'INV-DEL-001',
    ]);

    expect($lr->fresh()->status)->toBe(LrStatus::Invoiced);

    invoiceParityActAs($ctx, 'member');

    $this->delete(route('branch.broker.invoices.destroy', [$invoice]), [
        'delete_remark' => 'Entered by mistake',
    ])
        ->assertRedirect('/invoices?source=broker')
        ->assertSessionHas('success');

    $this->assertSoftDeleted('broker_invoices', ['id' => $invoice->id]);
    expect($lr->fresh()->status)->toBe(LrStatus::Delivered);

    $link = AccountingPostingLink::query()
        ->where('company_id', $ctx['company']->id)
        ->where('source_type', BrokerInvoice::class)
        ->where('source_id', $invoice->id)
        ->where('posting_purpose', 'invoice_issued')
        ->firstOrFail();

    expect($link->status)->toBe(AccountingPostingStatus::Reversed);
});

test('LEG-BRO-00399 destroy custom invoice soft deletes invoice without resetting lr status from invoiced', function () {
    tripGrant('customer.admin', PermissionCodes::PLATFORM_DELETE);
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $customer = invoiceParityCustomer($ctx);
    $lr = invoiceParityDeliveredLr($ctx, $customer, 100.0);

    $service = app(BrokerInvoiceService::class);
    $baseInvoice = $service->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$lr->id],
        'manual_invoice_number' => 'INV-BASE-001',
    ]);
    $baseInvoice->forceFill(['created_at' => now()->subMinute()])->save();
    expect($lr->fresh()->status)->toBe(LrStatus::Invoiced);

    $customInvoice = BrokerInvoice::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'lorry_receipt_id' => $lr->id,
        'billing_customer_party_id' => $customer->id,
        'invoice_number' => 'BRK-CUSTOM-002',
        'manual_invoice_number' => 'INV-DEL-CUSTOM-001',
        'status' => BrokerInvoiceStatus::Issued,
        'payment_status' => BrokerInvoicePaymentStatus::Unpaid->value,
        'custom_invoice_type' => 'rate_difference',
        'invoice_date' => tripCompanyToday($ctx),
        'taxable_total' => '100.00',
        'gst_amount' => '0.00',
        'invoice_total' => '100.00',
        'amount_received' => '0.00',
        'customer_tds_amount' => '0.00',
        'balance_due' => '100.00',
        'created_by_user_id' => $ctx['member']->id,
    ]);
    $customInvoice->lines()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $ctx['company']->id,
        'lorry_receipt_id' => null,
        'description' => 'Rate difference '.$lr->lr_number,
        'freight_amount' => '100.00',
        'charges_amount' => '0.00',
        'shortage_damage_amount' => '0.00',
        'line_total' => '100.00',
        'amount' => '100.00',
        'position' => 1,
    ]);

    invoiceParityActAs($ctx, 'member');

    $this->delete(route('branch.broker.invoices.destroy', [$customInvoice]), [
        'delete_remark' => 'Entered by mistake',
    ])
        ->assertRedirect('/invoices?source=broker')
        ->assertSessionHas('success');

    $this->assertSoftDeleted('broker_invoices', ['id' => $customInvoice->id]);
    expect($lr->fresh()->status)->toBe(LrStatus::Invoiced)
        ->and($baseInvoice->fresh()->deleted_at)->toBeNull();
});

test('LEG-BRO-00400 FTL suggested invoice numbers stay company scoped', function () {
    $ctxA = brokerWorkspace();
    tripActivate($ctxA['company'], $ctxA['branch']);
    $custA = invoiceParityCustomer($ctxA, 'Admin Cust');
    $lrA = invoiceParityDeliveredLr($ctxA, $custA, 500.0);
    app(BrokerInvoiceService::class)->createInvoice($ctxA['company'], $ctxA['branch'], $ctxA['member'], [
        'billing_customer_party_id' => $custA->id,
        'lorry_receipt_ids' => [$lrA->id],
        'manual_invoice_number' => 'INV-ADMIN-1',
    ]);

    $ctxB = brokerWorkspace();
    tripActivate($ctxB['company'], $ctxB['branch']);
    $custB = invoiceParityCustomer($ctxB, 'Other Cust');
    $lrB = invoiceParityDeliveredLr($ctxB, $custB, 500.0);
    app(BrokerInvoiceService::class)->createInvoice($ctxB['company'], $ctxB['branch'], $ctxB['member'], [
        'billing_customer_party_id' => $custB->id,
        'lorry_receipt_ids' => [$lrB->id],
        'manual_invoice_number' => 'INV-OTHER-1',
    ]);

    expect(BrokerInvoice::query()->where('company_id', $ctxA['company']->id)->where('manual_invoice_number', 'INV-ADMIN-1')->exists())->toBeTrue()
        ->and(BrokerInvoice::query()->where('company_id', $ctxA['company']->id)->where('manual_invoice_number', 'INV-OTHER-1')->exists())->toBeFalse();
});

test('LEG-BRO-00401 FTL create groups only the selected customer Bilties', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $customerA = invoiceParityCustomer($ctx, 'Customer A');
    $customerB = invoiceParityCustomer($ctx, 'Customer B');
    $lrA = invoiceParityDeliveredLr($ctx, $customerA, 400.0);
    $lrB = invoiceParityDeliveredLr($ctx, $customerB, 600.0);

    invoiceParityActAs($ctx, 'member');

    $this->get(route('branch.ftl-invoices.create', ['customer_id' => $customerA->id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('branch/invoices/ftl/form')
            ->where('customer.id', $customerA->id)
            ->where('groups', fn ($groups) => collect($groups)->flatMap(fn ($group) => $group['bilties'])->pluck('id')->contains($lrA->id)
                && ! collect($groups)->flatMap(fn ($group) => $group['bilties'])->pluck('id')->contains($lrB->id)));
});

test('LEG-BRO-00402 FTL create groups support memo numbers containing slashes', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $customer = invoiceParityCustomer($ctx);
    $memo = '9387429/9387429';
    $lr = invoiceParityDeliveredLr($ctx, $customer, 250.0, $memo);

    invoiceParityActAs($ctx, 'member');

    $this->get(route('branch.ftl-invoices.create', ['customer_id' => $customer->id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('branch/invoices/ftl/form')
            ->where('groups', fn ($groups) => collect($groups)->contains(fn ($group) => ($group['memo_number'] ?? null) === $memo
                && collect($group['bilties'])->contains(fn ($bilty) => $bilty['id'] === $lr->id))));
});

test('LEG-BRO-00403 register payload reflects full settled amount and zero remaining for tds and deduction cleared invoice', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $customer = invoiceParityCustomer($ctx);
    $lr = invoiceParityDeliveredLr($ctx, $customer, 10000.0);

    $service = app(BrokerInvoiceService::class);
    $invoice = $service->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$lr->id],
        'manual_invoice_number' => 'INV-TDS-DT-1',
    ]);

    $service->recordPayment($invoice, $ctx['member'], [
        'payment_mode' => 'bank',
        'amount_received' => 9500,
        'tds_amount' => 300,
        'deduction_amount' => 200,
        'deduction_reason' => 'Transit shortage',
        'payment_date' => now()->toDateString(),
    ]);

    invoiceParityActAs($ctx, 'member');

    $json = $this->getJson('/invoices?source=broker')
        ->assertOk()
        ->json();

    $matched = collect($json['data'])->firstWhere('id', $invoice->id);

    expect($matched)->not->toBeNull()
        ->and($matched['paid_amount'])->toBe('10000.00')
        ->and($matched['balance_due'])->toBe('0.00')
        ->and($matched['payment_status'])->toBe('paid');

    invoiceParityActAs($ctx, 'member');
    $this->get('/invoices?source=broker')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('branch/invoices/index')
            ->where('invoices.data.0.id', $invoice->id)
            ->where('invoices.data.0.paid_amount', '10000.00')
            ->where('invoices.data.0.balance_due', '0.00'));
});
