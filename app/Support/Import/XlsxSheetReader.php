<?php

declare(strict_types=1);

namespace App\Support\Import;

use SimpleXMLElement;
use ZipArchive;

/**
 * Reads the first data worksheet from an .xlsx file using ZipArchive + OOXML.
 * No spreadsheet package is required.
 */
final class XlsxSheetReader
{
    private const int MAX_ROWS = 5000;

    private const int MAX_COLS = 80;

    /**
     * @return array{headers: list<string>, rows: list<list<string>>}|null
     */
    public function read(string $path): ?array
    {
        $grid = $this->grid($path);
        if ($grid === null || $grid === []) {
            return null;
        }

        $headers = $this->trimTrailingEmpty($grid[0]);
        if ($headers === []) {
            return null;
        }

        $columnCount = count($headers);
        $rows = [];
        $lastRow = count($grid);
        for ($rowNumber = 1; $rowNumber < $lastRow; $rowNumber++) {
            $row = $grid[$rowNumber] ?? [];
            $normalized = [];
            for ($col = 0; $col < $columnCount; $col++) {
                $normalized[] = $row[$col] ?? '';
            }
            $rows[] = $normalized;
        }

        return [
            'headers' => $headers,
            'rows' => $rows,
        ];
    }

    /**
     * Full worksheet grid, including title rows above the header.
     *
     * @return list<list<string>>|null
     */
    public function grid(string $path, ?int $maxRows = self::MAX_ROWS): ?array
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            return null;
        }

        try {
            $sheetPath = $this->dataSheetPath($zip);
            if ($sheetPath === null) {
                return null;
            }

            $sheetXml = $this->zipXml($zip, $sheetPath);
            if ($sheetXml === null) {
                return null;
            }

            $sharedStrings = $this->sharedStrings($zip);
            $dateStyleIndexes = $this->dateStyleIndexes($zip);
            $grid = $this->sheetGrid($sheetXml, $sharedStrings, $dateStyleIndexes, $maxRows);
        } finally {
            $zip->close();
        }

        if ($grid === []) {
            return null;
        }

        $lastRow = max(array_keys($grid));
        if ($maxRows !== null) {
            $lastRow = min($lastRow, $maxRows);
        }
        $rows = [];
        for ($rowNumber = 1; $rowNumber <= $lastRow; $rowNumber++) {
            $rows[] = $grid[$rowNumber] ?? [];
        }

        return $rows;
    }

    private function dataSheetPath(ZipArchive $zip): ?string
    {
        $workbook = $this->zipXml($zip, 'xl/workbook.xml');
        $rels = $this->zipXml($zip, 'xl/_rels/workbook.xml.rels');
        if ($workbook === null || $rels === null) {
            return $zip->locateName('xl/worksheets/sheet1.xml') !== false
                ? 'xl/worksheets/sheet1.xml'
                : null;
        }

        $relTargets = [];
        foreach ($rels->Relationship as $relationship) {
            $id = (string) $relationship['Id'];
            $target = str_replace('\\', '/', (string) $relationship['Target']);
            if ($id === '' || $target === '' || str_contains($target, '..')) {
                continue;
            }
            $relTargets[$id] = str_starts_with($target, '/')
                ? ltrim($target, '/')
                : 'xl/'.ltrim($target, '/');
        }

        $firstPath = null;
        foreach ($workbook->sheets->sheet as $sheet) {
            $name = trim((string) $sheet['name']);
            $relId = (string) ($sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id']
                ?? $sheet['id']
                ?? '');
            $path = $relTargets[$relId] ?? null;
            if ($path === null) {
                continue;
            }
            $firstPath ??= $path;
            if (in_array(strtolower($name), ['parties', 'stations', 'trucks', 'vehicles'], true)) {
                return $path;
            }
        }

        return $firstPath;
    }

    /**
     * @return list<string>
     */
    private function sharedStrings(ZipArchive $zip): array
    {
        $xml = $this->zipXml($zip, 'xl/sharedStrings.xml');
        if ($xml === null) {
            return [];
        }

        $strings = [];
        foreach ($xml->si as $item) {
            $strings[] = $this->richText($item);
        }

        return $strings;
    }

    /**
     * @return array<int, true>
     */
    private function dateStyleIndexes(ZipArchive $zip): array
    {
        $xml = $this->zipXml($zip, 'xl/styles.xml');
        if ($xml === null) {
            return [];
        }

        $customDateFormats = [];
        if (isset($xml->numFmts->numFmt)) {
            foreach ($xml->numFmts->numFmt as $numFmt) {
                $id = (int) $numFmt['numFmtId'];
                $code = strtolower((string) $numFmt['formatCode']);
                if ($this->formatLooksLikeDate($code)) {
                    $customDateFormats[$id] = true;
                }
            }
        }

        $indexes = [];
        if (! isset($xml->cellXfs->xf)) {
            return [];
        }

        $index = 0;
        foreach ($xml->cellXfs->xf as $xf) {
            $numFmtId = (int) ($xf['numFmtId'] ?? 0);
            if ($this->isBuiltInDateFormat($numFmtId) || isset($customDateFormats[$numFmtId])) {
                $indexes[$index] = true;
            }
            $index++;
        }

        return $indexes;
    }

    /**
     * @param  list<string>  $sharedStrings
     * @param  array<int, true>  $dateStyleIndexes
     * @return array<int, list<string>>
     */
    private function sheetGrid(SimpleXMLElement $sheetXml, array $sharedStrings, array $dateStyleIndexes, ?int $maxRows): array
    {
        $grid = [];
        if (! isset($sheetXml->sheetData->row)) {
            return [];
        }

        foreach ($sheetXml->sheetData->row as $row) {
            $rowNumber = (int) ($row['r'] ?? 0);
            if ($rowNumber < 1 || ($maxRows !== null && $rowNumber > $maxRows)) {
                continue;
            }

            $cells = [];
            foreach ($row->c as $cell) {
                $ref = strtoupper((string) $cell['r']);
                $col = $this->columnIndex($ref);
                if ($col < 1 || $col > self::MAX_COLS) {
                    continue;
                }
                $cells[$col - 1] = $this->cellValue($cell, $sharedStrings, $dateStyleIndexes);
            }

            if ($cells === []) {
                $grid[$rowNumber] = [];

                continue;
            }

            $width = max(array_keys($cells)) + 1;
            $normalized = [];
            for ($i = 0; $i < $width; $i++) {
                $normalized[] = $cells[$i] ?? '';
            }
            $grid[$rowNumber] = $normalized;
        }

        return $grid;
    }

    /**
     * @param  list<string>  $sharedStrings
     * @param  array<int, true>  $dateStyleIndexes
     */
    private function cellValue(SimpleXMLElement $cell, array $sharedStrings, array $dateStyleIndexes): string
    {
        $type = (string) ($cell['t'] ?? '');
        if ($type === 's') {
            $index = (int) ($cell->v ?? -1);

            return trim($sharedStrings[$index] ?? '');
        }
        if ($type === 'inlineStr') {
            return trim($this->richText($cell->is ?? $cell));
        }
        if ($type === 'b') {
            return ((string) ($cell->v ?? '0')) === '1' ? '1' : '0';
        }
        if ($type === 'str' || $type === 'e') {
            return trim((string) ($cell->v ?? ''));
        }

        $raw = trim((string) ($cell->v ?? ''));
        if ($raw === '') {
            return '';
        }

        $styleIndex = isset($cell['s']) ? (int) $cell['s'] : null;
        if ($styleIndex !== null && isset($dateStyleIndexes[$styleIndex]) && is_numeric($raw)) {
            return $this->excelSerialToDate((float) $raw);
        }

        return $this->normalizeNumericString($raw);
    }

    private function richText(SimpleXMLElement $node): string
    {
        if (isset($node->t)) {
            return (string) $node->t;
        }

        $text = '';
        foreach ($node->r as $run) {
            $text .= (string) ($run->t ?? '');
        }

        return $text;
    }

    private function normalizeNumericString(string $raw): string
    {
        if (! is_numeric($raw)) {
            return $raw;
        }

        if (preg_match('/[eE]/', $raw) === 1) {
            $raw = rtrim(rtrim(sprintf('%.10F', (float) $raw), '0'), '.');
        }

        if (preg_match('/^-?\d+\.0+$/', $raw) === 1) {
            return (string) (int) $raw;
        }

        return $raw;
    }

    private function excelSerialToDate(float $serial): string
    {
        $days = (int) floor($serial);
        $unix = ($days - 25569) * 86400;
        $fraction = $serial - $days;
        if ($fraction > 0.0000001) {
            $seconds = (int) round($fraction * 86400);

            return gmdate('Y-m-d H:i:s', $unix + $seconds);
        }

        return gmdate('Y-m-d', $unix);
    }

    private function isBuiltInDateFormat(int $numFmtId): bool
    {
        return ($numFmtId >= 14 && $numFmtId <= 22) || ($numFmtId >= 45 && $numFmtId <= 47);
    }

    private function formatLooksLikeDate(string $formatCode): bool
    {
        $stripped = preg_replace('/"[^"]*"/', '', $formatCode) ?? $formatCode;

        return preg_match('/[dy]/', $stripped) === 1
            || (str_contains($stripped, 'm') && str_contains($stripped, 'd'));
    }

    private function columnIndex(string $cellRef): int
    {
        if (preg_match('/^([A-Z]+)/', $cellRef, $matches) !== 1) {
            return 0;
        }

        $index = 0;
        foreach (str_split($matches[1]) as $letter) {
            $index = ($index * 26) + (ord($letter) - 64);
        }

        return $index;
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private function trimTrailingEmpty(array $values): array
    {
        while ($values !== [] && trim((string) end($values)) === '') {
            array_pop($values);
        }

        return array_map(fn (string $value): string => trim($value), $values);
    }

    private function zipXml(ZipArchive $zip, string $name): ?SimpleXMLElement
    {
        $stat = $zip->statName($name);
        if (is_array($stat) && $stat['size'] > 15_000_000) {
            return null;
        }

        $contents = $zip->getFromName($name);
        if (! is_string($contents) || $contents === '') {
            return null;
        }

        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($contents, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $xml instanceof SimpleXMLElement ? $xml : null;
    }
}
