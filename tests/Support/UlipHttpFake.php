<?php

declare(strict_types=1);

use App\Domains\Ulip\Support\CinNormalizer;
use App\Domains\Ulip\Support\DinNormalizer;
use App\Domains\Ulip\Support\DlNumberNormalizer;
use App\Domains\Ulip\Support\EwbNormalizer;
use App\Domains\Ulip\Support\GstinNormalizer;
use App\Domains\Ulip\Support\UdyamNormalizer;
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

            if (str_contains($path, '/sarathi/01')) {
                return Http::response(ulipFakeSarathi01($json), 200);
            }

            if (str_contains($path, '/sarathi/02')) {
                return Http::response(ulipFakeSarathi02($json), 200);
            }

            if (str_contains($path, '/tgsarathi/01')) {
                return Http::response(ulipFakeTgsarathi01($json), 200);
            }

            if (str_contains($path, '/udyam/01')) {
                return Http::response(ulipFakeUdyam01($json), 200);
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

    if ($ewbNo === '101000609219') {
        $payload = ulipFakeEwaybillSuccess($ewbNo);
        $payload['response'][0]['response']['status'] = 'CNL';

        return $payload;
    }

    if ($ewbNo === '101000609220') {
        $payload = ulipFakeEwaybillSuccess($ewbNo);
        $payload['response'][0]['response']['ewayBillDate'] = '01/01/2027 10:00:00 AM';
        $payload['response'][0]['response']['validUpto'] = '10/01/2027 11:59:00 PM';

        return $payload;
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

/**
 * @param  array<string, mixed>  $json
 * @return array<string, mixed>
 */
function ulipFakeSarathi01(array $json): array
{
    $dlNumber = DlNumberNormalizer::sarathi01Form($json['dlnumber'] ?? null);
    $dob = trim((string) ($json['dob'] ?? ''));

    if ($dlNumber === 'GJ04 20120005008' && $dob === '1987-05-26') {
        return ulipFakeSarathi01Success('GJ04 20120005008');
    }

    if ($dlNumber === 'MH12 20180009999' && $dob === '1987-05-26') {
        return ulipFakeSarathi01Success('GJ04 20120005008');
    }

    return ulipFakeSarathi01NotFound();
}

/**
 * @return array<string, mixed>
 */
function ulipFakeSarathi01NotFound(): array
{
    return [
        'response' => [[
            'response' => [
                'dldetobj' => [[
                    'transReqObj' => null,
                    'dlTest' => null,
                    'dlEndorsementObj' => null,
                    'objections' => null,
                    'psvBadgeissued' => null,
                    'dbLoc' => 'National Register',
                    'dlHzHillObj' => null,
                    'errorcd' => -1,
                    'dlCovHistObj' => null,
                    'dlcovs' => null,
                    'bioObj' => null,
                    'idIdpIssuedpPojo' => null,
                    'dlobj' => null,
                    'erormsg' => 'No Details are available.',
                    'bioImgObj' => null,
                    'dlHistObj' => null,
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
 * @return array<string, mixed>
 */
function ulipFakeSarathi01Success(string $dlNumber): array
{
    return [
        'response' => [[
            'response' => [
                'dldetobj' => [[
                    'errorcd' => 0,
                    'erormsg' => null,
                    'bioObj' => [
                        'bioFullName' => 'RAMSANEHI',
                        'bioDob' => '1987-05-26',
                    ],
                    'dlobj' => [
                        'dlLicno' => $dlNumber,
                        'dlStatus' => 'Active',
                        'dlNtValdtoDt' => '27-04-2031',
                        'dlTrValdtoDt' => '16-02-2028',
                    ],
                    'dlcovs' => [
                        [
                            'covabbrv' => 'LMV',
                            'covdesc' => 'LIGHT MOTOR VEHICLE',
                        ],
                        [
                            'covabbrv' => 'TRANS',
                            'covdesc' => 'Transport Vehicle-M/HMV (Goods and Passenger)',
                        ],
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
function ulipFakeSarathi02(array $json): array
{
    $dlNumber = DlNumberNormalizer::compact($json['dlnumber'] ?? null);

    if ($dlNumber === 'UP9620110001440') {
        return ulipFakeSarathi02Success();
    }

    if ($dlNumber === 'UP9620110001441') {
        $payload = ulipFakeSarathi02Success();
        $payload['response'][0]['response']['DLinformation']['DLNumber'] = 'UP9620110001999';

        return $payload;
    }

    return ulipFakeSarathi02NotFound();
}

/**
 * @return array<string, mixed>
 */
function ulipFakeSarathi02NotFound(): array
{
    return [
        'response' => [[
            'response' => [
                'errormessage' => 'Details not Found For Given DLNumber',
                'errorcode' => -1,
            ],
            'responseStatus' => 'SUCCESS',
            'message' => null,
        ]],
        'error' => 'false',
        'code' => '200',
        'message' => 'Success',
    ];
}

/**
 * @return array<string, mixed>
 */
function ulipFakeSarathi02Success(): array
{
    return [
        'response' => [[
            'response' => [
                'DLinformation' => [
                    'Classofcovs' => [
                        [
                            'CovDiscription' => 'Motor Cycle with Gear(Non Transport)',
                            'CovCode' => 3,
                        ],
                        [
                            'CovDiscription' => 'LIGHT MOTOR VEHICLE',
                            'CovCode' => 4,
                        ],
                        [
                            'CovDiscription' => 'Transport Vehicle-M/HMV (Goods and Passenger)',
                            'CovCode' => 10,
                        ],
                    ],
                    'NonTransportValidityTodate' => '27-04-2031',
                    'TransportValidityTodate' => '16-02-2028',
                    'DL_Holder_FullName' => 'RAMSANEHI',
                    'DL_status' => 'Active.',
                ],
            ],
            'responseStatus' => 'SUCCESS',
            'message' => null,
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
function ulipFakeTgsarathi01(array $json): array
{
    $dlNumber = DlNumberNormalizer::tgsarathiForm($json['dlnumber'] ?? null);

    if ($dlNumber === 'AP01120130018301') {
        return ulipFakeTgsarathi01Success($dlNumber);
    }

    if ($dlNumber === 'TG0120990000001') {
        return ulipFakeTgsarathi01Success('AP01120130018301');
    }

    return ulipFakeTgsarathi01NotFound();
}

/**
 * @return array<string, mixed>
 */
function ulipFakeTgsarathi01NotFound(): array
{
    return [
        'response' => [[
            'response' => "<NewDataSet>\n <errors>\n <isError>Y</isError>\n <errorMessage>No data found</errorMessage>\n </errors>\n <data>\n <FullName></FullName>\n <DateOfBirth></DateOfBirth>\n <MobileNumber></MobileNumber>\n <DLNumber></DLNumber>\n <DLStatus></DLStatus>\n </data>\n</NewDataSet>",
            'responseStatus' => 'SUCCESS',
            'message' => null,
        ]],
        'error' => 'false',
        'code' => '200',
        'message' => 'Success',
    ];
}

/**
 * @return array<string, mixed>
 */
function ulipFakeTgsarathi01Success(string $dlNumber): array
{
    $xml = "<NewDataSet>\n <errors>\n <isError>N</isError>\n <errorMessage></errorMessage>\n </errors>\n <data>\n"
        ." <FullName>M*D*U*U*A* S*Y*N*</FullName>\n"
        ." <DateOfBirth>XXXXXXXXXXX</DateOfBirth>\n"
        ." <MobileNumber>XXXXXX1253</MobileNumber>\n"
        ." <PermanentAddress>29-4851/3 RAJAMPET COLONY,SECENDERABAD,502001</PermanentAddress>\n"
        ." <TemporaryAddress>29-4851/3 RAJAMPET COLONY,SECENDERABAD,502001</TemporaryAddress>\n"
        .' <DLNumber>'.$dlNumber."</DLNumber>\n"
        ." <PermanentDistrictName>HYDERABAD</PermanentDistrictName>\n"
        ." <TemporaryDistictName>HYDERABAD</TemporaryDistictName>\n"
        ." <StateCode>TG</StateCode>\n"
        ." <StateName>TELANGANA</StateName>\n"
        ." <DLTransportValidityToDate>25/09/2027</DLTransportValidityToDate>\n"
        ." <DLNonTransportValidityFromDate>25/09/2030</DLNonTransportValidityFromDate>\n"
        ." <DLStatus>APPROVED</DLStatus>\n"
        ." <DLCovcode>MCWG, LMVNT,TVEH,HZRD</DLCovcode>\n"
        ." <covDescription>MOTORCYCLEWITHGEAR,LIGHTMOTORVEHICLE</covDescription>\n"
        ." </data>\n</NewDataSet>";

    return [
        'response' => [[
            'response' => $xml,
            'responseStatus' => 'SUCCESS',
            'message' => null,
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
function ulipFakeUdyam01(array $json): array
{
    $udyamNo = UdyamNormalizer::normalize($json['UdyamNo'] ?? null);

    if ($udyamNo === 'UDYAM-AP-01-0019566') {
        return ulipFakeUdyamSuccess($udyamNo);
    }

    if ($udyamNo === 'UDYAM-AP-01-0099999') {
        return ulipFakeUdyamSuccess('UDYAM-AP-01-0019566');
    }

    if ($udyamNo === 'UDYAM-AP-01-0088888') {
        return [
            'response' => [[
                'responseStatus' => 'ERROR',
                'message' => [
                    'id' => null,
                    'params' => null,
                    'text' => 'Service unavailable',
                ],
            ]],
            'error' => 'false',
            'code' => '200',
            'message' => 'Success',
        ];
    }

    return ulipFakeUdyamNotFound();
}

/**
 * @return array<string, mixed>
 */
function ulipFakeUdyamNotFound(): array
{
    return [
        'response' => [[
            'responseStatus' => 'ERROR',
            'message' => [
                'id' => null,
                'params' => null,
                'text' => 'Wrong Detail',
            ],
        ]],
        'error' => 'false',
        'code' => '200',
        'message' => 'Success',
    ];
}

/**
 * @return array<string, mixed>
 */
function ulipFakeUdyamSuccess(string $udyamNo): array
{
    return [
        'response' => [[
            'response' => [
                'EnterpriseDetails' => [[
                    'ApplicationId' => 9401089,
                    'UdyamNo' => $udyamNo,
                    'OwnerName' => 'SHRI DEVARAKONDA VENKATESH',
                    'EnterpriseName' => 'SHRI DEVARAKONDA VENKATESH',
                    'OrganisationType' => 'Proprietary',
                    'SocialCategory' => 'OBC',
                    'Gender' => 'Male',
                    'PH' => 'No',
                    'FlatNo' => '4/440',
                    'BuildingName' => 'Tarimela',
                    'RoadStreetLane' => 'Tarimela',
                    'VillageTown' => 'Tarimela',
                    'BlockName' => 'Tarimela',
                    'CityName' => 'Anantapur',
                    'LG_ST_Code' => 28,
                    'State' => 'ANDHRA PRADESH',
                    'LG_DT_Code' => 502,
                    'DISTRICT_NAME' => 'ANANTHAPUR',
                    'PINCode' => '515611',
                    'EmailId' => 'sv.netcentre143@gmail.com',
                    'MajorActivity' => 'Services',
                    'IncorporationDate' => '13/06/2022',
                    'WhetherProdCommenced' => 'YES',
                    'CommmenceDate' => '14/06/2022',
                    'MaleEmp' => 1,
                    'FemaleEmp' => 0,
                    'OthersEmp' => 1,
                    'RegistrationDate' => '27/06/2022',
                ]],
                'EType' => [[
                    'ApplicationId' => 9401089,
                    'CL_Year' => '2022-23',
                    'CL_Date' => '27/06/2022',
                    'EnterpriseTypee' => 'Micro',
                ]],
                'PlantLocation' => [[
                    'ApplicationId' => 9401089,
                    'UnitName' => 'SHRI DEVARAKONDA VENKATESH',
                    'PCity' => 'Anantapur',
                    'State' => 'ANDHRA PRADESH',
                    'PPin' => '515611',
                ]],
                'Activities' => [[
                    'ApplicationId' => 9401089,
                    'NIC5DigitId' => '64990',
                    'Activity' => 'Services',
                ]],
            ],
            'responseStatus' => 'SUCCESS',
        ]],
        'error' => 'false',
        'code' => '200',
        'message' => 'Success',
    ];
}
