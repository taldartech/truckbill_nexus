<?php

declare(strict_types=1);

namespace App\Domains\Master\Party;

use App\Domains\Master\Party\Enums\PartyRoleType;
use ZipArchive;

/**
 * Builds an .xlsx Party bulk-upload template with Excel Conditional Formatting.
 *
 * Columns follow UI-selected roles (e.g. no License Number unless Driver is selected).
 * All headers stay white. When a row has Roles: mandatory data cells → pink;
 * optional data cells → light blue; empty rows stay white.
 *
 * No external spreadsheet package — ZipArchive + OOXML only.
 */
final class PartyBulkUploadXlsxTemplate
{
    /** @deprecated Use PartyBulkUploadMandatoryFields::allHeadersInOrder() */
    public const HEADERS = [
        'Party Name',
        'Short Name',
        'Roles',
        'Contact Person',
        'Address',
        'State',
        'City',
        'Mobile',
        'Email',
        'PAN Number',
        'GST Number',
        'GST Applicable',
        'Driver Type',
        'License Number',
        'License Expiry',
        'Joining Date',
        'Aadhaar',
        'Driver PAN',
        'Emergency Contact Name',
        'Emergency Contact Mobile',
        'Monthly Payment Base',
        'PAN Active',
        'Declaration Given',
        'Goods Vehicles Count',
        'TDS Percentage',
        'TDS Adjustment Remark',
        'Bank Name',
        'Account Holder Name',
        'Account Number',
        'IFSC Code',
        'Bank Short Name',
        'Beneficiary ID',
        'Group',
        'Bilty Charge',
        'Surcharge',
        'Handling Charge',
    ];

    private const int DATA_START_ROW = 2;

    private const int DATA_END_ROW = 201;

    /**
     * @param  list<string>  $defaultRoles  Normalized role values from the UI
     * @param  list<string>  $stateNames  Active State Master names for the State dropdown
     */
    public function build(array $defaultRoles, array $stateNames = []): string
    {
        $roles = array_values(array_unique(array_filter($defaultRoles)));
        if ($roles === []) {
            $roles = [PartyRoleType::Customer->value];
        }
        $defaults = implode(',', $roles);
        $headers = PartyBulkUploadMandatoryFields::headersForSelectedRoles($roles);
        $dropdownRoles = $this->dropdownRoleLabels($roles);
        $states = [];
        foreach ($stateNames as $stateName) {
            $trimmed = trim((string) $stateName);
            if ($trimmed !== '') {
                $states[] = $trimmed;
            }
        }
        $states = array_values(array_unique($states));

        $tmp = tempnam(sys_get_temp_dir(), 'party-bulk-');
        if ($tmp === false) {
            throw new \RuntimeException('Could not create temporary file for Excel template.');
        }

        $xlsxPath = $tmp.'.xlsx';
        @unlink($tmp);

        $zip = new ZipArchive;
        if ($zip->open($xlsxPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Could not create Excel template archive.');
        }

        $zip->addFromString('[Content_Types].xml', $this->contentTypes());
        $zip->addFromString('_rels/.rels', $this->rootRels());
        $zip->addFromString('xl/workbook.xml', $this->workbook());
        $zip->addFromString('xl/_rels/workbook.xml.rels', $this->workbookRels());
        $zip->addFromString('xl/styles.xml', $this->styles());
        $driverTypes = in_array('Driver Type', $headers, true)
            ? ['permanent', 'temporary']
            : [];

        $zip->addFromString('xl/worksheets/sheet1.xml', $this->partiesSheet($headers, $dropdownRoles, $states, $driverTypes));
        $zip->addFromString('xl/worksheets/sheet2.xml', $this->instructionsSheet($headers, $defaults));
        $zip->addFromString('xl/worksheets/sheet3.xml', $this->listsSheet($dropdownRoles, $states, $driverTypes));
        $zip->close();

        $bytes = file_get_contents($xlsxPath);
        @unlink($xlsxPath);

        if (! is_string($bytes) || $bytes === '') {
            throw new \RuntimeException('Excel template generation produced an empty file.');
        }

        return $bytes;
    }

    private function contentTypes(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
  <Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>
  <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
  <Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
  <Override PartName="/xl/worksheets/sheet3.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
</Types>
XML;
    }

    private function rootRels(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>
XML;
    }

    private function workbook(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
  <sheets>
    <sheet name="Parties" sheetId="1" r:id="rId1"/>
    <sheet name="Instructions" sheetId="2" r:id="rId2"/>
    <sheet name="Lists" sheetId="3" r:id="rId4" state="hidden"/>
  </sheets>
  <calcPr fullCalcOnLoad="1"/>
</workbook>
XML;
    }

    private function workbookRels(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
  <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>
  <Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>
  <Relationship Id="rId4" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet3.xml"/>
</Relationships>
XML;
    }

    private function styles(): string
    {
        // fonts 0=normal, 1=bold white header, 2=bold red (common mandatory header)
        // fills 0=none, 1=gray125, 2=pink header
        // dxf 0 = mandatory pink, dxf 1 = optional light blue
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <fonts count="3">
    <font><sz val="11"/><color theme="1"/><name val="Calibri"/></font>
    <font><b/><sz val="11"/><color theme="1"/><name val="Calibri"/></font>
    <font><b/><sz val="11"/><color rgb="FF9C0006"/><name val="Calibri"/></font>
  </fonts>
  <fills count="3">
    <fill><patternFill patternType="none"/></fill>
    <fill><patternFill patternType="gray125"/></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFFFC7CE"/><bgColor rgb="FFFFC7CE"/></patternFill></fill>
  </fills>
  <borders count="1">
    <border><left/><right/><top/><bottom/><diagonal/></border>
  </borders>
  <cellStyleXfs count="1">
    <xf numFmtId="0" fontId="0" fillId="0" borderId="0"/>
  </cellStyleXfs>
  <cellXfs count="3">
    <xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>
    <xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1" applyFill="1"/>
    <xf numFmtId="0" fontId="2" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>
  </cellXfs>
  <dxfs count="2">
    <dxf>
      <font><color rgb="FF9C0006"/></font>
      <fill><patternFill patternType="solid"><fgColor rgb="FFFFC7CE"/><bgColor rgb="FFFFC7CE"/></patternFill></fill>
    </dxf>
    <dxf>
      <font><color rgb="FF075985"/></font>
      <fill><patternFill patternType="solid"><fgColor rgb="FFE0F2FE"/><bgColor rgb="FFE0F2FE"/></patternFill></fill>
    </dxf>
  </dxfs>
</styleSheet>
XML;
    }

    /**
     * @param  list<string>  $headers
     * @param  list<string>  $roles
     * @param  list<string>  $states
     * @param  list<string>  $driverTypes
     */
    private function partiesSheet(array $headers, array $roles, array $states, array $driverTypes): string
    {
        $headerIndex = [];
        foreach ($headers as $i => $header) {
            $headerIndex[$header] = $i + 1;
        }

        $rolesColIndex = $headerIndex['Roles'] ?? 3;
        $rolesCol = $this->colLetter($rolesColIndex);
        $tdsCol = isset($headerIndex['TDS Percentage'])
            ? $this->colLetter($headerIndex['TDS Percentage'])
            : null;
        $driverTypeCol = isset($headerIndex['Driver Type'])
            ? $this->colLetter($headerIndex['Driver Type'])
            : null;

        // Helpers sit after a gap so they never overlap data columns (full mixed sheet is > 26 cols).
        $helperStartIndex = count($headers) + 2;
        $helperKeys = PartyBulkUploadMandatoryFields::excelHelperKeys();
        $helperCols = [];
        foreach ($helperKeys as $offset => $key) {
            $helperCols[$key] = $this->colLetter($helperStartIndex + $offset);
        }
        $lastHelperIndex = $helperStartIndex + count($helperKeys) - 1;

        $rowsXml = '<row r="1">';
        foreach ($headers as $index => $header) {
            $col = $this->colLetter($index + 1);
            // All headers stay bold white — mandatory highlighting is row-wise on data cells only.
            $rowsXml .= '<c r="'.$col.'1" t="inlineStr" s="1"><is><t>'.$this->xml($header).'</t></is></c>';
        }
        $rowsXml .= '</row>';

        for ($r = self::DATA_START_ROW; $r <= self::DATA_END_ROW; $r++) {
            $rowsXml .= '<row r="'.$r.'">';
            $helperFormulas = PartyBulkUploadMandatoryFields::excelHelperFormulas(
                $r,
                $rolesCol,
                $helperCols,
                $tdsCol,
                $driverTypeCol,
            );
            foreach ($helperKeys as $key) {
                $col = $helperCols[$key];
                $rowsXml .= '<c r="'.$col.$r.'"><f>'.$this->xml($helperFormulas[$key]).'</f></c>';
            }
            $rowsXml .= '</row>';
        }

        $start = self::DATA_START_ROW;
        $end = self::DATA_END_ROW;
        $helperCells = [];
        foreach ($helperCols as $key => $col) {
            $helperCells[$key] = '$'.$col.$start;
        }
        $highlight = PartyBulkUploadMandatoryFields::excelHighlightFormulas($helperCells);

        $cf = '';
        $priority = 1;

        // Pink first (higher priority), then blue. Fields that do not apply to the
        // row's role match neither rule and stay white.
        foreach ($headers as $label) {
            $rules = $highlight[$label] ?? null;
            if ($rules === null || ! isset($headerIndex[$label])) {
                continue;
            }
            $col = $this->colLetter($headerIndex[$label]);
            $range = $col.$start.':'.$col.$end;
            if (is_string($rules['pink']) && $rules['pink'] !== '') {
                $cf .= $this->cfRule($range, $rules['pink'], $priority++, 0);
            }
        }
        foreach ($headers as $label) {
            $rules = $highlight[$label] ?? null;
            if ($rules === null || ! isset($headerIndex[$label])) {
                continue;
            }
            $col = $this->colLetter($headerIndex[$label]);
            $range = $col.$start.':'.$col.$end;
            if (is_string($rules['blue']) && $rules['blue'] !== '') {
                $cf .= $this->cfRule($range, $rules['blue'], $priority++, 1);
            }
        }

        $colCount = max(count($headers), 1);
        $validations = $this->dataValidations($headerIndex, $roles, $states, $driverTypes);

        return <<<XML
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
  <sheetViews>
    <sheetView workbookViewId="0">
      <pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>
    </sheetView>
  </sheetViews>
  <cols>
    <col min="1" max="{$colCount}" width="18" customWidth="1"/>
    <col min="{$helperStartIndex}" max="{$lastHelperIndex}" width="12" customWidth="1" hidden="1"/>
  </cols>
  <sheetData>
    {$rowsXml}
  </sheetData>
  {$cf}
  {$validations}
</worksheet>
XML;
    }

    /**
     * @param  array<string, int>  $headerIndex
     * @param  list<string>  $roles
     * @param  list<string>  $states
     * @param  list<string>  $driverTypes
     */
    private function dataValidations(array $headerIndex, array $roles, array $states, array $driverTypes): string
    {
        $rules = '';
        $count = 0;
        $start = self::DATA_START_ROW;
        $end = self::DATA_END_ROW;

        if (isset($headerIndex['Roles']) && $roles !== []) {
            $col = $this->colLetter($headerIndex['Roles']);
            $range = $col.$start.':'.$col.$end;
            $last = count($roles);
            $rules .= $this->listValidation($range, 'A', $last);
            $count++;
        }

        if (isset($headerIndex['State']) && $states !== []) {
            $col = $this->colLetter($headerIndex['State']);
            $range = $col.$start.':'.$col.$end;
            $last = count($states);
            $rules .= $this->listValidation($range, 'B', $last);
            $count++;
        }

        if (isset($headerIndex['Driver Type']) && $driverTypes !== []) {
            $col = $this->colLetter($headerIndex['Driver Type']);
            $range = $col.$start.':'.$col.$end;
            $last = count($driverTypes);
            $rules .= $this->listValidation($range, 'C', $last);
            $count++;
        }

        if ($count === 0) {
            return '';
        }

        return '<dataValidations count="'.$count.'">'.$rules.'</dataValidations>';
    }

    private function listValidation(string $range, string $listColumn, int $lastRow): string
    {
        return '<dataValidation type="list" allowBlank="1" showErrorMessage="1" errorStyle="warning" sqref="'.$this->xml($range).'">'
            .'<formula1>Lists!$'.$listColumn.'$1:$'.$listColumn.'$'.$lastRow.'</formula1>'
            .'</dataValidation>';
    }

    /**
     * @param  list<string>  $roles
     * @return list<string>
     */
    private function dropdownRoleLabels(array $roles): array
    {
        $labels = [];
        foreach ($roles as $role) {
            $type = PartyRoleType::tryFrom($role);
            $label = match ($type) {
                PartyRoleType::Customer => 'Customer',
                PartyRoleType::Consignor => 'Consignor',
                PartyRoleType::Consignee => 'Consignee',
                PartyRoleType::Transporter => 'Transporter',
                PartyRoleType::TruckOwner => 'Truck Owner',
                PartyRoleType::Driver => 'Driver',
                PartyRoleType::GeneralVendor => 'General Vendor',
                PartyRoleType::PumpVendor => 'Pump Vendor',
                null => $role,
            };
            if ($label !== '') {
                $labels[] = $label;
            }
        }

        return $labels;
    }

    /**
     * @param  list<string>  $roles
     * @param  list<string>  $states
     * @param  list<string>  $driverTypes
     */
    private function listsSheet(array $roles, array $states, array $driverTypes): string
    {
        $maxRows = max(count($roles), count($states), count($driverTypes), 1);
        $rowsXml = '';
        for ($row = 1; $row <= $maxRows; $row++) {
            $rowsXml .= '<row r="'.$row.'">';
            $role = $roles[$row - 1] ?? '';
            if ($role !== '') {
                $rowsXml .= '<c r="A'.$row.'" t="inlineStr"><is><t>'.$this->xml($role).'</t></is></c>';
            }
            $state = $states[$row - 1] ?? '';
            if ($state !== '') {
                $rowsXml .= '<c r="B'.$row.'" t="inlineStr"><is><t>'.$this->xml($state).'</t></is></c>';
            }
            $driverType = $driverTypes[$row - 1] ?? '';
            if ($driverType !== '') {
                $rowsXml .= '<c r="C'.$row.'" t="inlineStr"><is><t>'.$this->xml($driverType).'</t></is></c>';
            }
            $rowsXml .= '</row>';
        }

        return <<<XML
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <sheetData>
    {$rowsXml}
  </sheetData>
</worksheet>
XML;
    }

    private function cfRule(string $sqref, string $formula, int $priority, int $dxfId): string
    {
        return '<conditionalFormatting sqref="'.$this->xml($sqref).'">'
            .'<cfRule type="expression" dxfId="'.$dxfId.'" priority="'.$priority.'">'
            .'<formula>'.$this->xml($formula).'</formula>'
            .'</cfRule>'
            .'</conditionalFormatting>';
    }

    /**
     * @param  list<string>  $headers
     */
    private function instructionsSheet(array $headers, string $defaultRoles): string
    {
        $lines = [
            'Party Master Bulk Upload — Instructions',
            '',
            '1. Columns in this file match the roles selected in TruckBill: '.implode(', ', $headers),
            '2. All column headers stay white.',
            '3. Leave Roles blank and the row stays white. Type a role in Roles on a row to colour only that row:',
            '   - Mandatory cells for that role turn light pink',
            '   - Optional cells for that role turn light blue',
            '   - Fields that do not apply to that role stay white',
            '4. Columns follow the Party form: transporter/driver/vendor include Bank details; customer includes default charges.',
            '5. Spell roles exactly (transporter not transpoter). Blank Roles on upload uses UI defaults: '.$defaultRoles,
            '6. Transporter / Truck Owner: TDS Percentage is optional. If TDS Percentage is filled, TDS Adjustment Remark is required.',
            '7. Driver: Driver Type is required (permanent or temporary; market = temporary). License Number is required for Permanent. Joining Date, Aadhaar, Driver PAN, Emergency Contact Name/Mobile and Monthly Payment Base apply to Permanent drivers.',
            '8. State and City are required for Customer / Consignor / Consignee / Transporter / Truck Owner. They are optional for Driver, General Vendor and Pump Vendor.',
            '9. Upload this .xlsx file in TruckBill, or Save As CSV (UTF-8) and upload the CSV.',
        ];

        $rowsXml = '';
        foreach ($lines as $i => $line) {
            $r = $i + 1;
            $rowsXml .= '<row r="'.$r.'"><c r="A'.$r.'" t="inlineStr"><is><t>'.$this->xml($line).'</t></is></c></row>';
        }

        return <<<XML
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <cols><col min="1" max="1" width="110" customWidth="1"/></cols>
  <sheetData>
    {$rowsXml}
  </sheetData>
</worksheet>
XML;
    }

    private function colLetter(int $index1Based): string
    {
        $index = $index1Based;
        $letter = '';
        while ($index > 0) {
            $index--;
            $letter = chr(65 + ($index % 26)).$letter;
            $index = intdiv($index, 26);
        }

        return $letter;
    }

    private function xml(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
