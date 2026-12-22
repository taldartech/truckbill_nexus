<?php

declare(strict_types=1);

use App\Domains\Ulip\Support\VahanResponseSupport;
use App\Domains\Ulip\Support\VahanVehicleNumber;

test('vahan vehicle numbers follow the official 5 to 11 alphanumeric rule', function () {
    expect(VahanVehicleNumber::normalize(' tn28aq3165 '))->toBe('TN28AQ3165')
        ->and(VahanVehicleNumber::normalize('TN-28-AQ-3165'))->toBe('TN28AQ3165')
        ->and(VahanVehicleNumber::isValid('TN28AQ3165'))->toBeTrue()
        ->and(VahanVehicleNumber::isValid('ABC12'))->toBeTrue()
        ->and(VahanVehicleNumber::isValid('ABC1'))->toBeFalse()
        ->and(VahanVehicleNumber::isValid('ABCDEFGHIJKL'))->toBeFalse();
});

test('vahan support unwraps the official rc payload and maps documented dates', function () {
    $raw = [
        'response' => [[
            'response' => [
                'rcInsurancePolicyNo' => 'N7222771',
                'rcMakerDesc' => 'ASHOK LEYLAND LTD',
                'rcMakerModel' => 'AL 3118 IL',
                'rcVhClassDesc' => 'Goods Carrier',
                'rcManuMonthYr' => '1/2013',
                'rcRegnDt' => '28-May-2013',
                'rcInsuranceUpto' => '02-May-2027',
                'rcFitUpto' => '29-Oct-2026',
                'rcPuccUpto' => '03-Feb-2027',
                'rcTaxUpto' => '30-Sep-2026',
                'rcRegnNo' => 'TN28AQ3165',
            ],
            'responseStatus' => 'SUCCESS',
        ]],
        'error' => 'false',
        'code' => '200',
        'message' => 'Success',
    ];
    $body = VahanResponseSupport::unwrapBody($raw);

    expect($body)->toBeArray()
        ->and(VahanResponseSupport::looksLikeRcPayload($body ?? []))->toBeTrue();

    $normalized = VahanResponseSupport::normalize($body ?? [], 'TN28AQ3165');

    expect($normalized['rcRegnNo'])->toBe('TN28AQ3165')
        ->and($normalized['rcMakerDesc'])->toBe('ASHOK LEYLAND LTD')
        ->and($normalized['rcMakerModel'])->toBe('AL 3118 IL')
        ->and($normalized['rcVhClassDesc'])->toBe('Goods Carrier')
        ->and($normalized['rcInsurancePolicyNo'])->toBe('N7222771')
        ->and(VahanResponseSupport::toIsoDate($normalized['rcRegnDt']))->toBe('2013-05-28')
        ->and(VahanResponseSupport::toIsoDate($normalized['rcInsuranceUpto']))->toBe('2027-05-02')
        ->and(VahanResponseSupport::toIsoDate($normalized['rcFitUpto']))->toBe('2026-10-29')
        ->and(VahanResponseSupport::toIsoDate($normalized['rcPuccUpto']))->toBe('2027-02-03')
        ->and(VahanResponseSupport::toIsoDate($normalized['rcTaxUpto']))->toBe('2026-09-30')
        ->and(VahanResponseSupport::manufactureYear($normalized['rcManuMonthYr']))->toBe(2013);
});

test('vahan support treats official no-data as missing vehicle details', function () {
    $raw = [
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

    expect(VahanResponseSupport::isNoDataEnvelope($raw))->toBeTrue();
});

test('vahan support treats live staging statusMessage not-found as missing vehicle details', function () {
    $raw = [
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
    $body = VahanResponseSupport::unwrapBody($raw);

    expect($body)->toBeArray()
        ->and(VahanResponseSupport::looksLikeRcPayload($body ?? []))->toBeFalse()
        ->and(VahanResponseSupport::isNoDataEnvelope($raw, $body))->toBeTrue();
});
