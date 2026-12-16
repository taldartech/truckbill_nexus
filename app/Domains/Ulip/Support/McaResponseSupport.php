<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Support;

final class McaResponseSupport
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public static function isNoDataEnvelope(array $raw): bool
    {
        $candidates = [
            $raw['message'] ?? null,
            $raw['status'] ?? null,
            $raw['statusMessage'] ?? null,
            $raw['error'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && stripos($candidate, 'no data') !== false) {
                return true;
            }
        }

        if (isset($raw['data']) && is_array($raw['data']) && $raw['data'] === []) {
            $message = (string) ($raw['message'] ?? '');
            if (stripos($message, 'no data') !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return list<array<string, mixed>>
     */
    public static function dataRows(array $raw): array
    {
        $data = $raw['data'] ?? $raw['Data'] ?? [];

        if (! is_array($data)) {
            return [];
        }

        if ($data === []) {
            return [];
        }

        if (array_is_list($data)) {
            /** @var list<array<string, mixed>> $rows */
            $rows = [];
            foreach ($data as $row) {
                if (is_array($row)) {
                    $rows[] = UlipNullish::normalizeArray($row);
                }
            }

            return $rows;
        }

        return [UlipNullish::normalizeArray($data)];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public static function isBalanceSheetRow(array $row): bool
    {
        $needles = ['BALANCESHEET', 'BALANCE_SHEET', 'FIN_YEAR', 'TURNOVER', 'NETWORTH'];
        foreach (array_keys($row) as $key) {
            $upper = strtoupper((string) $key);
            foreach ($needles as $needle) {
                if (str_contains($upper, $needle)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $permittedFields
     * @return array<string, mixed>
     */
    public static function filterFields(array $data, array $permittedFields): array
    {
        if ($permittedFields === []) {
            return $data;
        }

        $permitted = array_fill_keys($permittedFields, true);
        $filtered = [];
        foreach ($data as $key => $value) {
            if (isset($permitted[$key])) {
                $filtered[$key] = $value;
            }
        }

        return $filtered;
    }
}
