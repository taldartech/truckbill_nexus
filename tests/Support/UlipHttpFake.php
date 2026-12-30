<?php

declare(strict_types=1);

use App\Domains\Ulip\Support\CinNormalizer;
use App\Domains\Ulip\Support\DinNormalizer;
use App\Domains\Ulip\Support\DlNumberNormalizer;
use App\Domains\Ulip\Support\EchallanVehicleNumber;
use App\Domains\Ulip\Support\EwbNormalizer;
use App\Domains\Ulip\Support\GstinNormalizer;
use App\Domains\Ulip\Support\UdyamNormalizer;
use App\Domains\Ulip\Support\VahanVehicleNumber;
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

            if (str_contains($path, '/echallan/01')) {
                return Http::response(ulipFakeEchallan01($json), 200);
            }

            if (str_contains($path, '/vahan/04')) {
                return Http::response(ulipFakeVahan04($json), 200);
            }

            if (str_contains($path, '/vahan/05')) {
                return Http::response(ulipFakeVahan05($json), 200);
            }

            if (str_contains($path, '/tgvahan/01')) {
                return Http::response(ulipFakeTgvahan01($json), 200);
            }

            if (str_contains($path, '/fastag/01')) {
                return Http::response(ulipFakeFastag01($json), 200);
            }

            if (str_contains($path, '/fastag/02')) {
                return Http::response(ulipFakeFastag02($json), 200);
            }

            if (str_contains($path, '/toll/01')) {
                return Http::response(ulipFakeToll01($json), 200);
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

/**
 * @param  array<string, mixed>  $json
 * @return array<string, mixed>
 */
function ulipFakeEchallan01(array $json): array
{
    $vehicleNumber = EchallanVehicleNumber::normalize($json['vehicleNumber'] ?? '');

    if (in_array($vehicleNumber, ['KL150000', 'KL07AB1234'], true)) {
        return ulipFakeEchallanSuccess();
    }

    return ulipFakeEchallanNotFound();
}

/**
 * @return array<string, mixed>
 */
function ulipFakeEchallanNotFound(): array
{
    return [
        'response' => [[
            'response' => [
                'code' => '305',
                'message' => 'No Records Found!',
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
function ulipFakeEchallanInvalidFormat(): array
{
    return [
        'response' => null,
        'error' => 'true',
        'code' => '400',
        'message' => 'Data format failed OR wrong value entered at: nhno. Format should follow [A-Z]{2}-[A-Z0-9]{1,4}',
    ];
}

/**
 * @return array<string, mixed>
 */
function ulipFakeEchallanSuccess(): array
{
    return [
        'response' => [[
            'response' => [
                'data' => [
                    'Disposed_data' => [[
                        'challan_place' => '',
                        'sent_to_reg_court' => 'No',
                        'owner_name' => 'T**T P*T L*D',
                        'receipt_no' => null,
                        'challan_date_time' => '11-03-2022 11:38:21',
                        'document_impounded' => '',
                        'received_amount' => 1,
                        'sent_to_court_on' => null,
                        'remark' => 'NA',
                        'fine_imposed' => '1',
                        'amount_of_fine_imposed' => null,
                        'challan_no' => 'KL48648220311113821',
                        'dl_no' => null,
                        'name_of_violator' => 'T**T P*T L*D',
                        'sent_to_virtual_court' => 'No',
                        'date_of_proceeding' => null,
                        'driver_name' => 'T**T P*T L*D',
                        'court_address' => 'Secret Court Road',
                        'challan_status' => 'Disposed',
                        'department' => 'Traffic',
                        'state_code' => 'KL',
                        'court_name' => null,
                        'offence_details' => [[
                            'act' => '',
                            'name' => 'test offence 1 rupee',
                        ]],
                    ]],
                    'Pending_data' => [[
                        'challan_place' => 'test',
                        'sent_to_reg_court' => 'No',
                        'owner_name' => 'T**T P*T L*D',
                        'challan_date_time' => '01-09-2023 17:36:00',
                        'document_impounded' => '',
                        'sent_to_court_on' => null,
                        'remark' => 'gdgg',
                        'fine_imposed' => '7750',
                        'amount_of_fine_imposed' => null,
                        'challan_no' => 'KL548476230713105383',
                        'dl_no' => 'KL0120230001234',
                        'name_of_violator' => 'T**T P*T L*D',
                        'sent_to_virtual_court' => 'No',
                        'date_of_proceeding' => null,
                        'driver_name' => null,
                        'court_address' => 'Secret Court Road',
                        'rto_distric_name' => 'Thiruvananthapuram',
                        'challan_status' => 'Pending',
                        'department' => 'Traffic',
                        'state_code' => 'KL',
                        'court_name' => null,
                        'offence_details' => [[
                            'act' => 'S130(4)',
                            'name' => 'Fitness certificate (CF) of a transport vehicle not produced on demand for examination by the officer authorised.',
                        ]],
                    ]],
                ],
                'message' => 'Record finds successfully',
                'status' => '200',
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
function ulipFakeVahan04(array $json): array
{
    $vehicleNumber = VahanVehicleNumber::normalize($json['vehiclenumber'] ?? '');

    if ($vehicleNumber === 'TN28AQ3165') {
        return ulipFakeVahanSuccess();
    }

    if ($vehicleNumber === 'TN28AQ3166') {
        $payload = ulipFakeVahanSuccess();
        $payload['response'][0]['response']['rcRegnNo'] = 'TN28AQ3166';
        $payload['response'][0]['response']['rcInsuranceUpto'] = null;

        return $payload;
    }

    if ($vehicleNumber === 'RJ09AU9864') {
        return ulipFakeVahanLiveNotFound();
    }

    if ($vehicleNumber === 'TG08T1024') {
        $tg = ulipFakeTgvahanSuccess();

        return $tg;
    }

    return ulipFakeVahanNotFound();
}

/**
 * @return array<string, mixed>
 */
function ulipFakeVahanNotFound(): array
{
    return [
        'response' => [[
            'response' => null,
            'responseStatus' => 'ERROR',
            'message' => [
                'id' => null,
                'code' => 'NO_DATA_FOUND',
                'params' => null,
                'text' => 'Vehicle Details not Found (code 231)',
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
function ulipFakeVahanLiveNotFound(): array
{
    return [
        'response' => [[
            'response' => [
                'statusMessage' => 'Vehicle Details not Found',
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
function ulipFakeVahanInvalidFormat(): array
{
    return [
        'response' => null,
        'error' => 'true',
        'code' => '400 BAD_REQUEST',
        'message' => 'Data format failed OR wrong value entered at: vehiclenumber. Format should follow ^[A-Z0-9]{5,11}$',
    ];
}

/**
 * @return array<string, mixed>
 */
function ulipFakeVahanSuccess(): array
{
    return [
        'response' => [[
            'response' => [
                'rcInsurancePolicyNo' => 'N7222771',
                'rcFinancer' => 'HINDUJA LEYLAND FINANCE LIMITED',
                'rcStatus' => 'ACTIVE',
                'rcUnldWt' => '10280',
                'rcManuMonthYr' => '1/2013',
                'rcSeatCap' => '3',
                'rcInsuranceUpto' => '02-May-2027',
                'rcInsuranceComp' => 'IFFCO Tokio General Insurance Co. Ltd.',
                'rcSaleAmt' => '2087200.0',
                'rcPresentAddress' => null,
                'rcBodyTypeDesc' => 'OPEN',
                'rcTaxUpto' => '30-Sep-2026',
                'rcPurchaseDt' => '22-Apr-2013',
                'rcFuelDesc' => 'DIESEL',
                'rcRegisteredAt' => 'NAMAKKAL (NORTH) RTO, Tamil Nadu',
                'rcPermanentAddress' => null,
                'rcPuccUpto' => '03-Feb-2027',
                'rcMakerDesc' => 'ASHOK LEYLAND LTD',
                'rcRegnDt' => '28-May-2013',
                'rcColor' => 'NP',
                'rcMakerModel' => 'AL 3118 IL',
                'rcVhClassDesc' => 'Goods Carrier',
                'rcVhType' => 'T',
                'rcFitUpto' => '29-Oct-2026',
                'rcNoCyl' => '6',
                'rcRegnNo' => 'TN28AQ3165',
                'rcWheelbase' => '5200',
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
function ulipFakeVahan05(array $json): array
{
    $chassis = trim((string) ($json['chasisnumber'] ?? ''));
    $engine = trim((string) ($json['enginenumber'] ?? ''));

    if ($chassis === 'MBJTYKL1SPK188136' && $engine === '62242') {
        return ulipFakeVahan05Success();
    }

    return ulipFakeVahanNotFound();
}

/**
 * Official VAHAN/05 success sample from ULIP VAHAN Integration Requirement Document Version 7.0.
 *
 * @return array<string, mixed>
 */
function ulipFakeVahan05Success(): array
{
    return [
        'response' => [[
            'response' => [
                'rcInsurancePolicyNo' => '177974/N0003107554',
                'rcFinancer' => 'STATE BANK OF INDIA',
                'rcStatus' => 'ACTIVE',
                'rcUnldWt' => '1150',
                'rcManuMonthYr' => '10/2023',
                'rcSeatCap' => '5',
                'rcInsuranceUpto' => '30-Oct-2026',
                'rcInsuranceComp' => 'SBI GENERAL INS CO LTD',
                'rcSaleAmt' => '1070000.0',
                'rcPresentAddress' => null,
                'rcBodyTypeDesc' => 'RIGID (PASSENGER CAR)',
                'rcTaxUpto' => '05-Nov-2038',
                'rcPurchaseDt' => '31-Oct-2023',
                'rcFuelDesc' => 'PETROL/HYBRID',
                'rcRegisteredAt' => 'TRANS GOMTI ARTO LUCKNOW (UP321), Uttar Pradesh',
                'rcPermanentAddress' => null,
                'rcPuccUpto' => '13-Aug-2026',
                'rcMakerDesc' => 'MARUTI SUZUKI INDIA LTD',
                'rcRegnDt' => '06-Nov-2023',
                'rcColor' => 'PRME CELESTIAL BLUE',
                'rcMakerModel' => 'G VITARA SMART HYBRID SIGMA',
                'rcVhClassDesc' => 'Motor Car',
                'rcVhType' => 'N',
                'rcFitUpto' => '05-Nov-2038',
                'rcNoCyl' => '4',
                'rcRegnNo' => 'UP32NY5563',
                'rcWheelbase' => '2600',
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
function ulipFakeVahan05InvalidFormat(): array
{
    return [
        'response' => null,
        'error' => 'true',
        'code' => '400 BAD_REQUEST',
        'message' => 'Data format failed OR wrong value entered at: chasisnumber. Format should follow ^[^\\s]{5,24}$',
    ];
}

/**
 * @param  array<string, mixed>  $json
 * @return array<string, mixed>
 */
function ulipFakeTgvahan01(array $json): array
{
    $vehicleNumber = VahanVehicleNumber::normalize($json['vehiclenumber'] ?? '');

    if ($vehicleNumber === 'TG08T1024') {
        return ulipFakeTgvahanSuccess();
    }

    return ulipFakeTgvahanNotFound();
}

/**
 * @return array<string, mixed>
 */
function ulipFakeTgvahanNotFound(): array
{
    return [
        'response' => [[
            'response' => '<NewDataSet><errors><isError>Y</isError><errorMessage>No data found</errorMessage></errors><data><Regn_No /><Owner_Name /></data></NewDataSet>',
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
function ulipFakeTgvahanInvalidFormat(): array
{
    return [
        'response' => null,
        'error' => 'true',
        'code' => '400',
        'message' => 'Data format failed OR wrong value entered at: vehiclenumber. Format should follow ^[A-Z0-9]{5,11}$',
    ];
}

/**
 * @return array<string, mixed>
 */
function ulipFakeTgvahanSuccess(): array
{
    $xml = '<NewDataSet><errors><isError>N</isError><errorMessage /></errors><data>'
        .'<Regn_No>TG08T1024</Regn_No>'
        .'<RegistrationDate>Apr 23 2024 4:07PM</RegistrationDate>'
        .'<Chassis_No>MB1A5CHD7RPNA1586</Chassis_No>'
        .'<Engine_No>RNPZ107043</Engine_No>'
        .'<Vehicle_Classdesc>Goods Carriage</Vehicle_Classdesc>'
        .'<Maker_Name>ASHOK LEYLAND LTD</Maker_Name>'
        .'<Model_Desc>EA 1920/66 H CO FES BSVI-PH2</Model_Desc>'
        .'<Make_Yr>Feb 2 2024 12:00AM</Make_Yr>'
        .'<IssuePlace>TG008</IssuePlace>'
        .'<Insurance_CmpyName>CHOLAMANDALAM MS GENERAL INSURANCE COMPANY LTD.</Insurance_CmpyName>'
        .'<Insurance_No>123</Insurance_No>'
        .'<Insurance_Validity>Mar 14 2025 12:00AM</Insurance_Validity>'
        .'<FC_Validity>Apr 22 2026 2:45PM</FC_Validity>'
        .'<PUCCVALIDFROM />'
        .'<PUCCVALIDTO />'
        .'<Tax_Validity>Sep 30 2024 12:00AM</Tax_Validity>'
        .'<PERMITNO>TG008/2982/NPPUC/2024</PERMITNO>'
        .'<Permit_Validity>Apr 23 2029 4:11PM</Permit_Validity>'
        .'<PERMIT_TYPE>NP</PERMIT_TYPE>'
        .'<rc_np_upto />'
        .'<rc_np_issued_by />'
        .'<RCValid_Upto>Apr 22 2026 4:07PM</RCValid_Upto>'
        .'</data></NewDataSet>';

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
 * @return array<string, mixed>
 */
function ulipFakeEnvelope(mixed $response, string $status = 'SUCCESS'): array
{
    return [
        'response' => [['response' => $response, 'responseStatus' => $status]],
        'error' => 'false',
        'code' => '200',
        'message' => 'Success',
    ];
}

/**
 * Replace the FASTAG_01 transactions returned by the fake. Null restores the default fixture.
 *
 * @param  list<array<string, mixed>>|null  $transactions
 * @return list<array<string, mixed>>|null
 */
function ulipFakeFastagTransactions(?array $transactions = null, bool $set = false): ?array
{
    static $current = null;
    if ($set) {
        $current = $transactions;
    }

    return $current;
}

/**
 * @param  array<string, mixed>  $json
 * @return array<string, mixed>
 */
function ulipFakeFastag01(array $json): array
{
    $vehicle = (string) ($json['vehiclenumber'] ?? '');
    if ($vehicle === 'XX00NONE00') {
        return ulipFakeEnvelope([
            'result' => 'FAILURE',
            'respCode' => '000',
            'ts' => '2022-02-15T11:34:31',
            'vehicle' => ['errCode' => '740'],
        ]);
    }

    $transactions = ulipFakeFastagTransactions() ?? [
        ulipFakeFastagTransaction('seq-1', '2021-10-30 12:26:09.0', $vehicle),
        ulipFakeFastagTransaction('seq-2', '2021-10-30 12:41:23.0', $vehicle),
    ];

    return ulipFakeFastag01Success($transactions);
}

/**
 * @param  list<array<string, mixed>>  $transactions
 * @param  array<string, string>  $indicators
 * @return array<string, mixed>
 */
function ulipFakeFastag01Success(array $transactions, array $indicators = []): array
{
    $count = (string) count($transactions);

    return ulipFakeEnvelope([
        'result' => 'SUCCESS',
        'respCode' => '000',
        'ts' => '2021-11-01T19:20:47',
        'vehicle' => [
            'errCode' => '000',
            'vehltxnList' => [
                'totalTagsInMsg' => $count,
                'msgNum' => '1',
                'totalTagsInresponse' => $count,
                'totalMsg' => '1',
                ...$indicators,
                'txn' => $transactions,
            ],
        ],
    ]);
}

/**
 * @return array<string, string>
 */
function ulipFakeFastagTransaction(
    string $sequence,
    string $readTime,
    string $vehicle,
    string $plaza = 'Tundla Toll Plaza',
    string $geocode = '27.2183,78.2729',
    string $vehicleType = 'VC11',
): array {
    return [
        'readerReadTime' => $readTime,
        'seqNo' => $sequence,
        'laneDirection' => 'N',
        'tollPlazaGeocode' => $geocode,
        'tollPlazaName' => $plaza,
        'vehicleType' => $vehicleType,
        'vehicleRegNo' => $vehicle,
    ];
}

/**
 * @param  array<string, mixed>  $json
 * @return array<string, mixed>
 */
function ulipFakeFastag02(array $json): array
{
    $vehicle = (string) ($json['vehiclenumber'] ?? '');
    $tag = (string) ($json['tagid'] ?? '');

    if ($vehicle === 'XX00NONE00' || ($vehicle !== '' && $tag !== '')) {
        return ulipFakeEnvelope([
            'result' => 'FAILURE',
            'successReqCnt' => '0',
            'totReqCnt' => '1',
            'respCode' => '239',
            'ts' => '2024-03-14T14:07:09',
            'vehicle' => ['errCode' => '239'],
        ]);
    }

    if ($tag !== '') {
        return ulipFakeFastag02Success([ulipFakeFastagTag($tag, 'MAT735701', 'A')]);
    }

    $tags = [
        ulipFakeFastagTag('34161FA820328972020FB320', $vehicle, 'I'),
        ulipFakeFastagTag('34161FA82033E764D9F45341', $vehicle, 'A'),
    ];
    if ($vehicle === 'MH12MULTI1') {
        $tags[] = ulipFakeFastagTag('34161FA82033E764D9F45342', $vehicle, 'A');
    }

    return ulipFakeFastag02Success($tags);
}

/**
 * @param  list<array<string, mixed>>  $tags
 * @return array<string, mixed>
 */
function ulipFakeFastag02Success(array $tags): array
{
    return ulipFakeEnvelope([
        'result' => 'SUCCESS',
        'successReqCnt' => '1',
        'totReqCnt' => '1',
        'respCode' => '000',
        'ts' => '2024-03-14T14:07:48',
        'vehicle' => ['errCode' => '000', 'vehicledetails' => $tags],
    ]);
}

/**
 * @return array{detail: list<array{name: string, value: string}>}
 */
function ulipFakeFastagTag(string $tagId, string $vehicle, string $status): array
{
    $fields = [
        'TAGID' => $tagId,
        'REGNUMBER' => $vehicle,
        'TID' => 'E20034120183C2FFEEB86B77',
        'VEHICLECLASS' => 'VC11',
        'TAGSTATUS' => $status,
        'ISSUEDATE' => '2019-10-11',
        'EXCCODE' => $status === 'A' ? '00' : '06',
        'BANKID' => '652210',
        'COMVEHICLE' => 'T',
    ];

    $detail = [];
    foreach ($fields as $name => $value) {
        $detail[] = ['name' => $name, 'value' => $value];
    }

    return ['detail' => $detail];
}

/**
 * Replace the TOLL_01 plazas searched by the fake. Null restores the default fixture.
 *
 * @param  list<array<string, mixed>>|null  $plazas
 * @return list<array<string, mixed>>|null
 */
function ulipFakeTollPlazas(?array $plazas = null, bool $set = false): ?array
{
    static $current = null;
    if ($set) {
        $current = $plazas;
    }

    return $current;
}

/**
 * @param  array<string, mixed>  $json
 * @return array<string, mixed>
 */
function ulipFakeToll01(array $json): array
{
    $plazas = ulipFakeTollPlazas() ?? [
        ulipFakeTollPlaza(),
        ulipFakeTollPlaza(['tollCode' => 15003, 'tollName' => 'Chillakallu', 'stateName' => 'ANDHRA PRADESH', 'latitude' => 16.9, 'longitude' => 80.1]),
    ];

    $code = (string) ($json['tollCode'] ?? '');
    $name = strtolower((string) ($json['tollName'] ?? ''));
    $state = strtolower((string) ($json['stateName'] ?? ''));

    $matches = array_values(array_filter($plazas, static function (array $plaza) use ($code, $name, $state): bool {
        return match (true) {
            $code !== '' => (int) $plaza['tollCode'] === (int) $code,
            $name !== '' => str_contains(strtolower((string) $plaza['tollName']), $name),
            default => strtolower((string) $plaza['stateName']) === $state,
        };
    }));

    return ulipFakeEnvelope($matches);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function ulipFakeTollPlaza(array $overrides = []): array
{
    return array_merge([
        'lcvRateMulti' => 260,
        'hcmEmeMonthly' => 19085,
        'latitude' => 27.218247,
        'multiAxlerateMulti' => 595,
        'sevenOrMoreExelSingle' => 695,
        'fourToSixExelCommReg' => 285,
        'sevenOrMoreExelReturn' => 1045,
        'dtEffectiveRates' => '01-10-2025',
        'fourToSixExelReturn' => 860,
        'lcvRateSingle' => 175,
        'hcmEmeSingle' => 575,
        'stateName' => 'UTTAR PRADESH',
        'lcvRateMth' => 5810,
        'tollName' => 'Tundla',
        'carRateMth' => 3595,
        'piu' => 'AGRA',
        'longitude' => 78.272821,
        'lcvRateCommReg' => 85,
        'busRateMth' => 12170,
        'fourToSixExelMonthly' => 19085,
        'carRateCommReg' => 55,
        'fourToSixExelSingle' => 575,
        'hcmEmeReturn' => 860,
        'carRateMulti' => 160,
        'busRateCommReg' => 185,
        'busRateSingle' => 365,
        'hcmEmeCommReg' => 285,
        'multiAxlerateSingle' => 400,
        'sevenOrMoreExelMonthly' => 23235,
        'dtRateRevision' => '31-03-2026',
        'tollCode' => 180001,
        'multiAxlerateCommReg' => 200,
        'multiAxlerateMth' => 13280,
        'sevenOrMoreExelCommReg' => 350,
        'busRateMulti' => 550,
        'ro' => 'LUCKNOW (UP WEST)',
        'carRateSingle' => 110,
    ], $overrides);
}
