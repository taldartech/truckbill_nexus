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
        $failure = self::providerFailure($raw);
        if ($failure !== null) {
            return false;
        }

        $normalized = self::normalizeEnvelope($raw);

        $candidates = [
            $normalized['message'] ?? null,
            $normalized['status'] ?? null,
            $normalized['statusMessage'] ?? null,
            $normalized['error'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && stripos($candidate, 'no data') !== false) {
                return true;
            }
        }

        if (isset($normalized['data']) && is_array($normalized['data']) && $normalized['data'] === []) {
            $message = (string) ($normalized['message'] ?? '');
            if (stripos($message, 'no data') !== false || $message === '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Detect ULIP gateway / third-party failures wrapped in HTTP 200 envelopes.
     *
     * @param  array<string, mixed>  $raw
     * @return array{message: string, classification: string}|null
     */
    public static function providerFailure(array $raw): ?array
    {
        $items = self::gatewayResultItems($raw);
        foreach ($items as $item) {
            $status = strtoupper((string) ($item['responseStatus'] ?? $item['status'] ?? ''));
            if ($status === 'ERROR' || $status === 'FAILED' || $status === 'FAILURE') {
                $text = self::extractMessageText($item['message'] ?? null)
                    ?? 'ULIP MCA provider returned an error.';

                return [
                    'message' => $text,
                    'classification' => self::classificationFromMessage($text),
                ];
            }
        }

        $outerError = $raw['error'] ?? null;
        if (is_string($outerError) && ! in_array(strtolower($outerError), ['false', '0', ''], true)) {
            $text = self::extractMessageText($raw['message'] ?? $outerError) ?? 'ULIP MCA provider returned an error.';

            return [
                'message' => $text,
                'classification' => self::classificationFromMessage($text),
            ];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return list<array<string, mixed>>
     */
    public static function dataRows(array $raw): array
    {
        $normalized = self::normalizeEnvelope($raw);
        $data = $normalized['data'] ?? $normalized['Data'] ?? [];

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
        if (isset($row['COMPANY_NAME']) || isset($row['company_name'])) {
            return false;
        }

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

    /**
     * Normalize mock (`data`) and live ULIP gateway (`response[]`) envelopes.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    public static function normalizeEnvelope(array $raw): array
    {
        if (isset($raw['data']) || isset($raw['Data'])) {
            return $raw;
        }

        $items = self::gatewayResultItems($raw);
        if ($items === []) {
            return $raw;
        }

        $rows = [];
        foreach ($items as $item) {
            $payload = $item['response'] ?? null;
            if ($payload === null) {
                continue;
            }

            if (is_array($payload)) {
                if (isset($payload['data']) && is_array($payload['data'])) {
                    $payload = $payload['data'];
                }

                if (array_is_list($payload)) {
                    foreach ($payload as $row) {
                        if (is_array($row)) {
                            $rows[] = $row;
                        }
                    }

                    continue;
                }

                $rows[] = $payload;
            }
        }

        return [
            'message' => (string) ($raw['message'] ?? ''),
            'data' => $rows,
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return list<array<string, mixed>>
     */
    private static function gatewayResultItems(array $raw): array
    {
        $response = $raw['response'] ?? null;
        if (! is_array($response)) {
            return [];
        }

        if (array_is_list($response)) {
            $items = [];
            foreach ($response as $item) {
                if (is_array($item)) {
                    $items[] = $item;
                }
            }

            return $items;
        }

        // Single gateway object (not typical for MCA lists).
        if (isset($response['responseStatus']) || array_key_exists('response', $response)) {
            return [$response];
        }

        return [];
    }

    private static function extractMessageText(mixed $message): ?string
    {
        if (is_string($message) && trim($message) !== '') {
            return trim($message);
        }

        if (is_array($message)) {
            foreach (['text', 'message', 'description'] as $key) {
                if (isset($message[$key]) && is_string($message[$key]) && trim($message[$key]) !== '') {
                    return trim($message[$key]);
                }
            }
        }

        return null;
    }

    private static function classificationFromMessage(string $message): string
    {
        $lower = strtolower($message);
        if (str_contains($lower, 'time out') || str_contains($lower, 'timeout')) {
            return 'timeout';
        }

        return 'provider_error';
    }
}
