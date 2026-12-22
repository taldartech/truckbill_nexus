<?php

declare(strict_types=1);

use App\Domains\Ulip\Support\CinNormalizer;
use App\Domains\Ulip\Support\DinNormalizer;
use App\Domains\Ulip\Support\EchallanVehicleNumber;
use App\Domains\Ulip\Support\GstinNormalizer;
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
