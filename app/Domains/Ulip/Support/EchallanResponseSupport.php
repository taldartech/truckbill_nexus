<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Support;

/**
 * Unwrap the official ULIP ECHALLAN_01 envelope and map documented challan fields.
 */
final class EchallanResponseSupport
{
    /**
     * Official snake_case fields, plus the documented rto_distric_name spelling.
     *
     * @var array<string, string>
     */
    private const CHALLAN_FIELDS = [
        'challan_no' => 'challan_no',
        'challan_status' => 'challan_status',
        'challan_date_time' => 'challan_date_time',
        'challan_place' => 'challan_place',
        'state_code' => 'state_code',
        'department' => 'department',
        'owner_name' => 'owner_name',
        'name_of_violator' => 'name_of_violator',
        'driver_name' => 'driver_name',
        'dl_no' => 'dl_no',
        'fine_imposed' => 'fine_imposed',
        'amount_of_fine_imposed' => 'amount_of_fine_imposed',
        'received_amount' => 'received_amount',
        'receipt_no' => 'receipt_no',
        'remark' => 'remark',
        'sent_to_reg_court' => 'sent_to_reg_court',
        'sent_to_virtual_court' => 'sent_to_virtual_court',
        'sent_to_court_on' => 'sent_to_court_on',
        'date_of_proceeding' => 'date_of_proceeding',
        'court_name' => 'court_name',
        'court_address' => 'court_address',
        'rto_distric_name' => 'rto_distric_name',
        'document_impounded' => 'document_impounded',
    ];

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>|null
     */
    public static function firstGatewayItem(array $raw): ?array
    {
        $response = $raw['response'] ?? null;
        if (! is_array($response)) {
            return null;
        }

        if (array_is_list($response)) {
            $first = $response[0] ?? null;

            return is_array($first) ? $first : null;
        }

        if (isset($response['responseStatus']) || array_key_exists('response', $response)) {
            return $response;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>|null
     */
    public static function unwrapBody(array $raw): ?array
    {
        $item = self::firstGatewayItem($raw);
        if ($item === null) {
            return self::looksLikeChallanPayload($raw) ? $raw : null;
        }

        $payload = self::decodePayload($item['response'] ?? null);
        if ($payload === null) {
            return null;
        }

        $data = $payload['data'] ?? null;
        if (is_array($data) && self::looksLikeChallanPayload($data)) {
            return array_merge($data, [
                'status' => $payload['status'] ?? ($data['status'] ?? null),
                'message' => $payload['message'] ?? ($data['message'] ?? null),
            ]);
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    public static function looksLikeChallanPayload(array $body): bool
    {
        return isset($body['Pending_data'])
            || isset($body['Disposed_data'])
            || isset($body['pending_data'])
            || isset($body['disposed_data']);
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  array<string, mixed>|null  $body
     */
    public static function isNoDataEnvelope(array $raw, ?array $body = null): bool
    {
        $item = self::firstGatewayItem($raw) ?? [];
        $inner = is_array($item['response'] ?? null) ? $item['response'] : [];
        $body ??= [];

        $codes = [
            $inner['code'] ?? null,
            $body['code'] ?? null,
        ];
        foreach ($codes as $code) {
            if ((string) $code === '305') {
                return true;
            }
        }

        $candidates = [
            $inner['message'] ?? null,
            $body['message'] ?? null,
            $item['message'] ?? null,
        ];
        foreach ($candidates as $candidate) {
            $text = self::messageText($candidate);
            if ($text !== null && self::messageLooksLikeNoData($text)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public static function normalize(array $body, string $requestedVehicle): array
    {
        $pending = self::normalizeChallanList($body['Pending_data'] ?? $body['pending_data'] ?? []);
        $disposed = self::normalizeChallanList($body['Disposed_data'] ?? $body['disposed_data'] ?? []);

        return [
            'vehicle_number' => $requestedVehicle,
            'status' => self::text($body['status'] ?? null),
            'message' => self::text($body['message'] ?? null),
            'pending_count' => count($pending),
            'disposed_count' => count($disposed),
            'pending' => $pending,
            'disposed' => $disposed,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function normalizeChallanList(mixed $rows): array
    {
        if (! is_array($rows)) {
            return [];
        }

        $normalized = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $filtered = self::filterChallan($row);
            if ($filtered !== []) {
                $normalized[] = $filtered;
            }
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function filterChallan(array $row): array
    {
        $filtered = [];
        foreach (self::CHALLAN_FIELDS as $source => $target) {
            if (! array_key_exists($source, $row)) {
                continue;
            }
            $filtered[$target] = self::fieldValue($row[$source]);
        }

        $offences = [];
        $rawOffences = $row['offence_details'] ?? [];
        if (is_array($rawOffences)) {
            foreach ($rawOffences as $offence) {
                if (! is_array($offence)) {
                    continue;
                }
                $act = self::text($offence['act'] ?? null);
                $name = self::text($offence['name'] ?? null);
                if ($act === null && $name === null) {
                    continue;
                }
                $offences[] = ['act' => $act, 'name' => $name];
            }
        }
        $filtered['offence_details'] = $offences;

        return $filtered;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function decodePayload(mixed $payload): ?array
    {
        if (is_string($payload) && trim($payload) !== '') {
            try {
                $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return null;
            }
            $payload = $decoded;
        }

        return is_array($payload) ? $payload : null;
    }

    private static function messageText(mixed $message): ?string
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

    private static function messageLooksLikeNoData(string $message): bool
    {
        $lower = strtolower($message);

        return str_contains($lower, 'no records found')
            || str_contains($lower, 'no record');
    }

    private static function fieldValue(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            $trimmed = trim($value);

            return $trimmed === '' ? null : $trimmed;
        }

        return $value;
    }

    private static function text(mixed $value): ?string
    {
        $normalized = self::fieldValue($value);
        if ($normalized === null || is_bool($normalized)) {
            return null;
        }

        $text = trim((string) $normalized);

        return $text === '' ? null : $text;
    }
}
