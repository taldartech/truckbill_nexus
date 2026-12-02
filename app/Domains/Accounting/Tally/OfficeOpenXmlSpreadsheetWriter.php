<?php

declare(strict_types=1);

namespace App\Domains\Accounting\Tally;

use RuntimeException;
use ZipArchive;

/**
 * Minimal XLSX writer (OOXML) for TallyPrime import files without external spreadsheet packages.
 */
final class OfficeOpenXmlSpreadsheetWriter
{
    /** @var array<int, array{name: string, headers: list<string>, rows: list<list<string|float|int|null>>}> */
    private array $sheets = [];

    /**
     * @param  list<string>  $headers
     * @param  list<list<string|float|int|null>>  $rows
     */
    public function addSheet(string $name, array $headers, array $rows): void
    {
        $this->sheets[] = [
            'name' => $this->sanitizeSheetName($name),
            'headers' => $headers,
            'rows' => $rows,
        ];
    }

    public function toBinary(): string
    {
        if ($this->sheets === []) {
            throw new RuntimeException('Tally export requires at least one worksheet.');
        }

        $tmp = tempnam(sys_get_temp_dir(), 'tbxlsx');
        if ($tmp === false) {
            throw new RuntimeException('Unable to allocate temporary file for Tally export.');
        }

        $zip = new ZipArchive;
        if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Unable to create XLSX archive.');
        }

        $zip->addFromString('[Content_Types].xml', $this->contentTypesXml());
        $zip->addFromString('_rels/.rels', $this->rootRelsXml());
        $zip->addFromString('xl/workbook.xml', $this->workbookXml());
        $zip->addFromString('xl/_rels/workbook.xml.rels', $this->workbookRelsXml());

        foreach ($this->sheets as $index => $sheet) {
            $sheetNumber = $index + 1;
            $zip->addFromString(
                "xl/worksheets/sheet{$sheetNumber}.xml",
                $this->worksheetXml($sheet['headers'], $sheet['rows']),
            );
        }

        $zip->close();

        $binary = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $binary;
    }

    private function sanitizeSheetName(string $name): string
    {
        $clean = preg_replace('/[\[\]\:\*\?\/\\\\]/', ' ', $name) ?? $name;
        $clean = trim($clean);

        return mb_substr($clean !== '' ? $clean : 'Sheet1', 0, 31);
    }

    private function contentTypesXml(): string
    {
        $sheetOverrides = '';
        foreach ($this->sheets as $index => $sheet) {
            $partName = '/xl/worksheets/sheet'.($index + 1).'.xml';
            $sheetOverrides .= '<Override PartName="'.$partName.'" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .$sheetOverrides
            .'</Types>';
    }

    private function rootRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>';
    }

    private function workbookXml(): string
    {
        $sheetsXml = '';
        foreach ($this->sheets as $index => $sheet) {
            $sheetId = $index + 1;
            $escapedName = htmlspecialchars($sheet['name'], ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $sheetsXml .= '<sheet name="'.$escapedName.'" sheetId="'.$sheetId.'" r:id="rId'.$sheetId.'"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets>'.$sheetsXml.'</sheets>'
            .'</workbook>';
    }

    private function workbookRelsXml(): string
    {
        $rels = '';
        foreach ($this->sheets as $index => $sheet) {
            $sheetNumber = $index + 1;
            $rels .= '<Relationship Id="rId'.$sheetNumber.'" '
                .'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" '
                .'Target="worksheets/sheet'.$sheetNumber.'.xml"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .$rels
            .'</Relationships>';
    }

    /**
     * @param  list<string>  $headers
     * @param  list<list<string|float|int|null>>  $rows
     */
    private function worksheetXml(array $headers, array $rows): string
    {
        $allRows = array_merge([$headers], $rows);
        $rowsXml = '';

        foreach ($allRows as $rowIndex => $row) {
            $rowNumber = $rowIndex + 1;
            $cellsXml = '';
            foreach ($row as $colIndex => $value) {
                $colLetter = $this->columnLetter($colIndex + 1);
                $cellRef = $colLetter.$rowNumber;
                $cellsXml .= $this->cellXml($cellRef, $value);
            }
            $rowsXml .= '<row r="'.$rowNumber.'">'.$cellsXml.'</row>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<sheetData>'.$rowsXml.'</sheetData>'
            .'</worksheet>';
    }

    private function cellXml(string $cellRef, string|float|int|null $value): string
    {
        if ($value === null || $value === '') {
            return '<c r="'.$cellRef.'"/>';
        }

        if (is_int($value) || is_float($value)) {
            return '<c r="'.$cellRef.'"><v>'.(string) $value.'</v></c>';
        }

        $text = TallySpreadsheetSanitizer::cellString((string) $value);
        $escaped = htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        return '<c r="'.$cellRef.'" t="inlineStr"><is><t>'.$escaped.'</t></is></c>';
    }

    private function columnLetter(int $column): string
    {
        $letter = '';
        while ($column > 0) {
            $mod = ($column - 1) % 26;
            $letter = chr(65 + $mod).$letter;
            $column = intdiv($column - 1, 26);
        }

        return $letter;
    }
}
