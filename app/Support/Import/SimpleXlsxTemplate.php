<?php

declare(strict_types=1);

namespace App\Support\Import;

use ZipArchive;

/**
 * Builds an .xlsx template (data sheet, optional instructions, optional hidden Lists) without a spreadsheet package.
 */
final class SimpleXlsxTemplate
{
    private const int DATA_END_ROW = 201;

    /**
     * @param  list<string>  $headers
     * @param  list<string>  $requiredHeaders
     * @param  list<string>  $instructions
     * @param  list<array{header: string, formula: string, required: bool}>  $conditionalRules
     * @param  list<array{header: string, values: list<string>}>  $dropdowns
     * @param  array<string, 'integer'|'date'>  $columnFormats
     */
    public function build(
        string $dataSheetName,
        array $headers,
        array $requiredHeaders,
        array $instructions,
        array $conditionalRules = [],
        array $dropdowns = [],
        array $columnFormats = [],
        bool $withInstructions = true,
    ): string {
        $tmp = tempnam(sys_get_temp_dir(), 'bulk-xlsx-');
        if ($tmp === false) {
            throw new \RuntimeException('Could not create temporary file for Excel template.');
        }

        $xlsxPath = $tmp.'.xlsx';
        @unlink($tmp);

        $zip = new ZipArchive;
        if ($zip->open($xlsxPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Could not create Excel template archive.');
        }

        $listColumns = $this->normalizedDropdowns($headers, $dropdowns);
        $hasLists = $listColumns !== [];

        $zip->addFromString('[Content_Types].xml', $this->contentTypes($withInstructions, $hasLists));
        $zip->addFromString('_rels/.rels', $this->rootRels());
        $zip->addFromString('xl/workbook.xml', $this->workbook($dataSheetName, $withInstructions, $hasLists));
        $zip->addFromString('xl/_rels/workbook.xml.rels', $this->workbookRels($withInstructions, $hasLists));
        $zip->addFromString('xl/styles.xml', $this->styles());
        $zip->addFromString(
            'xl/worksheets/sheet1.xml',
            $this->dataSheet($headers, $requiredHeaders, $conditionalRules, $listColumns, $columnFormats),
        );
        if ($withInstructions) {
            $zip->addFromString('xl/worksheets/sheet2.xml', $this->instructionsSheet($instructions));
        }
        if ($hasLists) {
            $listsSheet = $withInstructions ? 'xl/worksheets/sheet3.xml' : 'xl/worksheets/sheet2.xml';
            $zip->addFromString($listsSheet, $this->listsSheet($listColumns));
        }
        $zip->close();

        $bytes = file_get_contents($xlsxPath);
        @unlink($xlsxPath);

        if (! is_string($bytes) || $bytes === '') {
            throw new \RuntimeException('Excel template generation produced an empty file.');
        }

        return $bytes;
    }

    private function contentTypes(bool $withInstructions, bool $hasLists): string
    {
        $extra = '';
        if ($withInstructions) {
            $extra .= "\n  <Override PartName=\"/xl/worksheets/sheet2.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>";
        }
        if ($hasLists) {
            $sheet = $withInstructions ? 'sheet3' : 'sheet2';
            $extra .= "\n  <Override PartName=\"/xl/worksheets/{$sheet}.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>";
        }

        return <<<XML
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
  <Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>
  <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>{$extra}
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

    private function workbook(string $dataSheetName, bool $withInstructions, bool $hasLists): string
    {
        $name = $this->xml($dataSheetName);
        $sheets = "    <sheet name=\"{$name}\" sheetId=\"1\" r:id=\"rId1\"/>";
        if ($withInstructions) {
            $sheets .= "\n    <sheet name=\"Instructions\" sheetId=\"2\" r:id=\"rId2\"/>";
        }
        if ($hasLists) {
            $sheetId = $withInstructions ? 3 : 2;
            $relId = $withInstructions ? 'rId4' : 'rId3';
            $sheets .= "\n    <sheet name=\"Lists\" sheetId=\"{$sheetId}\" r:id=\"{$relId}\" state=\"hidden\"/>";
        }

        return <<<XML
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
  <sheets>
{$sheets}
  </sheets>
  <calcPr fullCalcOnLoad="1"/>
</workbook>
XML;
    }

    private function workbookRels(bool $withInstructions, bool $hasLists): string
    {
        $rels = '  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>';
        if ($withInstructions) {
            $rels .= "\n  <Relationship Id=\"rId2\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet\" Target=\"worksheets/sheet2.xml\"/>";
            $rels .= "\n  <Relationship Id=\"rId3\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles\" Target=\"styles.xml\"/>";
            if ($hasLists) {
                $rels .= "\n  <Relationship Id=\"rId4\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet\" Target=\"worksheets/sheet3.xml\"/>";
            }
        } else {
            $rels .= "\n  <Relationship Id=\"rId2\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles\" Target=\"styles.xml\"/>";
            if ($hasLists) {
                $rels .= "\n  <Relationship Id=\"rId3\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet\" Target=\"worksheets/sheet2.xml\"/>";
            }
        }

        return <<<XML
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
{$rels}
</Relationships>
XML;
    }

    private function styles(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <numFmts count="1">
    <numFmt numFmtId="164" formatCode="yyyy-mm-dd"/>
  </numFmts>
  <fonts count="3">
    <font><sz val="11"/><color theme="1"/><name val="Calibri"/></font>
    <font><b/><sz val="11"/><color rgb="FF9C0006"/><name val="Calibri"/></font>
    <font><b/><sz val="11"/><color rgb="FF075985"/><name val="Calibri"/></font>
  </fonts>
  <fills count="4">
    <fill><patternFill patternType="none"/></fill>
    <fill><patternFill patternType="gray125"/></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFFFC7CE"/><bgColor rgb="FFFFC7CE"/></patternFill></fill>
    <fill><patternFill patternType="solid"><fgColor rgb="FFE0F2FE"/><bgColor rgb="FFE0F2FE"/></patternFill></fill>
  </fills>
  <borders count="1">
    <border><left/><right/><top/><bottom/><diagonal/></border>
  </borders>
  <cellStyleXfs count="1">
    <xf numFmtId="0" fontId="0" fillId="0" borderId="0"/>
  </cellStyleXfs>
  <cellXfs count="5">
    <xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>
    <xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>
    <xf numFmtId="0" fontId="2" fillId="3" borderId="0" xfId="0" applyFont="1" applyFill="1"/>
    <xf numFmtId="1" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>
    <xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>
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
     * @param  list<string>  $requiredHeaders
     * @param  list<array{header: string, formula: string, required: bool}>  $conditionalRules
     * @param  list<array{header: string, column: string, values: list<string>}>  $listColumns
     * @param  array<string, 'integer'|'date'>  $columnFormats
     */
    private function dataSheet(
        array $headers,
        array $requiredHeaders,
        array $conditionalRules,
        array $listColumns,
        array $columnFormats,
    ): string {
        $required = array_fill_keys($requiredHeaders, true);
        $rowsXml = '<row r="1">';
        foreach ($headers as $index => $header) {
            $col = $this->colLetter($index + 1);
            $style = isset($required[$header]) ? '1' : '2';
            $rowsXml .= '<c r="'.$col.'1" t="inlineStr" s="'.$style.'"><is><t>'.$this->xml($header).'</t></is></c>';
        }
        $rowsXml .= '</row>';
        $rowsXml .= $this->formattedEmptyRows($headers, $columnFormats);

        $headerIndex = [];
        foreach ($headers as $i => $header) {
            $headerIndex[$header] = $i + 1;
        }

        $cf = '';
        $priority = 1;
        foreach ($conditionalRules as $rule) {
            if (! isset($headerIndex[$rule['header']])) {
                continue;
            }
            $col = $this->colLetter($headerIndex[$rule['header']]);
            $range = $col.'2:'.$col.self::DATA_END_ROW;
            $dxfId = $rule['required'] ? 0 : 1;
            $cf .= '<conditionalFormatting sqref="'.$this->xml($range).'">'
                .'<cfRule type="expression" dxfId="'.$dxfId.'" priority="'.$priority++.'">'
                .'<formula>'.$this->xml($rule['formula']).'</formula>'
                .'</cfRule>'
                .'</conditionalFormatting>';
        }

        $validations = $this->dataValidations($headerIndex, $listColumns);
        $colsXml = $this->columnDefinitions($headers, $columnFormats);

        return <<<XML
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
  <sheetViews>
    <sheetView workbookViewId="0">
      <pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>
    </sheetView>
  </sheetViews>
  <cols>
    {$colsXml}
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
     * @param  list<string>  $headers
     * @param  array<string, 'integer'|'date'>  $columnFormats
     */
    private function columnDefinitions(array $headers, array $columnFormats): string
    {
        $colsXml = '';
        foreach ($headers as $index => $header) {
            $column = $index + 1;
            $style = $this->columnFormatStyle($columnFormats[$header] ?? null);
            $styleAttr = $style !== null ? ' style="'.$style.'"' : '';
            $colsXml .= '<col min="'.$column.'" max="'.$column.'" width="22" customWidth="1"'.$styleAttr.'/>';
        }

        return $colsXml;
    }

    /**
     * Empty styled cells keep Excel from inheriting Date format onto year columns.
     *
     * @param  list<string>  $headers
     * @param  array<string, 'integer'|'date'>  $columnFormats
     */
    private function formattedEmptyRows(array $headers, array $columnFormats): string
    {
        $styledColumns = [];
        foreach ($headers as $index => $header) {
            $style = $this->columnFormatStyle($columnFormats[$header] ?? null);
            if ($style !== null) {
                $styledColumns[$index + 1] = $style;
            }
        }
        if ($styledColumns === []) {
            return '';
        }

        $rowsXml = '';
        for ($row = 2; $row <= self::DATA_END_ROW; $row++) {
            $rowsXml .= '<row r="'.$row.'">';
            foreach ($styledColumns as $column => $style) {
                $rowsXml .= '<c r="'.$this->colLetter($column).$row.'" s="'.$style.'"/>';
            }
            $rowsXml .= '</row>';
        }

        return $rowsXml;
    }

    private function columnFormatStyle(?string $format): ?string
    {
        return match ($format) {
            'integer' => '3',
            'date' => '4',
            default => null,
        };
    }

    /**
     * @param  array<string, int>  $headerIndex
     * @param  list<array{header: string, column: string, values: list<string>}>  $listColumns
     */
    private function dataValidations(array $headerIndex, array $listColumns): string
    {
        if ($listColumns === []) {
            return '';
        }

        $rules = '';
        $count = 0;
        foreach ($listColumns as $list) {
            if (! isset($headerIndex[$list['header']]) || $list['values'] === []) {
                continue;
            }
            $col = $this->colLetter($headerIndex[$list['header']]);
            $range = $col.'2:'.$col.self::DATA_END_ROW;
            $last = count($list['values']);
            $formula = 'Lists!$'.$list['column'].'$1:$'.$list['column'].'$'.$last;
            $rules .= '<dataValidation type="list" allowBlank="1" showErrorMessage="1" errorStyle="warning" sqref="'.$this->xml($range).'">'
                .'<formula1>'.$this->xml($formula).'</formula1>'
                .'</dataValidation>';
            $count++;
        }

        if ($count === 0) {
            return '';
        }

        return '<dataValidations count="'.$count.'">'.$rules.'</dataValidations>';
    }

    /**
     * @param  list<array{header: string, column: string, values: list<string>}>  $listColumns
     */
    private function listsSheet(array $listColumns): string
    {
        $maxRows = 1;
        foreach ($listColumns as $list) {
            $maxRows = max($maxRows, count($list['values']));
        }

        $rowsXml = '';
        for ($row = 1; $row <= $maxRows; $row++) {
            $rowsXml .= '<row r="'.$row.'">';
            foreach ($listColumns as $list) {
                $value = $list['values'][$row - 1] ?? '';
                if ($value === '') {
                    continue;
                }
                $rowsXml .= '<c r="'.$list['column'].$row.'" t="inlineStr"><is><t>'.$this->xml($value).'</t></is></c>';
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

    /**
     * @param  list<string>  $headers
     * @param  list<array{header: string, values: list<string>}>  $dropdowns
     * @return list<array{header: string, column: string, values: list<string>}>
     */
    private function normalizedDropdowns(array $headers, array $dropdowns): array
    {
        $headerSet = array_fill_keys($headers, true);
        $normalized = [];
        $columnIndex = 1;
        foreach ($dropdowns as $dropdown) {
            $header = $dropdown['header'];
            if (! isset($headerSet[$header])) {
                continue;
            }
            $values = [];
            $seen = [];
            foreach ($dropdown['values'] as $value) {
                $trimmed = trim((string) $value);
                if ($trimmed === '') {
                    continue;
                }
                $key = mb_strtolower($trimmed, 'UTF-8');
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $values[] = $trimmed;
            }
            if ($values === []) {
                continue;
            }
            $normalized[] = [
                'header' => $header,
                'column' => $this->colLetter($columnIndex),
                'values' => $values,
            ];
            $columnIndex++;
        }

        return $normalized;
    }

    /**
     * @param  list<string>  $lines
     */
    private function instructionsSheet(array $lines): string
    {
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
