<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Support;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * Unwrap the official ULIP VAHAN/04 envelope and keep documented RC fields.
 */
final class VahanResponseSupport
{
    /**
     * Official camelCase RC fields from VAHAN Integration Requirement Document Version 7.0.
     *
     * @var list<string>
     */
    private const RC_FIELDS = [
        'rcInsurancePolicyNo',
        'rcFinancer',
        'rcStatus',
        'rcUnldWt',
        'rcManuMonthYr',
        'rcSeatCap',
        'rcInsuranceUpto',
        'rcInsuranceComp',
        'rcSaleAmt',
        'rcPresentAddress',
        'rcBodyTypeDesc',
        'rcTaxUpto',
        'rcPurchaseDt',
        'rcFuelDesc',
        'rcRegisteredAt',
        'rcPermanentAddress',
        'rcPuccUpto',
        'rcMakerDesc',
        'rcRegnDt',
        'rcColor',
        'rcMakerModel',
        'rcVhClassDesc',
        'rcVhType',
        'rcFitUpto',
        'rcNoCyl',
        'rcRegnNo',
        'rcWheelbase',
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
            return self::looksLikeRcPayload($raw) ? $raw : null;
        }

        $payload = $item['response'] ?? null;
        if (is_string($payload) && $payload !== '') {
            $decoded = json_decode($payload, true);
            $payload = is_array($decoded) ? $decoded : null;
        }

        return is_array($payload) ? $payload : null;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    public static function looksLikeRcPayload(array $body): bool
    {
        foreach (self::RC_FIELDS as $field) {
            if (array_key_exists($field, $body)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  array<string, mixed>|null  $body
     */
    public static function isNoDataEnvelope(array $raw, ?array $body = null): bool
    {
        $item = self::firstGatewayItem($raw) ?? [];
        $message = $item['message'] ?? ($body['message'] ?? null);
        $code = null;
        $text = null;

        if (is_array($message)) {
            $code = $message['code'] ?? null;
            $text = $message['text'] ?? null;
        } elseif (is_string($message)) {
            $text = $message;
        }

        if ((string) $code === 'NO_DATA_FOUND' || (string) ($body['code'] ?? '') === 'NO_DATA_FOUND') {
            return true;
        }

        if (self::textContainsNoData((string) $text)) {
            return true;
        }

        $statusMessage = self::text($body['statusMessage'] ?? ($item['statusMessage'] ?? null));

        return self::textContainsNoData((string) $statusMessage);
    }

    public static function textContainsNoData(string $text): bool
    {
        $haystack = strtolower(trim($text));

        return $haystack !== '' && (
            str_contains($haystack, 'vehicle details not found')
            || str_contains($haystack, 'code 231')
            || str_contains($haystack, 'no data found')
        );
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, string|null>
     */
    public static function normalize(array $body, string $requestedVehicle): array
    {
        $normalized = [];
        foreach (self::RC_FIELDS as $field) {
            $normalized[$field] = self::text($body[$field] ?? null);
        }

        $normalized['vehicle_number'] = $normalized['rcRegnNo'] ?? $requestedVehicle;

        return $normalized;
    }

    public static function toIsoDate(mixed $value): ?string
    {
        $text = self::text($value);
        if ($text === null) {
            return null;
        }

        foreach (['d-M-Y', 'j-M-Y', 'd/m/Y', 'Y-m-d', 'M j Y g:iA', 'M j Y g:i A', 'M d Y'] as $format) {
            try {
                $parsed = CarbonImmutable::createFromFormat('!'.$format, $text);
            } catch (Throwable) {
                continue;
            }

            if ($parsed instanceof CarbonImmutable && $parsed->format($format) === $text) {
                return $parsed->toDateString();
            }
        }

        return null;
    }

    public static function manufactureYear(mixed $value): ?int
    {
        $text = self::text($value);
        if ($text === null) {
            return null;
        }

        if (preg_match('/^(?:0?[1-9]|1[0-2])\/(\d{4})$/', $text, $matches) === 1) {
            return (int) $matches[1];
        }

        if (preg_match('/^(\d{4})$/', $text, $matches) === 1) {
            return (int) $matches[1];
        }

        return null;
    }

    public static function text(mixed $value): ?string
    {
        $normalized = UlipNullish::normalize($value);
        if (! is_string($normalized) && ! is_numeric($normalized)) {
            return null;
        }

        $text = trim((string) $normalized);

        return $text === '' ? null : $text;
    }
}
