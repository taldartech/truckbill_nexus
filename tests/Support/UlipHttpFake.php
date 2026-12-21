<?php

declare(strict_types=1);

use App\Domains\Ulip\Support\CinNormalizer;
use App\Domains\Ulip\Support\DinNormalizer;
use App\Domains\Ulip\Support\EwbNormalizer;
use App\Domains\Ulip\Support\GstinNormalizer;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Test-only ULIP HTTP fixtures. Production UlipService never returns these.
 */
function fakeUlipHttp(): void
{
    config([
        'ulip.username' => config('ulip.username') ?: 'ulip-test-user',
        'ulip.password' => config('ulip.password') ?: 'ulip-test-password',
        'ulip.base_url' => config('ulip.base_url') ?: 'https://www.ulipstaging.dpiit.gov.in',
        'ulip.proxy_url' => null,
    ]);

    $host = parse_url((string) config('ulip.base_url'), PHP_URL_HOST) ?: 'www.ulipstaging.dpiit.gov.in';

    Http::fake([
        $host.'/*' => function (Request $request) {
            $path = strtolower((string) parse_url($request->url(), PHP_URL_PATH));
            $json = $request->data();

            if (str_contains($path, 'login') || str_contains($path, '/user/')) {
                return Http::response(['token' => 'ulip-test-token'], 200);
            }

            if (str_contains($path, '/mca/03')) {
                return Http::response(ulipFakeMca03($json), 200);
            }

            if (str_contains($path, '/mca/04')) {
                return Http::response(ulipFakeMca04($json), 200);
            }

            if (str_contains($path, '/mca/05')) {
                return Http::response(ulipFakeMca05($json), 200);
            }

            if (str_contains($path, '/gst/01')) {
                return Http::response(ulipFakeGst01($json), 200);
            }

            if (str_contains($path, '/ewaybill/01')) {
                return Http::response(ulipFakeEwaybill01($json), 200);
            }

            return Http::response(['message' => 'Fake ULIP route not implemented.'], 404);
        },
    ]);

    Http::preventStrayRequests();
}

/**
 * Replace any previous ULIP HTTP fake so a test can install a custom stub.
 *
 * @param  array<string, mixed>|callable  $callback
 */
function replaceUlipHttpFake(array|callable $callback): void
{
    Http::swap(new Factory);
    Http::fake($callback);
    Http::preventStrayRequests();
}

/**
 * @param  array<string, mixed>  $json
 * @return array<string, mixed>
 */
function ulipFakeMca03(array $json): array
{
    $cin = CinNormalizer::normalize($json['CIN'] ?? $json['cin'] ?? null);

    if ($cin !== 'U01100AP2018PTC107442') {
        return ['message' => 'No Data', 'data' => []];
    }

    return [
        'message' => 'Success',
        'data' => [
            [
                'CIN' => 'U01100AP2018PTC107442',
                'COMPANY_NAME' => 'TRUCKBILL MOCK LOGISTICS PRIVATE LIMITED',
                'COMPANY_STATUS' => 'Active',
                'REGISTERED_STATE' => 'Andhra Pradesh',
                'REGISTERED_CITY' => 'Visakhapatnam',
                'DATE_OF_INCORPORATION' => '2018-04-12',
            ],
            [
                'CIN' => 'U01100AP2018PTC107442',
                'FIN_YEAR' => '2023-24',
                'TURNOVER' => '12500000',
                'NETWORTH' => '4200000',
            ],
        ],
    ];
}

/**
 * @param  array<string, mixed>  $json
 * @return array<string, mixed>
 */
function ulipFakeMca04(array $json): array
{
    $cin = CinNormalizer::normalize($json['CIN'] ?? $json['cin'] ?? null);
    if ($cin !== 'U01100AP2018PTC107442') {
        return ['message' => 'No Data', 'data' => []];
    }

    $director = [
        'DIN' => '09597232',
        'FIRST_NAME' => 'MOCK',
        'LAST_NAME' => 'DIRECTOR',
        'DESIGNATION' => 'Director',
    ];

    return [
        'message' => 'Success',
        'data' => [$director, $director],
    ];
}

/**
 * @param  array<string, mixed>  $json
 * @return array<string, mixed>
 */
function ulipFakeMca05(array $json): array
{
    $din = DinNormalizer::normalize($json['DIN'] ?? $json['din'] ?? null);
    if ($din !== '09597232') {
        return ['message' => 'No Data', 'data' => []];
    }

    return [
        'message' => 'Success',
        'data' => [
            [
                'DIN' => '09597232',
                'FIRST_NAME' => 'MOCK',
                'MIDDLE_NAME' => 'K',
                'LAST_NAME' => 'DIRECTOR',
                'FATHER_FIRST_NAME' => 'REDACTED',
                'DATE_OF_BIRTH' => '1980-01-01',
                'DIN_STATUS' => 'Approved',
            ],
        ],
    ];
}

/**
 * @param  array<string, mixed>  $json
 * @return array<string, mixed>
 */
function ulipFakeGst01(array $json): array
{
    $gstin = GstinNormalizer::normalize($json['gstin'] ?? null);

    if ($gstin === '29ABCDE1234F1Z5' || $gstin === null) {
        return ulipFakeGstNotFound();
    }

    if ($gstin === '27AAPFU0939F1ZV') {
        return ulipFakeGstSuccess('06AAXCS8821M1ZF', 'Active', '');
    }

    if ($gstin === '07AABCU9603R1ZM') {
        return ulipFakeGstSuccess($gstin, 'Cancelled', '01/01/2024');
    }

    if ($gstin === '06AAXCS8821M1ZF') {
        return ulipFakeGstSuccess($gstin, 'Active', '');
    }

    return ulipFakeGstNotFound();
}

/**
 * @return array<string, mixed>
 */
function ulipFakeGstNotFound(): array
{
    return [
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
    ];
}

/**
 * @return array<string, mixed>
 */
function ulipFakeGstSuccess(string $gstin, string $status, string $cancelledOn): array
{
    return [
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
    ];
}

/**
 * @param  array<string, mixed>  $json
 * @return array<string, mixed>
 */
function ulipFakeEwaybill01(array $json): array
{
    $ewbNo = EwbNormalizer::normalize($json['ewbNo'] ?? null);

    if ($ewbNo === '101000609218') {
        return ulipFakeEwaybillSuccess($ewbNo);
    }

    if ($ewbNo === '871347047092') {
        return ulipFakeEwaybillSuccess('101000609218');
    }

    return ulipFakeEwaybillNotFound();
}

/**
 * @return array<string, mixed>
 */
function ulipFakeEwaybillNotFound(): array
{
    return [
        'response' => [[
            'response' => [
                'errorCodes' => '404',
            ],
            'responseStatus' => 'ERROR',
        ]],
        'error' => 'false',
        'code' => '200',
        'message' => 'Success',
    ];
}

/**
 * @return array<string, mixed>
 */
function ulipFakeEwaybillSuccess(string $ewbNo): array
{
    return [
        'response' => [[
            'response' => [
                'fromPincode' => 301404,
                'hsnCode' => '',
                'ewayBillDate' => '29/11/2017 04:30:00 PM',
                'validUpto' => '11/12/2017 11:59:00 PM',
                'ewbNo' => (int) $ewbNo,
                'toPincode' => 302014,
                'VehiclListDetails' => [
                    [
                        'vehicleNo' => 'RJ14CG4508',
                        'enteredDate' => '29/11/2017 04:30:00 PM',
                        'transMode' => '1',
                    ],
                ],
                'status' => 'ACT',
            ],
            'responseStatus' => 'SUCCESS',
        ]],
        'error' => 'false',
        'code' => '200',
        'message' => 'Success',
    ];
}
