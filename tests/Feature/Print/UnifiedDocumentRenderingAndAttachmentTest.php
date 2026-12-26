<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
use App\Domains\Broker\Enums\VoucherPaymentMode;
use App\Domains\Broker\Enums\VoucherPaymentType;
use App\Domains\Broker\Invoice\BrokerInvoiceService;
use App\Domains\Broker\Voucher\TransporterVoucherService;
use App\Domains\Communications\CommunicationCreditService;
use App\Domains\Communications\CommunicationDispatchService;
use App\Domains\Communications\CommunicationProviderRegistry;
use App\Domains\Communications\Enums\CommunicationChannel;
use App\Domains\Communications\Enums\CommunicationDeliveryStatus;
use App\Domains\Communications\Mail\OperationalCommunicationMail;
use App\Domains\Communications\Providers\MetaWhatsAppCommunicationProvider;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptOperationalStatusService;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\CustomerInvoice\Ftl\FtlInvoiceService;
use App\Domains\Partload\Challan\PartloadChallanService;
use App\Domains\Partload\Delivery\PartloadDeliveryReceiptService;
use App\Domains\Partload\Enums\PartloadDeliveryPaymentMode;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Partload\MainChallan\PartloadMainChallanService;
use App\Domains\Print\DocumentPrintAttachmentService;
use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Print\Exceptions\DocumentPrintException;
use App\Domains\Print\PrintTemplateConfigurationService;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Billing\PlatformBillingProfileService;
use App\Domains\Subscription\Billing\SubscriptionInvoiceDocumentService;
use App\Domains\Subscription\Billing\SubscriptionInvoiceService;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Domains\Subscription\Payments\PaymentIntentService;
use App\Http\Middleware\EnforceWebSessionPolicy;
use App\Jobs\ProcessCommunicationDeliveryJob;
use App\Mail\SubscriptionInvoiceMail;
use App\Models\AccountingVoucher;
use App\Models\BankCashAccount;
use App\Models\City;
use App\Models\CommunicationConsent;
use App\Models\CustomerWebSession;
use App\Models\GstRate;
use App\Models\Permission;
use App\Models\Role;
use App\Models\State;
use App\Models\User;
use App\Support\Files\PrivateFileService;
use App\Support\Tenant\TenantContextHolder;
use App\Support\Workspace\WorkspaceSession;
use Database\Seeders\CommunicationFoundationSeeder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Database\Seeders\TdsReferenceRulesSeeder;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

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

function unifiedPrintAuth(array $ctx, ?User $actor = null): void
{
    $user = $actor ?? $ctx['member'];
    test()->withoutMiddleware([
        PreventRequestForgery::class,
        EnsureEmailIsVerified::class,
        EnforceWebSessionPolicy::class,
    ]);
    test()->flushSession();
    CustomerWebSession::query()->where('user_id', $user->id)->delete();
    test()->actingAs($user);
    session()->forget(WebSessionService::SESSION_VERSION_KEY);
    seedBranchSession($ctx['company'], $ctx['branch']);
}

/**
 * Decode compressed /FlateDecode content streams and /ToUnicode CMap tables from PDF-1.4 bytes
 * so assertions validate actual rendered Unicode text, page count, MediaBox, and image XObjects.
 *
 * @return array{
 *     page_count: int,
 *     media_boxes: list<string>,
 *     image_object_count: int,
 *     text: string,
 *     streams: list<string>
 * }
 */
function inspectPdfBytes(string $pdfBytes): array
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

    // Parse ToUnicode CMap mappings (<XXXX> <YYYY...>) strictly from /ToUnicode objects
    $gidToUtf8 = [];
    if (preg_match_all('/\/ToUnicode\s+(\d+)\s+0\s+R/', $pdfBytes, $cmapRefMatches)) {
        foreach ($cmapRefMatches[1] as $cmapObjIdStr) {
            $stream = $streamsByObjId[(int) $cmapObjIdStr] ?? '';
            if ($stream === '' || ! str_contains($stream, 'begincodespacerange')) {
                continue;
            }
            if (preg_match_all('/<([0-9A-Fa-f]{4})>\s*<([0-9A-Fa-f]{4,16})>/', $stream, $cmapMatches, PREG_SET_ORDER)) {
                foreach ($cmapMatches as $cm) {
                    $gidHex = strtoupper($cm[1]);
                    $utf16Hex = $cm[2];
                    $utf16Bin = hex2bin($utf16Hex);
                    if (is_string($utf16Bin)) {
                        $utf8 = mb_convert_encoding($utf16Bin, 'UTF-8', 'UTF-16BE');
                        if (is_string($utf8)) {
                            $gidToUtf8[$gidHex] = $utf8;
                        }
                    }
                }
            }
        }
    }

    // Read only actual PDF page /Contents streams (never font binary streams)
    $decodedTextChunks = [];
    $contentStreams = [];
    if (preg_match_all('/\/Type\s*\/Page\b[^\r\n]*\/Contents\s+(\d+)\s+0\s+R/', $pdfBytes, $pageMatches)) {
        foreach ($pageMatches[1] as $contentObjIdStr) {
            $stream = $streamsByObjId[(int) $contentObjIdStr] ?? '';
            if ($stream === '') {
                continue;
            }
            $contentStreams[] = $stream;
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

    preg_match_all('/\/MediaBox\s*\[([^\]]+)\]/', $pdfBytes, $mbMatches);
    $mediaBoxes = array_values(array_map('trim', $mbMatches[1] ?? []));
    $imageCount = preg_match_all('/\/Subtype\s*\/Image/', $pdfBytes);

    return [
        'page_count' => count($contentStreams),
        'media_boxes' => $mediaBoxes,
        'image_object_count' => (int) $imageCount,
        'text' => implode("\n", $decodedTextChunks),
        'streams' => $contentStreams,
    ];
}

function makeSolidPngUploadedFile(string $name = 'logo.png'): UploadedFile
{
    $img = imagecreatetruecolor(48, 24);
    assert($img !== false);
    $green = imagecolorallocate($img, 47, 179, 111);
    assert($green !== false);
    imagefill($img, 0, 0, $green);
    ob_start();
    imagepng($img);
    $png = (string) ob_get_clean();
    imagedestroy($img);

    $tmp = tempnam(sys_get_temp_dir(), 'tb_png_');
    file_put_contents($tmp, $png);

    return new UploadedFile($tmp, $name, 'image/png', null, true);
}

test('unified PDF rendering produces identical template, layout, Unicode, INR, logo, and immutable snapshots across Browser PDF, Email, and WhatsApp attachments', function (): void {
    $this->seed(CommunicationFoundationSeeder::class);
    Mail::fake();
    Queue::fake();

    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);

    brokerGrantLorryHirePermissions();
    brokerGrantDeliveryAdjustmentPermissions();
    brokerGrantVoucherPermissions();
    brokerGrantInvoicePermissions();
    tripGrantMany('customer.admin', [
        PermissionCodes::PLATFORM_VIEW_FREIGHT,
        PermissionCodes::INVOICE_PRINT,
    ]);

    // Upload real Company PNG Logo & Signature so PDF embeds Image XObjects
    unifiedPrintAuth($ctx, $ctx['owner']);
    $files = app(PrivateFileService::class);
    $logoFile = $files->storeCompanyImage(makeSolidPngUploadedFile('company-logo.png'), $ctx['company']->id);
    $sigFile = $files->storeCompanyImage(makeSolidPngUploadedFile('company-sig.png'), $ctx['company']->id);
    $ctx['company']->update([
        'name' => 'श्री राम ट्रांसपोर्ट कंपनी',
        'gstin' => '27AAACT1234A1Z5',
        'logo_file_id' => $logoFile->id,
        'signature_file_id' => $sigFile->id,
    ]);

    $hire = brokerCreateLorryHire($ctx);
    $customer = brokerSetBillingCustomer($hire->lorryReceipt, $ctx);
    $customer->update(['name' => 'भारती लॉजिस्टिक्स प्रा. लि.', 'address' => 'मुम्बई, महाराष्ट्र']);
    $deliveredLr = brokerDeliverLr($hire->lorryReceipt, $ctx, 'MEMO-UNI-101');

    $invoice = app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$deliveredLr->id],
        'invoice_date' => tripCompanyToday($ctx),
    ]);
    $originalGstin = (string) ($invoice->gst_rate_snapshot['supplier_gstin'] ?? $ctx['company']->gstin);

    // Configure branch override so Browser Print, PDF Download, Email, and WhatsApp all use legacy_compact
    $config = app(PrintTemplateConfigurationService::class);
    $config->save($ctx['owner'], $ctx['company'], $ctx['branch'], PrintDocumentType::CustomerInvoice->value, 'legacy_compact');

    // Mutate Company GSTIN AFTER invoice issuance to prove historical tax snapshots never rewrite
    $ctx['company']->update(['gstin' => '29MUTAT1234Z1Z5']);
    $ctx['company']->refresh();

    unifiedPrintAuth($ctx);

    // 1. Browser Print HTML/Inertia check
    $this->get(route('branch.broker.invoices.print', $invoice))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('broker/invoices/print')
            ->where('printTemplate.template_key', 'legacy_compact')
            ->where('company.gstin', $originalGstin)
            ->where('urls.pdf', route('branch.documents.pdf', ['broker_invoice', $invoice->id], absolute: false)));

    // 2. Browser PDF Download endpoint check
    $downloadResp = $this->get(route('branch.documents.pdf', ['broker_invoice', $invoice->id]))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('X-Print-Template-Key', 'legacy_compact');

    $downloadInspect = inspectPdfBytes((string) $downloadResp->getContent());
    expect($downloadInspect['page_count'])->toBe(1)
        ->and($downloadInspect['image_object_count'])->toBe(2) // Company logo + signature
        ->and($downloadInspect['text'])->toContain('Digitally Managed by TruckBill (www.truckbill.in)')
        ->and($downloadInspect['text'])->toContain('श्री राम ट्रांसपोर्ट कंपनी')
        ->and($downloadInspect['text'])->toContain('भारती लॉजिस्टिक्स प्रा. लि.')
        ->and($downloadInspect['text'])->toContain('₹')
        ->and($downloadInspect['text'])->toContain($originalGstin)
        ->and($downloadInspect['text'])->not->toContain('29MUTAT1234Z1Z5');

    // 3. Email Attachment check via OperationalCommunicationMail
    CommunicationConsent::query()->create([
        'company_id' => $ctx['company']->id,
        'subject_type' => 'broker_invoice',
        'subject_id' => $invoice->id,
        'channel' => 'email',
        'status' => 'granted',
        'consented_at' => now(),
    ]);
    CommunicationConsent::query()->create([
        'company_id' => $ctx['company']->id,
        'subject_type' => 'broker_invoice',
        'subject_id' => $invoice->id,
        'channel' => 'whatsapp',
        'status' => 'granted',
        'consented_at' => now(),
    ]);

    $attachments = app(DocumentPrintAttachmentService::class);
    $meta = $attachments->resolveMetadata($ctx['company'], $ctx['branch'], 'broker_invoice', $invoice->id, $invoice->invoice_number);

    $capturedEmailBytes = null;
    $emailReq = app(CommunicationDispatchService::class)->queue(
        $ctx['company'],
        'broker.invoice_issued',
        CommunicationChannel::Email,
        [
            'to_email' => 'customer@example.test',
            'subject' => 'Invoice '.$invoice->invoice_number,
            'body' => 'Please find invoice attached.',
            'attachment_branch_id' => $meta['branch_id'],
            'attachment_subject_type' => $meta['subject_type'],
            'attachment_subject_id' => $meta['subject_id'],
            'attachment_filename' => $meta['filename'],
        ],
        ['subject_type' => 'broker_invoice', 'subject_id' => $invoice->id],
        dedupeKey: 'unified-em-'.substr($invoice->id, 0, 20),
        creditMicros: 0,
    );

    (new ProcessCommunicationDeliveryJob($emailReq->id))->handle(
        app(CommunicationProviderRegistry::class),
        app(CommunicationCreditService::class),
    );

    Mail::assertSent(OperationalCommunicationMail::class, function (OperationalCommunicationMail $mail) use (&$capturedEmailBytes): bool {
        $capturedEmailBytes = $mail->attachmentPdfBytes;

        return $mail->attachmentPdfBytes !== null && str_starts_with($mail->attachmentPdfBytes, '%PDF-1.4');
    });
    expect($capturedEmailBytes)->toBe((string) $downloadResp->getContent());

    // 4. WhatsApp Attachment check via MetaWhatsAppCommunicationProvider HTTP contract (no live send)
    Http::fake([
        'https://graph.facebook.com/v20.0/123456789/media' => Http::response(['id' => 'media_pdf_999'], 200),
        'https://graph.facebook.com/v20.0/123456789/messages' => Http::response(['messages' => [['id' => 'wamid.unified.999']]], 200),
    ]);

    $waReq = app(CommunicationDispatchService::class)->queue(
        $ctx['company'],
        'broker.invoice_issued',
        CommunicationChannel::WhatsApp,
        [
            'to_whatsapp' => '+919876543210',
            'subject' => 'Invoice '.$invoice->invoice_number,
            'body' => 'WhatsApp PDF',
            'attachment_branch_id' => $meta['branch_id'],
            'attachment_subject_type' => $meta['subject_type'],
            'attachment_subject_id' => $meta['subject_id'],
            'attachment_filename' => $meta['filename'],
        ],
        ['subject_type' => 'broker_invoice', 'subject_id' => $invoice->id],
        dedupeKey: 'unified-wa-'.substr($invoice->id, 0, 20),
        creditMicros: 0,
    );

    $metaProvider = new MetaWhatsAppCommunicationProvider('https://graph.facebook.com/v20.0', '123456789', 'token_test_123');
    $waResult = $metaProvider->dispatch($waReq, $waReq->payload ?? []);

    expect($waResult->status)->toBe(CommunicationDeliveryStatus::Accepted);
    Http::assertSent(function ($request) use ($downloadResp): bool {
        return str_contains($request->url(), '/media')
            && str_contains($request->body(), (string) $downloadResp->getContent());
    });
});

test('all 15 operational and subscription document types render valid PDFs with exact paper sizes, orientations, multi-copy, and multi-page pagination', function (): void {
    $ctx = tripWorkspace(
        [SubscriptionModule::Broker->value, SubscriptionModule::OwnFleet->value, SubscriptionModule::Partload->value],
        ['accounting', 'lorry_hire_voucher', 'invoice', 'challan_main_challan', 'inward_dr'],
    );
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);

    brokerGrantLorryHirePermissions();
    brokerGrantDeliveryAdjustmentPermissions();
    brokerGrantVoucherPermissions();
    brokerGrantInvoicePermissions();
    partloadGrantPermissions();
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
        PermissionCodes::TRIP_VIEW,
        PermissionCodes::TRIP_CREATE,
        PermissionCodes::TRIP_COMPLETE,
        PermissionCodes::INVOICE_VIEW,
        PermissionCodes::INVOICE_CREATE,
        PermissionCodes::INVOICE_PRINT,
        PermissionCodes::PLATFORM_VIEW_FREIGHT,
        PermissionCodes::BRANCH_ACCOUNTING_VIEW,
    ]);

    $cash = BankCashAccount::query()->create([
        'company_id' => $ctx['company']->id,
        'branch_id' => $ctx['branch']->id,
        'name' => 'Unified PDF Cash',
        'account_kind' => 'cash',
        'is_active' => true,
    ]);

    // A) Broker Bilty (multi-page via 38 goods rows -> automatic multi-page + multi-copy)
    $hire = brokerCreateLorryHire($ctx);
    $customer = brokerSetBillingCustomer($hire->lorryReceipt, $ctx);
    $brokerLr = $hire->lorryReceipt;
    for ($i = 1; $i <= 38; $i++) {
        $brokerLr->goodsRows()->create([
            'company_id' => $ctx['company']->id,
            'position' => $i + 1,
            'goods_description' => "Industrial Machine Carton Item #{$i}",
            'package_count' => 2,
            'actual_weight' => '1.250',
            'charged_weight' => '1.300',
            'freight_rate_type' => FreightRateType::PerPackageUnit,
            'freight_rate' => '100.0000',
            'freight_amount' => '200.00',
        ]);
    }
    $deliveredLr = brokerDeliverLr($brokerLr, $ctx, 'MEMO-ALL-1');
    $voucher = app(TransporterVoucherService::class)->createForLorryHire($hire, $ctx['member'], [
        'amount' => '500.00',
        'payment_type' => VoucherPaymentType::Advance->value,
        'payment_mode' => VoucherPaymentMode::Cash->value,
        'bank_cash_account_id' => $cash->id,
        'voucher_date' => tripCompanyToday($ctx),
    ]);
    $brokerInv = app(BrokerInvoiceService::class)->createInvoice($ctx['company'], $ctx['branch'], $ctx['member'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$deliveredLr->id],
        'invoice_date' => tripCompanyToday($ctx),
    ]);
    $brokerPayment = app(BrokerInvoiceService::class)->recordPayment($brokerInv, $ctx['member'], [
        'amount_received' => $brokerInv->invoice_total,
        'payment_mode' => 'cash',
        'bank_cash_account_id' => $cash->id,
        'payment_date' => tripCompanyToday($ctx),
    ]);

    // B) OwnFleet Trip, Driver Settlement, Trip Invoice, Payment Receipt
    $trip = tripCreatePendingTrip($ctx);
    $ofLr = $trip->lorryReceipt()->firstOrFail();
    tripAssignBillingCustomer($ofLr, $customer, $ctx);
    tripCompleteTrip($ctx, $trip->fresh());
    $status = app(LorryReceiptOperationalStatusService::class);
    $status->changeStatus($ofLr->fresh(), $ctx['member'], [
        'status' => LrStatus::InProgress->value,
        'starting_odometer' => '1000',
    ]);
    $ofDelivered = $status->changeStatus($ofLr->fresh(), $ctx['member'], [
        'status' => LrStatus::Delivered->value,
        'ending_odometer' => '1150',
    ])->fresh();
    $ftl = app(FtlInvoiceService::class);
    $tripSuggested = $ftl->suggestedInvoiceNumber($ctx['company']);
    $tripInv = $ftl->create($ctx['member'], $ctx['company'], $ctx['branch'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$ofDelivered->id],
        'invoice_date' => tripCompanyToday($ctx),
        'invoice_number' => $tripSuggested,
        'suggested_invoice_number' => $tripSuggested,
    ]);
    $tripPayment = app(BrokerInvoiceService::class)->recordPayment($tripInv, $ctx['member'], [
        'amount_received' => $tripInv->invoice_total,
        'payment_mode' => 'cash',
        'bank_cash_account_id' => $cash->id,
        'payment_date' => tripCompanyToday($ctx),
    ]);

    // C) Partload Bilty, Challan, Main Challan (A4 landscape), Delivery Receipt, Invoice, Payment Receipt, Accounting Voucher
    // Create Partload flow inside the same company/branch so one workspace tests all 15
    $fromStation = $ctx['fromStation'];
    $toStation = $ctx['toStation'];
    $vehicle = $ctx['vehicle'];
    $driver = $ctx['primaryDriver'];

    $plLr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'workflow_context' => LrWorkflowContext::Partload->value,
        'lr_date' => tripCompanyToday($ctx),
        'from_station_id' => $fromStation->id,
        'to_station_id' => $toStation->id,
        'consignor_party_id' => $customer->id,
        'consignee_party_id' => $customer->id,
        'billing_customer_party_id' => $customer->id,
        'freight_payment_term' => PartloadFreightPaymentTerm::ToBeBilled->value,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'package_count' => 5,
            'actual_weight' => 1.5,
            'charged_weight' => 1.5,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 1200,
            'freight_amount' => 1200,
        ]],
    ]);
    $plChallanLr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'workflow_context' => LrWorkflowContext::Partload->value,
        'lr_date' => tripCompanyToday($ctx),
        'from_station_id' => $fromStation->id,
        'to_station_id' => $toStation->id,
        'consignor_party_id' => $customer->id,
        'consignee_party_id' => $customer->id,
        'billing_customer_party_id' => $customer->id,
        'freight_payment_term' => PartloadFreightPaymentTerm::ToPay->value,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'package_count' => 4,
            'actual_weight' => 1.0,
            'charged_weight' => 1.0,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 900,
            'freight_amount' => 900,
        ]],
    ]);

    $challan = app(PartloadChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $fromStation->id,
        'to_station_id' => $toStation->id,
        'vehicle_id' => $vehicle->id,
        'driver_party_id' => $driver->id,
        'lorry_receipt_ids' => [$plChallanLr->id],
    ]);
    $mainChallan = app(PartloadMainChallanService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'from_station_id' => $fromStation->id,
        'to_station_id' => $toStation->id,
        'vehicle_id' => $vehicle->id,
        'driver_party_id' => $driver->id,
        'partload_challan_ids' => [$challan->id],
        'truck_freight' => 600,
        'dispatch' => true,
    ]);
    $plInwardLine = partloadDeliveryInwardLine($ctx, $plChallanLr);
    $dr = app(PartloadDeliveryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'partload_inward_line_id' => $plInwardLine->id,
        'payment_mode' => PartloadDeliveryPaymentMode::Due->value,
        'payment_due_from_party_id' => $customer->id,
    ]);
    $plLr->forceFill(['status' => LrStatus::Delivered, 'delivered_at' => now()])->save();
    $plSuggested = $ftl->suggestedInvoiceNumber($ctx['company']);
    $partloadInv = $ftl->create($ctx['member'], $ctx['company'], $ctx['branch'], [
        'billing_customer_party_id' => $customer->id,
        'lorry_receipt_ids' => [$plLr->fresh()->id],
        'invoice_date' => tripCompanyToday($ctx),
        'invoice_number' => $plSuggested,
        'suggested_invoice_number' => $plSuggested,
    ]);
    $partloadPayment = app(BrokerInvoiceService::class)->recordPayment($partloadInv, $ctx['member'], [
        'amount_received' => $partloadInv->invoice_total,
        'payment_mode' => 'cash',
        'bank_cash_account_id' => $cash->id,
        'payment_date' => tripCompanyToday($ctx),
    ]);

    $accountingVoucher = AccountingVoucher::query()->where('company_id', $ctx['company']->id)->latest('created_at')->firstOrFail();

    // Configure A5 compact payment receipt & A4 landscape manifest main challan
    $config = app(PrintTemplateConfigurationService::class);
    $config->save($ctx['owner'], $ctx['company'], null, PrintDocumentType::PaymentReceipt->value, 'compact');
    $config->save($ctx['owner'], $ctx['company'], null, PrintDocumentType::MainChallan->value, 'manifest');

    unifiedPrintAuth($ctx);

    $subjects = [
        ['lorry_receipt', $brokerLr->id, 'A4', 'portrait', true],
        ['lorry_receipt', $ofLr->id, 'A4', 'portrait', false],
        ['partload_bilty', $plLr->id, 'A4', 'portrait', false],
        ['lorry_hire', $hire->id, 'A4', 'portrait', false],
        ['transporter_voucher', $voucher->id, 'A4', 'portrait', false],
        ['memo_pod', $hire->id, 'A4', 'portrait', false],
        ['broker_invoice', $brokerInv->id, 'A4', 'portrait', false],
        ['broker_invoice', $partloadInv->id, 'A4', 'portrait', false],
        ['broker_invoice', $tripInv->id, 'A4', 'portrait', false],
        ['payment_receipt', $brokerPayment->id, 'A5', 'portrait', false],
        ['payment_receipt', $tripPayment->id, 'A5', 'portrait', false],
        ['payment_receipt', $partloadPayment->id, 'A5', 'portrait', false],
        ['driver_settlement', $trip->id, 'A4', 'portrait', false],
        ['partload_challan', $challan->id, 'A4', 'portrait', false],
        ['partload_main_challan', $mainChallan->id, 'A4', 'landscape', false],
        ['partload_delivery_receipt', $dr->id, 'A4', 'portrait', false],
        ['accounting_voucher', $accountingVoucher->id, 'A4', 'portrait', false],
    ];

    foreach ($subjects as [$type, $id, $expectedPaper, $expectedOrientation, $expectMultiPage]) {
        $resp = $this->get(route('branch.documents.pdf', [$type, $id]))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Print-Paper-Size', $expectedPaper)
            ->assertHeader('X-Print-Orientation', $expectedOrientation);

        $bytes = (string) $resp->getContent();
        expect(str_starts_with($bytes, '%PDF-1.4'))->toBeTrue();
        $parsed = inspectPdfBytes($bytes);
        expect($parsed['page_count'])->toBeGreaterThanOrEqual(1);
        if ($expectMultiPage) {
            // 4 copies × 2+ pages each = > 4 pages with repeated goods headers & Page X of Y
            expect($parsed['page_count'])->toBeGreaterThan(4)
                ->and($parsed['text'])->toContain('Continued')
                ->and($parsed['text'])->toContain('CONSIGNOR COPY')
                ->and($parsed['text'])->toContain('OFFICE COPY');
        }
        if ($expectedPaper === 'A5') {
            expect($parsed['media_boxes'][0])->toBe('0 0 419.53 595.28');
        }
        if ($expectedOrientation === 'landscape') {
            expect($parsed['media_boxes'][0])->toBe('0 0 841.89 595.28');
        }
    }

    // D) Subscription Invoice PDF + SubscriptionInvoiceMail attachment + unapproved gate
    $admin = User::factory()->internal()->superAdmin()->create();
    $mh = State::query()->firstOrCreate(['code' => 'MH'], ['id' => (string) Str::uuid(), 'name' => 'Maharashtra', 'gst_code' => '27', 'is_active' => true, 'country_code' => 'IN']);
    $pune = City::query()->firstOrCreate(['state_id' => $mh->id, 'name_normalized' => 'pune'], ['id' => (string) Str::uuid(), 'name' => 'Pune', 'is_active' => true]);
    $gst18 = GstRate::query()->firstOrCreate(['rate_percent' => '18.000', 'version' => 1], ['id' => (string) Str::uuid(), 'effective_from' => '2025-04-01', 'is_active' => true]);
    $profiles = app(PlatformBillingProfileService::class);
    $profiles->updateSubscriptionGstRate($admin, $gst18->id);
    $profile = $profiles->create($admin, [
        'legal_name' => 'TruckBill Billing India Pvt Ltd',
        'pan' => 'AABCT9999A',
        'contact_number' => '9876543210',
        'email' => 'billing@truckbill.test',
        'gstin' => '27AABCT9999A1Z5',
        'registered_address' => 'Baner Road, Pune',
        'city_id' => $pune->id,
        'state_id' => $mh->id,
        'pin_code' => '411045',
        'invoice_prefix' => 'TBINV',
        'is_default' => true,
        'is_active' => true,
    ]);

    $intent = app(PaymentIntentService::class)->create(
        company: $ctx['company'],
        purpose: 'initial_purchase',
        amount: '1180.00',
        idempotencyKey: 'idem-sub-print-'.substr($ctx['company']->id, 0, 12),
    );
    $intent->update([
        'status' => 'paid',
        'verification_status' => 'verified',
        'gateway_payment_id' => 'pay_sub_print_001',
    ]);
    $subInv = app(SubscriptionInvoiceService::class)->createPendingApprovalFromPayment($intent, [
        ['description' => 'Broker Annual Subscription', 'quantity' => 1, 'amount' => '1000.00', 'sac_code' => '998315'],
    ]);
    $subInv->update([
        'subtotal_amount' => '1000.00',
        'discount_amount' => '0.00',
        'taxable_amount' => '1000.00',
        'gst_rate_percent' => '18.00',
        'cgst_amount' => '90.00',
        'sgst_amount' => '90.00',
        'igst_amount' => '0.00',
        'total_tax_amount' => '180.00',
        'amount' => '1180.00',
        'is_inter_state' => false,
    ]);

    // Unapproved subscription invoice must fail explicitly
    expect(fn () => app(DocumentPrintAttachmentService::class)->renderForDownload($ctx['company'], null, 'subscription_invoice', $subInv->id, $ctx['owner']))
        ->toThrow(DocumentPrintException::class);

    $todayIst = now('Asia/Kolkata')->toDateString();
    $approvedSubInv = app(SubscriptionInvoiceService::class)->approveInvoice(
        $admin,
        $subInv->fresh(),
        $profile->id,
        'TBINV-2627-001',
        $todayIst,
    );

    unifiedPrintAuth($ctx, $ctx['owner']);
    session()->forget(WorkspaceSession::BRANCH_KEY);
    $chrome = '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
    $chromeAvailable = is_executable($chrome) || is_executable('/usr/bin/google-chrome') || is_executable('/usr/bin/chromium');
    if ($chromeAvailable) {
        config(['print.chrome_in_tests' => true]);
    }

    $subPdfResp = $this->get(route('owner.companies.subscription.invoices.download', [
        'company' => $ctx['company']->id,
        'invoice' => $approvedSubInv->id,
        'format' => 'pdf',
    ]));

    if (! $chromeAvailable) {
        $subPdfResp->assertStatus(503)
            ->assertSee('The subscription invoice PDF could not be generated.', false);

        return;
    }

    $subPdfResp->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect((string) $subPdfResp->getContent())->toStartWith('%PDF')
        ->and(subscriptionInvoiceUnifiedPdfText((string) $subPdfResp->getContent()))
        ->toContain('TBINV-2627-001')
        ->toContain('TruckBill Billing India Pvt Ltd')
        ->not->toContain('EMAILED');

    Mail::fake();
    app(SubscriptionInvoiceDocumentService::class)->dispatchEmail($approvedSubInv->fresh(), $ctx['owner']);
    Mail::assertQueued(SubscriptionInvoiceMail::class, function (SubscriptionInvoiceMail $mail): bool {
        $bytes = $mail->resolvedAttachmentPdfBytes();

        return json_encode(['serialized' => serialize($mail)]) !== false
            && is_string($bytes)
            && str_starts_with($bytes, '%PDF')
            && str_contains(subscriptionInvoiceUnifiedPdfText($bytes), 'TBINV-2627-001')
            && ! str_contains(subscriptionInvoiceUnifiedPdfText($bytes), 'EMAILED');
    });
});

function subscriptionInvoiceUnifiedPdfText(string $pdfBytes): string
{
    $path = tempnam(sys_get_temp_dir(), 'tb-invoice-pdf-');
    if ($path === false) {
        return '';
    }

    file_put_contents($path, $pdfBytes);
    $script = 'from pypdf import PdfReader; import sys; reader = PdfReader(sys.argv[1]); print("\\n".join((page.extract_text() or "") for page in reader.pages))';
    $output = shell_exec('python3 -c '.escapeshellarg($script).' '.escapeshellarg($path).' 2>/dev/null');
    @unlink($path);

    return is_string($output) ? $output : '';
}

test('document attachments enforce tenant isolation, unassigned memo rejection, no-freight masking, and confidential document sharing restrictions', function (): void {
    $this->seed(CommunicationFoundationSeeder::class);

    $ctxA = tripWorkspace(
        [SubscriptionModule::Broker->value, SubscriptionModule::OwnFleet->value],
        ['accounting', 'lorry_hire_voucher', 'invoice'],
    );
    tripActivate($ctxA['company'], $ctxA['branch']);
    tripEnsureCompanyGstSnapshot($ctxA['company']);
    brokerGrantLorryHirePermissions();
    brokerGrantDeliveryAdjustmentPermissions();
    brokerGrantInvoicePermissions();
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::TRIP_VIEW,
        PermissionCodes::INVOICE_PRINT,
        PermissionCodes::BRANCH_ACCOUNTING_VIEW,
    ]);

    $ctxB = brokerWorkspace();
    tripActivate($ctxB['company'], $ctxB['branch']);

    $hireA = brokerCreateLorryHire($ctxA); // Memo is NOT assigned yet
    $customerA = brokerSetBillingCustomer($hireA->lorryReceipt, $ctxA);

    // 1. Unassigned Memo / POD fails explicitly — never returns blank PDF
    expect(fn () => app(DocumentPrintAttachmentService::class)->buildPdfForDelivery($ctxA['company']->id, [
        'attachment_branch_id' => $ctxA['branch']->id,
        'attachment_subject_type' => 'memo_pod',
        'attachment_subject_id' => $hireA->id,
    ]))->toThrow(DocumentPrintException::class);

    $deliveredLrA = brokerDeliverLr($hireA->lorryReceipt, $ctxA, 'MEMO-SEC-1');
    $invoiceA = app(BrokerInvoiceService::class)->createInvoice($ctxA['company'], $ctxA['branch'], $ctxA['member'], [
        'billing_customer_party_id' => $customerA->id,
        'lorry_receipt_ids' => [$deliveredLrA->id],
        'invoice_date' => tripCompanyToday($ctxA),
    ]);

    // 2. Missing subject & Cross-company subject fail explicitly
    expect(fn () => app(DocumentPrintAttachmentService::class)->buildPdfForDelivery($ctxA['company']->id, [
        'attachment_branch_id' => $ctxA['branch']->id,
        'attachment_subject_type' => 'broker_invoice',
        'attachment_subject_id' => (string) Str::uuid(),
    ]))->toThrow(DocumentPrintException::class);

    expect(fn () => app(DocumentPrintAttachmentService::class)->buildPdfForDelivery($ctxB['company']->id, [
        'attachment_branch_id' => $ctxB['branch']->id,
        'attachment_subject_type' => 'broker_invoice',
        'attachment_subject_id' => $invoiceA->id,
    ]))->toThrow(DocumentPrintException::class);

    // 3. No-Freight View user receives masked PDF ('Restricted') via download endpoint
    // Ensure customer.admin does NOT have PLATFORM_VIEW_FREIGHT
    $role = Role::query()->where('slug', 'customer.admin')->firstOrFail();
    $perm = Permission::query()->where('code', PermissionCodes::PLATFORM_VIEW_FREIGHT)->firstOrFail();
    DB::table('role_permissions')
        ->where('role_id', $role->id)
        ->where('permission_id', $perm->id)
        ->delete();
    Cache::flush();

    unifiedPrintAuth($ctxA);
    $maskedPdf = $this->get(route('branch.documents.pdf', ['broker_invoice', $invoiceA->id]))
        ->assertOk()
        ->getContent();
    $maskedInspect = inspectPdfBytes((string) $maskedPdf);
    expect($maskedInspect['text'])->toContain('Restricted')
        ->and($maskedInspect['text'])->not->toContain($invoiceA->invoice_total);

    // 4. Confidential accounting voucher cannot be sent anonymously or via external sharing endpoint
    $voucherA = AccountingVoucher::query()->where('company_id', $ctxA['company']->id)->firstOrFail();
    expect(fn () => app(DocumentPrintAttachmentService::class)->buildPdfForDelivery($ctxA['company']->id, [
        'attachment_branch_id' => $ctxA['branch']->id,
        'attachment_subject_type' => 'accounting_voucher',
        'attachment_subject_id' => $voucherA->id,
    ]))->toThrow(DocumentPrintException::class);

    $this->post(route('branch.communications.share'), [
        'event_code' => 'broker.invoice_issued',
        'channel' => 'email',
        'subject_type' => 'accounting_voucher',
        'subject_id' => $voucherA->id,
        'to_email' => 'leak@example.test',
        'message_preview' => 'Accounting leak test',
        'document_label' => $voucherA->voucher_number,
        'dedupe_key' => 'leak-test-'.substr($voucherA->id, 0, 16),
    ])->assertSessionHasErrors('subject_type');
});
