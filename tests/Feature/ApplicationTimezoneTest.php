<?php

declare(strict_types=1);

use App\Domains\Company\DashboardPeriod;
use App\Models\Company;
use App\Models\User;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require_once dirname(__DIR__).'/Support/OwnFleetTripHelpers.php';

test('application timezone defaults to Asia/Kolkata and timestamps persist in UTC', function () {
    expect(config('app.timezone'))->toBe('Asia/Kolkata')
        ->and(config('app.schedule_timezone'))->toBe('UTC');

    $instant = CarbonImmutable::parse('2026-04-01 00:30:00', 'Asia/Kolkata');
    CarbonImmutable::setTestNow($instant);

    $user = User::factory()->customer()->create();
    $stored = DB::table('users')->where('id', $user->id)->value('created_at');

    expect($user->created_at?->utc()->format('Y-m-d H:i:s'))->toBe('2026-03-31 19:00:00')
        ->and(substr((string) $stored, 0, 19))->toBe('2026-03-31 19:00:00');

    CarbonImmutable::setTestNow();
});

test('historical UTC timestamps keep the same absolute instant after the timezone change', function () {
    $user = User::factory()->customer()->create();
    DB::table('users')->where('id', $user->id)->update([
        'created_at' => '2026-03-31 19:00:00',
        'updated_at' => '2026-03-31 19:00:00',
    ]);

    $fresh = $user->fresh();

    expect($fresh?->created_at?->utc()->format('Y-m-d H:i:s'))->toBe('2026-03-31 19:00:00')
        ->and($fresh?->created_at?->timezone('Asia/Kolkata')->format('Y-m-d H:i:s'))->toBe('2026-04-01 00:30:00')
        ->and(substr((string) DB::table('users')->where('id', $user->id)->value('created_at'), 0, 19))
        ->toBe('2026-03-31 19:00:00');
});

test('date-only bilty dates are not timezone shifted', function () {
    $ctx = tripWorkspace();
    $lr = tripCreateOwnFleetLr($ctx, '2026-04-01');

    expect($lr->fresh()?->lr_date?->toDateString())->toBe('2026-04-01')
        ->and(substr((string) DB::table('lorry_receipts')->where('id', $lr->id)->value('lr_date'), 0, 10))
        ->toBe('2026-04-01');
});

test('company business clock rolls to the next Indian day after 18:30 UTC', function () {
    $company = Company::factory()->create([
        'timezone' => 'Asia/Kolkata',
    ]);

    expect(CompanyBusinessClock::today($company, CarbonImmutable::parse('2026-03-31 18:29:59', 'UTC')))
        ->toBe('2026-03-31')
        ->and(CompanyBusinessClock::today($company, CarbonImmutable::parse('2026-03-31 18:30:00', 'UTC')))
        ->toBe('2026-04-01')
        ->and(CompanyBusinessClock::today($company, CarbonImmutable::parse('2026-12-31 18:30:00', 'UTC')))
        ->toBe('2027-01-01');
});

test('financial year filter starts on 1 April in the Indian calendar', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-03-31 23:30:00', 'Asia/Kolkata'));
    $before = DashboardPeriod::fromRequest(
        Request::create('/dashboard', 'GET', ['period' => 'financial_year']),
    );

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-04-01 00:30:00', 'Asia/Kolkata'));
    $after = DashboardPeriod::fromRequest(
        Request::create('/dashboard', 'GET', ['period' => 'financial_year']),
    );

    expect($before->from)->toBe('2026-04-01')
        ->and($before->to)->toBe('2027-03-31')
        ->and($after->from)->toBe('2027-04-01')
        ->and($after->to)->toBe('2027-04-01');

    CarbonImmutable::setTestNow();
});
