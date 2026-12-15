<?php

declare(strict_types=1);

namespace App\Domains\Print\Stationery;

use App\Domains\Print\Pdf\TrueTypeUnicodeFont;

/**
 * Fixed-dimension data-only PDF for pre-printed stationery.
 * Never embeds the reference stationery background.
 */
final class StationeryDataOnlyPdfRenderer
{
    private const MM_TO_PT = 72.0 / 25.4;

    private TrueTypeUnicodeFont $regularFont;

    private TrueTypeUnicodeFont $boldFont;

    private string $regularFontPath;

    private string $boldFontPath;

    private string $currentStream = '';

    private float $pageWidth = 595.28;

    private float $pageHeight = 841.89;

    /** @var list<string> */
    private array $overflowWarnings = [];

    public function __construct(?string $regularFontPath = null, ?string $boldFontPath = null)
    {
        $this->regularFontPath = $regularFontPath ?? resource_path('fonts/FreeSans.ttf');
        $this->boldFontPath = $boldFontPath ?? resource_path('fonts/FreeSansBold.ttf');
        $this->regularFont = new TrueTypeUnicodeFont($this->regularFontPath, 'FreeSans');
        $this->boldFont = new TrueTypeUnicodeFont($this->boldFontPath, 'FreeSans-Bold');
    }

    /**
     * @param  array<string, mixed>  $layout
     * @param  array<string, mixed>  $values  Scalar field values keyed by field_key
     * @param  list<array<string, mixed>>  $goodsRows
     * @param  list<array{particular: string, amount: string|float|int}>  $chargeRows
     * @param  array{offset_x_mm?: float, offset_y_mm?: float, scale_x?: float, scale_y?: float}|null  $calibration
     * @return array{pdf: string, warnings: list<string>}
     */
    public function render(
        array $layout,
        array $values,
        array $goodsRows = [],
        array $chargeRows = [],
        ?array $calibration = null,
        bool $includeCalibrationMarks = false,
    ): array {
        $this->overflowWarnings = [];
        $this->currentStream = '';
        $this->regularFont = new TrueTypeUnicodeFont($this->regularFontPath, 'FreeSans');
        $this->boldFont = new TrueTypeUnicodeFont($this->boldFontPath, 'FreeSans-Bold');

        $paper = $layout['paper'] ?? [];
        $widthMm = (float) ($paper['width_mm'] ?? 210);
        $heightMm = (float) ($paper['height_mm'] ?? 297);
        $this->pageWidth = $widthMm * self::MM_TO_PT;
        $this->pageHeight = $heightMm * self::MM_TO_PT;

        $cal = [
            'offset_x_mm' => (float) ($calibration['offset_x_mm'] ?? 0),
            'offset_y_mm' => (float) ($calibration['offset_y_mm'] ?? 0),
            'scale_x' => (float) ($calibration['scale_x'] ?? 1),
            'scale_y' => (float) ($calibration['scale_y'] ?? 1),
        ];

        $copies = is_array($layout['copies'] ?? null) ? $layout['copies'] : [];
        $fields = is_array($layout['fields'] ?? null) ? $layout['fields'] : [];
        $regions = is_array($layout['regions'] ?? null) ? $layout['regions'] : [];

        foreach ($copies as $copy) {
            if (! is_array($copy)) {
                continue;
            }
            $copyKey = (string) ($copy['key'] ?? '');
            $ox = (float) ($copy['offset_x_mm'] ?? 0);
            $oy = (float) ($copy['offset_y_mm'] ?? 0);

            foreach ($fields as $field) {
                if (! is_array($field) || ($field['copy_key'] ?? null) !== $copyKey) {
                    continue;
                }
                if (! ($field['visible'] ?? true)) {
                    continue;
                }
                $key = (string) ($field['field_key'] ?? '');
                $text = $this->stringify($values[$key] ?? '');
                if ($text === '') {
                    continue;
                }
                $this->drawField($field, $text, $ox, $oy, $cal);
            }

            foreach ($regions as $region) {
                if (! is_array($region) || ($region['copy_key'] ?? null) !== $copyKey) {
                    continue;
                }
                $type = (string) ($region['type'] ?? '');
                if ($type === 'goods_rows') {
                    $this->drawGoodsRegion($region, $goodsRows, $ox, $oy, $cal);
                } elseif ($type === 'charges_rows') {
                    $this->drawChargesRegion($region, $chargeRows, $ox, $oy, $cal);
                }
            }
        }

        if ($includeCalibrationMarks) {
            $this->drawCalibrationMarks($cal);
        }

        return [
            'pdf' => $this->buildPdf(),
            'warnings' => $this->overflowWarnings,
        ];
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array{offset_x_mm: float, offset_y_mm: float, scale_x: float, scale_y: float}  $cal
     */
    private function drawField(array $field, string $text, float $copyOx, float $copyOy, array $cal): void
    {
        $xMm = $copyOx + (float) ($field['x_mm'] ?? 0);
        $yMm = $copyOy + (float) ($field['y_mm'] ?? 0);
        $wMm = (float) ($field['width_mm'] ?? 20);
        $hMm = (float) ($field['height_mm'] ?? 5);
        $size = (float) ($field['font_size_pt'] ?? 9);
        $bold = ($field['font_weight'] ?? 'normal') === 'bold';
        $align = (string) ($field['align'] ?? 'left');
        $wrap = (bool) ($field['wrap'] ?? false);
        $overflow = (string) ($field['overflow'] ?? 'warn');

        $x = $this->mmX($xMm, $cal);
        $yTop = $this->mmY($yMm, $cal);
        $w = $wMm * self::MM_TO_PT * $cal['scale_x'];
        $h = $hMm * self::MM_TO_PT * $cal['scale_y'];
        $y = $this->pageHeight - $yTop - $h;

        $font = $bold ? $this->boldFont : $this->regularFont;
        if ($wrap) {
            $lines = $this->wrapLines($text, $size, $bold, $w);
            $lineH = $size * 1.2;
            if (count($lines) * $lineH > $h + 0.5) {
                $this->overflowWarnings[] = "Field [{$field['field_key']}] overflows configured height.";
                if ($overflow === 'shrink') {
                    $size = max(6.0, $size * 0.85);
                    $lines = $this->wrapLines($text, $size, $bold, $w);
                    $lineH = $size * 1.2;
                }
            }
            $cursor = $y + $h - $size;
            foreach ($lines as $line) {
                if ($cursor < $y - 0.5) {
                    break;
                }
                $this->drawAligned($line, $size, $bold, $x, $cursor, $w, $align);
                $cursor -= $lineH;
            }

            return;
        }

        $measured = $font->measureWidth($text, $size);
        if ($measured > $w + 0.5) {
            $this->overflowWarnings[] = "Field [{$field['field_key']}] exceeds configured width.";
            if ($overflow === 'shrink') {
                while ($size > 6.0 && $font->measureWidth($text, $size) > $w) {
                    $size -= 0.5;
                }
            } elseif ($overflow === 'wrap') {
                $this->drawField(array_merge($field, ['wrap' => true]), $text, $copyOx, $copyOy, $cal);

                return;
            }
        }

        $this->drawAligned($text, $size, $bold, $x, $y + ($h - $size) / 2.0, $w, $align);
    }

    /**
     * @param  array<string, mixed>  $region
     * @param  list<array<string, mixed>>  $rows
     * @param  array{offset_x_mm: float, offset_y_mm: float, scale_x: float, scale_y: float}  $cal
     */
    private function drawGoodsRegion(array $region, array $rows, float $copyOx, float $copyOy, array $cal): void
    {
        $maxRows = (int) ($region['max_rows'] ?? 8);
        if (count($rows) > $maxRows) {
            $this->overflowWarnings[] = 'Goods rows exceed max printable rows ('.$maxRows.').';
        }
        $rowH = (float) ($region['row_height_mm'] ?? 5);
        $fontSize = (float) ($region['font_size_pt'] ?? 8);
        $columns = is_array($region['columns'] ?? null) ? $region['columns'] : [];
        $baseY = $copyOy + (float) ($region['y_mm'] ?? 0);

        foreach (array_slice($rows, 0, $maxRows) as $rowIndex => $row) {
            $yMm = $baseY + ($rowIndex * $rowH);
            foreach ($columns as $column) {
                if (! is_array($column)) {
                    continue;
                }
                $key = (string) ($column['field_key'] ?? '');
                $text = $this->stringify($row[$key] ?? '');
                if ($text === '') {
                    continue;
                }
                $this->drawField([
                    'field_key' => $key,
                    'x_mm' => (float) ($column['x_mm'] ?? 0),
                    'y_mm' => $yMm - $copyOy,
                    'width_mm' => (float) ($column['width_mm'] ?? 20),
                    'height_mm' => $rowH,
                    'font_size_pt' => $fontSize,
                    'font_weight' => 'normal',
                    'align' => (string) ($column['align'] ?? 'left'),
                    'wrap' => (bool) ($column['wrap'] ?? false),
                    'overflow' => 'warn',
                    'visible' => true,
                ], $text, $copyOx, $copyOy, $cal);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $region
     * @param  list<array{particular: string, amount: string|float|int}>  $rows
     * @param  array{offset_x_mm: float, offset_y_mm: float, scale_x: float, scale_y: float}  $cal
     */
    private function drawChargesRegion(array $region, array $rows, float $copyOx, float $copyOy, array $cal): void
    {
        $hideZero = (bool) ($region['hide_zero_charges'] ?? true);
        $filtered = [];
        foreach ($rows as $row) {
            $amount = (float) ($row['amount'] ?? 0);
            if ($hideZero && abs($amount) < 0.00001) {
                continue;
            }
            $filtered[] = [
                'charge_particular' => (string) ($row['particular'] ?? ''),
                'charge_amount' => $this->stringify($row['amount'] ?? ''),
            ];
        }
        $this->drawGoodsRegion($region, $filtered, $copyOx, $copyOy, $cal);
    }

    /**
     * @param  array{offset_x_mm: float, offset_y_mm: float, scale_x: float, scale_y: float}  $cal
     */
    private function drawCalibrationMarks(array $cal): void
    {
        $marks = [
            [5.0, 5.0],
            [($this->pageWidth / self::MM_TO_PT) - 5.0, 5.0],
            [5.0, ($this->pageHeight / self::MM_TO_PT) - 5.0],
            [($this->pageWidth / self::MM_TO_PT) - 5.0, ($this->pageHeight / self::MM_TO_PT) - 5.0],
        ];
        foreach ($marks as [$xmm, $ymm]) {
            $x = $this->mmX($xmm, $cal);
            $y = $this->pageHeight - $this->mmY($ymm, $cal);
            $this->currentStream .= sprintf("%.2F %.2F m %.2F %.2F l S\n", $x - 5, $y, $x + 5, $y);
            $this->currentStream .= sprintf("%.2F %.2F m %.2F %.2F l S\n", $x, $y - 5, $x, $y + 5);
        }
        $this->drawText(
            sprintf('CAL ox=%.2F oy=%.2F sx=%.4F sy=%.4F', $cal['offset_x_mm'], $cal['offset_y_mm'], $cal['scale_x'], $cal['scale_y']),
            7,
            false,
            $this->mmX(10, $cal),
            $this->pageHeight - $this->mmY(10, $cal),
        );
    }

    /**
     * @param  array{offset_x_mm: float, offset_y_mm: float, scale_x: float, scale_y: float}  $cal
     */
    private function mmX(float $mm, array $cal): float
    {
        return ($cal['offset_x_mm'] + ($mm * $cal['scale_x'])) * self::MM_TO_PT;
    }

    /**
     * @param  array{offset_x_mm: float, offset_y_mm: float, scale_x: float, scale_y: float}  $cal
     */
    private function mmY(float $mm, array $cal): float
    {
        return ($cal['offset_y_mm'] + ($mm * $cal['scale_y'])) * self::MM_TO_PT;
    }

    private function drawAligned(string $text, float $size, bool $bold, float $x, float $y, float $width, string $align): void
    {
        $font = $bold ? $this->boldFont : $this->regularFont;
        $measured = $font->measureWidth($text, $size);
        $drawX = match ($align) {
            'center' => $x + max(0, ($width - $measured) / 2),
            'right' => $x + max(0, $width - $measured),
            default => $x,
        };
        $this->drawText($text, $size, $bold, $drawX, $y);
    }

    private function drawText(string $text, float $size, bool $bold, float $x, float $y): void
    {
        if ($text === '') {
            return;
        }
        $font = $bold ? $this->boldFont : $this->regularFont;
        $fontKey = $bold ? '/F2' : '/F1';
        $hex = $font->encodePdfHex($text);
        $this->currentStream .= sprintf("BT\n%s %.2F Tf\n%.2F %.2F Td\n%s Tj\nET\n", $fontKey, $size, $x, $y, $hex);
    }

    /**
     * @return list<string>
     */
    private function wrapLines(string $text, float $size, bool $bold, float $maxWidth): array
    {
        $font = $bold ? $this->boldFont : $this->regularFont;
        $words = preg_split('/\s+/u', trim($text)) ?: [];
        $lines = [];
        $current = '';
        foreach ($words as $word) {
            $candidate = $current === '' ? $word : $current.' '.$word;
            if ($font->measureWidth($candidate, $size) <= $maxWidth || $current === '') {
                $current = $candidate;
            } else {
                $lines[] = $current;
                $current = $word;
            }
        }
        if ($current !== '') {
            $lines[] = $current;
        }

        return $lines === [] ? [$text] : $lines;
    }

    private function stringify(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }
        if (is_float($value) || is_int($value)) {
            return is_float($value) ? rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.') : (string) $value;
        }

        return trim((string) $value);
    }

    private function buildPdf(): string
    {
        /** @var array<int, string> $objects */
        $objects = [];
        $nextId = 1;
        $alloc = static function () use (&$nextId): int {
            return $nextId++;
        };

        $catalogId = $alloc();
        $pagesId = $alloc();
        $f1 = $this->addTrueTypeFontObjects($this->regularFont, $objects, $alloc);
        $f2 = $this->addTrueTypeFontObjects($this->boldFont, $objects, $alloc);

        $compressed = gzcompress($this->currentStream, 6);
        if (! is_string($compressed)) {
            $compressed = $this->currentStream;
            $filter = '';
        } else {
            $filter = ' /Filter /FlateDecode';
        }

        $contentId = $alloc();
        $objects[$contentId] = '<< /Length '.strlen($compressed).$filter." >>\nstream\n{$compressed}\nendstream";

        $resources = "<< /Font << /F1 {$f1} 0 R /F2 {$f2} 0 R >> >>";
        $pageId = $alloc();
        $objects[$pageId] = sprintf(
            '<< /Type /Page /Parent %d 0 R /MediaBox [0 0 %.2F %.2F] /Resources %s /Contents %d 0 R >>',
            $pagesId,
            $this->pageWidth,
            $this->pageHeight,
            $resources,
            $contentId,
        );

        $objects[$catalogId] = "<< /Type /Catalog /Pages {$pagesId} 0 R >>";
        $objects[$pagesId] = "<< /Type /Pages /Kids [{$pageId} 0 R] /Count 1 >>";
        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0];
        foreach ($objects as $num => $body) {
            $offsets[$num] = strlen($pdf);
            $pdf .= "{$num} 0 obj\n{$body}\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $count = count($objects) + 1;
        $pdf .= "xref\n0 {$count}\n0000000000 65535 f \n";
        for ($i = 1; $i < $count; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
        }
        $pdf .= "trailer\n<< /Size {$count} /Root {$catalogId} 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF\n";

        return $pdf;
    }

    /**
     * @param  array<int, string>  $objects
     * @param  callable(): int  $alloc
     */
    private function addTrueTypeFontObjects(TrueTypeUnicodeFont $font, array &$objects, callable $alloc): int
    {
        $type0Id = $alloc();
        $cidFontId = $alloc();
        $descId = $alloc();
        $fontFileId = $alloc();
        $toUnicodeId = $alloc();

        $compressedTtf = $font->compressedBytes();
        $objects[$fontFileId] = sprintf(
            "<< /Length %d /Length1 %d /Filter /FlateDecode >>\nstream\n%s\nendstream",
            strlen($compressedTtf),
            $font->rawLength(),
            $compressedTtf,
        );

        $bbox = $font->bbox();
        $ps = $font->postScriptName();
        $objects[$descId] = sprintf(
            '<< /Type /FontDescriptor /FontName /%s /Flags 32 /FontBBox [%d %d %d %d] /ItalicAngle 0 /Ascent %d /Descent %d /CapHeight %d /StemV 80 /FontFile2 %d 0 R >>',
            $ps,
            $bbox[0],
            $bbox[1],
            $bbox[2],
            $bbox[3],
            $font->ascender(),
            $font->descender(),
            max(600, $font->ascender()),
            $fontFileId,
        );

        $widths = $font->buildPdfWidthsArray();
        $objects[$cidFontId] = sprintf(
            '<< /Type /Font /Subtype /CIDFontType2 /BaseFont /%s /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /FontDescriptor %d 0 R /DW 500 /W %s /CIDToGIDMap /Identity >>',
            $ps,
            $descId,
            $widths,
        );

        $cmapRaw = $font->buildToUnicodeCmap();
        $cmapCompressed = gzcompress($cmapRaw, 6);
        if (is_string($cmapCompressed)) {
            $objects[$toUnicodeId] = sprintf(
                "<< /Length %d /Filter /FlateDecode >>\nstream\n%s\nendstream",
                strlen($cmapCompressed),
                $cmapCompressed,
            );
        } else {
            $objects[$toUnicodeId] = sprintf("<< /Length %d >>\nstream\n%s\nendstream", strlen($cmapRaw), $cmapRaw);
        }

        $objects[$type0Id] = sprintf(
            '<< /Type /Font /Subtype /Type0 /BaseFont /%s /Encoding /Identity-H /DescendantFonts [%d 0 R] /ToUnicode %d 0 R >>',
            $ps,
            $cidFontId,
            $toUnicodeId,
        );

        return $type0Id;
    }
}
