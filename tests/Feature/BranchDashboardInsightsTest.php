<?php

declare(strict_types=1);

use App\Domains\Company\BranchDashboardService;
use App\Domains\Company\DashboardPeriod;
use App\Domains\Partload\PartloadOperationalOverview;
use App\Support\Tenant\TenantContextHolder;
use Illuminate\Http\Request;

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

test('branch dashboard payload includes module snapshots and a six month trend', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);

    $payload = app(BranchDashboardService::class)->forBranch(
        $ctx['company'],
        $ctx['branch'],
        $ctx['owner'],
        DashboardPeriod::fromRequest(Request::create('/dashboard')),
    );

    expect($payload['modules']['ownfleet'])->not->toBeNull()
        ->and($payload['modules']['ownfleet'])->toHaveKeys([
            'trips',
            'running_trips',
            'completed_trips',
            'available_vehicles',
        ])
        ->and($payload['chart'])->toHaveCount(6)
        ->and($payload['chart'][0])->toHaveKeys(['month', 'revenue', 'expenses']);

    $partload = partloadWorkspace();
    $partloadPayload = app(BranchDashboardService::class)->forBranch(
        $partload['company'],
        $partload['branch'],
        $partload['owner'],
        DashboardPeriod::fromRequest(Request::create('/dashboard')),
    );

    expect($partloadPayload['modules']['partload'])->not->toBeNull()
        ->and($partloadPayload['modules']['partload'])->toHaveKeys([
            'bilties',
            'in_transit',
            'pending_loading',
            'pending_deliveries',
        ]);
});
