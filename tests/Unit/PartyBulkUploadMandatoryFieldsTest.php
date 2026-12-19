<?php

declare(strict_types=1);

use App\Domains\Master\Party\PartyBulkUploadMandatoryFields;
use App\Domains\Master\Party\PartyBulkUploadXlsxTemplate;

/**
 * @return array<string, string>
 */
function partyBulkHelperCellsForRow(int $row = 2): array
{
    $cells = [];
    foreach (PartyBulkUploadMandatoryFields::excelHelperKeys() as $index => $key) {
        $cells[$key] = '$A'.($index + 1).$row;
    }

    return $cells;
}

test('common mandatory labels match party master always-required name field', function (): void {
    expect(PartyBulkUploadMandatoryFields::commonLabels())
        ->toBe(['Party Name']);
});

test('state and city are required only for customer family and payee roles', function (): void {
    expect(PartyBulkUploadMandatoryFields::stateCityRequired(['customer']))->toBeTrue()
        ->and(PartyBulkUploadMandatoryFields::stateCityRequired(['consignee']))->toBeTrue()
        ->and(PartyBulkUploadMandatoryFields::stateCityRequired(['transporter']))->toBeTrue()
        ->and(PartyBulkUploadMandatoryFields::stateCityRequired(['truck_owner']))->toBeTrue()
        ->and(PartyBulkUploadMandatoryFields::stateCityRequired(['driver']))->toBeFalse()
        ->and(PartyBulkUploadMandatoryFields::stateCityRequired(['general_vendor']))->toBeFalse()
        ->and(PartyBulkUploadMandatoryFields::stateCityRequired(['pump_vendor']))->toBeFalse()
        ->and(PartyBulkUploadMandatoryFields::stateCityRequired(['driver', 'customer']))->toBeTrue();
});

test('role-specific mandatory labels follow party master form rules for mixed sheet rows', function (): void {
    expect(PartyBulkUploadMandatoryFields::labelsForRoles(['transporter']))
        ->toBe(['PAN Number', 'PAN Active', 'Declaration Given', 'Mobile'])
        ->and(PartyBulkUploadMandatoryFields::labelsForRoles(['driver']))
        ->toBe(['Driver Type', 'Mobile'])
        ->and(PartyBulkUploadMandatoryFields::driverLicenseRequired(['driver'], 'permanent'))->toBeTrue()
        ->and(PartyBulkUploadMandatoryFields::driverLicenseRequired(['driver'], 'temporary'))->toBeFalse()
        ->and(PartyBulkUploadMandatoryFields::driverLicenseRequired(['driver'], 'market'))->toBeFalse()
        ->and(PartyBulkUploadMandatoryFields::labelsForRoles(['customer']))
        ->toBe(['Mobile'])
        ->and(PartyBulkUploadMandatoryFields::labelsForRoles(['pump_vendor']))
        ->toBe(['Mobile', 'Contact Person']);
});

test('tds adjustment remark is required when a transporter row fills tds percentage', function (): void {
    expect(PartyBulkUploadMandatoryFields::transporterTdsRemarkRequired(['transporter'], '5'))->toBeTrue()
        ->and(PartyBulkUploadMandatoryFields::transporterTdsRemarkRequired(['truck_owner'], '1.5'))->toBeTrue()
        ->and(PartyBulkUploadMandatoryFields::transporterTdsRemarkRequired(['transporter'], ''))->toBeFalse()
        ->and(PartyBulkUploadMandatoryFields::transporterTdsRemarkRequired(['customer'], '5'))->toBeFalse();
});

test('excel columns follow form visibility for each role family', function (): void {
    $transporterHeaders = PartyBulkUploadMandatoryFields::headersForSelectedRoles([
        'transporter',
    ]);
    expect($transporterHeaders)
        ->toContain('PAN Number')
        ->toContain('PAN Active')
        ->toContain('Declaration Given')
        ->toContain('Goods Vehicles Count')
        ->toContain('TDS Percentage')
        ->toContain('TDS Adjustment Remark')
        ->toContain('Bank Name')
        ->toContain('Account Number')
        ->toContain('IFSC Code')
        ->toContain('Contact Person')
        ->not->toContain('License Number')
        ->not->toContain('Bilty Charge')
        ->not->toContain('Handling Charge');

    $customerHeaders = PartyBulkUploadMandatoryFields::headersForSelectedRoles([
        'customer',
        'consignee',
    ]);
    expect($customerHeaders)
        ->toContain('Contact Person')
        ->toContain('GST Number')
        ->toContain('GST Applicable')
        ->toContain('Bilty Charge')
        ->toContain('Surcharge')
        ->toContain('Handling Charge')
        ->not->toContain('Bank Name')
        ->not->toContain('License Number')
        ->not->toContain('Driver Type')
        ->not->toContain('PAN Active')
        ->not->toContain('TDS Adjustment Remark');

    $driverHeaders = PartyBulkUploadMandatoryFields::headersForSelectedRoles(['driver']);
    expect($driverHeaders)
        ->toContain('Driver Type')
        ->toContain('License Number')
        ->toContain('License Expiry')
        ->toContain('Joining Date')
        ->toContain('Aadhaar')
        ->toContain('Driver PAN')
        ->toContain('Emergency Contact Name')
        ->toContain('Emergency Contact Mobile')
        ->toContain('Monthly Payment Base')
        ->toContain('Bank Name')
        ->not->toContain('PAN Active')
        ->not->toContain('GST Number')
        ->not->toContain('TDS Percentage');

    $vendorHeaders = PartyBulkUploadMandatoryFields::headersForSelectedRoles(['general_vendor']);
    expect($vendorHeaders)
        ->toContain('Contact Person')
        ->toContain('Bank Name')
        ->toContain('GST Number')
        ->not->toContain('License Number')
        ->not->toContain('Bilty Charge');
});

test('excel highlight formulas use short helper refs and require tds remark when tds is filled', function (): void {
    $helperCells = partyBulkHelperCellsForRow();
    $rules = PartyBulkUploadMandatoryFields::excelHighlightFormulas($helperCells);

    expect($rules['Party Name']['pink'])->toBe($helperCells['anyRole'])
        ->and($rules['Mobile']['pink'])->toBe($helperCells['anyRole'])
        ->and($rules['State']['pink'])->toBe($helperCells['stateCityRequired'])
        ->and($rules['GST Number']['blue'])->toBe($helperCells['gstShown'])
        ->and($rules['Handling Charge']['blue'])->toBe($helperCells['customer'])
        ->and($rules['PAN Active']['pink'])->toBe($helperCells['transporter'])
        ->and($rules['PAN Active']['blue'])->toBeNull()
        ->and($rules['Driver Type']['pink'])->toBe($helperCells['driver'])
        ->and($rules['License Number']['pink'])->toBe($helperCells['permanentDriver'])
        ->and($rules['Joining Date']['blue'])->toBe($helperCells['permanentDriver'])
        ->and($rules['Aadhaar']['blue'])->toBe($helperCells['permanentDriver'])
        ->and($rules['Emergency Contact Mobile']['blue'])->toBe($helperCells['permanentDriver'])
        ->and($rules['Monthly Payment Base']['blue'])->toBe($helperCells['permanentDriver'])
        ->and($rules['Bank Name']['blue'])->toBe($helperCells['bankShown'])
        ->and($rules['TDS Percentage']['blue'])->toBe($helperCells['transporter'])
        ->and($rules['TDS Adjustment Remark']['pink'])->toBe($helperCells['tdsRemarkRequired'])
        ->and($rules['TDS Adjustment Remark']['blue'])->toBe(
            'AND('.$helperCells['transporter'].',NOT('.$helperCells['tdsRemarkRequired'].'))',
        );

    foreach ($rules as $pair) {
        foreach (['pink', 'blue'] as $kind) {
            if (is_string($pair[$kind])) {
                expect(strlen($pair[$kind]))->toBeLessThanOrEqual(255);
            }
        }
    }
});

test('helper formulas search roles and flag tds remark when percentage is filled', function (): void {
    $helperCols = [];
    foreach (PartyBulkUploadMandatoryFields::excelHelperKeys() as $index => $key) {
        $helperCols[$key] = chr(65 + $index);
    }

    $formulas = PartyBulkUploadMandatoryFields::excelHelperFormulas(
        2,
        'C',
        $helperCols,
        'N',
        'O',
    );

    expect($formulas['transporter'])->toContain('SEARCH("transporter",$C2)')
        ->and($formulas['anyRole'])->toContain('$C2')
        ->and($formulas['anyRole'])->not->toContain('$W$1')
        ->and($formulas['tdsRemarkRequired'])->toContain('$'.$helperCols['transporter'].'2')
        ->and($formulas['tdsRemarkRequired'])->toContain('LEN(TRIM($N2))>0')
        ->and($formulas['permanentDriver'])->toContain('$'.$helperCols['driver'].'2')
        ->and($formulas['permanentDriver'])->toContain('SEARCH("temporary",$O2)');
});

test('xlsx template roles dropdown lists only the selected ui roles', function (): void {
    $bytes = (new PartyBulkUploadXlsxTemplate)->build(
        ['customer', 'transporter', 'driver'],
        ['Maharashtra', 'Gujarat'],
    );
    expect($bytes)->toStartWith('PK');

    $tmp = tempnam(sys_get_temp_dir(), 'pbr');
    expect($tmp)->not->toBeFalse();
    $xlsx = $tmp.'.xlsx';
    file_put_contents($xlsx, $bytes);

    $zip = new ZipArchive;
    expect($zip->open($xlsx))->toBeTrue();
    $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
    $lists = (string) $zip->getFromName('xl/worksheets/sheet3.xml');
    $workbook = (string) $zip->getFromName('xl/workbook.xml');
    $zip->close();
    @unlink($xlsx);
    @unlink($tmp);

    expect($sheet)->toContain('dataValidations')
        ->and($sheet)->toContain('Lists!$A$1:$A$3')
        ->and($sheet)->toContain('Lists!$B$1:$B$2')
        ->and($sheet)->toContain('Lists!$C$1:$C$2')
        ->and($lists)->toContain('Customer')
        ->and($lists)->toContain('Transporter')
        ->and($lists)->toContain('Driver')
        ->and($lists)->not->toContain('Truck Owner')
        ->and($lists)->toContain('Maharashtra')
        ->and($lists)->toContain('permanent')
        ->and($lists)->toContain('temporary')
        ->and($workbook)->toContain('Lists');
});

test('xlsx template roles dropdown expands with every selected ui role', function (): void {
    $roles = [
        'customer',
        'consignor',
        'consignee',
        'transporter',
        'truck_owner',
        'driver',
    ];
    $bytes = (new PartyBulkUploadXlsxTemplate)->build($roles, ['Maharashtra']);
    expect($bytes)->toStartWith('PK');

    $tmp = tempnam(sys_get_temp_dir(), 'pbr6');
    expect($tmp)->not->toBeFalse();
    $xlsx = $tmp.'.xlsx';
    file_put_contents($xlsx, $bytes);

    $zip = new ZipArchive;
    expect($zip->open($xlsx))->toBeTrue();
    $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
    $lists = (string) $zip->getFromName('xl/worksheets/sheet3.xml');
    $zip->close();
    @unlink($xlsx);
    @unlink($tmp);

    expect($sheet)->toContain('Lists!$A$1:$A$6')
        ->and($lists)->toContain('Customer')
        ->and($lists)->toContain('Consignor')
        ->and($lists)->toContain('Consignee')
        ->and($lists)->toContain('Transporter')
        ->and($lists)->toContain('Truck Owner')
        ->and($lists)->toContain('Driver')
        ->and($lists)->not->toContain('Pump Vendor');
});

test('xlsx template for driver includes permanent driver form columns', function (): void {
    $bytes = (new PartyBulkUploadXlsxTemplate)->build(['driver']);
    expect($bytes)->toStartWith('PK');

    $tmp = tempnam(sys_get_temp_dir(), 'pbd');
    expect($tmp)->not->toBeFalse();
    $xlsx = $tmp.'.xlsx';
    file_put_contents($xlsx, $bytes);

    $zip = new ZipArchive;
    expect($zip->open($xlsx))->toBeTrue();
    $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
    $lists = (string) $zip->getFromName('xl/worksheets/sheet3.xml');
    $zip->close();
    @unlink($xlsx);
    @unlink($tmp);

    expect($sheet)
        ->toContain('Driver Type')
        ->toContain('Joining Date')
        ->toContain('Aadhaar')
        ->toContain('Driver PAN')
        ->toContain('Emergency Contact Name')
        ->toContain('Emergency Contact Mobile')
        ->toContain('Monthly Payment Base')
        ->toContain('License Number')
        ->toContain('Bank Name')
        ->toContain('Lists!$C$1:$C$2')
        ->not->toContain('PAN Active')
        ->not->toContain('GST Number')
        ->and($lists)->toContain('permanent')
        ->and($lists)->toContain('temporary');
});

test('xlsx template without driver omits the driver type dropdown', function (): void {
    $bytes = (new PartyBulkUploadXlsxTemplate)->build(['customer'], ['Maharashtra']);
    expect($bytes)->toStartWith('PK');

    $tmp = tempnam(sys_get_temp_dir(), 'pbc');
    expect($tmp)->not->toBeFalse();
    $xlsx = $tmp.'.xlsx';
    file_put_contents($xlsx, $bytes);

    $zip = new ZipArchive;
    expect($zip->open($xlsx))->toBeTrue();
    $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
    $lists = (string) $zip->getFromName('xl/worksheets/sheet3.xml');
    $zip->close();
    @unlink($xlsx);
    @unlink($tmp);

    expect($sheet)
        ->not->toContain('Driver Type')
        ->not->toContain('Lists!$C$1:$C$2')
        ->and($lists)->not->toContain('permanent')
        ->and($lists)->not->toContain('temporary');
});

test('xlsx template for transporter includes bank columns, tds remark, and short cf', function (): void {
    $bytes = (new PartyBulkUploadXlsxTemplate)->build(['transporter']);
    expect($bytes)->toStartWith('PK');

    $tmp = tempnam(sys_get_temp_dir(), 'pbx');
    expect($tmp)->not->toBeFalse();
    $xlsx = $tmp.'.xlsx';
    file_put_contents($xlsx, $bytes);

    $zip = new ZipArchive;
    expect($zip->open($xlsx))->toBeTrue();
    $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
    $styles = (string) $zip->getFromName('xl/styles.xml');
    $zip->close();
    @unlink($xlsx);
    @unlink($tmp);

    expect($sheet)
        ->toContain('Bank Name')
        ->toContain('Account Holder Name')
        ->toContain('Account Number')
        ->toContain('IFSC Code')
        ->toContain('Beneficiary ID')
        ->toContain('Goods Vehicles Count')
        ->toContain('TDS Adjustment Remark')
        ->not->toContain('License Number')
        ->not->toContain('Handling Charge')
        ->toContain('SEARCH(&quot;transporter&quot;')
        ->toContain('r="A1" t="inlineStr" s="1"')
        ->not->toContain('s="2"')
        ->and($styles)->toContain('FFFFC7CE')
        ->and($styles)->toContain('FFE0F2FE');

    preg_match_all('/<formula>(.*?)<\/formula>/', $sheet, $matches);
    expect($matches[1])->not->toBeEmpty();
    foreach ($matches[1] as $formula) {
        expect(strlen(html_entity_decode($formula, ENT_XML1 | ENT_QUOTES, 'UTF-8')))
            ->toBeLessThanOrEqual(255);
    }
});
