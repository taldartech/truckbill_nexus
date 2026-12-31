<?php

declare(strict_types=1);

namespace App\Support\Import;

use DOMDocument;
use DOMElement;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use SimpleXMLElement;

/**
 * Reads CSV, XLSX and XLS (BIFF, SpreadsheetML or HTML) into a row grid.
 */
final class SpreadsheetGridReader
{
    public const int MAX_COLS = 80;

    /** Sheet rows kept in memory, including skipped zero-amount lines. */
    public const int MAX_ROWS = 10000;

    public function __construct(
        private readonly XlsxSheetReader $xlsx = new XlsxSheetReader,
        private readonly OleBiffSheetReader $biff = new OleBiffSheetReader,
    ) {}

    /**
     * @return list<list<string>>
     */
    public function read(UploadedFile $file): array
    {
        $path = $file->getRealPath();
        if ($path === false || ! is_file($path)) {
            throw ValidationException::withMessages(['file' => 'The uploaded file could not be read.']);
        }

        $extension = strtolower($file->getClientOriginalExtension());
        if (! in_array($extension, ['csv', 'txt', 'xlsx', 'xls'], true)) {
            throw ValidationException::withMessages([
                'file' => 'Upload a CSV, XLS or XLSX expense statement.',
            ]);
        }

        $grid = match ($extension) {
            'csv', 'txt' => $this->readCsv($path),
            'xlsx' => $this->xlsx->grid($path, self::MAX_ROWS + 1),
            default => $this->readXls($path),
        };

        if ($grid === null || $grid === []) {
            throw ValidationException::withMessages(['file' => 'The statement file is empty or could not be parsed.']);
        }
        if (count($grid) > self::MAX_ROWS) {
            throw ValidationException::withMessages(['file' => 'The statement has more than '.self::MAX_ROWS.' rows. Split it into smaller files.']);
        }

        return $this->normalizeGrid($grid);
    }

    /**
     * @return list<list<string>>
     */
    private function readCsv(string $path): array
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw ValidationException::withMessages(['file' => 'The CSV file could not be opened.']);
        }

        $rows = [];
        try {
            $first = fgets($handle);
            if ($first === false) {
                return [];
            }
            $delimiter = $this->detectDelimiter((string) file_get_contents($path, false, null, 0, 16384));
            rewind($handle);
            if (str_starts_with($first, "\xEF\xBB\xBF")) {
                fread($handle, 3);
            }

            while (($cells = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
                $row = [];
                foreach (array_slice($cells, 0, self::MAX_COLS) as $cell) {
                    $row[] = trim((string) $cell);
                }
                $rows[] = $row;
                if (count($rows) > self::MAX_ROWS) {
                    throw ValidationException::withMessages(['file' => 'The statement has more than '.self::MAX_ROWS.' rows. Split it into smaller files.']);
                }
            }
        } finally {
            fclose($handle);
        }

        return $rows;
    }

    /**
     * @return list<list<string>>|null
     */
    private function readXls(string $path): ?array
    {
        $header = (string) file_get_contents($path, false, null, 0, 8);
        if (str_starts_with($header, 'PK')) {
            return $this->xlsx->grid($path, self::MAX_ROWS + 1);
        }
        if (str_starts_with($header, "\xD0\xCF\x11\xE0")) {
            return $this->biff->grid($path, self::MAX_ROWS + 1);
        }

        $contents = (string) file_get_contents($path);
        $trimmed = ltrim($contents);
        if (str_starts_with($trimmed, '<?xml') || str_contains($trimmed, 'urn:schemas-microsoft-com:office:spreadsheet')) {
            return $this->readSpreadsheetMl($contents);
        }
        if (stripos($trimmed, '<table') !== false || stripos($trimmed, '<html') !== false) {
            return $this->readHtmlTable($contents);
        }

        if (mb_check_encoding($contents, 'UTF-8') && preg_match('/[,;\t]/', $contents) === 1) {
            return $this->readCsv($path);
        }

        return $this->biff->grid($path, self::MAX_ROWS + 1);
    }

    /**
     * @return list<list<string>>|null
     */
    private function readSpreadsheetMl(string $contents): ?array
    {
        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($contents, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (! $xml instanceof SimpleXMLElement) {
            return null;
        }

        $xml->registerXPathNamespace('ss', 'urn:schemas-microsoft-com:office:spreadsheet');
        $worksheets = $xml->xpath('//ss:Worksheet') ?: $xml->xpath('//Worksheet') ?: [];
        $worksheet = $worksheets[0] ?? null;
        if (! $worksheet instanceof SimpleXMLElement) {
            return null;
        }

        $rows = [];
        foreach ($worksheet->Table->Row ?? [] as $row) {
            $cells = [];
            $col = 0;
            foreach ($row->Cell as $cell) {
                $indexAttr = $cell->attributes('urn:schemas-microsoft-com:office:spreadsheet')['Index'] ?? null;
                if ($indexAttr !== null) {
                    $col = max(0, ((int) $indexAttr) - 1);
                }
                if ($col >= self::MAX_COLS) {
                    break;
                }
                $cells[$col] = trim((string) ($cell->Data ?? ''));
                $col++;
            }
            $rows[] = $this->denseRow($cells);
            if (count($rows) > self::MAX_ROWS) {
                throw ValidationException::withMessages(['file' => 'The statement has more than '.self::MAX_ROWS.' rows. Split it into smaller files.']);
            }
        }

        return $rows;
    }

    /**
     * @return list<list<string>>|null
     */
    private function readHtmlTable(string $contents): ?array
    {
        $previous = libxml_use_internal_errors(true);
        $dom = new DOMDocument;
        $loaded = $dom->loadHTML($contents, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (! $loaded) {
            return null;
        }

        $rows = [];
        foreach ($dom->getElementsByTagName('tr') as $tr) {
            $cells = [];
            foreach ($tr->childNodes as $cell) {
                if (! $cell instanceof DOMElement) {
                    continue;
                }
                if (! in_array(strtolower($cell->tagName), ['td', 'th'], true)) {
                    continue;
                }
                if (count($cells) >= self::MAX_COLS) {
                    break;
                }
                $cells[] = trim($cell->textContent);
            }
            if ($cells !== []) {
                $rows[] = $cells;
            }
            if (count($rows) > self::MAX_ROWS) {
                throw ValidationException::withMessages(['file' => 'The statement has more than '.self::MAX_ROWS.' rows. Split it into smaller files.']);
            }
        }

        return $rows === [] ? null : $rows;
    }

    private function detectDelimiter(string $line): string
    {
        $comma = substr_count($line, ',');
        $semi = substr_count($line, ';');
        $tab = substr_count($line, "\t");
        if ($tab > $comma && $tab > $semi) {
            return "\t";
        }
        if ($semi > $comma) {
            return ';';
        }

        return ',';
    }

    /**
     * @param  array<int, string>  $cells
     * @return list<string>
     */
    private function denseRow(array $cells): array
    {
        if ($cells === []) {
            return [];
        }
        $width = max(array_keys($cells)) + 1;
        $row = [];
        for ($i = 0; $i < $width; $i++) {
            $row[] = $cells[$i] ?? '';
        }

        return $row;
    }

    /**
     * @param  list<list<string>>  $grid
     * @return list<list<string>>
     */
    private function normalizeGrid(array $grid): array
    {
        $normalized = [];
        foreach ($grid as $row) {
            $normalized[] = array_map(
                static function (mixed $value): string {
                    $value = trim((string) $value);

                    return mb_check_encoding($value, 'UTF-8') ? $value : mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
                },
                array_slice($row, 0, self::MAX_COLS),
            );
        }

        return $normalized;
    }
}
