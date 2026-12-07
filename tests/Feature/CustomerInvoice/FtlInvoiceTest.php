<?php

use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Broker\LorryHire\LorryHireService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptOperationalStatusService;
use App\Domains\CustomerInvoice\Ftl\Exceptions\FtlInvoiceAuthorizationException;
use App\Domains\CustomerInvoice\Ftl\Exceptions\FtlInvoiceConflictException;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Rbac\RoleAssignmentService;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\AccountingPostingLink;
use App\Models\BrokerInvoice;
use App\Models\LorryReceipt;
use App\Models\Party;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Support\Audit\AuditEntry;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__.'/../../Support/BrokerLorryHireHelpers.php';
require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../../Support/RbacPersonaHelpers.php';

beforeEach(function () {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
    brokerGrantLorryHirePermissions();
    brokerGrantDeliveryAdjustmentPermissions();
    brokerGrantInvoicePermissions();
});

afterEach(function () {
    TenantContextHolder::clear();
});

/**
 * @param  list<string>  $addonCodes
 * @return array<string, mixed>
 */
function ftlWorkspace(array $addonCodes = []): array
{
    $addons = array_values(array_unique(array_merge(['lorry_hire_voucher', 'invoice'], $addonCodes)));
    $ctx = tripWorkspace([SubscriptionModule::Broker->value, SubscriptionModule::OwnFleet->value], $addons);
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    $ctx['customer'] = tripCreateBillingCustomer($ctx);

    return $ctx;
}

/**
 * @param  array<string, mixed>  $ctx
 * @param  array<int, array<string, mixed>>|null  $goods
 */
function ftlDeliveredBrokerLr(array $ctx, ?string $memoNumber = null, ?Party $customer = null, ?array $goods = null): LorryReceipt
{
    $lr = brokerCreateBrokerLr($ctx, $goods);
    brokerSetBillingCustomer($lr, $ctx, $customer ?? $ctx['customer']);
    app(LorryHireService::class)->createFromLorryReceipt($lr->fresh(), $ctx['member'], brokerHirePayloadFromLr($lr->fresh()));

    return brokerDeliverLr($lr->fresh(), $ctx, $memoNumber);
}

/**
 * @param  array<string, mixed>  $ctx
 */
function ftlDeliveredOwnFleetLr(array $ctx): LorryReceipt
{
    $trip = tripCreatePendingTrip(array_merge($ctx, ['billingCustomer' => $ctx['customer']]));
    tripActivate($ctx['company'], $ctx['branch']);
    $status = app(LorryReceiptOperationalStatusService::class);
    $lr = $status->changeStatus($trip->lorryReceipt()->firstOrFail(), $ctx['member'], [
        'status' => LrStatus::InProgress->value,
        'starting_odometer' => '1000',
    ]);

    return $status->changeStatus($lr->fresh(), $ctx['member'], [
        'status' => LrStatus::Delivered->value,
        'ending_odometer' => '1150',
    ])->fresh();
}

/**
 * @param  array<string, mixed>  $ctx
 * @param  list<string>  $lorryReceiptIds
 * @param  array<string, mixed>  $overrides
 */
function ftlCreate(array $ctx, array $lorryReceiptIds, array $overrides = []): BrokerInvoice
{
    tripActivate($ctx['company'], $ctx['branch']);
    $service = app(FtlInvoiceService::class);
    $suggested = $service->suggestedInvoiceNumber($ctx['company']);

    return $service->create($ctx['member'], $ctx['company'], $ctx['branch'], array_merge([
        'billing_customer_party_id' => $ctx['customer']->id,
        'lorry_receipt_ids' => $lorryReceiptIds,
        'invoice_date' => now()->toDateString(),
        'due_date' => null,
        'invoice_number' => $suggested,
        'suggested_invoice_number' => $suggested,
        'remark' => null,
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $ctx
 */
function ftlNoFreightCreator(array $ctx): User
{
    $user = User::factory()->customer()->create(['password' => Hash::make('no-freight-secret')]);
    $workspace = app(CompanyWorkspaceService::class);
    $membership = $workspace->addMembership($ctx['company'], $user, 'Join no freight');
    $assignment = $workspace->assignBranch($membership, $ctx['branch'], 'Assign no freight');
    app(RoleAssignmentService::class)->assignCustomerBranchRole(
        $ctx['owner'],
        $membership,
        $ctx['branch'],
        $assignment,
        Role::query()->where('slug', 'customer.viewer_no_freight')->where('domain', PermissionDomain::Customer->value)->firstOrFail(),
        'Grant no-freight creator',
    );
    foreach ([PermissionCodes::BROKER_INVOICE_VIEW, PermissionCodes::BROKER_INVOICE_CREATE, PermissionCodes::INVOICE_VIEW, PermissionCodes::INVOICE_CREATE] as $code) {
        tripGrant('customer.viewer_no_freight', $code);
    }

    return $user;
}

test('only delivered uninvoiced broker and ownfleet bilties of the customer are eligible, grouped by memo with NO POD last', function () {
    $ctx = ftlWorkspace();
    $memoLr = ftlDeliveredBrokerLr($ctx, 'MEMO-FTL-1');
    $noMemoLr = ftlDeliveredBrokerLr($ctx);
    $ownFleetLr = ftlDeliveredOwnFleetLr($ctx);

    $pendingLr = brokerCreateBrokerLr($ctx);
    brokerSetBillingCustomer($pendingLr, $ctx, $ctx['customer']);

    $otherCustomerLr = ftlDeliveredBrokerLr($ctx, customer: tripCreateBillingCustomer($ctx, 'AABCP9999E'));

    $partloadLr = ftlDeliveredBrokerLr($ctx);
    $partloadLr->forceFill(['workflow_context' => LrWorkflowContext::Partload])->save();

    $invoicedLr = ftlDeliveredBrokerLr($ctx);
    ftlCreate($ctx, [$invoicedLr->id]);

    rbacHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.ftl-invoices.create', ['customer_id' => $ctx['customer']->id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('branch/invoices/ftl/form')
            ->where('customer.id', $ctx['customer']->id)
            ->has('groups', 2)
            ->where('groups.0.memo_number', 'MEMO-FTL-1')
            ->where('groups.0.bilty_count', 1)
            ->where('groups.0.bilties.0.id', $memoLr->id)
            ->where('groups.1.label', 'NO POD')
            ->where('groups.1.memo_number', null)
            ->where('groups.1.bilty_count', 2)
            ->where('groups.1.bilties', fn ($bilties) => collect($bilties)->pluck('id')->sort()->values()->all()
                === collect([$noMemoLr->id, $ownFleetLr->id])->sort()->values()->all())
            ->where('permissions.can_view_freight', true)
            ->where('defaults.invoice_number', '2'));

    $eligibleIds = app(FtlInvoiceService::class)
        ->eligibleReceipts($ctx['member'], $ctx['company'], $ctx['branch'], $ctx['customer'])
        ->modelKeys();
    expect($eligibleIds)->not->toContain($pendingLr->id)
        ->and($eligibleIds)->not->toContain($otherCustomerLr->id)
        ->and($eligibleIds)->not->toContain($partloadLr->id)
        ->and($eligibleIds)->not->toContain($invoicedLr->id);
});

test('the create page shows only the customer selector until a customer is chosen', function () {
    $ctx = ftlWorkspace();
    ftlDeliveredBrokerLr($ctx);

    rbacHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.ftl-invoices.create'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('customer', null)
            ->where('groups', [])
            ->where('customerOptions', fn ($options) => collect($options)->pluck('id')->contains($ctx['customer']->id)));
});

test('bilties from another company cannot be invoiced', function () {
    $ctx = ftlWorkspace();
    $other = ftlWorkspace();
    $foreignLr = ftlDeliveredBrokerLr($other);

    expect(fn () => ftlCreate($ctx, [$foreignLr->id]))
        ->toThrow(FtlInvoiceConflictException::class);
});

test('bilties with multiple goods rates are flagged as Multiple with a per-row breakdown', function () {
    $ctx = ftlWorkspace();
    ftlDeliveredBrokerLr($ctx, goods: [
        [
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Cartons',
            'package_count' => 5,
            'actual_weight' => 1000,
            'charged_weight' => 1000,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 4000,
        ],
        [
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Drums',
            'package_count' => 2,
            'actual_weight' => 500,
            'charged_weight' => 500.5,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 2500,
        ],
    ]);

    rbacHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.ftl-invoices.create', ['customer_id' => $ctx['customer']->id]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('groups.0.bilties.0.has_multiple_rates', true)
            ->where('groups.0.bilties.0.rate', null)
            ->where('groups.0.bilties.0.charged_weight_kg', '1500.500')
            ->has('groups.0.bilties.0.goods', 2)
            ->where('groups.0.bilties.0.goods.0.rate', '4000.00')
            ->where('groups.0.bilties.0.goods.1.rate', '2500.00')
            ->where('groups.0.bilties.0.bilty_amount', '6500.00'));
});

test('no-freight users receive no freight, rates or amounts in props or preview', function () {
    $ctx = ftlWorkspace();
    $lr = ftlDeliveredBrokerLr($ctx, 'MEMO-NF-1');
    $viewer = ftlNoFreightCreator($ctx);

    $this->withoutMiddleware(PreventRequestForgery::class);
    rbacHttpAs($viewer, $ctx);
    $this->get(route('branch.ftl-invoices.create', ['customer_id' => $ctx['customer']->id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('permissions.can_view_freight', false)
            ->where('groups.0.freight_total', null)
            ->where('groups.0.bilties.0.bilty_amount', null)
            ->where('groups.0.bilties.0.net_amount', null)
            ->where('groups.0.bilties.0.goods.0.rate', null)
            ->where('groups.0.bilties.0.charged_weight_kg', '100.000'));

    rbacHttpAs($viewer, $ctx);
    $this->postJson(route('branch.ftl-invoices.preview'), [
        'billing_customer_party_id' => $ctx['customer']->id,
        'lorry_receipt_ids' => [$lr->id],
    ])->assertOk()
        ->assertJsonPath('totals.bilty_count', 1)
        ->assertJsonPath('totals.taxable_total', null)
        ->assertJsonPath('totals.invoice_total', null);
});

test('preview returns server totals with GST for a combined broker and ownfleet selection', function () {
    $ctx = ftlWorkspace();
    $broker = ftlDeliveredBrokerLr($ctx, 'MEMO-PV-1');
    $ownFleet = ftlDeliveredOwnFleetLr($ctx);

    $this->withoutMiddleware(PreventRequestForgery::class);
    rbacHttpAs($ctx['member'], $ctx);
    $this->postJson(route('branch.ftl-invoices.preview'), [
        'billing_customer_party_id' => $ctx['customer']->id,
        'lorry_receipt_ids' => [$broker->id, $ownFleet->id],
    ])->assertOk()
        ->assertJsonPath('totals.bilty_count', 2)
        ->assertJsonPath('totals.freight_total', '19500.00')
        ->assertJsonPath('totals.taxable_total', '19500.00')
        ->assertJsonPath('totals.round_off', '0.00');
});

test('creating an invoice is atomic: lines, snapshots, invoiced status, audit and the auto number', function () {
    $ctx = ftlWorkspace();
    $broker = ftlDeliveredBrokerLr($ctx, 'MEMO-CR-1');
    $ownFleet = ftlDeliveredOwnFleetLr($ctx);
    $suggested = app(FtlInvoiceService::class)->suggestedInvoiceNumber($ctx['company']);

    $this->withoutMiddleware(PreventRequestForgery::class);
    rbacHttpAs($ctx['member'], $ctx);
    $response = $this->post(route('branch.ftl-invoices.store'), [
        'billing_customer_party_id' => $ctx['customer']->id,
        'lorry_receipt_ids' => [$ownFleet->id, $broker->id],
        'invoice_date' => now()->toDateString(),
        'invoice_number' => $suggested,
        'suggested_invoice_number' => $suggested,
        'remark' => 'December freight',
    ]);

    $invoice = BrokerInvoice::query()->where('company_id', $ctx['company']->id)->latest('created_at')->firstOrFail();
    $response->assertRedirect(route('branch.broker.invoices.show', [$invoice]))
        ->assertSessionHas('success');

    expect($invoice->invoice_number)->toBe($suggested)
        ->and($invoice->status)->toBe(BrokerInvoiceStatus::Issued)
        ->and($invoice->remark)->toBe('December freight')
        ->and($invoice->lines()->count())->toBe(2)
        ->and($invoice->lines()->orderBy('position')->first()->lorry_receipt_id)->toBe($broker->id)
        ->and(data_get($invoice->gst_rate_snapshot, 'bilty_count'))->toBe(2)
        ->and(data_get($invoice->gst_rate_snapshot, 'round_off'))->toBe('0.00')
        ->and($broker->fresh()->status)->toBe(LrStatus::Invoiced)
        ->and($ownFleet->fresh()->status)->toBe(LrStatus::Invoiced)
        ->and(AuditEntry::query()->where('subject_type', BrokerInvoice::class)->where('subject_id', $invoice->id)->exists())->toBeTrue();
});

test('an edited invoice number is reserved as a manual number and duplicates are rejected', function () {
    $ctx = ftlWorkspace();
    $first = ftlDeliveredBrokerLr($ctx);
    $second = ftlDeliveredBrokerLr($ctx);

    $invoice = ftlCreate($ctx, [$first->id], ['invoice_number' => 'FTL/DEC/7']);
    expect($invoice->invoice_number)->toBe('FTL/DEC/7');

    expect(fn () => ftlCreate($ctx, [$second->id], ['invoice_number' => 'FTL/DEC/7']))
        ->toThrow(ValidationException::class);
    expect($second->fresh()->status)->toBe(LrStatus::Delivered);
});

test('a stale suggested number is not silently replaced when another invoice took it', function () {
    $ctx = ftlWorkspace();
    $first = ftlDeliveredBrokerLr($ctx);
    $second = ftlDeliveredBrokerLr($ctx);
    $stale = app(FtlInvoiceService::class)->suggestedInvoiceNumber($ctx['company']);

    ftlCreate($ctx, [$first->id]);

    try {
        ftlCreate($ctx, [$second->id], ['invoice_number' => $stale, 'suggested_invoice_number' => $stale]);
        $this->fail('Expected a stale-number validation error.');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey('invoice_number');
    }
    expect($second->fresh()->status)->toBe(LrStatus::Delivered)
        ->and(BrokerInvoice::query()->where('company_id', $ctx['company']->id)->count())->toBe(1);
});

test('a bilty already claimed by another invoice cannot be invoiced again', function () {
    $ctx = ftlWorkspace();
    $lr = ftlDeliveredBrokerLr($ctx);

    ftlCreate($ctx, [$lr->id]);

    $this->withoutMiddleware(PreventRequestForgery::class);
    rbacHttpAs($ctx['member'], $ctx);
    $suggested = app(FtlInvoiceService::class)->suggestedInvoiceNumber($ctx['company']);
    $this->post(route('branch.ftl-invoices.store'), [
        'billing_customer_party_id' => $ctx['customer']->id,
        'lorry_receipt_ids' => [$lr->id],
        'invoice_date' => now()->toDateString(),
        'invoice_number' => $suggested,
        'suggested_invoice_number' => $suggested,
    ])->assertSessionHasErrors('lorry_receipt_ids');

    expect(BrokerInvoice::query()->where('company_id', $ctx['company']->id)->count())->toBe(1);
});

test('users without ownfleet invoice permission cannot invoice ownfleet bilties', function () {
    $ctx = ftlWorkspace();
    $ownFleet = ftlDeliveredOwnFleetLr($ctx);
    RolePermission::query()
        ->where('role_id', Role::query()->where('slug', 'customer.admin')->where('domain', PermissionDomain::Customer->value)->value('id'))
        ->where('permission_id', Permission::query()->where('code', PermissionCodes::INVOICE_CREATE)->value('id'))
        ->delete();
    Cache::flush();

    $this->withoutMiddleware(PreventRequestForgery::class);
    rbacHttpAs($ctx['member'], $ctx);
    $suggested = app(FtlInvoiceService::class)->suggestedInvoiceNumber($ctx['company']);
    $this->post(route('branch.ftl-invoices.store'), [
        'billing_customer_party_id' => $ctx['customer']->id,
        'lorry_receipt_ids' => [$ownFleet->id],
        'invoice_date' => now()->toDateString(),
        'invoice_number' => $suggested,
        'suggested_invoice_number' => $suggested,
    ])->assertForbidden();

    expect($ownFleet->fresh()->status)->toBe(LrStatus::Delivered);
});

test('ownfleet-only companies can create unified ftl invoices without broker invoice add-on', function () {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    $ctx['customer'] = tripCreateBillingCustomer($ctx);
    $ownFleet = ftlDeliveredOwnFleetLr($ctx);

    rbacHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.ftl-invoices.create'))->assertOk();

    rbacHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.lorry-receipts.show', [$ownFleet]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where(
            'primaryOperation.invoice_create_url',
            route('branch.ftl-invoices.create', ['customer_id' => $ctx['customer']->id], absolute: false),
        ));
});

test('broker without invoice add-on cannot create unified ftl invoices for broker bilties', function () {
    $ctx = tripWorkspace(
        [SubscriptionModule::Broker->value, SubscriptionModule::OwnFleet->value],
        ['lorry_hire_voucher'],
    );
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    brokerGrantInvoicePermissions();
    $ctx['customer'] = tripCreateBillingCustomer($ctx);
    $brokerLr = ftlDeliveredBrokerLr($ctx, 'MEMO-NO-INV');
    $ownFleet = ftlDeliveredOwnFleetLr($ctx);

    $ftl = app(FtlInvoiceService::class);
    expect($ftl->eligibleReceipts($ctx['member'], $ctx['company'], $ctx['branch'], $ctx['customer'])->modelKeys())
        ->toBe([$ownFleet->id])
        ->and(fn () => $ftl->create($ctx['member'], $ctx['company'], $ctx['branch'], [
            'billing_customer_party_id' => $ctx['customer']->id,
            'lorry_receipt_ids' => [$brokerLr->id],
            'invoice_date' => tripCompanyToday($ctx),
            'invoice_number' => $ftl->suggestedInvoiceNumber($ctx['company']),
            'suggested_invoice_number' => $ftl->suggestedInvoiceNumber($ctx['company']),
        ]))->toThrow(FtlInvoiceAuthorizationException::class);
});

test('delivered ownfleet bilties link to the unified invoice screen', function () {
    $ctx = ftlWorkspace();
    $ownFleet = ftlDeliveredOwnFleetLr($ctx);

    rbacHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.lorry-receipts.show', [$ownFleet]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where(
            'primaryOperation.invoice_create_url',
            route('branch.ftl-invoices.create', ['customer_id' => $ctx['customer']->id], absolute: false),
        ));

    ftlCreate($ctx, [$ownFleet->id]);

    rbacHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.lorry-receipts.show', [$ownFleet]))
        ->assertInertia(fn (Assert $page) => $page->where('primaryOperation.invoice_create_url', null));
});

test('invoice issue posts accounting once when the accounting add-on is subscribed', function () {
    $ctx = ftlWorkspace(['accounting']);
    $lr = ftlDeliveredBrokerLr($ctx, 'MEMO-ACC-FTL');

    $invoice = ftlCreate($ctx, [$lr->id]);

    expect(AccountingPostingLink::query()
        ->where('source_type', BrokerInvoice::class)
        ->where('source_id', $invoice->id)
        ->where('posting_purpose', 'invoice_issued')
        ->count())->toBe(1);
});

test('editing an invoice adds and removes bilties, requires an edit remark and audits the change', function () {
    $ctx = ftlWorkspace();
    $kept = ftlDeliveredBrokerLr($ctx, 'MEMO-ED-1');
    $removed = ftlDeliveredBrokerLr($ctx);
    $added = ftlDeliveredOwnFleetLr($ctx);
    $invoice = ftlCreate($ctx, [$kept->id, $removed->id]);

    rbacHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.ftl-invoices.edit', [$invoice]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('mode', 'edit')
            ->where('selectedLorryReceiptIds', fn ($ids) => collect($ids)->sort()->values()->all() === collect([$kept->id, $removed->id])->sort()->values()->all())
            ->where('previous.totals.bilty_count', 2)
            ->has('groups', 2));

    $this->withoutMiddleware(PreventRequestForgery::class);
    rbacHttpAs($ctx['member'], $ctx);
    $this->put(route('branch.ftl-invoices.update', [$invoice]), [
        'lorry_receipt_ids' => [$kept->id, $added->id],
        'invoice_date' => now()->toDateString(),
    ])->assertSessionHasErrors('edit_remark');

    rbacHttpAs($ctx['member'], $ctx);
    $this->put(route('branch.ftl-invoices.update', [$invoice]), [
        'lorry_receipt_ids' => [$kept->id, $added->id],
        'invoice_date' => now()->toDateString(),
        'edit_remark' => 'Swap Bilty per customer request',
    ])->assertRedirect(route('branch.broker.invoices.show', [$invoice]));

    $invoice->refresh();
    expect($invoice->lines()->pluck('lorry_receipt_id')->sort()->values()->all())
        ->toBe(collect([$kept->id, $added->id])->sort()->values()->all())
        ->and($removed->fresh()->status)->toBe(LrStatus::Delivered)
        ->and($added->fresh()->status)->toBe(LrStatus::Invoiced)
        ->and(AuditEntry::query()
            ->where('subject_type', BrokerInvoice::class)
            ->where('subject_id', $invoice->id)
            ->where('remark', 'Swap Bilty per customer request')
            ->exists())->toBeTrue();
});

test('invoices with recorded payments cannot be edited', function () {
    $ctx = ftlWorkspace();
    $lr = ftlDeliveredBrokerLr($ctx);
    $invoice = ftlCreate($ctx, [$lr->id]);
    $invoice->forceFill(['amount_received' => '100.00'])->save();

    rbacHttpAs($ctx['member'], $ctx);
    $this->get(route('branch.ftl-invoices.edit', [$invoice]))
        ->assertRedirect(route('branch.broker.invoices.show', [$invoice]))
        ->assertSessionHas('error');
});

test('ftl invoice stores particulars, invoice charges and invoice tds basis', function () {
    $ctx = ftlWorkspace();
    $customer = $ctx['customer'];
    $customer->forceFill(['pan' => 'AABCP1234E'])->save();
    $lr = ftlDeliveredBrokerLr($ctx, null, $customer);

    $this->withoutMiddleware(PreventRequestForgery::class);
    rbacHttpAs($ctx['member'], $ctx);

    $this->postJson(route('branch.ftl-invoices.preview'), [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$lr->id],
        'charges' => [[
            'charge_type' => 'detention',
            'description' => 'Gate waiting',
            'amount' => '250.00',
        ]],
    ])->assertOk()
        ->assertJsonPath('totals.invoice_charges_total', '250.00')
        ->assertJsonPath('totals.invoice_tds_rate_percent', '2.00')
        ->assertJsonPath('totals.round_off', '0.00');

    $suggested = app(FtlInvoiceService::class)->suggestedInvoiceNumber($ctx['company']);
    $invoice = app(FtlInvoiceService::class)->create($ctx['member'], $ctx['company'], $ctx['branch'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$lr->id],
        'invoice_date' => now()->toDateString(),
        'due_date' => null,
        'invoice_number' => $suggested,
        'suggested_invoice_number' => $suggested,
        'particulars_mode' => 'combined_freight',
        'charges' => [[
            'charge_type' => 'detention',
            'description' => 'Gate waiting',
            'amount' => '250.00',
        ]],
    ]);

    expect($invoice->particulars_mode)->toBe('combined_freight')
        ->and((string) $invoice->additional_charges_total)->toBe('250.00')
        ->and((string) $invoice->invoice_tds_rate_percent)->toBe('2.00')
        ->and((string) $invoice->tds_basis_freight)->toBe(number_format((float) $lr->fresh()->freight_total, 2, '.', ''))
        ->and($invoice->charges()->count())->toBe(1)
        ->and((string) $invoice->gst_rate_snapshot['round_off'])->toBe('0.00');
});
