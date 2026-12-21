<?php

declare(strict_types=1);

use App\Domains\Ulip\Support\CinNormalizer;
use App\Domains\Ulip\Support\DinNormalizer;
use App\Domains\Ulip\Support\DlNumberNormalizer;
use App\Domains\Ulip\Support\EwbNormalizer;
use App\Domains\Ulip\Support\SarathiDate;
use App\Domains\Ulip\Support\TgsarathiXml;
use App\Domains\Ulip\Support\UdyamAddressFormatter;
use App\Domains\Ulip\Support\UdyamNormalizer;
use App\Domains\Ulip\Support\UlipMaskedValue;
use App\Domains\Ulip\Support\UlipNullish;

test('cin normalizer accepts documented happy path and rejects invalid', function () {
    $happy = CinNormalizer::normalize('u01100ap2018ptc107442');
    expect($happy)->toBe('U01100AP2018PTC107442')
        ->and(CinNormalizer::isValid($happy))->toBeTrue()
        ->and(CinNormalizer::isValid('INVALID'))->toBeFalse()
        ->and(CinNormalizer::isValid('U01100AP2018PTC000001'))->toBeTrue();
});

test('din normalizer preserves leading zeros', function () {
    expect(DinNormalizer::normalize('9597232'))->toBe('09597232')
        ->and(DinNormalizer::isValid('09597232'))->toBeTrue()
        ->and(DinNormalizer::normalize('12AB'))->toBeNull();
});

test('ewb normalizer accepts a documented 12-digit number and rejects other formats', function () {
    expect(EwbNormalizer::normalize(' 101000609218 '))->toBe('101000609218')
        ->and(EwbNormalizer::normalize('1010 0060 9218'))->toBe('101000609218')
        ->and(EwbNormalizer::isValid('101000609218'))->toBeTrue()
        ->and(EwbNormalizer::normalize(101000609218))->toBe('101000609218')
        ->and(EwbNormalizer::isValid(EwbNormalizer::normalize(101000609218)))->toBeTrue()
        ->and(EwbNormalizer::isValid('10100060921'))->toBeFalse()
        ->and(EwbNormalizer::isValid('1010006092180'))->toBeFalse()
        ->and(EwbNormalizer::isValid('10100060921A'))->toBeFalse()
        ->and(EwbNormalizer::normalize(''))->toBeNull();
});

test('dl number normalizer accepts documented sarathi forms', function () {
    expect(DlNumberNormalizer::sarathi01Form('gj0420120005008'))->toBe('GJ04 20120005008')
        ->and(DlNumberNormalizer::sarathi01Form('GJ04 20120005008'))->toBe('GJ04 20120005008')
        ->and(DlNumberNormalizer::compact(' UP96 20110001440 '))->toBe('UP9620110001440')
        ->and(DlNumberNormalizer::isValidSarathi02('UP9620110001440'))->toBeTrue()
        ->and(DlNumberNormalizer::isValidSarathi02('ABC'))->toBeFalse()
        ->and(DlNumberNormalizer::isValidSarathi02('12345678'))->toBeFalse()
        ->and(DlNumberNormalizer::isValidSarathi01('not-a-licence'))->toBeFalse()
        ->and(DlNumberNormalizer::sameLicence('GJ04 20120005008', 'GJ0420120005008'))->toBeTrue()
        ->and(DlNumberNormalizer::tgsarathiForm(' ap01 120130018301 '))->toBe('AP01120130018301')
        ->and(DlNumberNormalizer::isValidTgsarathi('AP01120130018301'))->toBeTrue()
        ->and(DlNumberNormalizer::isValidTgsarathi('AP01-12013'))->toBeTrue()
        ->and(DlNumberNormalizer::tgsarathiForm('bad licence!'))->toBeNull();
});

test('tgsarathi xml parser reads documented success and not-found envelopes', function () {
    $success = TgsarathiXml::parse(
        '<NewDataSet><errors><isError>N</isError><errorMessage></errorMessage></errors><data><FullName>M*D*</FullName><DLNumber>AP01120130018301</DLNumber><DLStatus>APPROVED</DLStatus></data></NewDataSet>',
    );
    $missing = TgsarathiXml::parse(
        '<NewDataSet><errors><isError>Y</isError><errorMessage>No data found</errorMessage></errors><data><DLNumber></DLNumber></data></NewDataSet>',
    );
    $incomplete = TgsarathiXml::parse(
        '<NewDataSet><errors><isError>N</isError><errorMessage></errorMessage></errors><data><DLNumber></DLNumber></data></NewDataSet>',
    );

    expect($success)->not->toBeNull()
        ->and($success['not_found'])->toBeFalse()
        ->and($success['data']['DLNumber'])->toBe('AP01120130018301')
        ->and($missing['not_found'] ?? null)->toBeTrue()
        ->and($incomplete)->toBeNull()
        ->and(UlipMaskedValue::unmasked('M*D*U*U*A* S*Y*N*'))->toBeNull()
        ->and(UlipMaskedValue::unmasked('XXXXXXXXXXX'))->toBeNull()
        ->and(UlipMaskedValue::unmasked('XXXXXX1253'))->toBeNull()
        ->and(UlipMaskedValue::unmasked('29-4851/3 RAJAMPET COLONY'))->toBe('29-4851/3 RAJAMPET COLONY');
});

test('sarathi dates convert documented validity values to iso dates', function () {
    expect(SarathiDate::isoDate('27-04-2031'))->toBe('2031-04-27')
        ->and(SarathiDate::isoDate('1987-05-26'))->toBe('1987-05-26')
        ->and(SarathiDate::isIsoDate('1987-05-26'))->toBeTrue()
        ->and(SarathiDate::isIsoDate('2020-02-31'))->toBeFalse()
        ->and(SarathiDate::later('2028-02-16', '2031-04-27'))->toBe('2031-04-27');
});

test('udyam normalizer accepts a documented registration number and rejects other formats', function () {
    expect(UdyamNormalizer::normalize(' udyam-ap-01-0019566 '))->toBe('UDYAM-AP-01-0019566')
        ->and(UdyamNormalizer::isValid('UDYAM-AP-01-0019566'))->toBeTrue()
        ->and(UdyamNormalizer::stateCode('UDYAM-AP-01-0019566'))->toBe('AP')
        ->and(UdyamNormalizer::isValid('UDYAM-AP-01-001956'))->toBeFalse()
        ->and(UdyamNormalizer::isValid('UDYAM-A-01-0019566'))->toBeFalse()
        ->and(UdyamNormalizer::isValid('UDYAM-AP-1-0019566'))->toBeFalse()
        ->and(UdyamNormalizer::normalize(''))->toBeNull();
});

test('udyam address line omits city, district, and state', function () {
    $line = UdyamAddressFormatter::line([
        'flat_no' => '4/440',
        'building_name' => 'Tarimela',
        'road_street_lane' => 'Tarimela',
        'village_town' => 'Tarimela',
        'block_name' => 'Tarimela',
        'city_name' => 'Anantapur',
        'district_name' => 'ANANTHAPUR',
        'state' => 'ANDHRA PRADESH',
        'pincode' => '515611',
    ]);

    expect($line)->toBe('4/440, Tarimela, 515611')
        ->and($line)->not->toContain('Anantapur')
        ->and($line)->not->toContain('ANANTHAPUR')
        ->and($line)->not->toContain('ANDHRA PRADESH');
});

test('ulip nullish normalizes provider nullish strings', function () {
    expect(UlipNullish::normalize('null'))->toBeNull()
        ->and(UlipNullish::normalize('true'))->toBeTrue()
        ->and(UlipNullish::normalize('false'))->toBeFalse();
});
