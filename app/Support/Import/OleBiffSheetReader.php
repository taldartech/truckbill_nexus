<?php

declare(strict_types=1);

namespace App\Support\Import;

/**
 * Reads the first worksheet from a BIFF8 .xls workbook via the OLE compound file.
 */
final class OleBiffSheetReader
{
    private const int MAX_COLS = 80;

    private ?int $maxRows = null;

    /**
     * @return list<list<string>>|null
     */
    public function grid(string $path, ?int $maxRows = null): ?array
    {
        $this->maxRows = $maxRows;
        $workbook = $this->workbookStream($path);
        if ($workbook === null || $workbook === '') {
            return null;
        }

        return $this->parseWorkbook($workbook);
    }

    private function workbookStream(string $path): ?string
    {
        $bytes = file_get_contents($path);
        if (! is_string($bytes) || strlen($bytes) < 512) {
            return null;
        }
        if (substr($bytes, 0, 8) !== "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") {
            return null;
        }

        $sectorShift = unpack('v', substr($bytes, 30, 2))[1] ?? 9;
        $sectorSize = 1 << $sectorShift;
        $miniShift = unpack('v', substr($bytes, 32, 2))[1] ?? 6;
        $miniSize = 1 << $miniShift;
        $fatCount = unpack('V', substr($bytes, 44, 4))[1] ?? 0;
        $dirStart = unpack('V', substr($bytes, 48, 4))[1] ?? 0;
        $miniCutoff = unpack('V', substr($bytes, 56, 4))[1] ?? 4096;
        $miniFatStart = unpack('V', substr($bytes, 60, 4))[1] ?? 0xFFFFFFFE;
        $difat = [];
        for ($i = 0; $i < 109; $i++) {
            $entry = unpack('V', substr($bytes, 76 + ($i * 4), 4))[1] ?? 0xFFFFFFFF;
            if ($entry < 0xFFFFFFFE) {
                $difat[] = $entry;
            }
        }

        $fat = [];
        foreach (array_slice($difat, 0, $fatCount) as $fatSector) {
            $offset = 512 + ($fatSector * $sectorSize);
            $chunk = substr($bytes, $offset, $sectorSize);
            for ($i = 0; $i < $sectorSize; $i += 4) {
                $fat[] = unpack('V', substr($chunk, $i, 4))[1] ?? 0xFFFFFFFF;
            }
        }

        $readChain = function (int $start) use ($bytes, $fat, $sectorSize): string {
            $data = '';
            $sector = $start;
            $guard = 0;
            while ($sector < 0xFFFFFFFE && $guard < 100000) {
                $offset = 512 + ($sector * $sectorSize);
                $data .= substr($bytes, $offset, $sectorSize);
                $sector = $fat[$sector] ?? 0xFFFFFFFE;
                $guard++;
            }

            return $data;
        };

        $directory = $readChain($dirStart);
        $rootStart = 0;
        $rootSize = 0;
        $workbookStart = null;
        $workbookSize = 0;
        $entryCount = intdiv(strlen($directory), 128);
        for ($i = 0; $i < $entryCount; $i++) {
            $entry = substr($directory, $i * 128, 128);
            $nameLen = unpack('v', substr($entry, 64, 2))[1] ?? 0;
            $name = '';
            if ($nameLen >= 2) {
                $name = mb_convert_encoding(substr($entry, 0, $nameLen - 2), 'UTF-8', 'UTF-16LE') ?: '';
            }
            $type = ord($entry[66] ?? "\0");
            $start = unpack('V', substr($entry, 116, 4))[1] ?? 0;
            $size = unpack('V', substr($entry, 120, 4))[1] ?? 0;
            if ($type === 5) {
                $rootStart = $start;
                $rootSize = $size;
            }
            if ($type === 2 && in_array($name, ['Workbook', 'Book'], true)) {
                $workbookStart = $start;
                $workbookSize = $size;
            }
        }

        if ($workbookStart === null) {
            return null;
        }

        if ($workbookSize < $miniCutoff) {
            $miniFat = [];
            $miniFatData = $readChain($miniFatStart);
            for ($i = 0; $i + 3 < strlen($miniFatData); $i += 4) {
                $miniFat[] = unpack('V', substr($miniFatData, $i, 4))[1] ?? 0xFFFFFFFE;
            }
            $miniStream = substr($readChain($rootStart), 0, $rootSize);
            $data = '';
            $sector = $workbookStart;
            $guard = 0;
            while ($sector < 0xFFFFFFFE && $guard < 100000) {
                $data .= substr($miniStream, $sector * $miniSize, $miniSize);
                $sector = $miniFat[$sector] ?? 0xFFFFFFFE;
                $guard++;
            }

            return substr($data, 0, $workbookSize);
        }

        return substr($readChain($workbookStart), 0, $workbookSize);
    }

    /**
     * @return list<list<string>>|null
     */
    private function parseWorkbook(string $workbook): ?array
    {
        $offset = 0;
        $length = strlen($workbook);
        $sst = [];
        $sheetOffset = null;
        $dateXfs = [];
        $xfIndex = 0;

        while ($offset + 4 <= $length) {
            $code = unpack('v', substr($workbook, $offset, 2))[1] ?? 0;
            $size = unpack('v', substr($workbook, $offset + 2, 2))[1] ?? 0;
            $payload = substr($workbook, $offset + 4, $size);
            $offset += 4 + (int) $size;

            if ($code === 0x00FC) {
                $sst = $this->parseSst($payload, $workbook, $offset);
            } elseif ($code === 0x00E0) {
                $format = unpack('v', substr($payload, 2, 2))[1] ?? 0;
                if ($this->isDateFormat($format)) {
                    $dateXfs[$xfIndex] = true;
                }
                $xfIndex++;
            } elseif ($code === 0x0085) {
                $sheetOffset = unpack('V', substr($payload, 0, 4))[1] ?? null;
                break;
            } elseif ($code === 0x000A) {
                break;
            }
        }

        if ($sheetOffset === null) {
            return null;
        }

        return $this->parseSheet($workbook, $sheetOffset, $sst, $dateXfs);
    }

    /**
     * @param-out int $offset
     *
     * @return list<string>
     */
    private function parseSst(string $payload, string $workbook, int &$offset): array
    {
        $unique = unpack('V', substr($payload, 4, 4))[1] ?? 0;
        $cursor = 8;
        $data = $payload;
        $strings = [];
        $length = strlen($workbook);

        while (count($strings) < $unique) {
            if ($cursor >= strlen($data)) {
                if ($offset + 4 > $length) {
                    break;
                }
                $code = unpack('v', substr($workbook, $offset, 2))[1] ?? 0;
                $size = unpack('v', substr($workbook, $offset + 2, 2))[1] ?? 0;
                if ($code !== 0x003C) {
                    break;
                }
                $data .= substr($workbook, $offset + 4, $size);
                $offset += 4 + (int) $size;
            }
            if ($cursor + 3 > strlen($data)) {
                break;
            }
            $charCount = unpack('v', substr($data, $cursor, 2))[1] ?? 0;
            $flags = ord($data[$cursor + 2] ?? "\0");
            $cursor += 3;
            $rich = ($flags & 0x08) === 0x08;
            $asian = ($flags & 0x04) === 0x04;
            $utf16 = ($flags & 0x01) === 0x01;
            $richRuns = 0;
            $asianSize = 0;
            if ($rich) {
                $richRuns = unpack('v', substr($data, $cursor, 2))[1] ?? 0;
                $cursor += 2;
            }
            if ($asian) {
                $asianSize = unpack('V', substr($data, $cursor, 4))[1] ?? 0;
                $cursor += 4;
            }
            $byteCount = $utf16 ? $charCount * 2 : $charCount;
            $raw = substr($data, $cursor, $byteCount);
            $cursor += $byteCount + ($richRuns * 4) + $asianSize;
            $strings[] = $utf16
                ? (mb_convert_encoding($raw, 'UTF-8', 'UTF-16LE') ?: '')
                : $raw;
        }

        return $strings;
    }

    /**
     * @param  list<string>  $sst
     * @param  array<int, true>  $dateXfs
     * @return list<list<string>>
     */
    private function parseSheet(string $workbook, int $sheetOffset, array $sst, array $dateXfs): array
    {
        $grid = [];
        $offset = $sheetOffset;
        $length = strlen($workbook);

        while ($offset + 4 <= $length) {
            $code = unpack('v', substr($workbook, $offset, 2))[1] ?? 0;
            $size = unpack('v', substr($workbook, $offset + 2, 2))[1] ?? 0;
            $payload = substr($workbook, $offset + 4, $size);
            $offset += 4 + (int) $size;

            if ($code === 0x000A) {
                break;
            }

            if ($code === 0x00FD && $size >= 10) {
                $row = unpack('v', substr($payload, 0, 2))[1] ?? 0;
                $col = unpack('v', substr($payload, 2, 2))[1] ?? 0;
                $sstIndex = unpack('V', substr($payload, 6, 4))[1] ?? 0;
                $this->put($grid, $row, $col, $sst[$sstIndex] ?? '');
            } elseif ($code === 0x0204 && $size >= 8) {
                $row = unpack('v', substr($payload, 0, 2))[1] ?? 0;
                $col = unpack('v', substr($payload, 2, 2))[1] ?? 0;
                $charCount = unpack('v', substr($payload, 6, 2))[1] ?? 0;
                $this->put($grid, $row, $col, substr($payload, 8, $charCount));
            } elseif ($code === 0x0203 && $size >= 14) {
                $row = unpack('v', substr($payload, 0, 2))[1] ?? 0;
                $col = unpack('v', substr($payload, 2, 2))[1] ?? 0;
                $xf = unpack('v', substr($payload, 4, 2))[1] ?? 0;
                $number = unpack('e', substr($payload, 6, 8))[1] ?? 0.0;
                $this->put($grid, $row, $col, $this->numericCell((float) $number, isset($dateXfs[$xf])));
            } elseif ($code === 0x027E && $size >= 10) {
                $row = unpack('v', substr($payload, 0, 2))[1] ?? 0;
                $col = unpack('v', substr($payload, 2, 2))[1] ?? 0;
                $xf = unpack('v', substr($payload, 4, 2))[1] ?? 0;
                $rk = unpack('V', substr($payload, 6, 4))[1] ?? 0;
                $this->put($grid, $row, $col, $this->numericCell($this->rkToFloat($rk), isset($dateXfs[$xf])));
            } elseif ($code === 0x00BD && $size >= 6) {
                $row = unpack('v', substr($payload, 0, 2))[1] ?? 0;
                $firstCol = unpack('v', substr($payload, 2, 2))[1] ?? 0;
                $lastCol = unpack('v', substr($payload, $size - 2, 2))[1] ?? $firstCol;
                $cursor = 4;
                for ($col = $firstCol; $col <= $lastCol; $col++) {
                    $xf = unpack('v', substr($payload, $cursor, 2))[1] ?? 0;
                    $rk = unpack('V', substr($payload, $cursor + 2, 4))[1] ?? 0;
                    $this->put($grid, $row, $col, $this->numericCell($this->rkToFloat($rk), isset($dateXfs[$xf])));
                    $cursor += 6;
                }
            }
        }

        if ($grid === []) {
            return [];
        }

        $lastRow = max(array_keys($grid));
        if ($this->maxRows !== null) {
            $lastRow = min($lastRow, $this->maxRows - 1);
        }
        $rows = [];
        for ($row = 0; $row <= $lastRow; $row++) {
            $cells = $grid[$row] ?? [];
            if ($cells === []) {
                $rows[] = [];

                continue;
            }
            $dense = [];
            $width = max(array_keys($cells)) + 1;
            for ($col = 0; $col < $width; $col++) {
                $dense[] = $cells[$col] ?? '';
            }
            $rows[] = $dense;
        }

        return $rows;
    }

    /**
     * @param  array<int, array<int, string>>  $grid
     */
    private function put(array &$grid, int $row, int $col, string $value): void
    {
        if (($this->maxRows !== null && $row >= $this->maxRows) || $col >= self::MAX_COLS) {
            return;
        }
        $grid[$row] ??= [];
        $grid[$row][$col] = trim($value);
    }

    private function rkToFloat(int $rk): float
    {
        $multiplied = ($rk & 0x01) === 0x01;
        $isInt = ($rk & 0x02) === 0x02;
        if ($isInt) {
            $value = $rk >> 2;
            if ($value >= 0x20000000) {
                $value -= 0x40000000;
            }
        } else {
            $packed = pack('V2', 0, $rk & 0xFFFFFFFC);
            $value = unpack('e', $packed)[1] ?? 0.0;
        }

        return $multiplied ? ((float) $value) / 100 : (float) $value;
    }

    private function numericCell(float $number, bool $isDate): string
    {
        if ($isDate) {
            $days = (int) floor($number);
            $unix = ($days - 25569) * 86400;
            $fraction = $number - $days;
            if ($fraction > 0.0000001) {
                return gmdate('Y-m-d H:i:s', $unix + (int) round($fraction * 86400));
            }

            return gmdate('Y-m-d', $unix);
        }

        if (abs($number - round($number)) < 0.0000001) {
            return (string) (int) round($number);
        }

        return rtrim(rtrim(sprintf('%.8F', $number), '0'), '.');
    }

    private function isDateFormat(int $format): bool
    {
        return ($format >= 14 && $format <= 22) || ($format >= 45 && $format <= 47) || $format === 164;
    }
}
