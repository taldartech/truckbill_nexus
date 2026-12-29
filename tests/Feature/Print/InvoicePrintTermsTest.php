<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\LorryReceiptOperationalStatusService;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Print\DocumentPrintAttachmentService;
use App\Domains\Print\DocumentPrintDataProvider;
use App\Domains\Print\DocumentSamplePreviewService;
use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Print\Pdf\UnifiedPdfRenderer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Billing\PlatformBillingProfileService;
use App\Domains\Subscription\Billing\SubscriptionInvoiceDocumentService;
use App\Domains\Subscription\Billing\SubscriptionInvoiceService;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Domains\Subscription\Payments\PaymentIntentService;
use App\Http\Middleware\EnforceWebSessionPolicy;
use App\Models\City;
use App\Models\CustomerWebSession;
use App\Models\GstRate;
use App\Models\State;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\Payments\HarnessPaymentGateway;

require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';
require_once __DIR__.'/../../Support/BrokerLorryHireHelpers.php';
require_once __DIR__.'/../../Support/PartloadHelpers.php';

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

function invoiceTermsPdfText(string $pdfBytes): string
{
    $streamsByObjId = [];
    if (preg_match_all('/(\d+)\s+0\s+obj\r?\n(<<[^\r\n]+>>)\r?\nstream\r?\n/m', $pdfBytes, $matches, PREG_OFFSET_CAPTURE)) {
        foreach ($matches[0] as $idx => $fullMatch) {
            $objId = (int) $matches[1][$idx][0];
            $dict = $matches[2][$idx][0];
            $streamStart = $fullMatch[1] + strlen($fullMatch[0]);
            if (preg_match('/\/Length\s+(\d+)/', $dict, $lenMatch)) {
                $raw = substr($pdfBytes, $streamStart, (int) $lenMatch[1]);
            } else {
                $endPos = strpos($pdfBytes, "\nendstream", $streamStart);
                $raw = $endPos !== false ? substr($pdfBytes, $streamStart, $endPos - $streamStart) : '';
            }
            if (str_contains($dict, '/FlateDecode')) {
                $decoded = @gzuncompress($raw);
                if (is_string($decoded)) {
                    $streamsByObjId[$objId] = $decoded;
                }
            } else {
                $streamsByObjId[$objId] = $raw;
            }
        }
    }

    $gidToUtf8 = [];
    if (preg_match_all('/\/ToUnicode\s+(\d+)\s+0\s+R/', $pdfBytes, $cmapRefMatches)) {
        foreach ($cmapRefMatches[1] as $cmapObjIdStr) {
            $stream = $streamsByObjId[(int) $cmapObjIdStr] ?? '';
            if ($stream === '' || ! str_contains($stream, 'begincodespacerange')) {
                continue;
            }
            if (preg_match_all('/<([0-9A-Fa-f]{4})>\s*<([0-9A-Fa-f]{4,16})>/', $stream, $cmapMatches, PREG_SET_ORDER)) {
                foreach ($cmapMatches as $cm) {
                    $utf16Bin = hex2bin($cm[2]);
                    if (is_string($utf16Bin)) {
                        $utf8 = mb_convert_encoding($utf16Bin, 'UTF-8', 'UTF-16BE');
                        if (is_string($utf8)) {
                            $gidToUtf8[strtoupper($cm[1])] = $utf8;
                        }
                    }
                }
            }
        }
    }

    $decodedTextChunks = [];
    if (preg_match_all('/\/Type\s*\/Page\b[^\r\n]*\/Contents\s+(\d+)\s+0\s+R/', $pdfBytes, $pageMatches)) {
        foreach ($pageMatches[1] as $contentObjIdStr) {
            $stream = $streamsByObjId[(int) $contentObjIdStr] ?? '';
            if ($stream === '') {
                continue;
            }
            if (preg_match_all('/<([0-9A-Fa-f]+)>\s*Tj/', $stream, $tjMatches)) {
                foreach ($tjMatches[1] as $hexSeq) {
                    $line = '';
                    $len = strlen($hexSeq);
                    for ($i = 0; $i + 3 < $len; $i += 4) {
                        $gid = strtoupper(substr($hexSeq, $i, 4));
                        $line .= $gidToUtf8[$gid] ?? '';
                    }
                    if ($line !== '') {
                        $decodedTextChunks[] = $line;
                    }
                }
            }
        }
    }

    return implode("\n", $decodedTextChunks);
}

/**
 * @param  array<string, mixed>  $ctx
 */
function invoiceTermsAuthBranch(array $ctx): void
{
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
}

/**
 * @param  array<string, mixed>  $ctx
 */
function invoiceTermsCreateBrokerInvoice(array $ctx, string $suffix = 'A'): mixed
{
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    brokerGrantInvoicePermissions();

    $hire = brokerCreateLorryHire($ctx);
    $customer = app(PartyService::class)->create(
        actor: $ctx['owner'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Terms Billing Customer '.$suffix,
            'contact_number' => '9'.substr(preg_replace('/\D/', '', md5($suffix.$ctx['company']->id)) ?? '800055010', 0, 9),
            'state' => 'MH',
            'city' => 'Mumbai',
            'is_gst_applicable' => false,
        ],
        roles: [['role' => PartyRoleType::Customer->value]],
        remark: 'Invoice terms billing customer',
    );
    brokerSetBillingCustomer($hire->lorryReceipt, $ctx, $customer);
    $deliveredLr = brokerDeliverLr($hire->lorryReceipt, $ctx, 'MEMO-TERMS-'.$suffix);

    return app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$deliveredLr->id],
        'invoice_date' => tripCompanyToday($ctx),
    ]);
}

function invoiceTermsAuthOwner(User $owner): void
{
    test()->actingAs($owner);
    test()->withoutMiddleware([
        EnsureEmailIsVerified::class,
        EnforceWebSessionPolicy::class,
        PreventRequestForgery::class,
    ]);
}

test('owner can save update enable and disable invoice terms for a company', function (): void {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Terms Co');
    invoiceTermsAuthOwner($owner);

    $this->get(route('owner.print-configuration.index', ['company' => $company->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('owner/print-templates/index')
            ->where('invoiceTerms.invoice_terms_enabled', false)
            ->where('invoiceTerms.invoice_terms', ''));

    $this->post(route('owner.print-configuration.invoice-terms'), [
        'company' => $company->id,
        'invoice_terms_enabled' => true,
        'invoice_terms' => "1. Pay within 15 days.\n2. Subject to Pune jurisdiction.",
    ])->assertRedirect(route('owner.print-configuration.index', ['company' => $company->id]));

    expect($company->fresh()->invoice_terms_enabled)->toBeTrue()
        ->and($company->fresh()->invoice_terms)->toBe("1. Pay within 15 days.\n2. Subject to Pune jurisdiction.");

    $this->post(route('owner.print-configuration.invoice-terms'), [
        'company' => $company->id,
        'invoice_terms_enabled' => false,
        'invoice_terms' => "1. Pay within 15 days.\n2. Subject to Pune jurisdiction.",
    ])->assertRedirect();

    expect($company->fresh()->invoice_terms_enabled)->toBeFalse()
        ->and($company->fresh()->invoice_terms)->toBe("1. Pay within 15 days.\n2. Subject to Pune jurisdiction.");

    $this->get(route('owner.companies.settings', ['company' => $company]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('links.print_configuration', route('owner.print-configuration.index', ['company' => $company->id]).'#invoice-terms'));
});

test('owner cannot save invoice terms for another company', function (): void {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $otherOwner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Owner Terms Co');
    $otherCompany = app(CompanyWorkspaceService::class)->createCompany($otherOwner, 'Other Terms Co');
    invoiceTermsAuthOwner($owner);

    $this->post(route('owner.print-configuration.invoice-terms'), [
        'company' => $otherCompany->id,
        'invoice_terms_enabled' => true,
        'invoice_terms' => 'Stolen terms',
    ])->assertNotFound();

    expect($otherCompany->fresh()->invoice_terms)->toBeNull()
        ->and($company->fresh()->invoice_terms)->toBeNull();
});

test('issued invoices keep snapshot terms after company configuration changes', function (): void {
    $ctx = brokerWorkspace();
    $invoice = invoiceTermsCreateBrokerInvoice($ctx, 'PRE');

    $ctx['company']->forceFill([
        'invoice_terms_enabled' => true,
        'invoice_terms' => "1. Original issued term.\n2. Keep line breaks.",
    ])->save();

    $issued = invoiceTermsCreateBrokerInvoice($ctx, 'ISS');
    $originalTotal = (string) $issued->invoice_total;
    expect($issued->print_terms_snapshot['enabled'] ?? null)->toBeTrue()
        ->and($issued->print_terms_snapshot['terms'] ?? null)->toBe("1. Original issued term.\n2. Keep line breaks.");

    $ctx['company']->forceFill([
        'invoice_terms_enabled' => true,
        'invoice_terms' => 'Replacement company terms.',
    ])->save();

    expect((string) $issued->fresh()->invoice_total)->toBe($originalTotal);

    invoiceTermsAuthBranch($ctx);
    $this->get(route('branch.broker.invoices.print', $issued))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('invoice.invoice_terms', "1. Original issued term.\n2. Keep line breaks."));

    $this->get(route('branch.broker.invoices.print', $invoice))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('invoice.invoice_terms', null));

    $document = app(DocumentPrintDataProvider::class)->build(
        company: $ctx['company'],
        branch: $ctx['branch'],
        subjectType: 'broker_invoice',
        subjectId: $issued->id,
        actor: $ctx['member'],
        previewTemplateKey: 'standard',
    );

    expect($document['invoice_terms'] ?? null)->toBe("1. Original issued term.\n2. Keep line breaks.")
        ->and(data_get($document, 'pages.0.standard_party_bill.invoice_terms'))->toBe("1. Original issued term.\n2. Keep line breaks.");

    $attachments = app(DocumentPrintAttachmentService::class);
    $html = (new ReflectionMethod($attachments, 'renderTemplateHtml'))->invoke(
        $attachments,
        $document,
        $ctx['company']->id,
        (string) ($ctx['company']->city ?? ''),
        (string) ($ctx['company']->mobile ?? ''),
        null,
        'broker_invoice',
        $issued->id,
        $ctx['branch'],
    );

    expect($html)->toContain('Terms &amp; Conditions')
        ->and($html)->toContain('1. Original issued term.')
        ->and($html)->toContain('2. Keep line breaks.')
        ->and($html)->not->toContain('Replacement company terms.');

    $pdfBytes = (new UnifiedPdfRenderer)->render($document);
    expect(invoiceTermsPdfText($pdfBytes))->toContain('Original issued term')
        ->and(invoiceTermsPdfText($pdfBytes))->not->toContain('Replacement company terms');
});

test('disabled or empty terms hide the printed section and escape html', function (): void {
    $ctx = brokerWorkspace();
    $ctx['company']->forceFill([
        'invoice_terms_enabled' => true,
        'invoice_terms' => '<script>alert(1)</script>',
    ])->save();
    $invoice = invoiceTermsCreateBrokerInvoice($ctx, 'XSS');

    $ctx['company']->forceFill([
        'invoice_terms_enabled' => false,
        'invoice_terms' => '',
    ])->save();
    $hidden = invoiceTermsCreateBrokerInvoice($ctx, 'HID');

    invoiceTermsAuthBranch($ctx);
    $this->get(route('branch.broker.invoices.print', $hidden))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('invoice.invoice_terms', null));

    $document = app(DocumentPrintDataProvider::class)->build(
        company: $ctx['company'],
        branch: $ctx['branch'],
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
        $ctx['branch'],
    );

    expect($html)->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
        ->and($html)->not->toContain('<script>alert(1)</script>');
});

test('customer invoice templates print the same snapshot terms', function (string $templateKey): void {
    $ctx = brokerWorkspace();
    tripActivatePaidModules($ctx['owner'], $ctx['company'], [
        SubscriptionModule::Broker->value,
        SubscriptionModule::OwnFleet->value,
        SubscriptionModule::Partload->value,
    ]);
    $ctx['company']->forceFill([
        'invoice_terms_enabled' => true,
        'invoice_terms' => "1. Shared template term.\n2. Numbered line.",
    ])->save();
    $invoice = invoiceTermsCreateBrokerInvoice($ctx);
    invoiceTermsAuthBranch($ctx);

    $this->get(route('branch.broker.invoices.print', [
        'brokerInvoice' => $invoice,
        'preview_template' => $templateKey,
    ]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('broker/invoices/print')
            ->where('printTemplate.template_key', $templateKey)
            ->where('invoice.invoice_terms', "1. Shared template term.\n2. Numbered line."));

    $document = app(DocumentPrintDataProvider::class)->build(
        company: $ctx['company'],
        branch: $ctx['branch'],
        subjectType: 'broker_invoice',
        subjectId: $invoice->id,
        actor: $ctx['member'],
        previewTemplateKey: $templateKey,
    );

    expect($document['invoice_terms'] ?? null)->toBe("1. Shared template term.\n2. Numbered line.");
})->with([
    'standard',
    'emerald',
    'partload',
    'broker_classic',
    'legacy_modern',
    'legacy_compact',
]);

test('ownfleet and partload invoices print snapshot terms', function (): void {
    $ownFleet = tripWorkspace();
    tripEnsureCompanyGstSnapshot($ownFleet['company']);
    $ownFleet['company']->forceFill([
        'invoice_terms_enabled' => true,
        'invoice_terms' => 'OwnFleet invoice terms.',
        'invoice_print_phone' => '9876543210',
        'invoice_print_email' => 'ownfleet@example.com',
        'mobile' => '9811111111',
        'email' => 'company-ownfleet@example.com',
    ])->save();
    $customer = tripCreateBillingCustomer($ownFleet, 'AAAHP1234A');
    $trip = tripCreatePendingTrip($ownFleet);
    $lr = $trip->lorryReceipt()->firstOrFail();
    tripAssignBillingCustomer($lr, $customer, $ownFleet);
    tripCompleteTrip($ownFleet, $trip->fresh());
    $status = app(LorryReceiptOperationalStatusService::class);
    $status->changeStatus($lr->fresh(), $ownFleet['member'], [
        'status' => LrStatus::InProgress->value,
        'starting_odometer' => '1000',
    ]);
    $delivered = $status->changeStatus($lr->fresh(), $ownFleet['member'], [
        'status' => LrStatus::Delivered->value,
        'ending_odometer' => '1150',
    ])->fresh();
    $ftl = app(FtlInvoiceService::class);
    $suggested = $ftl->suggestedInvoiceNumber($ownFleet['company']);
    $ownFleetInvoice = $ftl->create($ownFleet['member'], $ownFleet['company'], $ownFleet['branch'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$delivered->id],
        'invoice_date' => tripCompanyToday($ownFleet),
        'invoice_number' => $suggested,
        'suggested_invoice_number' => $suggested,
    ]);

    invoiceTermsAuthBranch($ownFleet);
    $this->get(route('branch.broker.invoices.print', $ownFleetInvoice))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('invoice.invoice_terms', 'OwnFleet invoice terms.')
            ->where('invoice.header_phone', '9876543210')
            ->where('invoice.header_email', 'ownfleet@example.com'));

    $partload = partloadWorkspace();
    tripEnsureCompanyGstSnapshot($partload['company']);
    tripGrant('customer.admin', PermissionCodes::INVOICE_VIEW);
    tripGrant('customer.admin', PermissionCodes::INVOICE_CREATE);
    tripGrant('customer.admin', PermissionCodes::INVOICE_PRINT);
    tripGrant('customer.admin', PermissionCodes::BROKER_INVOICE_PRINT);
    $partload['company']->forceFill([
        'invoice_terms_enabled' => true,
        'invoice_terms' => 'Partload invoice terms.',
        'invoice_print_phone' => '9876543210',
        'invoice_print_email' => 'partload@example.com',
        'mobile' => '9811111111',
        'email' => 'company-partload@example.com',
    ])->save();
    $partloadLr = partloadCreateBilty($partload, PartloadFreightPaymentTerm::ToBeBilled);
    $partloadLr->forceFill([
        'status' => LrStatus::Delivered,
        'delivered_at' => now(),
    ])->save();
    $partloadSuggested = $ftl->suggestedInvoiceNumber($partload['company']);
    $partloadInvoice = $ftl->create($partload['member'], $partload['company'], $partload['branch'], [
        'billing_customer_party_id' => $partload['customer']->id,
        'lorry_receipt_ids' => [$partloadLr->id],
        'invoice_date' => tripCompanyToday($partload),
        'invoice_number' => $partloadSuggested,
        'suggested_invoice_number' => $partloadSuggested,
    ]);

    invoiceTermsAuthBranch($partload);
    $this->get(route('branch.broker.invoices.print', $partloadInvoice))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('invoice.invoice_terms', 'Partload invoice terms.')
            ->where('invoice.header_phone', '9876543210')
            ->where('invoice.header_email', 'partload@example.com'));
});

test('print configuration preview uses draft company terms for invoice templates', function (): void {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Preview Terms Co');
    tripActivatePaidModules($owner, $company, [
        SubscriptionModule::Broker->value,
    ]);
    invoiceTermsAuthOwner($owner);

    $html = $this->get(route('owner.print-configuration.preview', [
        'company' => $company->id,
        'document_type' => PrintDocumentType::CustomerInvoice->value,
        'template_key' => 'standard',
        'paper_size' => 'A4',
        'orientation' => 'portrait',
        'invoice_terms_enabled' => '1',
        'invoice_terms' => "1. Preview term.\n2. Draft line.",
    ]));

    $html->assertOk();
    expect($html->getContent())->toContain('Preview term.')
        ->and($html->getContent())->toContain('Draft line.');

    $classic = $this->get(route('owner.print-configuration.preview', [
        'company' => $company->id,
        'document_type' => PrintDocumentType::CustomerInvoice->value,
        'template_key' => 'broker_classic',
        'paper_size' => 'A4',
        'orientation' => 'portrait',
        'invoice_terms_enabled' => '1',
        'invoice_terms' => 'Classic preview terms.',
    ]));
    $classic->assertOk();
    expect($classic->getContent())->toContain('Classic preview terms.');

    $pdf = app(DocumentSamplePreviewService::class)->renderSamplePdf(
        company: $company,
        documentType: PrintDocumentType::CustomerInvoice->value,
        templateKey: 'legacy_modern',
        paperSize: 'A4',
        orientation: 'portrait',
        invoiceTermsEnabled: true,
        invoiceTerms: 'Modern sample terms.',
    );
    expect(invoiceTermsPdfText($pdf['bytes']))->toContain('Modern sample terms');
});

test('subscription invoices print billing profile snapshot terms and ignore later profile edits', function (): void {
    $admin = User::factory()->internal()->superAdmin()->create(['password' => Hash::make('secret123')]);
    $profiles = app(PlatformBillingProfileService::class);
    $mh = State::query()->firstOrCreate(
        ['code' => 'MH'],
        ['id' => (string) Str::uuid(), 'name' => 'Maharashtra', 'gst_code' => '27', 'is_active' => true, 'country_code' => 'IN'],
    );
    $pune = City::query()->firstOrCreate(
        ['state_id' => $mh->id, 'name_normalized' => 'pune'],
        ['id' => (string) Str::uuid(), 'name' => 'Pune', 'is_active' => true],
    );
    $gst18 = GstRate::query()->firstOrCreate(
        ['rate_percent' => '18.000', 'version' => 1],
        ['id' => (string) Str::uuid(), 'effective_from' => '2025-04-01', 'is_active' => true],
    );
    $profiles->updateSubscriptionGstRate($admin, $gst18->id);
    $profile = $profiles->create($admin, [
        'legal_name' => 'Terms Supplier Pvt Ltd',
        'pan' => 'AABCT1111A',
        'contact_number' => '9876543210',
        'email' => 'terms@truckbill.test',
        'registered_address' => '12 Terms Road',
        'state_id' => $mh->id,
        'city_id' => $pune->id,
        'pin_code' => '411001',
        'gstin' => '27AABCT1111A1Z5',
        'notes_terms' => "Profile term one.\nProfile term two.",
        'print_invoice_terms' => true,
    ]);

    $owner = User::factory()->customer()->create(['password' => Hash::make('secret123')]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Terms Logistics Pvt Ltd');
    $company->forceFill([
        'registered_address' => '44 Customer Street',
        'state_id' => $mh->id,
        'state' => $mh->name,
        'city' => 'Pune',
        'pin' => '411001',
        'gstin' => '27AAACL1111A1Z5',
        'pan' => 'AAACL1111A',
        'contact_person' => 'Asha Patil',
        'mobile' => '9000010001',
        'email' => 'owner.terms@truckbill.test',
    ])->save();

    $intent = (new PaymentIntentService(new HarnessPaymentGateway))->create(
        $company,
        'renewal',
        '1180.00',
        'terms-sub-1',
    );
    $intent->forceFill([
        'status' => 'paid',
        'verification_status' => 'verified',
        'gateway' => 'direct_payment',
        'gateway_payment_id' => 'pay_terms_sub_1',
        'meta' => [
            'quote' => [
                'taxable_amount' => '1000.00',
                'subtotal_amount' => '1000.00',
                'discount_amount' => '0.00',
                'tenure' => 'monthly',
                'service_period_start' => '2026-08-07',
                'service_period_end' => '2026-09-06',
                'gst' => [
                    'gst_rate_percent' => '18.00',
                    'cgst_amount' => '90.00',
                    'sgst_amount' => '90.00',
                    'igst_amount' => '0.00',
                    'total_tax_amount' => '180.00',
                    'is_inter_state' => false,
                    'sac_code' => '998315',
                ],
            ],
        ],
    ])->save();

    $pending = app(SubscriptionInvoiceService::class)->createPendingApprovalFromPayment(
        $intent->fresh(),
        [[
            'name' => 'TruckBill – Broker Module',
            'description' => 'Monthly subscription charges for TruckBill – Broker',
            'quantity' => 1,
            'amount' => '1000.00',
            'sac_code' => '998315',
        ]],
    );
    $invoice = app(SubscriptionInvoiceService::class)->approveInvoice(
        $admin,
        $pending,
        $profile->id,
        'TERMS-SUB-1',
        now('Asia/Kolkata')->toDateString(),
    );

    $profiles->update($admin, $profile->fresh(), [
        'legal_name' => 'Terms Supplier Pvt Ltd',
        'pan' => 'AABCT1111A',
        'contact_number' => '9876543210',
        'email' => 'terms@truckbill.test',
        'registered_address' => '12 Terms Road',
        'state_id' => $mh->id,
        'city_id' => $pune->id,
        'pin_code' => '411001',
        'gstin' => '27AABCT1111A1Z5',
        'notes_terms' => 'Mutated profile terms.',
        'print_invoice_terms' => false,
    ], null, 'Changed terms after issue');

    $html = app(SubscriptionInvoiceDocumentService::class)->renderHtml($invoice->fresh());
    expect($html)->toContain('Profile term one.')
        ->and($html)->toContain('Profile term two.')
        ->and($html)->not->toContain('Mutated profile terms.')
        ->and($invoice->fresh()->supplier_snapshot['print_invoice_terms'])->toBeTrue();
});

test('owner can save optional invoice print phone and email without changing company contacts', function (): void {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Print Contact Co');
    $company->forceFill([
        'mobile' => '9811111111',
        'email' => 'company@example.com',
    ])->save();
    invoiceTermsAuthOwner($owner);

    $this->get(route('owner.print-configuration.index', ['company' => $company->id]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('invoiceTerms.invoice_print_phone', '')
            ->where('invoiceTerms.invoice_print_email', ''));

    $this->post(route('owner.print-configuration.invoice-terms'), [
        'company' => $company->id,
        'invoice_terms_enabled' => true,
        'invoice_terms' => 'Payment is subject to agreed credit terms.',
        'invoice_print_phone' => '+91 98765 43210',
        'invoice_print_email' => 'accounts@example.com',
    ])->assertRedirect(route('owner.print-configuration.index', ['company' => $company->id]));

    $fresh = $company->fresh();
    expect($fresh->invoice_print_phone)->toBe('9876543210')
        ->and($fresh->invoice_print_email)->toBe('accounts@example.com')
        ->and($fresh->mobile)->toBe('9811111111')
        ->and($fresh->email)->toBe('company@example.com');

    $this->post(route('owner.print-configuration.invoice-terms'), [
        'company' => $company->id,
        'invoice_terms_enabled' => true,
        'invoice_terms' => 'Payment is subject to agreed credit terms.',
        'invoice_print_phone' => '',
        'invoice_print_email' => 'billing@example.com',
    ])->assertRedirect();

    expect($company->fresh()->invoice_print_phone)->toBeNull()
        ->and($company->fresh()->invoice_print_email)->toBe('billing@example.com');
});

test('invoice print phone and email reject invalid values', function (): void {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Invalid Print Contact Co');
    invoiceTermsAuthOwner($owner);

    $this->from(route('owner.print-configuration.index', ['company' => $company->id]))
        ->post(route('owner.print-configuration.invoice-terms'), [
            'company' => $company->id,
            'invoice_terms_enabled' => false,
            'invoice_terms' => '',
            'invoice_print_phone' => '12345',
            'invoice_print_email' => 'not-an-email',
        ])
        ->assertRedirect()
        ->assertSessionHasErrors(['invoice_print_phone', 'invoice_print_email']);

    expect($company->fresh()->invoice_print_phone)->toBeNull()
        ->and($company->fresh()->invoice_print_email)->toBeNull();
});

test('issued invoices print snapshot phone and email in the header after company configuration changes', function (): void {
    $ctx = brokerWorkspace();
    $ctx['company']->forceFill([
        'invoice_terms_enabled' => true,
        'invoice_terms' => 'Payment is subject to agreed credit terms.',
        'invoice_print_phone' => '9876543210',
        'invoice_print_email' => 'accounts@example.com',
        'mobile' => '9811111111',
        'email' => 'company@example.com',
    ])->save();
    $ctx['branch']->forceFill([
        'contact_number' => '9822222222',
    ])->save();

    $issued = invoiceTermsCreateBrokerInvoice($ctx, 'CTC');
    expect($issued->print_terms_snapshot['phone'] ?? null)->toBe('9876543210')
        ->and($issued->print_terms_snapshot['email'] ?? null)->toBe('accounts@example.com');

    $ctx['company']->forceFill([
        'invoice_print_phone' => '9812345678',
        'invoice_print_email' => 'later@example.com',
        'mobile' => '9800000001',
        'email' => 'changed-company@example.com',
    ])->save();
    $ctx['branch']->forceFill([
        'contact_number' => '9800000002',
    ])->save();

    invoiceTermsAuthBranch($ctx);
    $this->get(route('branch.broker.invoices.print', $issued))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('invoice.invoice_terms', 'Payment is subject to agreed credit terms.')
            ->where('invoice.invoice_print_phone', '9876543210')
            ->where('invoice.invoice_print_email', 'accounts@example.com')
            ->where('invoice.header_phone', '9876543210')
            ->where('invoice.header_email', 'accounts@example.com'));

    $document = app(DocumentPrintDataProvider::class)->build(
        company: $ctx['company']->fresh(),
        branch: $ctx['branch']->fresh(),
        subjectType: 'broker_invoice',
        subjectId: $issued->id,
        actor: $ctx['member'],
        previewTemplateKey: 'standard',
    );

    expect($document['header_phone'] ?? null)->toBe('9876543210')
        ->and($document['header_email'] ?? null)->toBe('accounts@example.com')
        ->and($document['pages'][0]['standard_party_bill']['phone'] ?? null)->toBe('9876543210')
        ->and($document['pages'][0]['standard_party_bill']['email'] ?? null)->toBe('accounts@example.com');

    $attachments = app(DocumentPrintAttachmentService::class);
    $html = (new ReflectionMethod($attachments, 'renderTemplateHtml'))->invoke(
        $attachments,
        $document,
        $ctx['company']->id,
        (string) ($ctx['company']->city ?? ''),
        (string) ($ctx['company']->mobile ?? ''),
        null,
        'broker_invoice',
        $issued->id,
        $ctx['branch']->fresh(),
    );

    expect($html)->toContain('Mob: 9876543210')
        ->and($html)->toContain('Email: accounts@example.com')
        ->and($html)->toContain('Payment is subject to agreed credit terms.')
        ->and($html)->not->toContain('Phone: 9876543210')
        ->and($html)->not->toContain('later@example.com')
        ->and($html)->not->toContain('9811111111')
        ->and($html)->not->toContain('9822222222')
        ->and($html)->not->toContain('company@example.com');

    $pdfText = invoiceTermsPdfText((new UnifiedPdfRenderer)->render($document));
    expect($pdfText)->toContain('Mob: 9876543210')
        ->and($pdfText)->toContain('Email: accounts@example.com')
        ->and($pdfText)->toContain('Payment is subject to agreed credit terms.')
        ->and($pdfText)->not->toContain('Phone: 9876543210')
        ->and($pdfText)->not->toContain('later@example.com')
        ->and($pdfText)->not->toContain('9811111111')
        ->and($pdfText)->not->toContain('9822222222');

    $classic = app(DocumentPrintDataProvider::class)->build(
        company: $ctx['company']->fresh(),
        branch: $ctx['branch']->fresh(),
        subjectType: 'broker_invoice',
        subjectId: $issued->id,
        actor: $ctx['member'],
        previewTemplateKey: 'broker_classic',
    );
    $classicPdf = invoiceTermsPdfText((new UnifiedPdfRenderer)->render($classic));
    expect($classic['header_phone'] ?? null)->toBe('9876543210')
        ->and($classicPdf)->toContain('Phone No: 9876543210')
        ->and($classicPdf)->toContain('Email: accounts@example.com')
        ->and($classicPdf)->not->toContain('Phone: 9876543210');
});

test('invoice header phone and email fall back independently and hide when empty', function (): void {
    $ctx = brokerWorkspace();
    $ctx['company']->forceFill([
        'invoice_terms_enabled' => true,
        'invoice_terms' => 'Fallback terms.',
        'invoice_print_phone' => null,
        'invoice_print_email' => null,
        'mobile' => '9811111111',
        'email' => 'company@example.com',
    ])->save();
    $ctx['branch']->forceFill([
        'contact_number' => '9822222222',
    ])->save();

    $issued = invoiceTermsCreateBrokerInvoice($ctx, 'FB1');
    invoiceTermsAuthBranch($ctx);
    $this->get(route('branch.broker.invoices.print', $issued))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('invoice.header_phone', '9822222222')
            ->where('invoice.header_email', 'company@example.com'));

    $ctx['company']->forceFill([
        'invoice_print_phone' => '9876543210',
        'invoice_print_email' => null,
    ])->save();
    $customPhoneOnly = invoiceTermsCreateBrokerInvoice($ctx, 'FB2');
    $this->get(route('branch.broker.invoices.print', $customPhoneOnly))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('invoice.header_phone', '9876543210')
            ->where('invoice.header_email', 'company@example.com'));

    $ctx['branch']->forceFill(['contact_number' => null])->save();
    $ctx['company']->forceFill([
        'invoice_print_phone' => null,
        'invoice_print_email' => null,
        'mobile' => null,
        'email' => null,
    ])->save();
    $empty = invoiceTermsCreateBrokerInvoice($ctx, 'FB3');
    $this->get(route('branch.broker.invoices.print', $empty))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('invoice.header_phone', null)
            ->where('invoice.header_email', null));

    $emptyDocument = app(DocumentPrintDataProvider::class)->build(
        company: $ctx['company']->fresh(),
        branch: $ctx['branch']->fresh(),
        subjectType: 'broker_invoice',
        subjectId: $empty->id,
        actor: $ctx['member'],
        previewTemplateKey: 'standard',
    );
    $emptyHtml = (new ReflectionMethod(app(DocumentPrintAttachmentService::class), 'renderTemplateHtml'))->invoke(
        app(DocumentPrintAttachmentService::class),
        $emptyDocument,
        $ctx['company']->id,
        (string) ($ctx['company']->city ?? ''),
        '',
        null,
        'broker_invoice',
        $empty->id,
        $ctx['branch']->fresh(),
    );
    expect($emptyHtml)->not->toContain('Mob:')
        ->and($emptyHtml)->not->toContain('Email:');
});

test('print configuration preview uses draft invoice print phone and email', function (): void {
    $owner = User::factory()->customer()->create([
        'password' => Hash::make('owner-secret'),
        'email_verified_at' => now(),
    ]);
    $company = app(CompanyWorkspaceService::class)->createCompany($owner, 'Preview Contact Co');
    tripActivatePaidModules($owner, $company, [
        SubscriptionModule::Broker->value,
    ]);
    invoiceTermsAuthOwner($owner);

    $html = $this->get(route('owner.print-configuration.preview', [
        'company' => $company->id,
        'document_type' => PrintDocumentType::CustomerInvoice->value,
        'template_key' => 'standard',
        'paper_size' => 'A4',
        'orientation' => 'portrait',
        'invoice_terms_enabled' => '1',
        'invoice_terms' => 'Preview contact terms.',
        'invoice_print_phone' => '9876543210',
        'invoice_print_email' => 'preview@example.com',
    ]));

    $html->assertOk();
    expect($html->getContent())->toContain('Mob: 9876543210')
        ->and($html->getContent())->toContain('Email: preview@example.com')
        ->and($html->getContent())->toContain('Preview contact terms.')
        ->and($html->getContent())->not->toContain('Phone: 9876543210');

    $classicHtml = $this->get(route('owner.print-configuration.preview', [
        'company' => $company->id,
        'document_type' => PrintDocumentType::CustomerInvoice->value,
        'template_key' => 'broker_classic',
        'paper_size' => 'A4',
        'orientation' => 'portrait',
        'invoice_terms_enabled' => '1',
        'invoice_terms' => 'Preview contact terms.',
        'invoice_print_phone' => '9876543210',
        'invoice_print_email' => 'preview@example.com',
    ]));
    $classicHtml->assertOk();
    expect($classicHtml->getContent())->toContain('Phone No: 9876543210')
        ->and($classicHtml->getContent())->toContain('Email: preview@example.com')
        ->and($classicHtml->getContent())->not->toContain('Phone: 9876543210');

    $modernHtml = $this->get(route('owner.print-configuration.preview', [
        'company' => $company->id,
        'document_type' => PrintDocumentType::CustomerInvoice->value,
        'template_key' => 'legacy_modern',
        'paper_size' => 'A4',
        'orientation' => 'portrait',
        'invoice_terms_enabled' => '1',
        'invoice_terms' => 'Preview contact terms.',
        'invoice_print_phone' => '9876543210',
        'invoice_print_email' => 'preview@example.com',
    ]));
    $modernHtml->assertOk();
    expect($modernHtml->getContent())->toContain('Mob: 9876543210')
        ->and($modernHtml->getContent())->toContain('Email: preview@example.com')
        ->and($modernHtml->getContent())->toContain('Preview contact terms.')
        ->and($modernHtml->getContent())->not->toContain('Phone: 9876543210');
});
