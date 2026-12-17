<?php

declare(strict_types=1);

use App\Domains\Company\BranchDashboardService;
use App\Models\Company;

test('branch dashboard period defaults to this month and supports presets and custom ranges', function () {
    $service = app(BranchDashboardService::class);
    $company = new Company;
    $company->timezone = 'Asia/Kolkata';

    $defaultPeriod = $service->resolvePeriod($company, null);
    expect($defaultPeriod['key'])->toBe('this_month')
        ->and($defaultPeriod['label'])->toBe('This Month')
        ->and($defaultPeriod['from'])->toBeString()
        ->and($defaultPeriod['to'])->toBeString()
        ->and($defaultPeriod['from'] <= $defaultPeriod['to'])->toBeTrue();

    $today = $service->resolvePeriod($company, 'today');
    expect($today['key'])->toBe('today')
        ->and($today['from'])->toBe($today['to']);

    $sevenDays = $service->resolvePeriod($company, '7d');
    expect($sevenDays['key'])->toBe('7d')
        ->and($sevenDays['from'] <= $sevenDays['to'])->toBeTrue();

    $lastMonth = $service->resolvePeriod($company, 'last_month');
    expect($lastMonth['key'])->toBe('last_month')
        ->and($lastMonth['from'] <= $lastMonth['to'])->toBeTrue();

    // Swapped custom dates are normalized chronologically
    $custom = $service->resolvePeriod($company, 'custom', '2026-12-15', '2026-12-01');
    expect($custom['key'])->toBe('custom')
        ->and($custom['from'])->toBe('2026-12-01')
        ->and($custom['to'])->toBe('2026-12-15');

    // Invalid custom date falls back safely to this_month
    $fallback = $service->resolvePeriod($company, 'custom', 'not-a-date', '2026-12-15');
    expect($fallback['key'])->toBe('this_month');
});
