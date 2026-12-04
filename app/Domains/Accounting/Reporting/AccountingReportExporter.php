<?php

declare(strict_types=1);

namespace App\Domains\Accounting\Reporting;

use App\Support\Export\SpreadsheetFormulaSanitizer;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams accounting report exports.
 *
 * Excel is SpreadsheetML (.xls) so numeric amount cells open as numbers in Excel
 * without a spreadsheet package. CSV is UTF-8 with a BOM and unquoted numeric
 * cells. PDF is print-ready HTML (Content-Disposition inline, .html) for the
 * browser print-to-PDF flow used by subscription invoices.
 *
 * Binary DomPDF (or another PDF engine) packaging is deferred pending package approval.
 */
final class AccountingReportExporter
{
    /**
     * @param  array{
     *     title: string,
     *     company: string,
     *     period: string,
     *     columns: list<array{key: string, label: string, numeric: bool}>,
     *     rows: list<array<string, string>>,
     *     totals: list<array{label: string, values: array<string, string>}>
     * }  $payload
     */
    public function download(array $payload, string $format, string $reportKey): StreamedResponse|Response
    {
        $basename = str_replace('_', '-', $reportKey);

        return match ($format) {
            'excel' => $this->excel($payload, $basename.'.xls'),
            'csv' => $this->csv($payload, $basename.'.csv'),
            'pdf' => $this->printHtml($payload, $basename.'.html'),
            default => abort(422, 'Unsupported export format.'),
        };
    }

    /**
     * @param  array{
     *     title: string,
     *     company: string,
     *     period: string,
     *     columns: list<array{key: string, label: string, numeric: bool}>,
     *     rows: list<array<string, string>>,
     *     totals: list<array{label: string, values: array<string, string>}>
     * }  $payload
     */
    private function excel(array $payload, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($payload): void {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                return;
            }

            $sheet = $this->worksheetName($payload['title']);
            fwrite($handle, '<?xml version="1.0" encoding="UTF-8"?>'."\n");
            fwrite($handle, '<?mso-application progid="Excel.Sheet"?>'."\n");
            fwrite($handle, '<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet" xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet">');
            fwrite($handle, '<Worksheet ss:Name="'.$this->xml($sheet).'"><Table>');
            $this->writeXmlRow($handle, [$this->stringCell($payload['title'])]);
            $this->writeXmlRow($handle, [$this->stringCell($payload['company'])]);
            $this->writeXmlRow($handle, [$this->stringCell($payload['period'])]);
            $this->writeXmlRow($handle, [$this->stringCell('')]);

            $headings = [];
            foreach ($payload['columns'] as $column) {
                $headings[] = $this->stringCell($column['label']);
            }
            $this->writeXmlRow($handle, $headings);

            foreach ($payload['rows'] as $row) {
                $this->writeXmlRow($handle, $this->dataCells($payload['columns'], $row));
            }

            foreach ($payload['totals'] as $total) {
                $this->writeXmlRow($handle, $this->totalCells($payload['columns'], $total));
            }

            fwrite($handle, '</Table></Worksheet></Workbook>');
            fclose($handle);
        }, $filename, [
            'Content-Type' => 'application/vnd.ms-excel; charset=UTF-8',
        ]);
    }

    /**
     * @param  array{
     *     title: string,
     *     company: string,
     *     period: string,
     *     columns: list<array{key: string, label: string, numeric: bool}>,
     *     rows: list<array<string, string>>,
     *     totals: list<array{label: string, values: array<string, string>}>
     * }  $payload
     */
    private function csv(array $payload, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($payload): void {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                return;
            }

            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, [SpreadsheetFormulaSanitizer::neutralize($payload['title'], preserveNumeric: false)]);
            fputcsv($handle, [SpreadsheetFormulaSanitizer::neutralize($payload['company'], preserveNumeric: false)]);
            fputcsv($handle, [SpreadsheetFormulaSanitizer::neutralize($payload['period'], preserveNumeric: false)]);
            fwrite($handle, "\n");
            fputcsv($handle, array_map(
                static fn (array $column): string => SpreadsheetFormulaSanitizer::neutralize($column['label'], preserveNumeric: false),
                $payload['columns'],
            ));

            foreach ($payload['rows'] as $row) {
                $line = [];
                foreach ($payload['columns'] as $column) {
                    $raw = (string) ($row[$column['key']] ?? '');
                    $line[] = SpreadsheetFormulaSanitizer::neutralize($raw, preserveNumeric: $column['numeric']);
                }
                fputcsv($handle, $line);
            }

            foreach ($payload['totals'] as $total) {
                fputcsv($handle, $this->totalCsvCells($payload['columns'], $total));
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * Print HTML stands in for a PDF download until a binary PDF package is approved.
     *
     * @param  array{
     *     title: string,
     *     company: string,
     *     period: string,
     *     columns: list<array{key: string, label: string, numeric: bool}>,
     *     rows: list<array<string, string>>,
     *     totals: list<array{label: string, values: array<string, string>}>
     * }  $payload
     */
    private function printHtml(array $payload, string $filename): Response
    {
        return response()
            ->view('accounting.exports.report', ['report' => $payload])
            ->header('Content-Type', 'text/html; charset=UTF-8')
            ->header('Content-Disposition', 'inline; filename="'.$filename.'"');
    }

    /**
     * @param  list<array{key: string, label: string, numeric: bool}>  $columns
     * @param  array<string, string>  $row
     * @return list<array{type: string, value: string}>
     */
    private function dataCells(array $columns, array $row): array
    {
        $cells = [];
        foreach ($columns as $column) {
            $value = $row[$column['key']] ?? '';
            $cells[] = $column['numeric'] && is_numeric($value)
                ? $this->numberCell($value)
                : $this->stringCell($value);
        }

        return $cells;
    }

    /**
     * @param  list<array{key: string, label: string, numeric: bool}>  $columns
     * @param  array{label: string, values: array<string, string>}  $total
     * @return list<array{type: string, value: string}>
     */
    private function totalCells(array $columns, array $total): array
    {
        $cells = [];
        foreach ($columns as $index => $column) {
            if ($index === 0 && ! $column['numeric']) {
                $cells[] = $this->stringCell($total['label']);

                continue;
            }

            $value = $total['values'][$column['key']] ?? '';
            if ($value === '') {
                $cells[] = $this->stringCell('');

                continue;
            }

            $cells[] = $column['numeric'] && is_numeric($value)
                ? $this->numberCell($value)
                : $this->stringCell($value);
        }

        return $cells;
    }

    /**
     * @param  list<array{key: string, label: string, numeric: bool}>  $columns
     * @param  array{label: string, values: array<string, string>}  $total
     * @return list<string>
     */
    private function totalCsvCells(array $columns, array $total): array
    {
        $line = [];
        foreach ($columns as $index => $column) {
            if ($index === 0 && ! $column['numeric']) {
                $line[] = SpreadsheetFormulaSanitizer::neutralize($total['label'], preserveNumeric: false);

                continue;
            }

            $raw = (string) ($total['values'][$column['key']] ?? '');
            $line[] = SpreadsheetFormulaSanitizer::neutralize($raw, preserveNumeric: $column['numeric']);
        }

        return $line;
    }

    /**
     * @param  resource  $handle
     * @param  list<array{type: string, value: string}>  $cells
     */
    private function writeXmlRow(mixed $handle, array $cells): void
    {
        fwrite($handle, '<Row>');
        foreach ($cells as $cell) {
            $type = $cell['type'] === 'Number' ? 'Number' : 'String';
            fwrite($handle, '<Cell><Data ss:Type="'.$type.'">'.$this->xml($cell['value']).'</Data></Cell>');
        }
        fwrite($handle, '</Row>');
    }

    /**
     * @return array{type: string, value: string}
     */
    private function stringCell(string $value): array
    {
        return ['type' => 'String', 'value' => SpreadsheetFormulaSanitizer::neutralize($value, preserveNumeric: false)];
    }

    /**
     * @return array{type: string, value: string}
     */
    private function numberCell(string $value): array
    {
        return ['type' => 'Number', 'value' => $value];
    }

    private function worksheetName(string $title): string
    {
        $name = str_replace(['\\', '/', '?', '*', '[', ']', ':'], ' ', $title);
        $name = trim($name);

        if ($name === '') {
            $name = 'Report';
        }

        return mb_substr($name, 0, 31);
    }

    private function xml(string $value): string
    {
        $clean = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', $value) ?? $value;

        return htmlspecialchars($clean, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
