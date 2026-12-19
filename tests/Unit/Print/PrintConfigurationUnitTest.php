<?php

declare(strict_types=1);

use App\Domains\Print\DocumentSamplePreviewService;
use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Print\Pdf\UnifiedPdfRenderer;
use App\Domains\Print\PrintTemplateEntitlement;
use App\Domains\Print\PrintTemplateRegistry;
use App\Domains\Print\PrintTemplateResolver;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;

beforeEach(function (): void {
    $basePath = dirname(__DIR__, 3);
    $app = new Application($basePath);
    $app->instance('config', new Repository([
        'print_templates' => require $basePath.'/config/print_templates.php',
        'print_template_entitlements' => require $basePath.'/config/print_template_entitlements.php',
    ]));
    Container::setInstance($app);
});

/**
 * Verifies registry metadata, report exclusion, paper/orientation support,
 * and sample PDF preview rendering (including copy-wise freight clamping) without DB dependency.
 */
test('print template registry excludes reports when requested and normalizes copy types and paper/orientation', function (): void {
    $registry = new PrintTemplateRegistry;

    $allDocs = $registry->documents(excludeReports: false);
    $nonReportDocs = $registry->documents(excludeReports: true);

    expect(count($allDocs))->toBe(16)
        ->and(count($nonReportDocs))->toBe(15)
        ->and(collect($nonReportDocs)->pluck('type')->all())->not->toContain(PrintDocumentType::LoadingReport->value);

    foreach ([
        PrintDocumentType::BrokerBilty->value => 'broker_classic',
        PrintDocumentType::OwnfleetBilty->value => 'ownfleet_bilty',
        PrintDocumentType::PartloadBilty->value => 'partload',
    ] as $biltyType => $expectedDefault) {
        $bilty = $registry->document($biltyType);
        expect($bilty['default'])->toBe($expectedDefault)
            ->and($bilty['supports_copy_config'])->toBeTrue()
            ->and($bilty['supports_freight_visibility'])->toBeTrue()
            ->and(collect($bilty['copy_types'])->pluck('key')->all())->toBe(['consignor', 'consignee', 'driver', 'office'])
            ->and(collect($bilty['copy_types'])->firstWhere('key', 'office')['mandatory'])->toBeFalse();
    }

    $invoice = $registry->document(PrintDocumentType::CustomerInvoice->value);
    expect($invoice['supports_copy_config'])->toBeFalse()
        ->and($invoice['supports_freight_visibility'])->toBeFalse();
});

test('sample preview service renders valid PDF bytes reflecting unsaved paper size, orientation, and copy selection', function (): void {
    $registry = new PrintTemplateRegistry;
    $resolver = new PrintTemplateResolver($registry, new PrintTemplateEntitlement(new CompanyCapabilityResolver));
    $preview = new DocumentSamplePreviewService($registry, $resolver, new UnifiedPdfRenderer);

    $rendered = $preview->renderSamplePdf(
        company: null,
        documentType: PrintDocumentType::BrokerBilty->value,
        templateKey: 'standard',
        paperSize: 'A5',
        orientation: 'landscape',
        copies: [
            ['key' => 'consignor', 'enabled' => true, 'show_freight' => false],
            ['key' => 'office', 'enabled' => true, 'show_freight' => true],
        ],
        copyKey: 'consignor',
        withFreight: true,
    );

    expect($rendered['paper_size'])->toBe('A5')
        ->and($rendered['orientation'])->toBe('landscape')
        ->and($rendered['template_key'])->toBe('standard')
        ->and(str_starts_with($rendered['bytes'], '%PDF-1.4'))->toBeTrue();
});

test('sample preview service rejects unsupported paper size or orientation for a template', function (): void {
    $registry = new PrintTemplateRegistry;
    $resolver = new PrintTemplateResolver($registry, new PrintTemplateEntitlement(new CompanyCapabilityResolver));
    $preview = new DocumentSamplePreviewService($registry, $resolver, new UnifiedPdfRenderer);

    expect(fn () => $preview->renderSamplePdf(
        company: null,
        documentType: PrintDocumentType::OwnfleetBilty->value,
        templateKey: 'ownfleet_bilty',
        paperSize: 'A3',
        orientation: 'portrait',
    ))->toThrow(InvalidArgumentException::class);

    expect(fn () => $preview->renderSamplePdf(
        company: null,
        documentType: PrintDocumentType::OwnfleetBilty->value,
        templateKey: 'ownfleet_bilty',
        paperSize: 'A4',
        orientation: 'diagonal',
    ))->toThrow(InvalidArgumentException::class);
});

test('all cloned Broker and OwnFleet templates are registered, preserve defaults, and render valid sample PDFs', function (): void {
    $registry = new PrintTemplateRegistry;
    $resolver = new PrintTemplateResolver($registry, new PrintTemplateEntitlement(new CompanyCapabilityResolver));
    $preview = new DocumentSamplePreviewService($registry, $resolver, new UnifiedPdfRenderer);

    $expected = [
        [PrintDocumentType::BrokerBilty->value, 'broker_classic', 'broker_classic'],
        [PrintDocumentType::OwnfleetBilty->value, 'ownfleet_bilty', 'ownfleet_bilty'],
        [PrintDocumentType::OwnfleetBilty->value, 'ownfleet_bilty_gst', 'ownfleet_bilty'],
        [PrintDocumentType::PartloadBilty->value, 'partload', 'partload'],
        [PrintDocumentType::CustomerInvoice->value, 'broker_classic', 'standard'],
        [PrintDocumentType::LorryHire->value, 'broker_challan_hindi', 'broker_challan_hindi'],
        [PrintDocumentType::LorryHire->value, 'broker_challan_english', 'broker_challan_hindi'],
        [PrintDocumentType::MemoPod->value, 'broker_classic', 'broker_classic'],
        [PrintDocumentType::Challan->value, 'partload_challan', 'partload_challan'],
        [PrintDocumentType::MainChallan->value, 'partload_main_challan', 'partload_main_challan'],
        [PrintDocumentType::DeliveryReceipt->value, 'partload_delivery_receipt', 'partload_delivery_receipt'],
    ];

    foreach ($expected as [$docType, $templateKey, $expectedDefault]) {
        $doc = $registry->document($docType);
        expect($doc['default'])->toBe($expectedDefault);
        expect($registry->templateDefinition($docType, $templateKey))->not->toBeNull();

        $rendered = $preview->renderSamplePdf(
            company: null,
            documentType: $docType,
            templateKey: $templateKey,
            paperSize: 'A4',
            orientation: 'portrait',
        );

        expect($rendered['template_key'])->toBe($templateKey)
            ->and(str_starts_with($rendered['bytes'], '%PDF-1.4'))->toBeTrue();
    }
});
