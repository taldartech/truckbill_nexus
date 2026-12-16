<?php

declare(strict_types=1);

use App\Domains\Ulip\Enums\UlipScopeType;
use App\Domains\Ulip\Support\CinNormalizer;
use App\Domains\Ulip\Support\DinNormalizer;
use App\Domains\Ulip\Support\UlipNullish;
use App\Domains\Ulip\Support\UlipScopeKey;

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

test('ulip nullish normalizes provider nullish strings', function () {
    expect(UlipNullish::normalize('null'))->toBeNull()
        ->and(UlipNullish::normalize('true'))->toBeTrue()
        ->and(UlipNullish::normalize('false'))->toBeFalse();
});

test('scope keys are stable', function () {
    expect(UlipScopeKey::make(UlipScopeType::Global, null, null))->toBe('global')
        ->and(UlipScopeKey::make(UlipScopeType::Company, 'company-uuid', null))->toBe('company:company-uuid')
        ->and(UlipScopeKey::make(UlipScopeType::User, null, 42))->toBe('user:42');
});
