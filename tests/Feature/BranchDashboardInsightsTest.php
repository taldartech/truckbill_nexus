<?php

declare(strict_types=1);

use App\Domains\Company\BranchDashboardService;
use App\Domains\Partload\PartloadOperationalOverview;
use App\Support\Tenant\TenantContextHolder;

require_once dirname(__DIR__).'/Support/PartloadHelpers.php';
require_once dirname(__DIR__).'/Support/OwnFleetTripHelpers.php';

beforeEach(function () {
    TenantContextHolder::clear();
});

afterEach(function () {
    TenantContextHolder::clear();
});

test('partload live operations expose inward pending as forward plus delivery pending', function () {
    $ctx = partloadWorkspace();

    $overview = app(PartloadOperationalOverview::class)->forBranch(
        $ctx['company'],
        $ctx['branch'],
        $ctx['owner'],
    );

    expect($overview)->not->toBeNull()
        ->and($overview['can_view_inwards'])->toBeTrue()
        ->and($overview['metrics']['pending_forward'])->toBe(0)
        ->and($overview['metrics']['pending_deliveries'])->toBe(0)
        ->and($overview['metrics']['inward_pending'])->toBe(0)
        ->and($overview['links']['inwards'])->toBeString();
});

test('branch dashboard analytics trends partload inwards and returns fleet utilization details', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);

    $analytics = app(BranchDashboardService::class)->buildAnalytics(
        $ctx['company'],
        $ctx['branch'],
        $ctx['owner'],
        ['key' => 'this_month', 'label' => 'This Month', 'from' => now()->startOfMonth()->toDateString(), 'to' => now()->toDateString()],
    );

    expect($analytics['fleet_utilization'])->toBeArray()
        ->and($analytics['fleet_utilization']['utilization'])->toHaveKeys([
            'rate',
            'total_fleet',
            'available_days',
            'running_days',
            'idle_days',
            'period_days',
        ])
        ->and($analytics['fleet_utilization']['idle_trucks'])->toBeArray()
        ->and($analytics['fleet_utilization']['idle_thresholds']['default_filter_days'])->toBe(7);

    $partload = partloadWorkspace();
    $partloadAnalytics = app(BranchDashboardService::class)->buildAnalytics(
        $partload['company'],
        $partload['branch'],
        $partload['owner'],
    );

    expect($partloadAnalytics['partload']['trend'][0])->toHaveKeys(['month', 'bilties', 'inwards'])
        ->and($partloadAnalytics['partload']['trend'][0])->not->toHaveKey('challans');
});
