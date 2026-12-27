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

test('branch dashboard payload stays unified and follows the selected period chart', function () {
    $ctx = tripWorkspace();
    tripActivate($ctx['company'], $ctx['branch']);
    $period = DashboardPeriod::fromRequest(Request::create('/dashboard'));

    $payload = app(BranchDashboardService::class)->forBranch(
        $ctx['company'],
        $ctx['branch'],
        $ctx['owner'],
        $period,
    );
    $days = (int) ((strtotime($period->to) - strtotime($period->from)) / 86400) + 1;

    expect($payload)->not->toHaveKey('modules')
        ->and($payload['fleet'])->not->toBeNull()
        ->and($payload['fleet'])->toHaveKeys([
            'own_vehicles',
            'available_vehicles',
            'vehicles_on_trip',
            'maintenance_vehicles',
            'unavailable_vehicles',
        ])
        ->and($payload['chart_grain'])->toBe('day')
        ->and($payload['chart'])->toHaveCount($days)
        ->and($payload['chart'][0])->toHaveKeys(['month', 'revenue', 'expenses', 'profit', 'margin']);

    $partload = partloadWorkspace();
    $partloadPayload = app(BranchDashboardService::class)->forBranch(
        $partload['company'],
        $partload['branch'],
        $partload['owner'],
        $period,
    );

    expect($partloadPayload)->not->toHaveKey('modules')
        ->and($partloadPayload['fleet'])->toBeNull()
        ->and($partloadPayload['summary']['bilties'])->toBe(0);
});
