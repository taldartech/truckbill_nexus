<?php

declare(strict_types=1);

use App\Domains\OwnFleet\Trip\OwnFleetBiltyGoodsDescription;

test('legacy round trip route tags are stripped from goods descriptions', function (): void {
    expect(OwnFleetBiltyGoodsDescription::sanitize('Leg 1: Ahmedabad office → jaipur'))->toBeNull()
        ->and(OwnFleetBiltyGoodsDescription::sanitize('Leg 1: Ahmedabad office → jaipur — Steel coils'))->toBe('Steel coils')
        ->and(OwnFleetBiltyGoodsDescription::sanitize('Industrial Machinery Parts'))->toBe('Industrial Machinery Parts')
        ->and(OwnFleetBiltyGoodsDescription::sanitize('Leg 1 cargo'))->toBe('Leg 1 cargo')
        ->and(OwnFleetBiltyGoodsDescription::label(null, 'Cement'))->toBe('Cement')
        ->and(OwnFleetBiltyGoodsDescription::label('Leg 2: Pune → Nashik', null))->toBe('');
});
