<?php

declare(strict_types=1);

use App\Domains\Ulip\Support\CinNormalizer;
use App\Domains\Ulip\Support\DinNormalizer;
use App\Domains\Ulip\Support\DlNumberNormalizer;
use App\Domains\Ulip\Support\EwbNormalizer;
use App\Domains\Ulip\Support\SarathiDate;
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
        ->and(DlNumberNormalizer::isValidSarathi01('not-a-licence'))->toBeFalse()
        ->and(DlNumberNormalizer::sameLicence('GJ04 20120005008', 'GJ0420120005008'))->toBeTrue();
});

test('sarathi dates convert documented validity values to iso dates', function () {
    expect(SarathiDate::isoDate('27-04-2031'))->toBe('2031-04-27')
        ->and(SarathiDate::isoDate('1987-05-26'))->toBe('1987-05-26')
        ->and(SarathiDate::later('2028-02-16', '2031-04-27'))->toBe('2031-04-27');
});

test('ulip nullish normalizes provider nullish strings', function () {
    expect(UlipNullish::normalize('null'))->toBeNull()
        ->and(UlipNullish::normalize('true'))->toBeTrue()
        ->and(UlipNullish::normalize('false'))->toBeFalse();
});
