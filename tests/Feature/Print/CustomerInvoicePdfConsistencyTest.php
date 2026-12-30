<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Company\Enums\BranchGstMode;
use App\Domains\Company\Enums\DataVisibility;
use App\Domains\Company\Enums\GstRegistrationType;
use App\Domains\Company\Enums\TaxLiability;
use App\Domains\Print\DocumentPrintAttachmentService;
use App\Domains\Print\DocumentPrintDataProvider;
use App\Domains\Print\TruckBillPrintBrand;
use App\Domains\Rbac\PermissionCodes;
use App\Http\Middleware\EnforceWebSessionPolicy;
use App\Models\CustomerWebSession;
use App\Models\GstRate;
use App\Support\Formatting\IndianAmountInWords;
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

test('customer invoice pdf html keeps preview fields for every invoice template', function (string $templateKey): void {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    brokerGrantInvoicePermissions();
    tripGrant('customer.admin', PermissionCodes::PLATFORM_VIEW_FREIGHT);
    tripGrant('customer.admin', PermissionCodes::INVOICE_PRINT);

    $ctx['company']->forceFill([
        'invoice_terms_enabled' => true,
        'invoice_terms' => 'Pay within seven days.',
        'invoice_print_phone' => '9000011122',
        'invoice_print_email' => 'billing@example.com',
        'registered_address' => 'Plot 12, Transport Nagar, Andheri East, Mumbai',
        'city' => 'Mumbai',
        'state' => 'Maharashtra',
        'pin' => '400069',
    ])->save();

    $hire = brokerCreateLorryHire($ctx);
    $customer = brokerSetBillingCustomer($hire->lorryReceipt, $ctx);
    $customer->forceFill([
        'name' => 'Long Address Billing Party',
        'gstin' => '27AABCB9999C1Z1',
        'pan' => 'AABCB9999C',
        'address' => 'Warehouse 9, Very Long Industrial Estate Road, Bhiwandi',
        'city' => 'Thane',
        'state' => 'Maharashtra',
    ])->save();
    $deliveredLr = brokerDeliverLr($hire->lorryReceipt, $ctx, 'MEMO-PDF-CONSISTENCY');
    $deliveredLr->forceFill([
        'lr_number' => 'LR-CUSTOM-BILTY-2026-000184',
        'client_invoice_number' => 'CLIENT-INV-998877',
        'client_reference_number' => 'REF-LONG-445566',
    ])->save();

    $invoice = app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$deliveredLr->id],
        'invoice_date' => tripCompanyToday($ctx),
        'manual_invoice_number' => 'TB-MANUAL-INVOICE-2026-00991',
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
        company: $ctx['company']->fresh(),
        branch: $ctx['branch']->fresh(),
        subjectType: 'broker_invoice',
        subjectId: $invoice->id,
        actor: $ctx['member'],
        previewTemplateKey: $templateKey,
    );

    $html = (new ReflectionMethod(app(DocumentPrintAttachmentService::class), 'renderTemplateHtml'))->invoke(
        app(DocumentPrintAttachmentService::class),
        $document,
        $ctx['company']->id,
        (string) ($ctx['company']->city ?? ''),
        (string) ($ctx['company']->mobile ?? ''),
        null,
        'broker_invoice',
        $invoice->id,
        $ctx['branch']->fresh(),
    );

    $amountInWords = IndianAmountInWords::format($invoice->invoice_total);

    expect($html)->toBeString()
        ->and($html)->toContain('LR-CUSTOM-BILTY-2026-000184')
        ->and($html)->toContain('Memo: MEMO-PDF-CONSISTENCY')
        ->and($html)->toContain('REF-LONG-445566')
        ->and($html)->toContain('Amount in Words:')
        ->and($html)->toContain((string) $amountInWords)
        ->and($html)->toContain('Pay within seven days.')
        ->and($html)->toContain(TruckBillPrintBrand::TEXT)
        ->and($html)->toContain('9000011122')
        ->and($html)->toContain('billing@example.com')
        ->and($html)->toContain('Warehouse 9, Very Long Industrial Estate Road, Bhiwandi')
        ->and($html)->toContain('TB-MANUAL-INVOICE-2026-00991')
        ->and($html)->toContain('GSTIN');

    $pdf = $this->get(route('branch.documents.pdf', [
        'broker_invoice',
        $invoice->id,
        'preview_template' => $templateKey,
    ]));

    $pdf->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect(str_starts_with($pdf->getContent(), '%PDF'))->toBeTrue();
})->with([
    'standard',
    'emerald',
    'partload',
    'broker_classic',
    'legacy_modern',
    'legacy_compact',
]);

test('unregistered customer invoice pdf html hides gst fields and keeps invoice heading', function (): void {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    brokerGrantInvoicePermissions();
    tripGrant('customer.admin', PermissionCodes::PLATFORM_VIEW_FREIGHT);
    tripGrant('customer.admin', PermissionCodes::INVOICE_PRINT);

    GstRate::query()->firstOrCreate(
        ['rate_percent' => '18.000', 'version' => 1],
        [
            'effective_from' => now()->toDateString(),
            'effective_to' => null,
            'is_active' => true,
        ],
    );

    $ctx['company']->forceFill([
        'gst_registration_type' => GstRegistrationType::Unregistered,
        'tax_liability' => TaxLiability::Fcm,
        'gstin' => null,
        'gst_rate_id' => null,
        'gst_rate_snapshot' => null,
        'state' => 'Maharashtra',
        'pan' => 'ABCDE1234F',
        'registered_address' => '12 MG Road, Mumbai',
        'city' => 'Mumbai',
        'pin' => '400001',
        'mobile' => '9876543210',
        'data_visibility' => DataVisibility::SharedData,
    ])->save();
    $ctx['branch']->forceFill([
        'gst_mode' => BranchGstMode::InheritCompany,
        'state' => 'Maharashtra',
    ])->save();

    $hire = brokerCreateLorryHire($ctx);
    $customer = brokerSetBillingCustomer($hire->lorryReceipt, $ctx);
    $deliveredLr = brokerDeliverLr($hire->lorryReceipt, $ctx, 'MEMO-UNREG-PDF');
    $invoice = app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$deliveredLr->id],
        'invoice_date' => tripCompanyToday($ctx),
    ]);

    $document = app(DocumentPrintDataProvider::class)->build(
        company: $ctx['company']->fresh(),
        branch: $ctx['branch']->fresh(),
        subjectType: 'broker_invoice',
        subjectId: $invoice->id,
        actor: $ctx['member'],
        previewTemplateKey: 'standard',
    );

    $html = (new ReflectionMethod(app(DocumentPrintAttachmentService::class), 'renderTemplateHtml'))->invoke(
        app(DocumentPrintAttachmentService::class),
        $document,
        $ctx['company']->id,
        (string) ($ctx['company']->city ?? ''),
        (string) ($ctx['company']->mobile ?? ''),
        null,
        'broker_invoice',
        $invoice->id,
        $ctx['branch']->fresh(),
    );

    expect(data_get($document, 'pages.0.standard_party_bill.hide_gst_details'))->toBeTrue()
        ->and($html)->toContain('INVOICE')
        ->and($html)->not->toContain('TAX INVOICE')
        ->and($html)->not->toContain('Supplier GSTIN')
        ->and($html)->not->toContain('SAC / RCM')
        ->and($html)->toContain('Amount in Words:')
        ->and($html)->toContain('Memo: MEMO-UNREG-PDF');
});
