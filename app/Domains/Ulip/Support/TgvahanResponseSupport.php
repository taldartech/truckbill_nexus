<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Support;

use Carbon\CarbonImmutable;
use SimpleXMLElement;
use Throwable;

/**
 * Unwrap the official ULIP TGVAHAN/01 envelope and keep documented TG RC fields.
 */
final class TgvahanResponseSupport
{
    /**
     * Official TGVAHAN/01 fields from Telangana VAHAN Integration Requirement Document Version 2.0.
     *
     * @var list<string>
     */
    private const RC_FIELDS = [
        'Regn_No',
        'RegistrationDate',
        'Chassis_No',
        'Engine_No',
        'Vehicle_Classdesc',
        'Maker_Name',
        'Model_Desc',
        'Body_Type',
        'Fuel',
        'Color',
        'FC_Validity',
        'rc_np_upto',
        'Tax_Validity',
        'rc_norms_desc',
        'FinancerName',
        'Insurance_CmpyName',
        'Insurance_No',
        'Insurance_Validity',
        'IssuePlace',
        'RcStatus',
        'Make_Yr',
        'ULW',
        'GVW',
        'NumberofCylinder',
        'CubicCapacity',
        'SeatingCapacity',
        'SleeperCapacity',
        'StandCapacity',
        'WheelBase',
        'rc_np_issued_by',
        'OwnerSerialNo',
        'VehicleType',
        'PUCCVALIDFROM',
        'PUCCVALIDTO',
        'PERMITNO',
        'Permit_Validity',
        'PERMIT_TYPE',
        'TheftStatus',
        'RCValid_Upto',
        'Office_Code',
        'Vehicle_ClassID',
        'Approved_Date',
        'RCPurchaseDt',
        'NOCStay_Perd',
        'NOCIssueDt',
        'NOCTOOFFICE',
    ];

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>|null
     */
    public static function firstGatewayItem(array $raw): ?array
    {
        return VahanResponseSupport::firstGatewayItem($raw);
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, string|null>|null
     */
    public static function unwrapBody(array $raw): ?array
    {
        $item = self::firstGatewayItem($raw);
        if ($item === null) {
            return null;
        }

        $payload = $item['response'] ?? null;
        if (is_array($payload)) {
            return self::fieldsFromArray($payload);
        }

        if (! is_string($payload) || trim($payload) === '') {
            return null;
        }

        return self::fieldsFromXml($payload);
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  array<string, string|null>|null  $body
     */
    public static function isNoDataEnvelope(array $raw, ?array $body = null): bool
    {
        $item = self::firstGatewayItem($raw) ?? [];
        $payload = $item['response'] ?? null;
        $xml = is_string($payload) ? $payload : '';
        $body ??= is_string($payload) || is_array($payload) ? (self::unwrapBody($raw) ?? []) : [];

        $isError = strtoupper(trim((string) ($body['isError'] ?? '')));
        if ($isError === 'Y') {
            return true;
        }

        $errorMessage = strtolower(trim((string) ($body['errorMessage'] ?? '')));
        if ($errorMessage !== '' && str_contains($errorMessage, 'no data found')) {
            return true;
        }

        if ($xml !== '' && preg_match('/<isError>\s*Y\s*<\/isError>/i', $xml) === 1) {
            return true;
        }

        $regnNo = VahanResponseSupport::text($body['Regn_No'] ?? null);

        return $body !== [] && $regnNo === null && $isError !== 'N';
    }

    /**
     * @param  array<string, string|null>  $body
     * @return array<string, string|null>
     */
    public static function normalize(array $body, string $requestedVehicle): array
    {
        $normalized = [];
        foreach (self::RC_FIELDS as $field) {
            $normalized[$field] = VahanResponseSupport::text($body[$field] ?? null);
        }

        $normalized['isError'] = VahanResponseSupport::text($body['isError'] ?? null);
        $normalized['errorMessage'] = VahanResponseSupport::text($body['errorMessage'] ?? null);
        $normalized['vehicle_number'] = $normalized['Regn_No'] ?? $requestedVehicle;

        return $normalized;
    }

    public static function toIsoDate(mixed $value): ?string
    {
        $iso = VahanResponseSupport::toIsoDate($value);
        if ($iso !== null) {
            return $iso;
        }

        $text = VahanResponseSupport::text($value);
        if ($text === null) {
            return null;
        }

        foreach (['M j Y g:iA', 'M j Y g:i A', 'M d Y g:iA', 'M d Y'] as $format) {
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
        $year = VahanResponseSupport::manufactureYear($value);
        if ($year !== null) {
            return $year;
        }

        $iso = self::toIsoDate($value);
        if ($iso === null) {
            return null;
        }

        return (int) substr($iso, 0, 4);
    }

    public static function isTelanganaVehicle(string $normalizedVehicle): bool
    {
        return str_starts_with($normalizedVehicle, 'TG');
    }

    /**
     * @return array<string, string|null>|null
     */
    private static function fieldsFromXml(string $xml): ?array
    {
        $previous = libxml_use_internal_errors(true);

        try {
            $parsed = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        } catch (Throwable) {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);

            return null;
        }

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $parsed instanceof SimpleXMLElement) {
            return null;
        }

        $errors = $parsed->errors ?? null;
        $data = $parsed->data ?? $parsed;
        $fields = [
            'isError' => self::xmlText($errors->isError ?? null),
            'errorMessage' => self::xmlText($errors->errorMessage ?? null),
        ];

        foreach (self::RC_FIELDS as $field) {
            $fields[$field] = self::xmlText($data->{$field} ?? null);
        }

        return $fields;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, string|null>
     */
    private static function fieldsFromArray(array $payload): array
    {
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;
        $errors = is_array($payload['errors'] ?? null) ? $payload['errors'] : [];
        $fields = [
            'isError' => VahanResponseSupport::text($errors['isError'] ?? ($payload['isError'] ?? null)),
            'errorMessage' => VahanResponseSupport::text($errors['errorMessage'] ?? ($payload['errorMessage'] ?? null)),
        ];

        foreach (self::RC_FIELDS as $field) {
            $fields[$field] = VahanResponseSupport::text($data[$field] ?? null);
        }

        return $fields;
    }

    private static function xmlText(mixed $value): ?string
    {
        if ($value instanceof SimpleXMLElement) {
            return VahanResponseSupport::text((string) $value);
        }

        return VahanResponseSupport::text($value);
    }
}
