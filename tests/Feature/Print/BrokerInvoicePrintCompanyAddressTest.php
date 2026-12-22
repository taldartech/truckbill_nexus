<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Rbac\PermissionCodes;
use App\Http\Middleware\EnforceWebSessionPolicy;
use App\Models\CustomerWebSession;
use App\Support\Presentation\PostalAddressFormatter;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;

require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../../Support/BrokerLorryHireHelpers.php';

beforeEach(function (): void {
    TenantContextHolder::clear();
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
    (new TdsReferenceRulesSeeder)->run();
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

test('customer invoice snapshot and print payload keep a single company address line', function (): void {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    brokerGrantInvoicePermissions();
    tripGrant('customer.admin', PermissionCodes::PLATFORM_VIEW_FREIGHT);
    tripGrant('customer.admin', PermissionCodes::INVOICE_PRINT);

    $ctx['company']->forceFill([
        'registered_address' => '101 Tech Park, Baner Road, Pune',
        'city' => 'Pune',
        'state' => 'Maharashtra',
        'pin' => '411045',
    ])->save();

    $hire = brokerCreateLorryHire($ctx);
    $customer = brokerSetBillingCustomer($hire->lorryReceipt, $ctx);
    $deliveredLr = brokerDeliverLr($hire->lorryReceipt, $ctx, 'MEMO-ADDR-101');

    $invoice = app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$deliveredLr->id],
        'invoice_date' => tripCompanyToday($ctx),
    ]);

    $expectedAddress = PostalAddressFormatter::line(
        '101 Tech Park, Baner Road, Pune',
        'Pune',
        'Maharashtra',
        '411045',
    );

    expect($expectedAddress)->toBe('101 Tech Park, Baner Road, Pune, Maharashtra, 411045')
        ->and(data_get($invoice->gst_rate_snapshot, 'supplier_address'))->toBe($expectedAddress);

    test()->withoutMiddleware([
        PreventRequestForgery::class,
        EnsureEmailIsVerified::class,
        EnforceWebSessionPolicy::class,
    ]);
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $ctx['member']->id)->delete();
    test()->actingAs($ctx['member']);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);

    $this->get(route('branch.broker.invoices.print', $invoice))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('broker/invoices/print')
            ->where('company.registered_address', $expectedAddress)
            ->where('company.city', 'Pune')
            ->where('company.state', 'Maharashtra')
            ->where('company.pin', '411045'));
});
