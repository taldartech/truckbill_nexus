<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Print\DocumentPrintAttachmentService;
use App\Domains\Print\DocumentPrintDataProvider;
use App\Domains\Print\DocumentSamplePreviewService;
use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Print\PrintTemplateConfigurationService;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Http\Middleware\EnforceWebSessionPolicy;
use App\Models\CustomerWebSession;
use App\Models\User;
use App\Support\Tenant\TenantContextHolder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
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
});

afterEach(function (): void {
    TenantContextHolder::clear();
});

/**
 * @param  array<string, mixed>  $ctx
 */
function printFormatAuth(array $ctx, ?User $actor = null): void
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
 * @return array{page_count: int, text: string}
 */
function printFormatPdfText(string $pdfBytes): array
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
    $pageCount = 0;
    if (preg_match_all('/\/Type\s*\/Page\b[^\r\n]*\/Contents\s+(\d+)\s+0\s+R/', $pdfBytes, $pageMatches)) {
        foreach ($pageMatches[1] as $contentObjIdStr) {
            $stream = $streamsByObjId[(int) $contentObjIdStr] ?? '';
            if ($stream === '') {
                continue;
            }
            $pageCount++;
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

    return [
        'page_count' => $pageCount,
        'text' => implode("\n", $decodedTextChunks),
    ];
}

test('standard bilty print shows packages and actual weight with optional lc details', function (): void {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
        PermissionCodes::PLATFORM_VIEW_FREIGHT,
    ]);

    $lr = brokerCreateBrokerLr($ctx, [[
        'goods_type_id' => $ctx['goodsType']->id,
        'package_type_id' => $ctx['packageType']->id,
        'goods_description' => 'Standard cargo',
        'package_count' => 12,
        'actual_weight' => 2500,
        'charged_weight' => 4000,
        'freight_rate_type' => FreightRateType::FixedAmount->value,
        'freight_rate' => 9000,
    ]]);
    $lr->forceFill([
        'lc_number' => 'LC-STD-0091',
        'lc_date' => '2026-12-11',
    ])->save();

    app(PrintTemplateConfigurationService::class)->save(
        $ctx['owner'],
        $ctx['company'],
        null,
        PrintDocumentType::Bilty->value,
        'standard',
    );

    $document = app(DocumentPrintDataProvider::class)->build(
        company: $ctx['company'],
        branch: $ctx['branch'],
        subjectType: 'lorry_receipt',
        subjectId: $lr->id,
        actor: $ctx['member'],
        previewTemplateKey: 'standard',
    );

    $columns = collect($document['pages'][0]['tables'][0]['columns'] ?? [])->pluck('label')->all();
    $metaLabels = collect($document['pages'][0]['meta_pairs'] ?? [])->pluck('label')->all();
    $weightCell = (string) ($document['pages'][0]['tables'][0]['rows'][0][3] ?? '');

    expect($columns)->toBe(['#', 'Description / Goods', 'Packages', 'Weight', 'Rate', 'Amount'])
        ->and($columns)->not->toContain('Pkgs')
        ->and($columns)->not->toContain('Act Wt')
        ->and($columns)->not->toContain('Chg Wt')
        ->and($weightCell)->toBe('2.5 MT')
        ->and($weightCell)->not->toContain('4')
        ->and($metaLabels)->toContain('LC Number')
        ->and($metaLabels)->toContain('LC Date')
        ->and($metaLabels)->not->toContain('Workflow')
        ->and(collect($document['pages'][0]['meta_pairs'])->firstWhere('label', 'LC Number')['value'] ?? null)->toBe('LC-STD-0091')
        ->and(collect($document['pages'][0]['meta_pairs'])->firstWhere('label', 'LC Date')['value'] ?? null)->toBe('11-12-2026');

    $rendered = app(DocumentPrintAttachmentService::class)->renderForDownload(
        company: $ctx['company'],
        branch: $ctx['branch'],
        subjectType: 'lorry_receipt',
        subjectId: $lr->id,
        actor: $ctx['member'],
    );
    $pdf = printFormatPdfText($rendered['bytes']);

    expect($rendered['template_key'])->toBe('standard')
        ->and($pdf['page_count'])->toBeGreaterThanOrEqual(1)
        ->and($pdf['text'])->toContain('Packages')
        ->and($pdf['text'])->toContain('Weight')
        ->and($pdf['text'])->toContain('LC NUMBER')
        ->and($pdf['text'])->toContain('LC-STD-0091')
        ->and($pdf['text'])->toContain('LC DATE')
        ->and($pdf['text'])->toContain('11-12-2026')
        ->and($pdf['text'])->toContain('CONSIGNOR COPY')
        ->and($pdf['text'])->toContain('CONSIGNEE COPY')
        ->and($pdf['text'])->toContain('DRIVER COPY')
        ->and($pdf['text'])->toContain('OFFICE COPY')
        ->and($pdf['page_count'])->toBe(4)
        ->and($pdf['text'])->not->toContain('Pkgs')
        ->and($pdf['text'])->not->toContain('Act Wt')
        ->and($pdf['text'])->not->toContain('Chg Wt')
        ->and($pdf['text'])->not->toContain('Workflow')
        ->and($pdf['text'])->not->toContain('Template:')
        ->and($pdf['text'])->not->toContain('TruckBill Nexus')
        ->and($pdf['text'])->not->toContain('company_default')
        ->and($pdf['text'])->toContain('Digitally Managed by TruckBill (www.truckbill.in)');
});

test('standard bilty print hides lc details when they are not provided', function (): void {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
        PermissionCodes::PLATFORM_VIEW_FREIGHT,
    ]);

    $lr = brokerCreateBrokerLr($ctx);
    $lr->forceFill([
        'lc_number' => null,
        'lc_date' => null,
    ])->save();

    $document = app(DocumentPrintDataProvider::class)->build(
        company: $ctx['company'],
        branch: $ctx['branch'],
        subjectType: 'lorry_receipt',
        subjectId: $lr->id,
        actor: $ctx['member'],
        previewTemplateKey: 'standard',
    );
    $metaLabels = collect($document['pages'][0]['meta_pairs'] ?? [])->pluck('label')->all();

    expect($metaLabels)->not->toContain('LC Number')
        ->and($metaLabels)->not->toContain('LC Date');
});

test('ownfleet gst bilty print shows lc details only when provided', function (): void {
    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
        PermissionCodes::PLATFORM_VIEW_FREIGHT,
    ]);

    $parties = app(PartyService::class);
    $consignor = $parties->create(
        actor: $ctx['member'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'GST Print Consignor',
            'contact_number' => '9811100091',
            'state' => 'MH',
            'city' => 'Mumbai',
        ],
        roles: [
            ['role' => PartyRoleType::Consignor->value, 'attributes' => []],
            ['role' => PartyRoleType::Customer->value, 'attributes' => []],
        ],
        remark: 'gst print consignor',
    );
    $consignee = $parties->create(
        actor: $ctx['member'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'GST Print Consignee',
            'contact_number' => '9811100092',
            'state' => 'MH',
            'city' => 'Pune',
        ],
        roles: [
            ['role' => PartyRoleType::Consignee->value, 'attributes' => []],
            ['role' => PartyRoleType::Customer->value, 'attributes' => []],
        ],
        remark: 'gst print consignee',
    );
    $customer = tripCreateBillingCustomer($ctx, 'AABCG1234E');

    $lr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'workflow_context' => LrWorkflowContext::OwnFleet->value,
        'vehicle_id' => $ctx['vehicle']->id,
        'number_mode' => 'auto',
        'lr_date' => tripCompanyToday($ctx),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'billing_customer_party_id' => $customer->id,
        'consignor_party_id' => $consignor->id,
        'consignee_party_id' => $consignee->id,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'GST print cargo',
            'package_count' => 4,
            'actual_weight' => 1800,
            'charged_weight' => 1800,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 6200,
        ]],
    ]);

    app(PrintTemplateConfigurationService::class)->save(
        $ctx['owner'],
        $ctx['company'],
        null,
        PrintDocumentType::OwnfleetBilty->value,
        'ownfleet_bilty_gst',
    );

    $service = app(DocumentPrintAttachmentService::class);
    $htmlMethod = (new ReflectionClass($service))->getMethod('renderTemplateHtml');
    $htmlMethod->setAccessible(true);

    $emptyDocument = app(DocumentPrintDataProvider::class)->build(
        company: $ctx['company'],
        branch: $ctx['branch'],
        subjectType: 'lorry_receipt',
        subjectId: $lr->id,
        actor: $ctx['member'],
        previewTemplateKey: 'ownfleet_bilty_gst',
    );
    $emptyHtml = $htmlMethod->invoke($service, $emptyDocument, $ctx['company']->id, '', '', true, 'lorry_receipt', $lr->id, $ctx['branch']);

    expect($emptyHtml)->toBeString()
        ->and($emptyHtml)->toContain('GST PAYABLE BY')
        ->and($emptyHtml)->toContain('Billing Customer')
        ->and($emptyHtml)->not->toContain('LC Number')
        ->and($emptyHtml)->not->toContain('LC Date')
        ->and($emptyHtml)->toContain('Digitally Managed by TruckBill (www.truckbill.in)')
        ->and($emptyHtml)->not->toContain('TruckBill Nexus')
        ->and($emptyHtml)->not->toContain('alt="TruckBill"')
        ->and($emptyHtml)->not->toContain('truckbill-logo');

    $lr->forceFill([
        'lc_number' => 'LC-GST-0044',
        'lc_date' => '2026-12-12',
    ])->save();

    $filledDocument = app(DocumentPrintDataProvider::class)->build(
        company: $ctx['company'],
        branch: $ctx['branch'],
        subjectType: 'lorry_receipt',
        subjectId: $lr->id,
        actor: $ctx['member'],
        previewTemplateKey: 'ownfleet_bilty_gst',
    );
    $filledHtml = $htmlMethod->invoke($service, $filledDocument, $ctx['company']->id, '', '', true, 'lorry_receipt', $lr->id, $ctx['branch']);

    expect($filledHtml)->toBeString()
        ->and($filledHtml)->toContain('LC Number')
        ->and($filledHtml)->toContain('LC-GST-0044')
        ->and($filledHtml)->toContain('LC Date')
        ->and($filledHtml)->toContain('12-12-2026');
});

test('standard bilty browser print payload keeps lc fields for the inertia preview', function (): void {
    $ctx = brokerWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
        PermissionCodes::PLATFORM_VIEW_FREIGHT,
    ]);

    $lr = brokerCreateBrokerLr($ctx);
    $lr->forceFill([
        'lc_number' => 'LC-UI-0012',
        'lc_date' => '2026-12-13',
    ])->save();

    app(PrintTemplateConfigurationService::class)->save(
        $ctx['owner'],
        $ctx['company'],
        null,
        PrintDocumentType::Bilty->value,
        'standard',
    );

    printFormatAuth($ctx);

    $this->get(route('branch.lorry-receipts.print', $lr))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/lorry-receipts/print')
            ->where('printTemplate.template_key', 'standard')
            ->where('lorryReceipt.lc_number', 'LC-UI-0012')
            ->where('lorryReceipt.lc_date', '2026-12-13')
            ->has('lorryReceipt.goods.0.actual_weight')
            ->has('lorryReceipt.goods.0.charged_weight'));
});

test('ownfleet bilty and lr prints keep weight in mt only', function (): void {
    $preview = app(DocumentSamplePreviewService::class);

    foreach (['standard', 'ownfleet_bilty', 'ownfleet_bilty_gst'] as $templateKey) {
        $sample = $preview->renderSamplePdf(
            company: null,
            documentType: PrintDocumentType::OwnfleetBilty->value,
            templateKey: $templateKey,
            paperSize: 'A4',
            orientation: 'portrait',
        );
        $sampleText = printFormatPdfText($sample['bytes'])['text'];

        expect($sampleText)->toContain('10 MT')
            ->and($sampleText)->not->toContain('KG');
    }

    $ownFleetHtml = $preview->renderSampleHtml(
        company: null,
        documentType: PrintDocumentType::OwnfleetBilty->value,
        templateKey: 'ownfleet_bilty',
        paperSize: 'A4',
        orientation: 'portrait',
    );
    $ownFleetGstHtml = $preview->renderSampleHtml(
        company: null,
        documentType: PrintDocumentType::OwnfleetBilty->value,
        templateKey: 'ownfleet_bilty_gst',
        paperSize: 'A4',
        orientation: 'portrait',
    );
    $partloadSample = $preview->renderSamplePdf(
        company: null,
        documentType: PrintDocumentType::PartloadBilty->value,
        templateKey: 'partload',
        paperSize: 'A4',
        orientation: 'portrait',
    );

    expect($ownFleetHtml)->toContain('MT')
        ->and($ownFleetHtml)->not->toContain('KG')
        ->and($ownFleetGstHtml)->toContain('MT')
        ->and($ownFleetGstHtml)->not->toContain('KG')
        ->and(printFormatPdfText($partloadSample['bytes'])['text'])->toContain('10000 KG');

    $ctx = tripWorkspace([SubscriptionModule::OwnFleet->value]);
    tripActivate($ctx['company'], $ctx['branch']);
    tripEnsureCompanyGstSnapshot($ctx['company']);
    tripGrantMany('customer.admin', [
        PermissionCodes::LR_VIEW,
        PermissionCodes::LR_CREATE,
        PermissionCodes::PLATFORM_VIEW_FREIGHT,
    ]);

    $parties = app(PartyService::class);
    $consignor = $parties->create(
        actor: $ctx['member'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'MT Print Consignor',
            'contact_number' => '9811100191',
            'state' => 'MH',
            'city' => 'Mumbai',
        ],
        roles: [
            ['role' => PartyRoleType::Consignor->value, 'attributes' => []],
            ['role' => PartyRoleType::Customer->value, 'attributes' => []],
        ],
        remark: 'mt print consignor',
    );
    $consignee = $parties->create(
        actor: $ctx['member'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'MT Print Consignee',
            'contact_number' => '9811100192',
            'state' => 'MH',
            'city' => 'Pune',
        ],
        roles: [
            ['role' => PartyRoleType::Consignee->value, 'attributes' => []],
            ['role' => PartyRoleType::Customer->value, 'attributes' => []],
        ],
        remark: 'mt print consignee',
    );
    $customer = tripCreateBillingCustomer($ctx, 'AABCM1234E');

    $lr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'workflow_context' => LrWorkflowContext::OwnFleet->value,
        'vehicle_id' => $ctx['vehicle']->id,
        'number_mode' => 'auto',
        'lr_date' => tripCompanyToday($ctx),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'billing_customer_party_id' => $customer->id,
        'consignor_party_id' => $consignor->id,
        'consignee_party_id' => $consignee->id,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'MT print cargo',
            'package_count' => 8,
            'actual_weight' => 2500,
            'charged_weight' => 2500,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 7400,
        ]],
    ]);

    $attachments = app(DocumentPrintAttachmentService::class);
    foreach (['standard', 'ownfleet_bilty', 'ownfleet_bilty_gst'] as $templateKey) {
        $rendered = $attachments->renderForDownload(
            company: $ctx['company'],
            branch: $ctx['branch'],
            subjectType: 'lorry_receipt',
            subjectId: $lr->id,
            actor: $ctx['member'],
            previewTemplateKey: $templateKey,
        );
        $pdfText = printFormatPdfText($rendered['bytes'])['text'];

        expect($rendered['template_key'])->toBe($templateKey)
            ->and($pdfText)->toContain('2.5 MT')
            ->and($pdfText)->not->toContain('KG')
            ->and($pdfText)->not->toContain('2500');
    }
});
