<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\BrokerInvoice;
use App\Models\CustomerWebSession;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;

require_once __DIR__.'/../Support/OwnFleetTripHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
    $this->withoutMiddleware(PreventRequestForgery::class);
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

function actAsPartloadBranch(array $ctx): void
{
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $ctx['member']->id)->delete();
    test()->actingAs($ctx['member']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);
}

test('delivered partload bilty can be invoiced via unified create invoice into broker_invoices and listed on customer invoices', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::Partload->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
        PermissionCodes::INVOICE_VIEW,
        PermissionCodes::INVOICE_CREATE,
        PermissionCodes::INVOICE_EDIT,
        PermissionCodes::INVOICE_PRINT,
    ]);

    actAsPartloadBranch($ctx);

    $customer = app(PartyService::class)->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Partload Billing Customer',
            'contact_number' => '9800088011',
            'state' => 'MH',
            'city' => 'Pune',
            'is_gst_applicable' => false,
        ],
        roles: [
            ['role' => PartyRoleType::Customer->value],
            ['role' => PartyRoleType::Consignor->value],
            ['role' => PartyRoleType::Consignee->value],
        ],
        remark: 'Partload unified invoice customer',
    );

    $deliveredLr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'workflow_context' => LrWorkflowContext::Partload->value,
        'lr_date' => tripCompanyToday($ctx),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'billing_customer_party_id' => $customer->id,
        'consignor_party_id' => $customer->id,
        'consignee_party_id' => $customer->id,
        'freight_payment_term' => PartloadFreightPaymentTerm::ToBeBilled->value,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Cartons',
            'package_count' => 4,
            'actual_weight' => '200.00',
            'charged_weight' => '200.00',
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => '2500.00',
        ]],
    ]);

    $deliveredLr->forceFill([
        'status' => LrStatus::Delivered,
        'delivered_at' => now(),
    ])->save();

    $pendingLr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'workflow_context' => LrWorkflowContext::Partload->value,
        'lr_date' => tripCompanyToday($ctx),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'billing_customer_party_id' => $customer->id,
        'consignor_party_id' => $customer->id,
        'consignee_party_id' => $customer->id,
        'freight_payment_term' => PartloadFreightPaymentTerm::ToBeBilled->value,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Pending Cartons',
            'package_count' => 2,
            'actual_weight' => '100.00',
            'charged_weight' => '100.00',
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => '1200.00',
        ]],
    ]);

    $this->get(route('branch.invoices.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('urls.create', route('branch.ftl-invoices.create', absolute: false))
            ->where('urls.create_partload', null));

    actAsPartloadBranch($ctx);
    $this->get(route('branch.ftl-invoices.create', ['customer_id' => $customer->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('groups', 1)
            ->where('groups.0.bilties.0.id', $deliveredLr->id));

    actAsPartloadBranch($ctx);
    $this->post(route('branch.ftl-invoices.store'), [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$pendingLr->id],
        'invoice_number' => 'PL-INV-FAIL',
        'suggested_invoice_number' => 'PL-INV-FAIL',
        'invoice_date' => tripCompanyToday($ctx),
        'credit_days' => 30,
    ])->assertSessionHasErrors('lorry_receipt_ids');

    actAsPartloadBranch($ctx);
    $this->post(route('branch.ftl-invoices.store'), [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$deliveredLr->id],
        'invoice_number' => '1',
        'suggested_invoice_number' => '1',
        'invoice_date' => tripCompanyToday($ctx),
        'credit_days' => 30,
    ])->assertRedirect()->assertSessionHasNoErrors();

    $invoice = BrokerInvoice::query()
        ->where('company_id', $ctx['company']->id)
        ->first();

    expect($invoice)->not->toBeNull();
    expect($deliveredLr->fresh()?->status)->toBe(LrStatus::Invoiced);

    actAsPartloadBranch($ctx);
    $this->get(route('branch.invoices.index', ['source' => 'partload']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('invoices.data', 1)
            ->where('invoices.data.0.id', $invoice->id)
            ->where('invoices.data.0.source_label', 'Partload'));

    actAsPartloadBranch($ctx);
    $this->get(route('branch.broker.invoices.show', [$invoice]))
        ->assertOk();
});
