<?php

use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Models\BrokerInvoiceLine;
use App\Models\LorryReceipt;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Support\Facades\Cache;

require_once __DIR__.'/../Support/BrokerLorryHireHelpers.php';
require_once __DIR__.'/../Support/OwnFleetTripHelpers.php';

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

test('invoice lines snapshot lc fields so later bilty edits do not change the invoice', function () {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);

    $hire = brokerCreateLorryHire($ctx);
    $customer = brokerSetBillingCustomer($hire->lorryReceipt, $ctx);
    $lr = brokerDeliverLr($hire->lorryReceipt, $ctx);
    $lr->forceFill([
        'lc_number' => 'LC-INV-1',
        'lc_date' => '2026-12-01',
    ])->save();

    $invoice = app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$lr->id],
    ]);

    $line = BrokerInvoiceLine::query()
        ->where('broker_invoice_id', $invoice->id)
        ->where('lorry_receipt_id', $lr->id)
        ->first();

    expect($line)->not->toBeNull()
        ->and($line->lc_number)->toBe('LC-INV-1')
        ->and($line->lc_date?->toDateString())->toBe('2026-12-01');

    LorryReceipt::query()->whereKey($lr->id)->update([
        'lc_number' => 'LC-CHANGED-AFTER',
        'lc_date' => '2026-12-31',
    ]);

    $line->refresh();

    expect($line->lc_number)->toBe('LC-INV-1')
        ->and($line->lc_date?->toDateString())->toBe('2026-12-01');
});
