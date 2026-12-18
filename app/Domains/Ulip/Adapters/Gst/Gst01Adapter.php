<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Adapters\Gst;

use App\Domains\Ulip\Contracts\UlipApiAdapter;
use App\Domains\Ulip\DTOs\UlipAdapterResult;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Domains\Ulip\Support\GstAddressFormatter;
use App\Domains\Ulip\Support\GstinNormalizer;
use InvalidArgumentException;

final class Gst01Adapter implements UlipApiAdapter
{
    public function code(): string
    {
        return 'GST_01';
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function validate(array $input): array
    {
        $gstin = GstinNormalizer::normalize($input['gstin'] ?? null);
        if (! GstinNormalizer::isValid($gstin)) {
            throw new InvalidArgumentException('Enter a valid 15-character GSTIN.');
        }

        return ['gstin' => $gstin];
    }

    public function endpointPath(): string
    {
        return '/ulip/v1.0.0/GST/01';
    }

    public function buildPayload(array $validated): array
    {
        return ['gstin' => $validated['gstin']];
    }

    public function parseResponse(array $raw, int $httpStatus): UlipAdapterResult
    {
        if ($httpStatus < 200 || $httpStatus >= 300) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'GST lookup could not be completed.',
                errorClassification: 'http_'.$httpStatus,
            );
        }

        $outerError = $raw['error'] ?? null;
        if (is_string($outerError) && ! in_array(strtolower($outerError), ['false', '0', ''], true)) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'GST lookup was rejected.',
                errorClassification: 'provider_error',
            );
        }

        $item = $this->firstResult($raw);
        if ($item === null) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'GST lookup returned an unexpected response.',
                errorClassification: 'invalid_response',
            );
        }

        $status = strtoupper((string) ($item['responseStatus'] ?? ''));
        $body = is_array($item['response'] ?? null) ? $item['response'] : [];

        if ($status === 'ERROR') {
            $error = strtolower((string) ($body['error'] ?? ''));
            if ($error === 'record_not_found') {
                return new UlipAdapterResult(
                    status: UlipResultStatus::NoData,
                    data: null,
                    message: 'No GST registration was found for this GSTIN.',
                    errorClassification: 'record_not_found',
                );
            }

            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'GST lookup could not be completed.',
                errorClassification: $error !== '' ? $error : 'provider_error',
            );
        }

        if ($status !== 'SUCCESS' || $body === []) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'GST lookup returned an unexpected response.',
                errorClassification: 'invalid_response',
            );
        }

        $gstin = GstinNormalizer::normalize($body['gstIdentificationNumber'] ?? null);
        if (! GstinNormalizer::isValid($gstin)) {
            return new UlipAdapterResult(
                status: UlipResultStatus::ProviderFailed,
                data: null,
                message: 'GST lookup returned an incomplete registration.',
                errorClassification: 'incomplete_response',
            );
        }

        return new UlipAdapterResult(
            status: UlipResultStatus::Success,
            data: $this->normalize($body, $gstin),
        );
    }

    public function permittedResponseFields(): array
    {
        return [
            'gstin',
            'legal_name',
            'trade_name',
            'registration_status',
            'taxpayer_type',
            'constitution',
            'date_of_registration',
            'date_of_cancellation',
            'last_updated_date',
            'nature_of_business',
            'principal',
            'additional',
            'jurisdictions',
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>|null
     */
    private function firstResult(array $raw): ?array
    {
        $response = $raw['response'] ?? null;
        if (! is_array($response) || ! array_is_list($response)) {
            return null;
        }

        $first = $response[0] ?? null;

        return is_array($first) ? $first : null;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function normalize(array $body, string $gstin): array
    {
        $principal = is_array($body['principalPlaceOfBusinessFields'] ?? null)
            ? $body['principalPlaceOfBusinessFields']
            : [];
        $principalAddress = is_array($principal['principalPlaceOfBusinessAddress'] ?? null)
            ? $principal['principalPlaceOfBusinessAddress']
            : [];

        $additional = [];
        $extra = $body['additionalPlaceOfBusinessFields'] ?? [];
        if (is_array($extra)) {
            foreach ($extra as $place) {
                if (! is_array($place)) {
                    continue;
                }
                $address = is_array($place['additionalPlaceOfBusinessAddress'] ?? null)
                    ? $place['additionalPlaceOfBusinessAddress']
                    : [];
                $normalized = $this->place($address, GstAddressFormatter::text($place['natureOfAdditionalPlaceOfBusiness'] ?? null));
                if ($normalized['line'] !== '') {
                    $additional[] = $normalized;
                }
            }
        }

        $activities = [];
        $rawActivities = $body['natureOfBusinessActivity'] ?? [];
        if (is_array($rawActivities)) {
            foreach ($rawActivities as $activity) {
                $text = GstAddressFormatter::text($activity);
                if ($text !== null) {
                    $activities[] = $text;
                }
            }
        }

        return [
            'gstin' => $gstin,
            'legal_name' => GstAddressFormatter::text($body['legalNameOfBusiness'] ?? null),
            'trade_name' => GstAddressFormatter::text($body['tradeName'] ?? null),
            'registration_status' => GstAddressFormatter::text($body['gstinStatus'] ?? null),
            'taxpayer_type' => GstAddressFormatter::text($body['taxpayerType'] ?? null),
            'constitution' => GstAddressFormatter::text($body['constitutionOfBusiness'] ?? null),
            'date_of_registration' => GstAddressFormatter::text($body['dateOfRegistration'] ?? null),
            'date_of_cancellation' => GstAddressFormatter::text($body['dateOfCancellation'] ?? null),
            'last_updated_date' => GstAddressFormatter::text($body['lastUpdatedDate'] ?? null),
            'nature_of_business' => $activities,
            'principal' => $this->place(
                $principalAddress,
                GstAddressFormatter::text($principal['natureOfPrincipalPlaceOfBusiness'] ?? null),
            ),
            'additional' => $additional,
            'jurisdictions' => [
                'center' => GstAddressFormatter::text($body['centerJurisdiction'] ?? null),
                'center_code' => GstAddressFormatter::text($body['centerJurisdictionCode'] ?? null),
                'state' => GstAddressFormatter::text($body['stateJurisdiction'] ?? null),
                'state_code' => GstAddressFormatter::text($body['stateJurisdictionCode'] ?? null),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $address
     * @return array<string, string|null>
     */
    private function place(array $address, ?string $nature): array
    {
        return [
            'nature' => $nature,
            'building_number' => GstAddressFormatter::text($address['buildingNumber'] ?? null),
            'building_name' => GstAddressFormatter::text($address['buildingName'] ?? null),
            'floor_number' => GstAddressFormatter::text($address['floorNumber'] ?? null),
            'street' => GstAddressFormatter::text($address['streetName'] ?? null),
            'location' => GstAddressFormatter::text($address['location'] ?? null),
            'city' => GstAddressFormatter::text($address['city'] ?? null),
            'district' => GstAddressFormatter::text($address['districtName'] ?? null),
            'state_name' => GstAddressFormatter::text($address['stateName'] ?? null),
            'pincode' => GstAddressFormatter::text($address['pincode'] ?? null),
            'line' => GstAddressFormatter::line($address),
        ];
    }
}
