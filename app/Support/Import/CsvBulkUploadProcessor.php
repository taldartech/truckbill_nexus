<?php

declare(strict_types=1);

namespace App\Support\Import;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * CSV / XLSX bulk import processor (no spreadsheet package).
 */
final class CsvBulkUploadProcessor
{
    private const int CHUNK_SIZE = 250;

    private const int MAX_ERRORS = 1000;

    public function __construct(
        private readonly XlsxSheetReader $xlsxReader,
    ) {}

    /**
     * @param  array<string, array{
     *     label: string,
     *     required?: bool,
     *     aliases?: list<string>,
     *     rules?: list<string|ValidationRule>|string,
     *     unique?: bool,
     *     transform?: callable
     * }>  $columnSpecs
     * @return array{
     *     success: bool,
     *     summary: array{total: int, successful: int, failed: int, skipped: int},
     *     errors: list<array{row: int, field: string, value: string, message: string}>,
     *     message: string
     * }
     */
    public function process(
        UploadedFile $file,
        array $columnSpecs,
        callable $saveHandler,
        ?callable $rowValidator = null,
        ?callable $databaseUniqueExists = null,
    ): array {
        $path = $file->getRealPath();
        if ($path === false || ! file_exists($path)) {
            return $this->fileError($file->getClientOriginalName(), 'Uploaded file could not be read or is empty.', 'Failed to read uploaded file.');
        }

        $extension = strtolower($file->getClientOriginalExtension());
        if (! in_array($extension, ['csv', 'txt', 'xlsx'], true)) {
            return $this->fileError(
                $file->getClientOriginalName(),
                'Unsupported file format. Please upload a CSV (.csv) or Excel (.xlsx) file.',
                'Unsupported file format. Please upload a CSV or Excel file.',
            );
        }

        $sheetData = $extension === 'xlsx'
            ? $this->xlsxReader->read($path)
            : $this->readCsv($path);
        if ($sheetData === null || $sheetData['headers'] === []) {
            return $this->fileError(
                '',
                'The uploaded file is empty or does not contain a valid header row.',
                'The uploaded file does not contain valid headers.',
                'Header',
            );
        }

        $rawHeaders = $sheetData['headers'];
        $rows = $sheetData['rows'];
        $headerMap = $this->mapHeaders($rawHeaders, $columnSpecs);

        $missingRequired = [];
        foreach ($columnSpecs as $field => $spec) {
            if (! empty($spec['required']) && ! isset($headerMap[$field])) {
                $missingRequired[] = $spec['label'];
            }
        }

        if ($missingRequired !== []) {
            return [
                'success' => false,
                'summary' => ['total' => 0, 'successful' => 0, 'failed' => 0, 'skipped' => 0],
                'errors' => [
                    [
                        'row' => 1,
                        'field' => 'Header',
                        'value' => implode(', ', $rawHeaders),
                        'message' => 'Missing required column(s): '.implode(', ', $missingRequired).'. Please use the downloaded template.',
                    ],
                ],
                'message' => 'Missing required column(s): '.implode(', ', $missingRequired).'.',
            ];
        }

        $total = 0;
        $successful = 0;
        $failed = 0;
        $skipped = 0;
        $errors = [];
        $errorCount = 0;
        $seenInBatch = [];
        foreach ($columnSpecs as $field => $spec) {
            if (! empty($spec['unique'])) {
                $seenInBatch[$field] = [];
            }
        }

        $currentChunk = [];
        $rowNumber = 1;

        foreach ($rows as $row) {
            $rowNumber++;

            if ($this->isRowEmpty($row)) {
                $skipped++;

                continue;
            }

            $total++;
            $rowErrors = [];
            $rowData = [];
            $rawValues = [];
            $pendingUniques = [];

            foreach ($columnSpecs as $field => $spec) {
                $colIndex = $headerMap[$field] ?? null;
                $rawVal = ($colIndex !== null && isset($row[$colIndex])) ? trim((string) $row[$colIndex]) : '';

                if (isset($spec['transform'])) {
                    $val = ($spec['transform'])($rawVal);
                } else {
                    $val = $rawVal;
                }

                $rowData[$field] = $val;
                $rawValues[$field] = $rawVal;

                if (! empty($spec['rules'])) {
                    $validator = Validator::make(
                        [$field => $val],
                        [$field => $spec['rules']],
                        [],
                        [$field => $spec['label']],
                    );

                    if ($validator->fails()) {
                        foreach ($validator->errors()->all() as $msg) {
                            $rowErrors[] = [
                                'row' => $rowNumber,
                                'field' => $spec['label'],
                                'value' => $rawVal,
                                'message' => $msg,
                            ];
                        }
                    }
                }

                if (! empty($spec['unique']) && $val !== '' && $val !== null) {
                    $normalizedVal = mb_strtolower((string) $val, 'UTF-8');
                    if (isset($seenInBatch[$field][$normalizedVal])) {
                        $prevRow = $seenInBatch[$field][$normalizedVal];
                        $rowErrors[] = [
                            'row' => $rowNumber,
                            'field' => $spec['label'],
                            'value' => $rawVal,
                            'message' => sprintf(
                                'Duplicate %s "%s" in uploaded file (first seen on row %d).',
                                $spec['label'],
                                (string) $val,
                                $prevRow,
                            ),
                        ];
                    } else {
                        $pendingUniques[$field] = $normalizedVal;
                    }
                }
            }

            if ($rowValidator !== null) {
                $customErrors = $rowValidator($rowData, $rowNumber);
                if ($customErrors !== []) {
                    foreach ($customErrors as $err) {
                        $rowErrors[] = $this->normalizeError($err, $rowNumber);
                    }
                }
            }

            if ($databaseUniqueExists !== null) {
                foreach ($columnSpecs as $field => $spec) {
                    if (empty($spec['unique'])) {
                        continue;
                    }
                    $val = trim((string) ($rowData[$field] ?? ''));
                    if ($val === '') {
                        continue;
                    }
                    if ($databaseUniqueExists($field, $val)) {
                        $rowErrors[] = [
                            'row' => $rowNumber,
                            'field' => $spec['label'],
                            'value' => (string) ($rawValues[$field] ?? $val),
                            'message' => sprintf(
                                '%s "%s" already exists in records.',
                                $spec['label'],
                                $val,
                            ),
                        ];
                    }
                }
            }

            if ($rowErrors !== []) {
                $failed++;
                foreach ($rowErrors as $err) {
                    $this->addError($errors, $errorCount, $err);
                }

                continue;
            }

            foreach ($pendingUniques as $field => $normalizedVal) {
                $seenInBatch[$field][$normalizedVal] = $rowNumber;
            }

            $currentChunk[] = [
                'row' => $rowNumber,
                'data' => $rowData,
                'rawValues' => $rawValues,
            ];

            if (count($currentChunk) >= self::CHUNK_SIZE) {
                $this->processChunk(
                    $currentChunk,
                    $saveHandler,
                    $successful,
                    $failed,
                    $errors,
                    $errorCount,
                );
                $currentChunk = [];
            }
        }

        if ($currentChunk !== []) {
            $this->processChunk(
                $currentChunk,
                $saveHandler,
                $successful,
                $failed,
                $errors,
                $errorCount,
            );
        }

        if ($errors !== []) {
            usort($errors, fn (array $a, array $b): int => $a['row'] <=> $b['row']);
        }

        $message = sprintf(
            'Processed %d row%s: %d imported successfully, %d failed, %d empty row%s skipped.',
            $total,
            $total === 1 ? '' : 's',
            $successful,
            $failed,
            $skipped,
            $skipped === 1 ? '' : 's',
        );

        if ($errorCount > count($errors)) {
            $omitted = $errorCount - count($errors);
            $message .= sprintf(
                ' Note: Only the first %d errors are listed (%d additional error%s omitted).',
                count($errors),
                $omitted,
                $omitted === 1 ? '' : 's',
            );
        }

        return [
            'success' => $failed === 0,
            'summary' => [
                'total' => $total,
                'successful' => $successful,
                'failed' => $failed,
                'skipped' => $skipped,
            ],
            'errors' => $errors,
            'message' => $message,
        ];
    }

    /**
     * @param  list<string>  $headers
     */
    public function downloadTemplate(array $headers, string $fileName): StreamedResponse
    {
        return response()->stream(function () use ($headers): void {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                return;
            }

            fprintf($handle, chr(0xEF).chr(0xBB).chr(0xBF));
            fputcsv($handle, $headers);
            fclose($handle);
        }, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$fileName.'"',
            'Pragma' => 'no-cache',
            'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
            'Expires' => '0',
        ]);
    }

    /**
     * @param  list<array{row: int, data: array<string, mixed>, rawValues: array<string, string>}>  $chunk
     * @param  list<array{row: int, field: string, value: string, message: string}>  $errors
     */
    private function processChunk(
        array $chunk,
        callable $saveHandler,
        int &$successful,
        int &$failed,
        array &$errors,
        int &$errorCount,
    ): void {
        if ($chunk === []) {
            return;
        }

        foreach ($chunk as $item) {
            try {
                $saveHandler($item['data'], $item['row']);
                $successful++;
            } catch (UniqueConstraintViolationException) {
                $failed++;
                $this->addError($errors, $errorCount, [
                    'row' => $item['row'],
                    'field' => 'Database',
                    'value' => '',
                    'message' => 'This row conflicts with an existing record.',
                ]);
            } catch (ValidationException $e) {
                $failed++;
                $first = collect($e->errors())->flatten()->first();
                $this->addError($errors, $errorCount, [
                    'row' => $item['row'],
                    'field' => 'Database',
                    'value' => '',
                    'message' => is_string($first) ? $first : 'Validation failed.',
                ]);
            } catch (RuntimeException $e) {
                $failed++;
                $this->addError($errors, $errorCount, [
                    'row' => $item['row'],
                    'field' => 'Database',
                    'value' => '',
                    'message' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * @return array{headers: list<string>, rows: iterable<int, list<string|null>>}|null
     */
    private function readCsv(string $path): ?array
    {
        $delimiter = $this->detectDelimiter($path);
        $handle = fopen($path, 'r');
        if ($handle === false) {
            return null;
        }

        $rawHeaders = fgetcsv($handle, 0, $delimiter);
        if ($rawHeaders === false) {
            fclose($handle);

            return null;
        }

        if (isset($rawHeaders[0])) {
            $rawHeaders[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $rawHeaders[0]) ?? $rawHeaders[0];
        }

        while ($rawHeaders !== [] && (end($rawHeaders) === null || trim((string) end($rawHeaders)) === '')) {
            array_pop($rawHeaders);
        }

        if ($rawHeaders === []) {
            fclose($handle);

            return null;
        }

        $headers = array_map(fn ($h): string => trim((string) $h), $rawHeaders);

        $rowGenerator = function () use ($handle, $delimiter): \Generator {
            try {
                while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
                    yield $row;
                }
            } finally {
                if (is_resource($handle)) {
                    fclose($handle);
                }
            }
        };

        return [
            'headers' => $headers,
            'rows' => $rowGenerator(),
        ];
    }

    /**
     * @return array{row: int, field: string, value: string, message: string}
     */
    private function normalizeError(mixed $error, int $rowNumber): array
    {
        if (! is_array($error)) {
            return [
                'row' => $rowNumber,
                'field' => 'Row',
                'value' => '',
                'message' => (string) $error,
            ];
        }

        $row = $error['row'] ?? $rowNumber;

        return [
            'row' => is_numeric($row) ? (int) $row : $rowNumber,
            'field' => (string) ($error['field'] ?? 'Row'),
            'value' => (string) ($error['value'] ?? ''),
            'message' => (string) ($error['message'] ?? ''),
        ];
    }

    /**
     * @param  list<array{row: int, field: string, value: string, message: string}>  $errors
     * @param  array{row: int, field: string, value: string, message: string}  $error
     */
    private function addError(array &$errors, int &$errorCount, array $error): void
    {
        $errorCount++;

        if (count($errors) < self::MAX_ERRORS) {
            $errors[] = $error;
        }
    }

    /**
     * @return array{
     *     success: false,
     *     summary: array{total: int, successful: int, failed: int, skipped: int},
     *     errors: list<array{row: int, field: string, value: string, message: string}>,
     *     message: string
     * }
     */
    private function fileError(string $value, string $rowMessage, string $message, string $field = 'File'): array
    {
        return [
            'success' => false,
            'summary' => ['total' => 0, 'successful' => 0, 'failed' => 0, 'skipped' => 0],
            'errors' => [
                [
                    'row' => 1,
                    'field' => $field,
                    'value' => $value,
                    'message' => $rowMessage,
                ],
            ],
            'message' => $message,
        ];
    }

    private function detectDelimiter(string $path): string
    {
        $handle = fopen($path, 'r');
        if ($handle === false) {
            return ',';
        }

        $line = fgets($handle);
        fclose($handle);

        if ($line === false) {
            return ',';
        }

        $delimiters = [',', ';', "\t"];
        $counts = [];
        foreach ($delimiters as $del) {
            $counts[$del] = substr_count($line, $del);
        }

        arsort($counts);
        $best = (string) key($counts);

        return $counts[$best] > 0 ? $best : ',';
    }

    /**
     * @param  list<string>  $rawHeaders
     * @param  array<string, array<string, mixed>>  $specs
     * @return array<string, int>
     */
    private function mapHeaders(array $rawHeaders, array $specs): array
    {
        $map = [];
        $normalizedRaw = [];

        foreach ($rawHeaders as $idx => $header) {
            $normalizedRaw[$idx] = $this->normalizeColumnName($header);
        }

        foreach ($specs as $field => $spec) {
            $candidates = [$this->normalizeColumnName($field)];

            if (! empty($spec['label'])) {
                $candidates[] = $this->normalizeColumnName((string) $spec['label']);
            }

            if (! empty($spec['aliases'])) {
                foreach ($spec['aliases'] as $alias) {
                    $candidates[] = $this->normalizeColumnName((string) $alias);
                }
            }

            foreach ($normalizedRaw as $idx => $rawName) {
                if (in_array($rawName, $candidates, true)) {
                    $map[$field] = $idx;
                    break;
                }
            }
        }

        return $map;
    }

    private function normalizeColumnName(string $name): string
    {
        $name = preg_replace('/[^\p{L}\p{N}]+/u', '_', $name) ?? $name;

        return trim(mb_strtolower($name, 'UTF-8'), '_');
    }

    /**
     * @param  list<string|null>  $row
     */
    private function isRowEmpty(array $row): bool
    {
        foreach ($row as $cell) {
            if ($cell !== null && trim((string) $cell) !== '') {
                return false;
            }
        }

        return true;
    }
}
