<?php

namespace App\Support\Audit;

use Illuminate\Support\Carbon;

/**
 * Structured field-level diff for audit before/after payloads.
 *
 * Nested lists use stable row identities (id / uuid / key / code / number)
 * when available so reordered rows do not appear as wholesale replacements.
 */
final class AuditChangeDiff
{
    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     * @return array{
     *     previous: array<string, mixed>|null,
     *     revised: array<string, mixed>|null,
     *     added: list<array{path: string, previous: mixed, revised: mixed}>,
     *     removed: list<array{path: string, previous: mixed, revised: mixed}>,
     *     modified: list<array{path: string, previous: mixed, revised: mixed}>,
     *     rows: list<array{path: string, previous: mixed, revised: mixed, kind: string}>,
     *     changed_fields: list<string>,
     *     changed_field_count: int
     * }
     */
    public function diff(?array $before, ?array $after): array
    {
        $normalizedBefore = $this->normalizeValue($before);
        $normalizedAfter = $this->normalizeValue($after);

        $beforeMap = is_array($normalizedBefore) ? $this->flatten($normalizedBefore) : [];
        $afterMap = is_array($normalizedAfter) ? $this->flatten($normalizedAfter) : [];

        $paths = array_values(array_unique(array_merge(array_keys($beforeMap), array_keys($afterMap))));
        sort($paths);

        $added = [];
        $removed = [];
        $modified = [];
        $rows = [];
        $changedFields = [];

        foreach ($paths as $path) {
            $hasBefore = array_key_exists($path, $beforeMap);
            $hasAfter = array_key_exists($path, $afterMap);
            $previous = $hasBefore ? $beforeMap[$path] : null;
            $revised = $hasAfter ? $afterMap[$path] : null;

            if (! $hasBefore && $hasAfter) {
                $row = [
                    'path' => $path,
                    'previous' => null,
                    'revised' => $revised,
                    'kind' => 'added',
                ];
                $added[] = $row;
                $rows[] = $row;
                $changedFields[] = $path;

                continue;
            }

            if ($hasBefore && ! $hasAfter) {
                $row = [
                    'path' => $path,
                    'previous' => $previous,
                    'revised' => null,
                    'kind' => 'removed',
                ];
                $removed[] = $row;
                $rows[] = $row;
                $changedFields[] = $path;

                continue;
            }

            if ($this->valuesEqual($previous, $revised)) {
                continue;
            }

            $row = [
                'path' => $path,
                'previous' => $previous,
                'revised' => $revised,
                'kind' => 'modified',
            ];
            $modified[] = $row;
            $rows[] = $row;
            $changedFields[] = $path;
        }

        return [
            'previous' => is_array($normalizedBefore) ? $normalizedBefore : null,
            'revised' => is_array($normalizedAfter) ? $normalizedAfter : null,
            'added' => $added,
            'removed' => $removed,
            'modified' => $modified,
            'rows' => $rows,
            'changed_fields' => $changedFields,
            'changed_field_count' => count($changedFields),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function flatten(array $payload, string $prefix = ''): array
    {
        $flat = [];

        if ($this->isList($payload)) {
            $indexed = $this->indexList(array_values($payload));
            foreach ($indexed as $identity => $value) {
                $path = $prefix === '' ? (string) $identity : $prefix.'.'.$identity;
                if (is_array($value)) {
                    $flat = array_merge($flat, $this->flatten($value, $path));
                } else {
                    $flat[$path] = $value;
                }
            }

            return $flat;
        }

        foreach ($payload as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            if (is_array($value)) {
                $flat = array_merge($flat, $this->flatten($value, $path));
            } else {
                $flat[$path] = $value;
            }
        }

        return $flat;
    }

    public function present(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }

        if (is_int($value) || is_float($value)) {
            return $this->looksLikeMoneyKey('') ? $this->formatMoney($value) : $value;
        }

        if (! is_string($value)) {
            return $value;
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return '';
        }

        if ($this->looksLikeDate($trimmed)) {
            return $this->formatDate($trimmed);
        }

        if ($this->looksLikeMoneyString($trimmed)) {
            return $this->formatMoney($trimmed);
        }

        if (in_array(strtolower($trimmed), ['true', 'false', '1', '0'], true) && $this->isBooleanish($trimmed)) {
            return in_array(strtolower($trimmed), ['true', '1'], true) ? 'Yes' : 'No';
        }

        return $value;
    }

    public function presentAtPath(string $path, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        if (is_bool($value) || $this->pathSuggestsBool($path)) {
            if (is_bool($value)) {
                return $value ? 'Yes' : 'No';
            }
            if (is_string($value) && $this->isBooleanish($value)) {
                return in_array(strtolower(trim($value)), ['true', '1', 'yes'], true) ? 'Yes' : 'No';
            }
        }

        if ($this->pathSuggestsMoney($path)) {
            if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
                return $this->formatMoney($value);
            }
        }

        if ($this->pathSuggestsDate($path) && is_string($value)) {
            return $this->formatDate($value);
        }

        return $this->present($value);
    }

    /**
     * Re-present flattened diff rows with path-aware formatting.
     *
     * @param  array{
     *     previous: array<string, mixed>|null,
     *     revised: array<string, mixed>|null,
     *     added: list<array{path: string, previous: mixed, revised: mixed}>,
     *     removed: list<array{path: string, previous: mixed, revised: mixed}>,
     *     modified: list<array{path: string, previous: mixed, revised: mixed}>,
     *     rows: list<array{path: string, previous: mixed, revised: mixed, kind: string}>,
     *     changed_fields: list<string>,
     *     changed_field_count: int
     * }  $diff
     * @return array{
     *     previous: array<string, mixed>|null,
     *     revised: array<string, mixed>|null,
     *     added: list<array{path: string, previous: mixed, revised: mixed}>,
     *     removed: list<array{path: string, previous: mixed, revised: mixed}>,
     *     modified: list<array{path: string, previous: mixed, revised: mixed}>,
     *     rows: list<array{path: string, previous: mixed, revised: mixed, kind: string}>,
     *     changed_fields: list<string>,
     *     changed_field_count: int
     * }
     */
    public function withPresentedRows(array $diff): array
    {
        $mapRow = function (array $row): array {
            $path = (string) $row['path'];

            return [
                'path' => $path,
                'previous' => array_key_exists('previous', $row)
                    ? $this->presentAtPath($path, $row['previous'])
                    : null,
                'revised' => array_key_exists('revised', $row)
                    ? $this->presentAtPath($path, $row['revised'])
                    : null,
                'kind' => (string) ($row['kind'] ?? 'modified'),
            ];
        };

        $rows = array_map($mapRow, $diff['rows']);
        $added = array_values(array_filter($rows, fn (array $row): bool => $row['kind'] === 'added'));
        $removed = array_values(array_filter($rows, fn (array $row): bool => $row['kind'] === 'removed'));
        $modified = array_values(array_filter($rows, fn (array $row): bool => $row['kind'] === 'modified'));

        return [
            ...$diff,
            'rows' => $rows,
            'added' => $added,
            'removed' => $removed,
            'modified' => $modified,
        ];
    }

    private function normalizeValue(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            $trimmed = trim($value);

            return $trimmed === '' ? null : $trimmed;
        }

        if (is_array($value)) {
            $normalized = [];
            foreach ($value as $key => $child) {
                $normalizedChild = $this->normalizeValue($child);
                if ($normalizedChild === null && ! is_bool($child) && $child !== 0 && $child !== 0.0 && $child !== '0') {
                    // Preserve explicit null removals only when key exists in sibling maps via flatten.
                    $normalized[$key] = null;

                    continue;
                }
                $normalized[$key] = $normalizedChild;
            }

            return $normalized;
        }

        return $value;
    }

    /**
     * @param  list<mixed>  $list
     * @return array<string, mixed>
     */
    private function indexList(array $list): array
    {
        $indexed = [];
        $used = [];

        foreach ($list as $offset => $item) {
            $identity = $this->stableIdentity($item, (string) $offset);
            $base = $identity;
            $suffix = 1;
            while (isset($used[$identity])) {
                $identity = $base.'#'.$suffix;
                $suffix++;
            }
            $used[$identity] = true;
            $indexed[$identity] = $item;
        }

        return $indexed;
    }

    private function stableIdentity(mixed $item, string $fallback): string
    {
        if (! is_array($item)) {
            return $fallback;
        }

        foreach (['id', 'uuid', 'key', 'code', 'number', 'sku', 'name'] as $candidate) {
            if (! array_key_exists($candidate, $item)) {
                continue;
            }
            $value = $item[$candidate];
            if (is_scalar($value) && trim((string) $value) !== '') {
                return $candidate.':'.trim((string) $value);
            }
        }

        return $fallback;
    }

    /**
     * @param  array<mixed>  $value
     */
    private function isList(array $value): bool
    {
        if ($value === []) {
            return true;
        }

        return array_keys($value) === range(0, count($value) - 1);
    }

    private function valuesEqual(mixed $left, mixed $right): bool
    {
        $leftNorm = $this->normalizeComparable($left);
        $rightNorm = $this->normalizeComparable($right);

        return $leftNorm === $rightNorm;
    }

    private function normalizeComparable(mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return null;
            }
            if (is_numeric($trimmed)) {
                return (string) (0 + $trimmed);
            }

            return $trimmed;
        }

        return $value;
    }

    private function formatMoney(int|float|string $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    private function formatDate(string $value): string
    {
        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            return $value;
        }
    }

    private function looksLikeDate(string $value): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}(:\d{2})?)?/', $value);
    }

    private function looksLikeMoneyString(string $value): bool
    {
        return (bool) preg_match('/^-?\d+(\.\d{1,4})$/', $value);
    }

    private function looksLikeMoneyKey(string $path): bool
    {
        return $this->pathSuggestsMoney($path);
    }

    private function pathSuggestsMoney(string $path): bool
    {
        $haystack = strtolower($path);

        return str_contains($haystack, 'amount')
            || str_contains($haystack, 'freight')
            || str_contains($haystack, 'total')
            || str_contains($haystack, 'balance')
            || str_contains($haystack, 'price')
            || str_contains($haystack, 'rate')
            || str_contains($haystack, 'tds')
            || str_contains($haystack, 'gst')
            || str_contains($haystack, 'tax')
            || str_ends_with($haystack, '_inr');
    }

    private function pathSuggestsDate(string $path): bool
    {
        $haystack = strtolower($path);

        return str_contains($haystack, 'date')
            || str_contains($haystack, '_at')
            || str_ends_with($haystack, 'on');
    }

    private function pathSuggestsBool(string $path): bool
    {
        $haystack = strtolower($path);

        return str_starts_with($haystack, 'is_')
            || str_starts_with($haystack, 'has_')
            || str_contains($haystack, 'enabled')
            || str_contains($haystack, 'active');
    }

    private function isBooleanish(string $value): bool
    {
        return in_array(strtolower(trim($value)), ['true', 'false', '1', '0', 'yes', 'no'], true);
    }
}
