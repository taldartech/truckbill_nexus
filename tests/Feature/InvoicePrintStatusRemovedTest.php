<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Print\DocumentPrintAttachmentService;
use App\Domains\Print\DocumentPrintDataProvider;
use App\Http\Middleware\EnforceWebSessionPolicy;
use App\Models\CustomerWebSession;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;

require_once __DIR__.'/../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../Support/BrokerLorryHireHelpers.php';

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

test('customer invoice print html and pdf omit payment status', function (): void {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    brokerGrantInvoicePermissions();

    $hire = brokerCreateLorryHire($ctx);
    $customer = brokerSetBillingCustomer($hire->lorryReceipt, $ctx);
    $deliveredLr = brokerDeliverLr($hire->lorryReceipt, $ctx, 'MEMO-STATUS-101');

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

    $document = app(DocumentPrintDataProvider::class)->build(
        company: $ctx['company'],
        branch: $ctx['branch'],
        subjectType: 'broker_invoice',
        subjectId: $invoice->id,
        actor: $ctx['member'],
        previewTemplateKey: 'standard',
    );

    expect($document['status_badge'])->toBeNull()
        ->and(data_get($document, 'pages.0.standard_party_bill.payment_status'))->toBeNull();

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

    expect($html)->not->toContain('Status:')
        ->and($html)->not->toContain('UNPAID')
        ->and($html)->toContain('TRANSPORTATION BILL');

    $pdf = $this->get(route('branch.documents.pdf', ['broker_invoice', $invoice->id]))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');

    $previewDir = storage_path('app/print-previews');
    if (! is_dir($previewDir)) {
        mkdir($previewDir, 0775, true);
    }
    file_put_contents($previewDir.'/invoice-without-status.pdf', $pdf->getContent());

    $classic = app(DocumentPrintDataProvider::class)->build(
        company: $ctx['company'],
        branch: $ctx['branch'],
        subjectType: 'broker_invoice',
        subjectId: $invoice->id,
        actor: $ctx['member'],
        previewTemplateKey: 'broker_classic',
    );
    $classicHtml = view('print.template.broker-classic-invoice', [
        'document' => $classic,
        'company' => $classic['company'],
        'branch_line' => $classic['company']['branch_line'] ?? '',
        'with_freight' => true,
    ])->render();

    $classicPdf = $this->get(route('branch.documents.pdf', [
        'broker_invoice',
        $invoice->id,
        'preview_template' => 'broker_classic',
    ]))->assertOk();

    file_put_contents($previewDir.'/invoice-classic-without-status.pdf', $classicPdf->getContent());

    expect($classic['status_badge'])->toBeNull()
        ->and(str_contains($classicHtml, 'Status:'))->toBeFalse()
        ->and(str_contains($classicHtml, 'UNPAID'))->toBeFalse()
        ->and(str_starts_with($pdf->getContent(), '%PDF'))->toBeTrue()
        ->and(str_starts_with($classicPdf->getContent(), '%PDF'))->toBeTrue();
});
