<?php

declare(strict_types=1);

use App\Domains\Print\Enums\PrintDocumentType;
use App\Domains\Print\Stationery\StationeryDataOnlyPdfRenderer;
use App\Domains\Print\Stationery\StationeryFieldRegistry;
use App\Domains\Print\Stationery\StationeryLayoutService;
use App\Domains\Print\Stationery\StationeryLayoutValidator;
use App\Domains\Print\Stationery\StationeryPartloadBiltyValueMapper;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;

beforeEach(function (): void {
    $basePath = dirname(__DIR__, 3);
    $app = new Application($basePath);
    Container::setInstance($app);
});

test('stationery field registry exposes partload bilty keys in kg groups', function (): void {
    $registry = new StationeryFieldRegistry;
    $fields = $registry->fieldsFor(PrintDocumentType::PartloadBilty->value);

    expect($fields)->toHaveKey('gr_number')
        ->and($fields)->toHaveKey('hsn_code')
        ->and($fields)->toHaveKey('gst_payable_by_declaration')
        ->and($fields)->toHaveKey('actual_weight_kg')
        ->and($fields['actual_weight_kg']['unit'] ?? null)->toBe('kg')
        ->and($fields['total_charged_weight_kg']['unit'] ?? null)->toBe('kg')
        ->and($registry->isAllowed(PrintDocumentType::PartloadBilty->value, 'unknown_column'))->toBeFalse();
});

test('data-only pdf renderer emits pdf with configured page size and no stationery branding', function (): void {
    $basePath = dirname(__DIR__, 3);
    $service = new StationeryLayoutService;
    $layout = $service->samplePartloadBiltyLayoutJson();
    $sample = (new StationeryPartloadBiltyValueMapper)->sample();
    $renderer = new StationeryDataOnlyPdfRenderer(
        $basePath.'/resources/fonts/FreeSans.ttf',
        $basePath.'/resources/fonts/FreeSansBold.ttf',
    );

    $result = $renderer->render(
        $layout,
        $sample['values'],
        $sample['goods_rows'],
        $sample['charge_rows'],
        ['offset_x_mm' => 0.5, 'offset_y_mm' => -0.25, 'scale_x' => 1, 'scale_y' => 1],
        includeCalibrationMarks: true,
    );

    expect($result['pdf'])->toStartWith('%PDF-')
        ->and($result['pdf'])->not->toContain('Tirupati')
        ->and($result['pdf'])->not->toContain('Road Lines')
        ->and($result['pdf'])->not->toContain('AT OWNER')
        ->and(strlen($result['pdf']))->toBeGreaterThan(1000)
        ->and($result['warnings'])->toBeArray();

    expect($result['pdf'])->toMatch('/MediaBox\s*\[\s*0\s+0\s+595\.?\d*\s+419\.?\d*\s*\]/');
});

test('layout validator preserves simple print_offset for alignment adjustments', function (): void {
    $service = new StationeryLayoutService;
    $layout = $service->samplePartloadBiltyLayoutJson();
    $layout['print_offset'] = [
        'offset_x_mm' => 1.5,
        'offset_y_mm' => -2.25,
    ];

    $normalized = (new StationeryLayoutValidator)->validate(
        PrintDocumentType::PartloadBilty->value,
        $layout,
    );

    expect($normalized['print_offset']['offset_x_mm'])->toBe(1.5)
        ->and($normalized['print_offset']['offset_y_mm'])->toBe(-2.25);
});
