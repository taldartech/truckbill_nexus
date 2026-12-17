<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Client;

use App\Domains\Ulip\Contracts\UlipTransport;
use App\Domains\Ulip\DTOs\UlipHttpResponse;
use App\Domains\Ulip\Support\CinNormalizer;
use App\Domains\Ulip\Support\DinNormalizer;
use App\Domains\Ulip\Support\GstinNormalizer;

final class MockUlipTransport implements UlipTransport
{
    private const HAPPY_CIN = 'U01100AP2018PTC107442';

    private const NO_DATA_CIN = 'U01100AP2018PTC000001';

    private const HAPPY_DIN = '09597232';

    private const HAPPY_GSTIN = '06AAXCS8821M1ZF';

    private const NO_DATA_GSTIN = '29ABCDE1234F1Z5';

    private const CANCELLED_GSTIN = '07AABCU9603R1ZM';

    private const MISMATCH_GSTIN = '27AAPFU0939F1ZV';

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>|null  $json
     */
    public function request(string $method, string $path, array $headers, ?array $json): UlipHttpResponse
    {
        $normalizedPath = strtolower($path);

        if (str_contains($normalizedPath, 'login') || str_contains($normalizedPath, 'user')) {
            return new UlipHttpResponse(
                status: 200,
                json: ['token' => 'mock-ulip-token-'.substr(hash('sha256', (string) microtime(true)), 0, 12)],
                body: '',
            );
        }

        if (str_contains($normalizedPath, 'mca/03')) {
            return $this->mca03Response($json ?? []);
        }

        if (str_contains($normalizedPath, 'mca/04')) {
            return $this->mca04Response($json ?? []);
        }

        if (str_contains($normalizedPath, 'mca/05')) {
            return $this->mca05Response($json ?? []);
        }

        if (str_contains($normalizedPath, 'gst/01')) {
            return $this->gst01Response($json ?? []);
        }

        return new UlipHttpResponse(
            status: 404,
            json: ['message' => 'Mock transport route not implemented.'],
            body: '',
        );
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function mca03Response(array $json): UlipHttpResponse
    {
        $cin = CinNormalizer::normalize($json['CIN'] ?? $json['cin'] ?? null);

        if ($cin === self::NO_DATA_CIN) {
            return new UlipHttpResponse(
                status: 200,
                json: ['message' => 'No Data', 'data' => []],
                body: '',
            );
        }

        if ($cin !== self::HAPPY_CIN) {
            return new UlipHttpResponse(
                status: 200,
                json: ['message' => 'No Data', 'data' => []],
                body: '',
            );
        }

        return new UlipHttpResponse(
            status: 200,
            json: [
                'message' => 'Success',
                'data' => [
                    [
                        'CIN' => self::HAPPY_CIN,
                        'COMPANY_NAME' => 'TRUCKBILL MOCK LOGISTICS PRIVATE LIMITED',
                        'COMPANY_STATUS' => 'Active',
                        'REGISTERED_STATE' => 'Andhra Pradesh',
                        'REGISTERED_CITY' => 'Visakhapatnam',
                        'DATE_OF_INCORPORATION' => '2018-04-12',
                    ],
                    [
                        'CIN' => self::HAPPY_CIN,
                        'FIN_YEAR' => '2023-24',
                        'TURNOVER' => '12500000',
                        'NETWORTH' => '4200000',
                    ],
                ],
            ],
            body: '',
        );
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function mca04Response(array $json): UlipHttpResponse
    {
        $cin = CinNormalizer::normalize($json['CIN'] ?? $json['cin'] ?? null);

        if ($cin === self::NO_DATA_CIN || $cin !== self::HAPPY_CIN) {
            return new UlipHttpResponse(
                status: 200,
                json: ['message' => 'No Data', 'data' => []],
                body: '',
            );
        }

        $director = [
            'DIN' => self::HAPPY_DIN,
            'FIRST_NAME' => 'MOCK',
            'LAST_NAME' => 'DIRECTOR',
            'DESIGNATION' => 'Director',
        ];

        return new UlipHttpResponse(
            status: 200,
            json: [
                'message' => 'Success',
                'data' => [$director, $director],
            ],
            body: '',
        );
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function mca05Response(array $json): UlipHttpResponse
    {
        $din = DinNormalizer::normalize($json['DIN'] ?? $json['din'] ?? null);

        if ($din !== self::HAPPY_DIN) {
            return new UlipHttpResponse(
                status: 200,
                json: ['message' => 'No Data', 'data' => []],
                body: '',
            );
        }

        return new UlipHttpResponse(
            status: 200,
            json: [
                'message' => 'Success',
                'data' => [
                    [
                        'DIN' => self::HAPPY_DIN,
                        'FIRST_NAME' => 'MOCK',
                        'MIDDLE_NAME' => 'K',
                        'LAST_NAME' => 'DIRECTOR',
                        'FATHER_FIRST_NAME' => 'REDACTED',
                        'DATE_OF_BIRTH' => '1980-01-01',
                        'DIN_STATUS' => 'Approved',
                    ],
                ],
            ],
            body: '',
        );
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function gst01Response(array $json): UlipHttpResponse
    {
        $gstin = GstinNormalizer::normalize($json['gstin'] ?? null);

        if ($gstin === self::NO_DATA_GSTIN) {
            return new UlipHttpResponse(
                status: 200,
                json: [
                    'response' => [[
                        'response' => [
                            'error' => 'record_not_found',
                            'error_description' => 'No record found: Invalid GSTIN / UID',
                        ],
                        'responseStatus' => 'ERROR',
                    ]],
                    'error' => 'false',
                    'code' => '200',
                    'message' => 'Success',
                ],
                body: '',
            );
        }

        if ($gstin === self::MISMATCH_GSTIN) {
            return $this->gstSuccess(self::HAPPY_GSTIN, 'Active', '');
        }

        if ($gstin === self::CANCELLED_GSTIN) {
            return $this->gstSuccess($gstin, 'Cancelled', '01/01/2024');
        }

        if ($gstin === self::HAPPY_GSTIN) {
            return $this->gstSuccess($gstin, 'Active', '');
        }

        return new UlipHttpResponse(
            status: 200,
            json: [
                'response' => [[
                    'response' => [
                        'error' => 'record_not_found',
                        'error_description' => 'No record found: Invalid GSTIN / UID',
                    ],
                    'responseStatus' => 'ERROR',
                ]],
                'error' => 'false',
                'code' => '200',
                'message' => 'Success',
            ],
            body: '',
        );
    }

    private function gstSuccess(string $gstin, string $status, string $cancelledOn): UlipHttpResponse
    {
        return new UlipHttpResponse(
            status: 200,
            json: [
                'response' => [[
                    'response' => [
                        'gstIdentificationNumber' => $gstin,
                        'legalNameOfBusiness' => 'SAVADIKA RETAIL PRIVATE LIMITED',
                        'tradeName' => 'SAVADIKA RETAIL',
                        'gstinStatus' => $status,
                        'taxpayerType' => 'Regular',
                        'constitutionOfBusiness' => 'Private Limited Company',
                        'dateOfRegistration' => '01/07/2017',
                        'dateOfCancellation' => $cancelledOn,
                        'lastUpdatedDate' => '20/05/2022',
                        'natureOfBusinessActivity' => ['Retail Business'],
                        'centerJurisdiction' => 'R-37',
                        'centerJurisdictionCode' => 'ZO0602',
                        'stateJurisdiction' => 'Gurgaon (East) Ward 7',
                        'stateJurisdictionCode' => 'HR052',
                        'principalPlaceOfBusinessFields' => [
                            'natureOfPrincipalPlaceOfBusiness' => 'Retail Business',
                            'principalPlaceOfBusinessAddress' => [
                                'buildingNumber' => 'Office Bearing No 406, C',
                                'buildingName' => 'CENTRUM PLAZA',
                                'floorNumber' => '4th Floor',
                                'streetName' => 'Golf Course Road, Sector 53',
                                'location' => 'Tehsil Wazirabad',
                                'city' => '',
                                'districtName' => 'Gurugram',
                                'stateName' => 'Haryana',
                                'pincode' => '122001',
                            ],
                        ],
                        'additionalPlaceOfBusinessFields' => [[
                            'natureOfAdditionalPlaceOfBusiness' => 'Warehouse / Depot',
                            'additionalPlaceOfBusinessAddress' => [
                                'buildingNumber' => 'G-36',
                                'buildingName' => '',
                                'floorNumber' => 'Ground Floor',
                                'streetName' => 'Ambience Mall',
                                'location' => 'Gurgaon',
                                'city' => '',
                                'districtName' => 'Gurugram',
                                'stateName' => 'Haryana',
                                'pincode' => '122002',
                            ],
                        ]],
                    ],
                    'responseStatus' => 'SUCCESS',
                ]],
                'error' => 'false',
                'code' => '200',
                'message' => 'Success',
            ],
            body: '',
        );
    }
}
