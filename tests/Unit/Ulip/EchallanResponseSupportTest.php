<?php

declare(strict_types=1);

use App\Domains\Ulip\Support\EchallanResponseSupport;
use App\Domains\Ulip\Support\EchallanVehicleNumber;

test('echallan vehicle numbers follow the official 5 to 11 alphanumeric rule', function () {
    expect(EchallanVehicleNumber::normalize(' kl150000 '))->toBe('KL150000')
        ->and(EchallanVehicleNumber::isValid('KL150000'))->toBeTrue()
        ->and(EchallanVehicleNumber::isValid('KL07AB1234'))->toBeTrue()
        ->and(EchallanVehicleNumber::isValid('ABC12'))->toBeTrue()
        ->and(EchallanVehicleNumber::isValid('ABC1'))->toBeFalse()
        ->and(EchallanVehicleNumber::isValid('ABCDEFGHIJKL'))->toBeFalse()
        ->and(EchallanVehicleNumber::isValid('KL-150000'))->toBeFalse()
        ->and(EchallanVehicleNumber::isValid('KL 150000'))->toBeFalse();
});

test('echallan support unwraps the official Pending_data and Disposed_data envelope', function () {
    $raw = [
        'response' => [[
            'response' => [
                'data' => [
                    'Disposed_data' => [[
                        'challan_no' => 'KL48648220311113821',
                        'challan_status' => 'Disposed',
                        'dl_no' => null,
                        'court_address' => 'Secret Court Road',
                        'remark' => 'NA',
                        'offence_details' => [[
                            'act' => '',
                            'name' => 'test offence 1 rupee',
                        ]],
                    ]],
                    'Pending_data' => [[
                        'challan_no' => 'KL548476230713105383',
                        'challan_status' => 'Pending',
                        'name_of_violator' => 'T**T P*T L*D',
                        'dl_no' => 'KL0120230001234',
                        'court_address' => 'Secret Court Road',
                        'rto_distric_name' => 'Thiruvananthapuram',
                        'fine_imposed' => '7750',
                        'offence_details' => [[
                            'act' => 'S130(4)',
                            'name' => 'Fitness certificate not produced',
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

    $body = EchallanResponseSupport::unwrapBody($raw);

    expect($body)->toBeArray()
        ->and(EchallanResponseSupport::looksLikeChallanPayload($body ?? []))->toBeTrue();

    $normalized = EchallanResponseSupport::normalize($body ?? [], 'KL150000');
    $pending = $normalized['pending'][0] ?? [];
    $disposed = $normalized['disposed'][0] ?? [];

    expect($normalized['vehicle_number'])->toBe('KL150000')
        ->and($normalized['pending_count'])->toBe(1)
        ->and($normalized['disposed_count'])->toBe(1)
        ->and($pending['challan_no'] ?? null)->toBe('KL548476230713105383')
        ->and($pending['name_of_violator'] ?? null)->toBe('T**T P*T L*D')
        ->and($pending['dl_no'] ?? null)->toBe('KL0120230001234')
        ->and($pending['court_address'] ?? null)->toBe('Secret Court Road')
        ->and($pending['rto_distric_name'] ?? null)->toBe('Thiruvananthapuram')
        ->and($pending['offence_details'][0]['act'] ?? null)->toBe('S130(4)')
        ->and($disposed['remark'] ?? null)->toBe('NA')
        ->and($disposed['court_address'] ?? null)->toBe('Secret Court Road');
});

test('echallan support treats official code 305 as no data', function () {
    $raw = [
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

    expect(EchallanResponseSupport::isNoDataEnvelope($raw))->toBeTrue();
});
