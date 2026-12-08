<?php

namespace App\Support\Audit;

use App\Models\BrokerInvoice;
use App\Models\LorryHire;
use App\Models\LorryReceipt;
use App\Models\TransporterVoucher;
use App\Support\Export\SpreadsheetFormulaSanitizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Chunked CSV / SpreadsheetML export for authorized audit queries.
 */
final class AuditExportService
{
    public function __construct(
        private readonly SensitiveFieldFilter $sensitiveFieldFilter = new SensitiveFieldFilter,
        private readonly AuditChangeDiff $changeDiff = new AuditChangeDiff,
        private readonly AuditPresentationService $presentation = new AuditPresentationService,
    ) {}

    /**
     * @param  Builder<AuditEntry>  $query
     */
    public function stream(Builder $query, string $format = 'csv', string $basename = 'audit-export'): StreamedResponse
    {
        $format = strtolower($format) === 'excel' ? 'excel' : 'csv';
        $filename = $basename.($format === 'excel' ? '.xls' : '.csv');

        return $format === 'excel'
            ? $this->streamExcel($query, $filename)
            : $this->streamCsv($query, $filename);
    }

    /**
     * @param  Builder<AuditEntry>  $query
     */
    private function streamCsv(Builder $query, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($query): void {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                return;
            }

            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, array_map(
                static fn (string $label): string => SpreadsheetFormulaSanitizer::neutralize($label, preserveNumeric: false),
                $this->headers(),
            ));

            $query->clone()->orderBy('id')->chunkById(200, function ($entries) use ($handle): void {
                /** @var Collection<int, AuditEntry> $entries */
                $context = $this->presentation->loadContext(array_values($entries->all()));
                foreach ($entries as $entry) {
                    fputcsv($handle, $this->sanitizeRow($this->row($entry, $context)));
                }
            });

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @param  Builder<AuditEntry>  $query
     */
    private function streamExcel(Builder $query, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($query): void {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                return;
            }

            fwrite($handle, '<?xml version="1.0" encoding="UTF-8"?>'."\n");
            fwrite($handle, '<?mso-application progid="Excel.Sheet"?>'."\n");
            fwrite($handle, '<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet" xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet">');
            fwrite($handle, '<Worksheet ss:Name="Audit"><Table>');
            $this->writeXmlRow($handle, array_map(fn (string $h): string => $this->xmlStringCell($h), $this->headers()));

            $query->clone()->orderBy('id')->chunkById(200, function ($entries) use ($handle): void {
                /** @var Collection<int, AuditEntry> $entries */
                $context = $this->presentation->loadContext(array_values($entries->all()));
                foreach ($entries as $entry) {
                    $cells = [];
                    foreach ($this->row($entry, $context) as $value) {
                        $cells[] = $this->xmlStringCell(
                            SpreadsheetFormulaSanitizer::neutralize($value, preserveNumeric: false)
                        );
                    }
                    $this->writeXmlRow($handle, $cells);
                }
            });

            fwrite($handle, '</Table></Worksheet></Workbook>');
            fclose($handle);
        }, $filename, [
            'Content-Type' => 'application/vnd.ms-excel; charset=UTF-8',
        ]);
    }

    /**
     * @return list<string>
     */
    private function headers(): array
    {
        return [
            'UUID',
            'Created At',
            'Company',
            'Branch',
            'Module',
            'Submodule',
            'Record Number',
            'Subject Type',
            'Subject ID',
            'Action',
            'Actor Type',
            'Actor',
            'Actor Role',
            'Changed Fields',
            'Changed Field Count',
            'Remark',
            'Cancellation Reason',
            'Correlation ID',
            'Is Internal',
            'Owner ID',
        ];
    }

    /**
     * @param  array{
     *     lrs: array<string, LorryReceipt>,
     *     hires: array<string, LorryHire>,
     *     vouchers: array<string, TransporterVoucher>,
     *     invoices: array<string, BrokerInvoice>,
     *     companies: array<string, string>,
     *     branches: array<string, string>
     * }  $context
     * @return list<string>
     */
    private function row(AuditEntry $entry, array $context): array
    {
        $before = $this->sensitiveFieldFilter->filter(is_array($entry->before) ? $entry->before : null);
        $after = $this->sensitiveFieldFilter->filter(is_array($entry->after) ? $entry->after : null);
        $diff = $this->changeDiff->diff($before, $after);
        $presented = $this->presentation->presentListRow($entry, $context);

        return [
            (string) $entry->uuid,
            $entry->created_at->toIso8601String(),
            (string) ($presented['company']['name'] ?? ''),
            (string) ($presented['branch']['name'] ?? ''),
            (string) ($entry->module ?? ''),
            (string) ($entry->submodule ?? ''),
            (string) ($entry->record_number ?? ''),
            (string) class_basename($entry->subject_type),
            (string) $entry->subject_id,
            (string) $entry->action,
            (string) $entry->actor_type,
            (string) ($entry->actor_label ?? $entry->actor_id ?? ''),
            (string) ($entry->actor_role_snapshot ?? ''),
            implode('|', $diff['changed_fields']),
            (string) $diff['changed_field_count'],
            (string) ($entry->remark ?? ''),
            (string) ($entry->cancellation_reason ?? ''),
            (string) ($entry->correlation_id ?? ''),
            $entry->is_internal ? '1' : '0',
            (string) ($entry->owner_id ?? ''),
        ];
    }

    /**
     * @param  list<string>  $row
     * @return list<string>
     */
    private function sanitizeRow(array $row): array
    {
        return array_map(
            static fn (string $value): string => SpreadsheetFormulaSanitizer::neutralize($value, preserveNumeric: false),
            $row,
        );
    }

    /**
     * @param  resource  $handle
     * @param  list<string>  $cells
     */
    private function writeXmlRow($handle, array $cells): void
    {
        fwrite($handle, '<Row>');
        foreach ($cells as $cell) {
            fwrite($handle, $cell);
        }
        fwrite($handle, '</Row>');
    }

    private function xmlStringCell(string $value): string
    {
        $safe = htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        return '<Cell><Data ss:Type="String">'.$safe.'</Data></Cell>';
    }
}
