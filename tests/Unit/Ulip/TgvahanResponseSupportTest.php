<?php

declare(strict_types=1);

use App\Domains\Ulip\Support\TgvahanResponseSupport;

test('telangana vehicle numbers start with tg after normalization', function () {
    expect(TgvahanResponseSupport::isTelanganaVehicle('TG08T1024'))->toBeTrue()
        ->and(TgvahanResponseSupport::isTelanganaVehicle('TN28AQ3165'))->toBeFalse();
});

test('tgvahan support unwraps the official xml payload and maps documented dates', function () {
    $raw = ulipFakeTgvahanSuccess();
    $body = TgvahanResponseSupport::unwrapBody($raw);

    expect($body)->toBeArray()
        ->and($body['Regn_No'] ?? null)->toBe('TG08T1024')
        ->and($body['isError'] ?? null)->toBe('N');

    $normalized = TgvahanResponseSupport::normalize($body ?? [], 'TG08T1024');

    expect($normalized['Maker_Name'])->toBe('ASHOK LEYLAND LTD')
        ->and($normalized['Model_Desc'])->toBe('EA 1920/66 H CO FES BSVI-PH2')
        ->and($normalized['Vehicle_Classdesc'])->toBe('Goods Carriage')
        ->and($normalized['Insurance_No'])->toBe('123')
        ->and(TgvahanResponseSupport::toIsoDate($normalized['RegistrationDate']))->toBe('2024-04-23')
        ->and(TgvahanResponseSupport::toIsoDate($normalized['Insurance_Validity']))->toBe('2025-03-14')
        ->and(TgvahanResponseSupport::toIsoDate($normalized['FC_Validity']))->toBe('2026-04-22')
        ->and(TgvahanResponseSupport::toIsoDate($normalized['Tax_Validity']))->toBe('2024-09-30')
        ->and($normalized['PUCCVALIDTO'])->toBeNull()
        ->and($normalized['Chassis_No'])->toBe('MB1A5CHD7RPNA1586')
        ->and($normalized['Engine_No'])->toBe('RNPZ107043')
        ->and($normalized['PERMITNO'])->toBe('TG008/2982/NPPUC/2024')
        ->and($normalized['PERMIT_TYPE'])->toBe('NP')
        ->and(TgvahanResponseSupport::toIsoDate($normalized['Permit_Validity']))->toBe('2029-04-23')
        ->and(TgvahanResponseSupport::manufactureYear($normalized['Make_Yr']))->toBe(2024);
});

test('tgvahan support treats official no-data xml as missing vehicle details', function () {
    $raw = ulipFakeTgvahanNotFound();

    expect(TgvahanResponseSupport::isNoDataEnvelope($raw))->toBeTrue();
});
