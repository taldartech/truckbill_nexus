<?php

declare(strict_types=1);

namespace App\Domains\Print\Pdf;

use RuntimeException;

/**
 * Pure-PHP TrueType Unicode font parser & CIDFontType2 PDF embedder.
 * Preserves full UTF-8 glyphs (Latin, ₹ U+20B9, Devanagari/Hindi, punctuation)
 * with exact glyph widths, embedded FlateDecode FontFile2, and ToUnicode CMap.
 */
final class TrueTypeUnicodeFont
{
    /** @var array<string, array{raw: string, compressed: string, unitsPerEm: int, ascender: int, descender: int, bbox: list<int>, cmap: array<int, int>, widths: array<int, int>, psName: string}> */
    private static array $parsedCache = [];

    /** @var array<int, int> */
    private array $usedGlyphs = [0 => 0];

    /** @var array{raw: string, compressed: string, unitsPerEm: int, ascender: int, descender: int, bbox: list<int>, cmap: array<int, int>, widths: array<int, int>, psName: string} */
    private array $fontData;

    public function __construct(
        string $fontPath,
        string $postScriptFallbackName = 'FreeSans',
    ) {
        if (! isset(self::$parsedCache[$fontPath])) {
            self::$parsedCache[$fontPath] = self::parseFontFile($fontPath, $postScriptFallbackName);
        }

        $this->fontData = self::$parsedCache[$fontPath];
    }

    public function postScriptName(): string
    {
        return $this->fontData['psName'];
    }

    public function ascender(): int
    {
        return $this->fontData['ascender'];
    }

    public function descender(): int
    {
        return $this->fontData['descender'];
    }

    /**
     * @return list<int>
     */
    public function bbox(): array
    {
        return $this->fontData['bbox'];
    }

    public function rawLength(): int
    {
        return strlen($this->fontData['raw']);
    }

    public function compressedBytes(): string
    {
        return $this->fontData['compressed'];
    }

    /**
     * Encode UTF-8 string as PDF 2-byte big-endian glyph ID hex string `<GGGG...>`.
     */
    public function encodePdfHex(string $utf8): string
    {
        $hex = '';
        foreach ($this->codepoints($utf8) as $cp) {
            $gid = $this->glyphForCodepoint($cp);
            $this->usedGlyphs[$gid] = $cp;
            $hex .= sprintf('%04X', $gid);
        }

        return '<'.$hex.'>';
    }

    public function measureWidth(string $utf8, float $fontSizePt): float
    {
        $totalUnits = 0;
        foreach ($this->codepoints($utf8) as $cp) {
            $gid = $this->glyphForCodepoint($cp);
            $totalUnits += $this->fontData['widths'][$gid] ?? 500;
        }

        return ($totalUnits * $fontSizePt) / 1000.0;
    }

    /**
     * Wrap UTF-8 text within maxWidthPt without stripping Unicode characters.
     *
     * @return list<string>
     */
    public function wrapText(string $utf8, float $fontSizePt, float $maxWidthPt): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $utf8);
        $paragraphs = explode("\n", $normalized);
        $lines = [];

        foreach ($paragraphs as $paragraph) {
            $trimmed = trim($paragraph);
            if ($trimmed === '') {
                $lines[] = '';

                continue;
            }

            $words = preg_split('/\s+/u', $trimmed, -1, PREG_SPLIT_NO_EMPTY);
            if ($words === false) {
                $lines[] = '';

                continue;
            }

            $current = '';
            foreach ($words as $word) {
                $candidate = $current === '' ? $word : $current.' '.$word;
                if ($this->measureWidth($candidate, $fontSizePt) <= $maxWidthPt) {
                    $current = $candidate;

                    continue;
                }

                if ($current !== '') {
                    $lines[] = $current;
                    $current = '';
                }

                if ($this->measureWidth($word, $fontSizePt) <= $maxWidthPt) {
                    $current = $word;

                    continue;
                }

                // Character-level wrap for very long unbroken tokens (e.g. URLs, GSTIN, UUIDs).
                $chars = preg_split('//u', $word, -1, PREG_SPLIT_NO_EMPTY);
                if (! is_array($chars)) {
                    $current = $word;

                    continue;
                }
                $chunk = '';
                foreach ($chars as $ch) {
                    if ($chunk !== '' && $this->measureWidth($chunk.$ch, $fontSizePt) > $maxWidthPt) {
                        $lines[] = $chunk;
                        $chunk = $ch;
                    } else {
                        $chunk .= $ch;
                    }
                }
                $current = $chunk;
            }

            $lines[] = $current;
        }

        return $lines;
    }

    /**
     * Build PDF /W width array containing every used glyph ID.
     */
    public function buildPdfWidthsArray(): string
    {
        $gids = array_keys($this->usedGlyphs);
        sort($gids);
        $parts = [];
        foreach ($gids as $gid) {
            $w = $this->fontData['widths'][$gid] ?? 500;
            $parts[] = "{$gid} [{$w}]";
        }

        return '['.implode(' ', $parts).']';
    }

    /**
     * Build PDF /ToUnicode CMap stream mapping every used GID back to its UTF-16BE Unicode scalar.
     */
    public function buildToUnicodeCmap(): string
    {
        $gids = array_keys($this->usedGlyphs);
        sort($gids);

        $entries = [];
        foreach ($gids as $gid) {
            $cp = $this->usedGlyphs[$gid];
            if ($cp <= 0) {
                continue;
            }
            if ($cp <= 0xFFFF) {
                $dst = sprintf('%04X', $cp);
            } else {
                $adjusted = $cp - 0x10000;
                $high = 0xD800 + ($adjusted >> 10);
                $low = 0xDC00 + ($adjusted & 0x3FF);
                $dst = sprintf('%04X%04X', $high, $low);
            }
            $entries[] = sprintf('<%04X> <%s>', $gid, $dst);
        }

        $chunks = array_chunk($entries, 100);
        $body = '';
        foreach ($chunks as $chunk) {
            $count = count($chunk);
            $body .= "{$count} beginbfchar\n".implode("\n", $chunk)."\nendbfchar\n";
        }

        return "/CIDInit /ProcSet findresource begin\n"
            ."12 dict begin\n"
            ."begincmap\n"
            ."/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n"
            ."/CMapName /Adobe-Identity-UCS def\n"
            ."/CMapType 2 def\n"
            ."1 begincodespacerange\n"
            ."<0000> <FFFF>\n"
            ."endcodespacerange\n"
            .$body
            ."endcmap\n"
            ."CMapName currentdict /CMap defineresource pop\n"
            ."end\n"
            ."end\n";
    }

    private function glyphForCodepoint(int $cp): int
    {
        if (isset($this->fontData['cmap'][$cp])) {
            return $this->fontData['cmap'][$cp];
        }

        return $this->fontData['cmap'][0x003F] ?? 0;
    }

    /**
     * @return list<int>
     */
    private function codepoints(string $utf8): array
    {
        if ($utf8 === '') {
            return [];
        }

        $utf32 = mb_convert_encoding($utf8, 'UTF-32BE', 'UTF-8');
        if ($utf32 === '') {
            return [];
        }

        $unpacked = unpack('N*', $utf32);
        if (! is_array($unpacked)) {
            return [];
        }

        return array_values($unpacked);
    }

    /**
     * @return array{raw: string, compressed: string, unitsPerEm: int, ascender: int, descender: int, bbox: list<int>, cmap: array<int, int>, widths: array<int, int>, psName: string}
     */
    private static function parseFontFile(string $fontPath, string $psFallback): array
    {
        $raw = @file_get_contents($fontPath);
        if (! is_string($raw) || strlen($raw) < 64) {
            throw new RuntimeException('Unable to load TrueType font file: '.$fontPath);
        }

        $compressed = gzcompress($raw, 6);
        if (! is_string($compressed)) {
            throw new RuntimeException('Unable to compress TrueType font file: '.$fontPath);
        }

        $numTables = self::u16($raw, 4);
        /** @var array<string, array{offset: int, length: int}> $tables */
        $tables = [];
        for ($i = 0; $i < $numTables; $i++) {
            $dirOffset = 12 + ($i * 16);
            $tag = substr($raw, $dirOffset, 4);
            $tables[$tag] = [
                'offset' => self::u32($raw, $dirOffset + 8),
                'length' => self::u32($raw, $dirOffset + 12),
            ];
        }

        foreach (['head', 'hhea', 'maxp', 'hmtx', 'cmap'] as $req) {
            if (! isset($tables[$req])) {
                throw new RuntimeException("TrueType font missing required table [{$req}]: {$fontPath}");
            }
        }

        $headOff = $tables['head']['offset'];
        $unitsPerEm = max(1, self::u16($raw, $headOff + 18));
        $xMin = (int) round((self::s16($raw, $headOff + 36) * 1000) / $unitsPerEm);
        $yMin = (int) round((self::s16($raw, $headOff + 38) * 1000) / $unitsPerEm);
        $xMax = (int) round((self::s16($raw, $headOff + 40) * 1000) / $unitsPerEm);
        $yMax = (int) round((self::s16($raw, $headOff + 42) * 1000) / $unitsPerEm);

        $hheaOff = $tables['hhea']['offset'];
        $ascender = (int) round((self::s16($raw, $hheaOff + 4) * 1000) / $unitsPerEm);
        $descender = (int) round((self::s16($raw, $hheaOff + 6) * 1000) / $unitsPerEm);
        $numHMetrics = self::u16($raw, $hheaOff + 34);

        $maxpOff = $tables['maxp']['offset'];
        $numGlyphs = self::u16($raw, $maxpOff + 4);

        $hmtxOff = $tables['hmtx']['offset'];
        $widths = [];
        $lastAdvance = 500;
        for ($gid = 0; $gid < $numGlyphs; $gid++) {
            if ($gid < $numHMetrics) {
                $adv = self::u16($raw, $hmtxOff + ($gid * 4));
                $lastAdvance = (int) round(($adv * 1000) / $unitsPerEm);
            }
            $widths[$gid] = $lastAdvance;
        }

        $cmap = self::parseCmap($raw, $tables['cmap']['offset']);

        return [
            'raw' => $raw,
            'compressed' => $compressed,
            'unitsPerEm' => $unitsPerEm,
            'ascender' => $ascender,
            'descender' => $descender,
            'bbox' => [$xMin, $yMin, $xMax, $yMax],
            'cmap' => $cmap,
            'widths' => $widths,
            'psName' => $psFallback,
        ];
    }

    /**
     * @return array<int, int>
     */
    private static function parseCmap(string $raw, int $cmapOff): array
    {
        $numSubtables = self::u16($raw, $cmapOff + 2);
        $chosenFormat12 = null;
        $chosenFormat4 = null;

        for ($i = 0; $i < $numSubtables; $i++) {
            $rec = $cmapOff + 4 + ($i * 8);
            $pid = self::u16($raw, $rec);
            $eid = self::u16($raw, $rec + 2);
            $subOff = $cmapOff + self::u32($raw, $rec + 4);
            $fmt = self::u16($raw, $subOff);

            if ($fmt === 12 && (($pid === 3 && $eid === 10) || $pid === 0)) {
                $chosenFormat12 = $subOff;
            } elseif ($fmt === 4 && (($pid === 3 && $eid === 1) || $pid === 0)) {
                $chosenFormat4 ??= $subOff;
            }
        }

        $map = [];
        if ($chosenFormat4 !== null) {
            $segCount = intdiv(self::u16($raw, $chosenFormat4 + 6), 2);
            $endPos = $chosenFormat4 + 14;
            $startPos = $endPos + ($segCount * 2) + 2;
            $deltaPos = $startPos + ($segCount * 2);
            $rangePos = $deltaPos + ($segCount * 2);

            for ($i = 0; $i < $segCount; $i++) {
                $start = self::u16($raw, $startPos + ($i * 2));
                $end = self::u16($raw, $endPos + ($i * 2));
                if ($start === 0xFFFF && $end === 0xFFFF) {
                    continue;
                }
                $delta = self::s16($raw, $deltaPos + ($i * 2));
                $rangeOffset = self::u16($raw, $rangePos + ($i * 2));

                for ($cp = $start; $cp <= $end; $cp++) {
                    if ($rangeOffset === 0) {
                        $gid = ($cp + $delta) & 0xFFFF;
                    } else {
                        $glyphPtr = $rangePos + ($i * 2) + $rangeOffset + (($cp - $start) * 2);
                        $gid = self::u16($raw, $glyphPtr);
                        if ($gid !== 0) {
                            $gid = ($gid + $delta) & 0xFFFF;
                        }
                    }
                    if ($gid !== 0) {
                        $map[$cp] = $gid;
                    }
                }
            }
        }

        if ($chosenFormat12 !== null) {
            $numGroups = self::u32($raw, $chosenFormat12 + 12);
            for ($g = 0; $g < $numGroups; $g++) {
                $gOff = $chosenFormat12 + 16 + ($g * 12);
                $start = self::u32($raw, $gOff);
                $end = self::u32($raw, $gOff + 4);
                $startGid = self::u32($raw, $gOff + 8);
                for ($cp = $start; $cp <= $end; $cp++) {
                    $gid = $startGid + ($cp - $start);
                    if ($gid > 0 && $gid <= 0xFFFF) {
                        $map[$cp] = $gid;
                    }
                }
            }
        }

        return $map;
    }

    private static function u16(string $raw, int $offset): int
    {
        $val = unpack('n', substr($raw, $offset, 2));

        return is_array($val) ? (int) $val[1] : 0;
    }

    private static function s16(string $raw, int $offset): int
    {
        $u = self::u16($raw, $offset);

        return $u >= 0x8000 ? $u - 0x10000 : $u;
    }

    private static function u32(string $raw, int $offset): int
    {
        $val = unpack('N', substr($raw, $offset, 4));

        return is_array($val) ? (int) $val[1] : 0;
    }
}
