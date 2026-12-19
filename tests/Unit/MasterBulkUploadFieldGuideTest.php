<?php

declare(strict_types=1);

use App\Domains\Master\Station\StationBulkUploadService;
use App\Domains\Master\Station\StationService;
use App\Domains\Master\Vehicle\VehicleBulkUploadService;
use App\Domains\Master\Vehicle\VehicleService;
use App\Support\Import\CsvBulkUploadProcessor;
use App\Support\Import\SimpleXlsxTemplate;
use App\Support\Import\XlsxSheetReader;
use ReflectionMethod;

test('station bulk upload field guide matches template headers', function (): void {
    $guide = (new StationBulkUploadService(
        new CsvBulkUploadProcessor(new XlsxSheetReader),
        new StationService,
    ))->fieldGuide();
    $labels = [
        ...array_column($guide['required_fields'], 'label'),
        ...array_column($guide['optional_fields'], 'label'),
    ];

    expect($labels)->toBe(StationBulkUploadService::TEMPLATE_HEADERS)
        ->and($guide['required_fields'][1]['format'])->toContain('Excel dropdown of existing states')
        ->and($guide['required_fields'][2]['format'])->toContain('missing cities are created automatically');
});

test('truck bulk upload field guide covers template headers', function (): void {
    $guide = (new VehicleBulkUploadService(
        new CsvBulkUploadProcessor(new XlsxSheetReader),
        new VehicleService,
    ))->fieldGuide();
    $labels = [
        ...array_column($guide['required_fields'], 'label'),
        ...array_column($guide['role_mandatory_fields'], 'label'),
        ...array_column($guide['optional_fields'], 'label'),
    ];

    foreach (VehicleBulkUploadService::TEMPLATE_HEADERS as $header) {
        expect($labels)->toContain($header);
    }

    expect($guide['required_fields'][1]['format'])->toContain('Excel dropdown')
        ->and($guide['optional_fields'][1]['format'])->toContain('Excel dropdown of existing Drivers');

    $method = new ReflectionMethod(VehicleBulkUploadService::class, 'conditionalRules');
    $rules = $method->invoke(new VehicleBulkUploadService(
        new CsvBulkUploadProcessor(new XlsxSheetReader),
        new VehicleService,
    ));
    $tyreRules = array_values(array_filter(
        $rules,
        fn (array $rule): bool => $rule['header'] === 'Tyre Layout',
    ));

    expect($tyreRules)->toHaveCount(1)
        ->and($tyreRules[0]['required'])->toBeTrue()
        ->and($tyreRules[0]['formula'])->toContain('D2=""');
});

test('truck template keeps manufacture year as integer and registration date as date', function (): void {
    $bytes = (new SimpleXlsxTemplate)->build(
        dataSheetName: 'Trucks',
        headers: VehicleBulkUploadService::TEMPLATE_HEADERS,
        requiredHeaders: ['Truck Number', 'Ownership'],
        instructions: ['Truck instructions'],
        columnFormats: [
            'Registration Date' => 'date',
            'Manufacture Year' => 'integer',
        ],
    );

    $tmp = tempnam(sys_get_temp_dir(), 'tyf');
    expect($tmp)->not->toBeFalse();
    $path = $tmp.'.xlsx';
    file_put_contents($path, $bytes);

    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();
    $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
    $styles = (string) $zip->getFromName('xl/styles.xml');
    $zip->close();

    $parsed = (new XlsxSheetReader)->read($path);
    @unlink($path);
    @unlink($tmp);

    expect($styles)->toContain('numFmtId="1"')
        ->and($styles)->toContain('formatCode="yyyy-mm-dd"')
        ->and($sheet)->toContain('min="11" max="11" width="22" customWidth="1" style="3"')
        ->and($sheet)->toContain('min="7" max="7" width="22" customWidth="1" style="4"')
        ->and($sheet)->toContain('r="K2" s="3"')
        ->and($sheet)->toContain('r="G2" s="4"')
        ->and($parsed)->not->toBeNull()
        ->and($parsed['headers'])->toBe(VehicleBulkUploadService::TEMPLATE_HEADERS);
});

test('manufacture year recovers excel date serials and full dates', function (): void {
    $method = new ReflectionMethod(VehicleBulkUploadService::class, 'normalizeManufactureYear');
    $service = new VehicleBulkUploadService(
        new CsvBulkUploadProcessor(new XlsxSheetReader),
        new VehicleService,
    );

    expect($method->invoke($service, '2025', 2026))->toBe('2025')
        ->and($method->invoke($service, '1905-07-17', 2026))->toBe('2025')
        ->and($method->invoke($service, '17-07-1905', 2026))->toBe('2025')
        ->and($method->invoke($service, '2025-05-08', 2026))->toBe('2025')
        ->and($method->invoke($service, '1905', 2026))->toBeNull();
});

test('truck bulk upload template is readable as xlsx', function (): void {
    $bytes = (new SimpleXlsxTemplate)->build(
        dataSheetName: 'Trucks',
        headers: VehicleBulkUploadService::TEMPLATE_HEADERS,
        requiredHeaders: ['Truck Number', 'Ownership'],
        instructions: ['Truck instructions'],
    );
    $tmp = tempnam(sys_get_temp_dir(), 'txr');
    expect($tmp)->not->toBeFalse();
    $path = $tmp.'.xlsx';
    file_put_contents($path, $bytes);

    $sheet = (new XlsxSheetReader)->read($path);
    @unlink($path);
    @unlink($tmp);

    expect($sheet)->not->toBeNull()
        ->and($sheet['headers'])->toBe(VehicleBulkUploadService::TEMPLATE_HEADERS);
});

test('station and truck templates include excel dropdown validations', function (): void {
    $stationBytes = (new SimpleXlsxTemplate)->build(
        dataSheetName: 'Stations',
        headers: StationBulkUploadService::TEMPLATE_HEADERS,
        requiredHeaders: ['Station Name', 'State', 'City'],
        instructions: ['Station instructions'],
        dropdowns: [
            ['header' => 'State', 'values' => ['Maharashtra', 'Gujarat']],
            ['header' => 'Default Transporter', 'values' => ['Alpha Transport', 'Beta Transport']],
        ],
    );
    $truckBytes = (new SimpleXlsxTemplate)->build(
        dataSheetName: 'Trucks',
        headers: VehicleBulkUploadService::TEMPLATE_HEADERS,
        requiredHeaders: ['Truck Number', 'Ownership'],
        instructions: ['Truck instructions'],
        dropdowns: [
            ['header' => 'Ownership', 'values' => ['Own', 'Market']],
            ['header' => 'Truck Type', 'values' => ['Open Body', 'Container']],
            ['header' => 'Tyre Layout', 'values' => ['6 Tyre', '10 Tyre']],
            ['header' => 'Driver', 'values' => ['Ravi Driver', 'Sita Driver']],
        ],
    );

    $stationXml = unzipTemplateParts($stationBytes);
    $truckXml = unzipTemplateParts($truckBytes);

    expect($stationXml['sheet1'])->toContain('dataValidations')
        ->and($stationXml['sheet1'])->toContain('Lists!$A$1:$A$2')
        ->and($stationXml['sheet1'])->toContain('Lists!$B$1:$B$2')
        ->and($stationXml['sheet1'])->toContain('B2:B201')
        ->and($stationXml['sheet1'])->toContain('D2:D201')
        ->and($stationXml['sheet3'])->toContain('Maharashtra')
        ->and($stationXml['sheet3'])->toContain('Alpha Transport')
        ->and($stationXml['workbook'])->toContain('Lists')
        ->and($truckXml['sheet1'])->toContain('dataValidations')
        ->and($truckXml['sheet1'])->toContain('Lists!$A$1:$A$2')
        ->and($truckXml['sheet1'])->toContain('Lists!$B$1:$B$2')
        ->and($truckXml['sheet1'])->toContain('Lists!$C$1:$C$2')
        ->and($truckXml['sheet1'])->toContain('Lists!$D$1:$D$2')
        ->and($truckXml['sheet1'])->toContain('B2:B201')
        ->and($truckXml['sheet1'])->toContain('C2:C201')
        ->and($truckXml['sheet1'])->toContain('D2:D201')
        ->and($truckXml['sheet1'])->toContain('F2:F201')
        ->and($truckXml['sheet3'])->toContain('Own')
        ->and($truckXml['sheet3'])->toContain('Market')
        ->and($truckXml['sheet3'])->toContain('Open Body')
        ->and($truckXml['sheet3'])->toContain('10 Tyre')
        ->and($truckXml['sheet3'])->toContain('Ravi Driver');

    $tmp = tempnam(sys_get_temp_dir(), 'tdr');
    expect($tmp)->not->toBeFalse();
    $path = $tmp.'.xlsx';
    file_put_contents($path, $truckBytes);
    $sheet = (new XlsxSheetReader)->read($path);
    @unlink($path);
    @unlink($tmp);

    expect($sheet)->not->toBeNull()
        ->and($sheet['headers'])->toBe(VehicleBulkUploadService::TEMPLATE_HEADERS);
});

/**
 * @return array{workbook: string, sheet1: string, sheet3: string}
 */
function unzipTemplateParts(string $bytes): array
{
    $tmp = tempnam(sys_get_temp_dir(), 'tzp');
    expect($tmp)->not->toBeFalse();
    $path = $tmp.'.xlsx';
    file_put_contents($path, $bytes);

    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();
    $parts = [
        'workbook' => (string) $zip->getFromName('xl/workbook.xml'),
        'sheet1' => (string) $zip->getFromName('xl/worksheets/sheet1.xml'),
        'sheet3' => (string) $zip->getFromName('xl/worksheets/sheet3.xml'),
    ];
    $zip->close();
    @unlink($path);
    @unlink($tmp);

    return $parts;
}
