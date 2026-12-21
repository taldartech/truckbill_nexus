<?php

declare(strict_types=1);

use App\Domains\Master\Party\PartyBulkUploadMandatoryFields;
use App\Domains\Master\Party\PartyBulkUploadXlsxTemplate;
use App\Domains\Master\Station\StationBulkUploadService;
use App\Support\Import\SimpleXlsxTemplate;
use App\Support\Import\XlsxSheetReader;

/**
 * @param  list<list<string>>  $rows
 */
function writeMinimalPartyXlsx(string $path, array $rows): void
{
    $zip = new ZipArchive;
    expect($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE))->toBeTrue();

    $shared = [];
    $sheetRows = '';
    foreach ($rows as $rowIndex => $row) {
        $r = $rowIndex + 1;
        $sheetRows .= '<row r="'.$r.'">';
        foreach ($row as $colIndex => $value) {
            $col = '';
            $n = $colIndex + 1;
            while ($n > 0) {
                $n--;
                $col = chr(65 + ($n % 26)).$col;
                $n = intdiv($n, 26);
            }
            $shared[] = $value;
            $si = count($shared) - 1;
            $sheetRows .= '<c r="'.$col.$r.'" t="s"><v>'.$si.'</v></c>';
        }
        $sheetRows .= '</row>';
    }

    $sharedXml = '';
    foreach ($shared as $value) {
        $sharedXml .= '<si><t>'.htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</t></si>';
    }

    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/></Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Parties" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
    $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0" encoding="UTF-8"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="'.count($shared).'" uniqueCount="'.count($shared).'">'.$sharedXml.'</sst>');
    $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$sheetRows.'</sheetData></worksheet>');
    $zip->close();
}

test('xlsx reader loads party template headers and ignores helper columns', function (): void {
    $bytes = (new PartyBulkUploadXlsxTemplate)->build(['customer']);
    $tmp = tempnam(sys_get_temp_dir(), 'pxr');
    expect($tmp)->not->toBeFalse();
    $path = $tmp.'.xlsx';
    file_put_contents($path, $bytes);

    $sheet = (new XlsxSheetReader)->read($path);
    @unlink($path);
    @unlink($tmp);

    expect($sheet)->not->toBeNull()
        ->and($sheet['headers'])->toBe(PartyBulkUploadMandatoryFields::headersForSelectedRoles(['customer']))
        ->and($sheet['headers'])->not->toContain('');
});

test('xlsx reader returns shared-string party rows', function (): void {
    $tmp = tempnam(sys_get_temp_dir(), 'pxr');
    expect($tmp)->not->toBeFalse();
    $path = $tmp.'.xlsx';
    writeMinimalPartyXlsx($path, [
        ['Party Name', 'Roles', 'State', 'City', 'Mobile'],
        ['Excel Party', 'customer', 'Rajasthan', 'Udaipur', '9829012345'],
    ]);

    $sheet = (new XlsxSheetReader)->read($path);
    @unlink($path);
    @unlink($tmp);

    expect($sheet)->not->toBeNull()
        ->and($sheet['headers'])->toBe(['Party Name', 'Roles', 'State', 'City', 'Mobile'])
        ->and($sheet['rows'][0])->toBe(['Excel Party', 'customer', 'Rajasthan', 'Udaipur', '9829012345']);
});

test('xlsx reader loads station bulk template headers', function (): void {
    $bytes = (new SimpleXlsxTemplate)->build(
        dataSheetName: 'Stations',
        headers: StationBulkUploadService::TEMPLATE_HEADERS,
        requiredHeaders: ['Station Name', 'State', 'City'],
        instructions: ['Station instructions'],
    );
    $tmp = tempnam(sys_get_temp_dir(), 'sxr');
    expect($tmp)->not->toBeFalse();
    $path = $tmp.'.xlsx';
    file_put_contents($path, $bytes);

    $sheet = (new XlsxSheetReader)->read($path);
    @unlink($path);
    @unlink($tmp);

    expect($sheet)->not->toBeNull()
        ->and($sheet['headers'])->toBe(StationBulkUploadService::TEMPLATE_HEADERS);
});
