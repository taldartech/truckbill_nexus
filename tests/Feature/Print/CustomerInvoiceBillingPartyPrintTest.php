<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Print\DocumentPrintAttachmentService;
use App\Domains\Print\DocumentPrintDataProvider;
use App\Domains\Rbac\PermissionCodes;
use App\Http\Middleware\EnforceWebSessionPolicy;
use App\Models\CustomerWebSession;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;
use ReflectionMethod;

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

test('customer invoice view print and download show billing party gstin and pan', function (): void {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    brokerGrantInvoicePermissions();
    tripGrant('customer.admin', PermissionCodes::PLATFORM_VIEW_FREIGHT);

    $hire = brokerCreateLorryHire($ctx);
    $customer = brokerSetBillingCustomer($hire->lorryReceipt, $ctx);
    $customer->forceFill([
        'name' => 'Billing Party Logistics',
        'gstin' => '27AABCB9999C1Z1',
        'pan' => 'AABCB9999C',
        'address' => '14 Billing Street',
        'city' => 'Mumbai',
        'state' => 'Maharashtra',
    ])->save();
    $deliveredLr = brokerDeliverLr($hire->lorryReceipt, $ctx, 'MEMO-BILL-101');

    $invoice = app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$deliveredLr->id],
        'invoice_date' => tripCompanyToday($ctx),
    ]);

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

    $this->get(route('branch.broker.invoices.show', $invoice))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('broker/invoices/show')
            ->where('invoice.billing_customer.name', 'Billing Party Logistics')
            ->where('invoice.billing_customer.gstin', '27AABCB9999C1Z1')
            ->where('invoice.billing_customer.pan', 'AABCB9999C'));

    $this->get(route('branch.broker.invoices.print', $invoice))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('broker/invoices/print')
            ->where('invoice.billing_customer.gstin', '27AABCB9999C1Z1')
            ->where('invoice.billing_customer.pan', 'AABCB9999C'));

    $document = app(DocumentPrintDataProvider::class)->build(
        company: $ctx['company'],
        branch: $ctx['branch'],
        subjectType: 'broker_invoice',
        subjectId: $invoice->id,
        actor: $ctx['member'],
        previewTemplateKey: 'standard',
    );

    expect(data_get($document, 'pages.0.standard_party_bill.customer_gstin'))->toBe('27AABCB9999C1Z1')
        ->and(data_get($document, 'pages.0.standard_party_bill.customer_pan'))->toBe('AABCB9999C');

    $attachments = app(DocumentPrintAttachmentService::class);
    $html = (new ReflectionMethod($attachments, 'renderTemplateHtml'))->invoke(
        $attachments,
        $document,
        $ctx['company']->id,
        (string) ($ctx['company']->city ?? ''),
        (string) ($ctx['company']->mobile ?? ''),
        null,
        'broker_invoice',
        $invoice->id,
        $ctx['branch'],
    );

    expect($html)->toContain('TO / BILLING PARTY')
        ->and($html)->toContain('Billing Party Logistics')
        ->and($html)->toContain('GSTIN: 27AABCB9999C1Z1')
        ->and($html)->toContain('PAN: AABCB9999C');

    $this->get(route('branch.documents.pdf', ['broker_invoice', $invoice->id]))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');
});
