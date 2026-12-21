<?php

declare(strict_types=1);

use App\Domains\Ulip\Support\CinNormalizer;
use App\Domains\Ulip\Support\DinNormalizer;
use App\Domains\Ulip\Support\EwbNormalizer;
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

test('ulip nullish normalizes provider nullish strings', function () {
    expect(UlipNullish::normalize('null'))->toBeNull()
        ->and(UlipNullish::normalize('true'))->toBeTrue()
        ->and(UlipNullish::normalize('false'))->toBeFalse();
});
