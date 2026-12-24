<?php

declare(strict_types=1);

use App\Domains\Auth\WebSessionService;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Party\PartyService;
use App\Domains\Partload\Enums\PartloadFreightPaymentTerm;
use App\Domains\Print\DocumentPrintAttachmentService;
use App\Domains\Print\DocumentPrintDataProvider;
use App\Domains\Print\DocumentSamplePreviewService;
use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Print\Stationery\StationeryPartloadBiltyValueMapper;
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
require_once __DIR__.'/../../Support/PartloadHelpers.php';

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
function printWeightAuth(array $ctx, ?User $actor = null): void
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
function printWeightPdfText(string $pdfBytes): array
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

test('sample print previews use dynamic MT units for ten tonne cargo', function (): void {
    $preview = app(DocumentSamplePreviewService::class);

    $ownFleetHtml = $preview->renderSampleHtml(
        company: null,
        documentType: PrintDocumentType::OwnfleetBilty->value,
        templateKey: 'ownfleet_bilty',
        paperSize: 'A4',
        orientation: 'portrait',
    );
    $partloadHtml = $preview->renderSampleHtml(
        company: null,
        documentType: PrintDocumentType::PartloadBilty->value,
        templateKey: 'partload',
        paperSize: 'A4',
        orientation: 'portrait',
    );
    $partloadPdf = $preview->renderSamplePdf(
        company: null,
        documentType: PrintDocumentType::PartloadBilty->value,
        templateKey: 'partload',
        paperSize: 'A4',
        orientation: 'portrait',
    );

    expect($ownFleetHtml)->toContain('10 MT')
        ->and($ownFleetHtml)->not->toContain('10000 KG')
        ->and($partloadHtml)->toContain('10 MT')
        ->and($partloadHtml)->not->toContain('10000 KG')
        ->and(printWeightPdfText($partloadPdf['bytes'])['text'])->toContain('10 MT');
});

test('partload stationery sample weights use the dynamic kg mt formatter', function (): void {
    $sample = app(StationeryPartloadBiltyValueMapper::class)->sample();

    expect($sample['values']['actual_weight_kg'])->toBe('250 KG')
        ->and($sample['values']['charged_weight_kg'])->toBe('250 KG')
        ->and($sample['values']['total_actual_weight_kg'])->toBe('250 KG')
        ->and($sample['goods_rows'][0]['actual_weight_kg'])->toBe('250 KG');
});

test('broker bilty print payload formats kg source weights below equal and above one tonne', function (int $weightKg, string $printed): void {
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
        'goods_description' => 'Print weight cargo',
        'package_count' => 4,
        'actual_weight' => $weightKg,
        'charged_weight' => $weightKg,
        'freight_rate_type' => FreightRateType::FixedAmount->value,
        'freight_rate' => 1500,
    ]]);

    $document = app(DocumentPrintDataProvider::class)->build(
        company: $ctx['company'],
        branch: $ctx['branch'],
        subjectType: 'lorry_receipt',
        subjectId: $lr->id,
        actor: $ctx['member'],
        previewTemplateKey: 'standard',
    );

    expect((string) ($document['pages'][0]['tables'][0]['rows'][0][3] ?? ''))->toBe($printed);

    printWeightAuth($ctx);
    $this->get(route('branch.lorry-receipts.print', $lr))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('branch/lorry-receipts/print')
            ->where('lorryReceipt.goods.0.actual_weight', number_format($weightKg, 3, '.', '')));
})->with([
    'below one tonne' => [250, '250 KG'],
    'exactly one tonne' => [1000, '1 MT'],
    'above one tonne' => [1250, '1.25 MT'],
]);

test('ownfleet bilty pdf prints kg below one tonne and mt at or above one tonne', function (int $weightKg, string $printed, string $absent): void {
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
            'name' => 'Print Weight Consignor',
            'contact_number' => '9811100291',
            'state' => 'MH',
            'city' => 'Mumbai',
        ],
        roles: [
            ['role' => PartyRoleType::Customer->value, 'attributes' => []],
        ],
        remark: 'print weight consignor',
    );
    $consignee = $parties->create(
        actor: $ctx['member'],
        company: $ctx['company'],
        branch: null,
        attributes: [
            'name' => 'Print Weight Consignee',
            'contact_number' => '9811100292',
            'state' => 'MH',
            'city' => 'Pune',
        ],
        roles: [
            ['role' => PartyRoleType::Customer->value, 'attributes' => []],
        ],
        remark: 'print weight consignee',
    );
    $customer = tripCreateBillingCustomer($ctx, 'AABCM2234E');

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
            'goods_description' => 'OwnFleet print cargo',
            'package_count' => 3,
            'actual_weight' => $weightKg,
            'charged_weight' => $weightKg,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 2200,
        ]],
    ]);

    $rendered = app(DocumentPrintAttachmentService::class)->renderForDownload(
        company: $ctx['company'],
        branch: $ctx['branch'],
        subjectType: 'lorry_receipt',
        subjectId: $lr->id,
        actor: $ctx['member'],
        previewTemplateKey: 'ownfleet_bilty',
    );
    $pdfText = printWeightPdfText($rendered['bytes'])['text'];

    expect($pdfText)->toContain($printed)
        ->and($pdfText)->not->toContain($absent);
})->with([
    'below one tonne' => [250, '250 KG', '0.25 MT'],
    'exactly one tonne' => [1000, '1 MT', '1000 KG'],
    'above one tonne' => [16500, '16.5 MT', '16500 KG'],
]);

test('partload bilty pdf formats kg-stored weights with the same kg mt switch', function (int $weightKg, string $printed, string $absent): void {
    $ctx = partloadWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);

    $lr = app(LorryReceiptService::class)->create($ctx['company'], $ctx['branch'], $ctx['member'], [
        'workflow_context' => LrWorkflowContext::Partload->value,
        'lr_date' => tripCompanyToday($ctx),
        'from_station_id' => $ctx['fromStation']->id,
        'to_station_id' => $ctx['toStation']->id,
        'billing_customer_party_id' => $ctx['customer']->id,
        'consignor_party_id' => $ctx['customer']->id,
        'consignee_party_id' => $ctx['customer']->id,
        'freight_payment_term' => PartloadFreightPaymentTerm::ToPay->value,
        'goods' => [[
            'goods_type_id' => $ctx['goodsType']->id,
            'package_type_id' => $ctx['packageType']->id,
            'goods_description' => 'Partload print cartons',
            'package_count' => 5,
            'actual_weight' => $weightKg,
            'charged_weight' => $weightKg,
            'freight_rate_type' => FreightRateType::FixedAmount->value,
            'freight_rate' => 1500,
            'freight_amount' => 1500,
        ]],
    ]);

    $document = app(DocumentPrintDataProvider::class)->build(
        company: $ctx['company'],
        branch: $ctx['branch'],
        subjectType: 'partload_bilty',
        subjectId: $lr->id,
        actor: $ctx['member'],
        previewTemplateKey: 'partload',
    );
    $rendered = app(DocumentPrintAttachmentService::class)->renderForDownload(
        company: $ctx['company'],
        branch: $ctx['branch'],
        subjectType: 'partload_bilty',
        subjectId: $lr->id,
        actor: $ctx['member'],
        previewTemplateKey: 'partload',
    );
    $pdfText = printWeightPdfText($rendered['bytes'])['text'];

    expect((string) ($document['pages'][0]['tables'][0]['rows'][0][3] ?? ''))->toBe($printed)
        ->and((string) ($document['pages'][0]['tables'][0]['rows'][0][4] ?? ''))->toBe($printed)
        ->and($pdfText)->toContain($printed)
        ->and($pdfText)->not->toContain($absent)
        ->and($pdfText)->not->toContain('₹1,500.00 /');
})->with([
    'below one tonne' => [250, '250 KG', '0.25 MT'],
    'exactly one tonne' => [1000, '1 MT', '1,000 KG'],
    'above one tonne' => [2500, '2.5 MT', '2,500 KG'],
]);
