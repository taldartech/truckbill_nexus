<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\BrokerInvoice;
use App\Models\CustomerWebSession;
use App\Models\LorryReceipt;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;

require_once __DIR__.'/../../Support/BrokerLorryHireHelpers.php';
require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';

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

function unifiedDeleteActAs(array $ctx): void
{
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $ctx['member']->id)->delete();
    test()->actingAs($ctx['member']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);
}

function unifiedDeleteCreateCustomer(array $ctx)
{
    return app(PartyService::class)->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Unified Delete Customer',
            'contact_number' => '9800088099',
            'state' => 'MH',
            'city' => 'Pune',
            'is_gst_applicable' => false,
        ],
        roles: [
            ['role' => PartyRoleType::Customer->value],
            ['role' => PartyRoleType::Consignor->value],
            ['role' => PartyRoleType::Consignee->value],
        ],
        remark: 'Unified delete test customer',
    );
}

function unifiedDeleteCreateInvoiceForLr(array $ctx, $customer, LorryReceipt $lr, string $invoiceNumber, string $invoiceDate): BrokerInvoice
{
    return app(FtlInvoiceService::class)->create($ctx['member'], $ctx['company'], $ctx['branch'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$lr->id],
        'invoice_number' => $invoiceNumber,
        'suggested_invoice_number' => $invoiceNumber,
        'invoice_date' => $invoiceDate,
        'credit_days' => 30,
    ]);
}

function unifiedDeleteCreateDeliveredPartloadLr(array $ctx, $customer): LorryReceipt
{
    $lr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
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
            'package_count' => 2,
            'actual_weight' => '100.00',
            'charged_weight' => '100.00',
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => '1500.00',
        ]],
    ]);

    $lr->forceFill([
        'status' => LrStatus::Delivered,
        'delivered_at' => now(),
    ])->save();

    return $lr->fresh() ?? $lr;
}

test('only the latest unpaid invoice across ownfleet, broker, and partload in broker_invoices can be deleted while older unpaid invoices can be cancelled', function (): void {
    $ctx = tripWorkspace([
        SubscriptionModule::OwnFleet->value,
        SubscriptionModule::Broker->value,
        SubscriptionModule::Partload->value,
    ], ['lorry_hire_voucher', 'invoice']);
    tripActivate($ctx['company'], $ctx['branch']);
    brokerGrantLorryHirePermissions();
    brokerGrantInvoicePermissions();
    tripGrantMany('customer.admin', [
        PermissionCodes::INVOICE_VIEW,
        PermissionCodes::INVOICE_CREATE,
        PermissionCodes::INVOICE_EDIT,
        PermissionCodes::INVOICE_CANCEL,
        PermissionCodes::INVOICE_DELETE,
        PermissionCodes::INVOICE_PRINT,
        PermissionCodes::PAYMENT_CREATE,
    ]);

    $customer = unifiedDeleteCreateCustomer($ctx);

    // 1. Oldest invoice: OwnFleet
    $ofTrip = tripCreatePendingTrip($ctx);
    $ofLr = $ofTrip->lorryReceipt()->firstOrFail();
    $ofLr->forceFill([
        'billing_customer_party_id' => $customer->id,
        'status' => LrStatus::Delivered,
        'delivered_at' => now(),
    ])->save();
    $ofTrip->forceFill(['status' => TripStatus::Completed])->save();
    $ownFleetInv = unifiedDeleteCreateInvoiceForLr($ctx, $customer, $ofLr->fresh(), '1', '2026-12-01');

    // 2. Middle invoice: Broker
    $brokerLr = brokerCreateLorryHire($ctx)->lorryReceipt;
    $brokerLr->forceFill([
        'billing_customer_party_id' => $customer->id,
        'status' => LrStatus::Delivered,
        'delivered_at' => now(),
    ])->save();
    $brokerInv = unifiedDeleteCreateInvoiceForLr($ctx, $customer, $brokerLr->fresh(), '2', '2026-12-02');

    // 3. Latest invoice: Partload (unpaid)
    $partloadLr = unifiedDeleteCreateDeliveredPartloadLr($ctx, $customer);
    $partloadInv = unifiedDeleteCreateInvoiceForLr($ctx, $customer, $partloadLr, '3', '2026-12-03');

    unifiedDeleteActAs($ctx);
    $this->get(route('branch.invoices.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('invoices.data', 3)
            ->where('invoices.data.0.id', $partloadInv->id)
            ->where('invoices.data.0.can_delete', true)
            ->where('invoices.data.1.id', $brokerInv->id)
            ->where('invoices.data.1.can_delete', false)
            ->where('invoices.data.1.urls.destroy', null)
            ->where('invoices.data.2.id', $ownFleetInv->id)
            ->where('invoices.data.2.can_delete', false)
            ->where('invoices.data.2.urls.destroy', null));

    // Older unpaid invoice cannot be deleted, but can be cancelled.
    unifiedDeleteActAs($ctx);
    $this->delete(route('branch.invoices.destroy', ['source' => 'broker', 'invoice' => $brokerInv->id]), [
        'delete_remark' => 'Should fail because not latest',
    ])->assertSessionHasErrors('delete_remark');

    unifiedDeleteActAs($ctx);
    $this->post(route('branch.broker.invoices.cancel', [$ownFleetInv]), [
        'cancellation_remark' => 'Cancelled older unpaid invoice',
    ])->assertRedirect();
    expect($ownFleetInv->fresh()?->status->value)->toBe('cancelled');

    // Latest unpaid invoice (Partload in broker_invoices) can be deleted and reverts LR to Delivered.
    unifiedDeleteActAs($ctx);
    $this->delete(route('branch.invoices.destroy', ['source' => 'broker', 'invoice' => $partloadInv->id]), [
        'delete_remark' => 'Delete latest unpaid Partload invoice',
    ])->assertRedirect()->assertSessionHasNoErrors();

    expect(BrokerInvoice::withTrashed()->find($partloadInv->id)?->deleted_at)->not->toBeNull();
    expect($partloadLr->fresh()?->status)->toBe(LrStatus::Delivered);

    // Next latest unpaid invoice (Broker) now becomes deletable unless paid.
    unifiedDeleteActAs($ctx);
    $this->get(route('branch.invoices.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('invoices.data', 2)
            ->where('invoices.data.0.id', $brokerInv->id)
            ->where('invoices.data.0.can_delete', true));

    // Record payment on Broker invoice -> paid invoice cannot be deleted.
    app(BrokerInvoiceService::class)->recordPayment($brokerInv->fresh(), $ctx['member'], [
        'amount_received' => (string) $brokerInv->invoice_total,
        'payment_mode' => 'bank',
    ]);

    unifiedDeleteActAs($ctx);
    $this->get(route('branch.invoices.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('invoices.data.0.id', $brokerInv->id)
            ->where('invoices.data.0.can_delete', false)
            ->where('invoices.data.0.urls.destroy', null));

    unifiedDeleteActAs($ctx);
    $this->delete(route('branch.invoices.destroy', ['source' => 'broker', 'invoice' => $brokerInv->id]), [
        'delete_remark' => 'Should fail because paid',
    ])->assertSessionHasErrors('delete_remark');
});
