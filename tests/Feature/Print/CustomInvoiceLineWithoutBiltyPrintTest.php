<?php

declare(strict_types=1);

use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Print\DocumentPrintAttachmentService;
use App\Domains\Print\DocumentPrintDataProvider;
use App\Domains\Rbac\PermissionCodes;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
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

test('custom invoice print keeps line description when the line has no bilty', function (string $templateKey): void {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    brokerGrantInvoicePermissions();
    tripGrant('customer.admin', PermissionCodes::PLATFORM_VIEW_FREIGHT);
    tripGrant('customer.admin', PermissionCodes::INVOICE_PRINT);

    $hire = brokerCreateLorryHire($ctx);
    $customer = brokerSetBillingCustomer($hire->lorryReceipt, $ctx);
    $deliveredLr = brokerDeliverLr($hire->lorryReceipt, $ctx, 'MEMO-CUSTOM-PRINT');

    $invoice = app(BrokerInvoiceService::class)->createCustomInvoice(
        $ctx['company'],
        $ctx['branch'],
        $ctx['member'],
        [
            'custom_invoice_type' => 'rate_difference',
            'lr_number' => $deliveredLr->lr_number,
            'billing_customer_party_id' => $customer->id,
            'amount' => '150.00',
            'invoice_date' => tripCompanyToday($ctx),
            'remark' => 'Custom invoice print without line bilty',
        ],
    );

    $line = $invoice->lines()->firstOrFail();
    $description = 'Custom (Rate Difference) — LR '.$deliveredLr->lr_number;

    expect($line->lorry_receipt_id)->toBeNull()
        ->and($line->description)->toBe($description);

    $document = app(DocumentPrintDataProvider::class)->build(
        company: $ctx['company'],
        branch: $ctx['branch'],
        subjectType: 'broker_invoice',
        subjectId: $invoice->id,
        actor: $ctx['member'],
        previewTemplateKey: $templateKey,
    );

    $printLine = $templateKey === 'broker_classic'
        ? data_get($document, 'pages.0.classic_party_bill.lines.0')
        : data_get($document, 'pages.0.standard_party_bill.lines.0');

    expect($printLine)->toBeArray()
        ->and($printLine['lr_number'] ?? null)->toBe($description)
        ->and($printLine['date'] ?? null)->toBe('—')
        ->and($printLine['truck_no'] ?? null)->toBe('—');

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

    expect($html)->toBeString()
        ->and($html)->toContain('Custom (Rate Difference)')
        ->and($html)->toContain($deliveredLr->lr_number);
})->with(['standard', 'broker_classic']);
