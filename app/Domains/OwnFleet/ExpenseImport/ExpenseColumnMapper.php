<?php

declare(strict_types=1);

namespace App\Domains\OwnFleet\ExpenseImport;

use App\Domains\OwnFleet\ExpenseImport\Enums\ExpenseImportKind;
use Illuminate\Validation\ValidationException;

final class ExpenseColumnMapper
{
    private const HEADER_SCAN_ROWS = 40;

    public function __construct(
        private readonly ExpenseImportFieldCatalog $catalog = new ExpenseImportFieldCatalog,
    ) {}

    /**
     * @param  list<list<string>>  $grid
     * @return array{header_row: int, headers: list<string>, column_map: array<string, int>}
     */
    public function detect(array $grid, ExpenseImportKind $kind, ?int $forcedHeaderRow = null): array
    {
        if ($forcedHeaderRow !== null) {
            $headers = $grid[$forcedHeaderRow] ?? [];

            return [
                'header_row' => $forcedHeaderRow,
                'headers' => $headers,
                'column_map' => $this->suggest($headers, $kind),
            ];
        }

        $best = ['header_row' => 0, 'headers' => $grid[0] ?? [], 'column_map' => []];
        $bestScore = 0;
        foreach (array_slice($grid, 0, self::HEADER_SCAN_ROWS) as $index => $row) {
            $map = $this->suggest($row, $kind);
            $score = count($map) + (isset($map['transaction_date']) ? 2 : 0);
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = ['header_row' => $index, 'headers' => $row, 'column_map' => $map];
            }
        }

        return $best;
    }

    /**
     * @param  list<string>  $headers
     * @return array<string, int>
     */
    public function suggest(array $headers, ExpenseImportKind $kind): array
    {
        $normalized = array_map($this->normalizeHeader(...), $headers);
        $aliases = $this->catalog->aliases($kind);
        $map = [];

        foreach ($aliases as $field => $candidates) {
            foreach ($candidates as $alias) {
                $index = array_search($alias, $normalized, true);
                if ($index !== false && ! in_array($index, $map, true)) {
                    $map[$field] = $index;
                    break;
                }
            }
        }

        foreach ($aliases as $field => $candidates) {
            if (isset($map[$field])) {
                continue;
            }
            $index = $this->partialMatch($normalized, $candidates, $map);
            if ($index !== null) {
                $map[$field] = $index;
            }
        }

        return $map;
    }

    /**
     * @param  list<string>  $headers
     * @param  array<string, int>  $map
     * @return array<string, int>
     */
    public function filters(array $headers, array $map): array
    {
        $normalized = array_map($this->normalizeHeader(...), $headers);
        $filters = [];
        foreach ($this->catalog->filterAliases() as $field => $candidates) {
            foreach ($candidates as $alias) {
                $index = array_search($alias, $normalized, true);
                if ($index !== false && ! in_array($index, $map, true)) {
                    $filters[$field] = $index;
                    break;
                }
            }
        }

        return $filters;
    }

    /**
     * @param  array<string, mixed>  $map
     * @param  list<string>  $headers
     * @return array<string, int>
     */
    public function sanitize(array $map, ExpenseImportKind $kind, array $headers): array
    {
        $allowed = array_column($this->catalog->fields($kind), 'key');
        $clean = [];
        foreach ($map as $field => $index) {
            if (! in_array($field, $allowed, true) || $index === null || $index === '') {
                continue;
            }
            $column = (int) $index;
            if (! array_key_exists($column, $headers)) {
                throw ValidationException::withMessages(['column_map' => 'A mapped column is outside the uploaded file.']);
            }
            if (in_array($column, $clean, true)) {
                throw ValidationException::withMessages(['column_map' => 'Each file column can be mapped only once.']);
            }
            $clean[$field] = $column;
        }

        return $clean;
    }

    /**
     * @param  array<string, int>  $map
     */
    public function missingRequirement(array $map, ExpenseImportKind $kind, bool $hasDefaultVehicle = false): ?string
    {
        if (! isset($map['transaction_date'])) {
            return 'Map the Date & Time column.';
        }
        if (! isset($map['vehicle']) && ! $hasDefaultVehicle) {
            return 'Map the Vehicle Number column or choose a vehicle for this file.';
        }
        if ($kind === ExpenseImportKind::Fastag && ! isset($map['amount'])) {
            return 'Map the Amount column.';
        }
        if ($kind === ExpenseImportKind::Fuel && ! isset($map['amount']) && ! (isset($map['litres']) && isset($map['rate']))) {
            return 'Map Amount, or both Litres and Rate.';
        }

        return null;
    }

    /**
     * @param  list<string>  $headers
     * @param  list<string>  $candidates
     * @param  array<string, int>  $map
     */
    private function partialMatch(array $headers, array $candidates, array $map): ?int
    {
        foreach ($candidates as $alias) {
            if (strlen($alias) < 7) {
                continue;
            }
            foreach ($headers as $index => $header) {
                if ($header !== '' && ! in_array($index, $map, true) && str_contains($header, $alias)) {
                    return $index;
                }
            }
        }

        return null;
    }

    private function normalizeHeader(string $header): string
    {
        $header = strtolower($header);
        $header = preg_replace('/\((?:inr|rs\.?|₹|l|ltrs?|litres?|liters?|inr\/l|rs\/l)\)/u', '', $header) ?? $header;

        return preg_replace('/[^a-z0-9]/', '', $header) ?? '';
    }
}
