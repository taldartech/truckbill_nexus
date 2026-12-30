<?php

declare(strict_types=1);

use App\Domains\Ulip\Support\VahanChassisEngine;

test('vahan chassis and engine inputs follow the official VAHAN/05 formats', function () {
    expect(VahanChassisEngine::normalize(' MBJTYKL1SPK188136 '))->toBe('MBJTYKL1SPK188136')
        ->and(VahanChassisEngine::isValidChassis('MBJTYKL1SPK188136'))->toBeTrue()
        ->and(VahanChassisEngine::isValidChassis('ABCD'))->toBeFalse()
        ->and(VahanChassisEngine::isValidChassis('MBJ TYKL1SPK188136'))->toBeFalse()
        ->and(VahanChassisEngine::isValidEngine('62242'))->toBeTrue()
        ->and(VahanChassisEngine::isValidEngine(''))->toBeFalse()
        ->and(VahanChassisEngine::isValidEngine('62 242'))->toBeFalse();
});
