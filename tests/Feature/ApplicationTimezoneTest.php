<?php

declare(strict_types=1);

use App\Domains\Company\DashboardPeriod;
use App\Models\Company;
use App\Models\User;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require_once dirname(__DIR__).'/Support/OwnFleetTripHelpers.php';

test('application timezone defaults to Asia/Kolkata and timestamps persist in UTC', function () {
    expect(config('app.timezone'))->toBe('Asia/Kolkata')
        ->and(config('app.schedule_timezone'))->toBe('Asia/Kolkata')
        ->and(config('subscription.timezone'))->toBe('Asia/Kolkata');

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

test('query builder date-only writes keep the Indian calendar date', function () {
    $ctx = tripWorkspace();
    $lr = tripCreateOwnFleetLr($ctx, '2026-04-01');

    DB::table('lorry_receipts')->where('id', $lr->id)->update([
        'lr_date' => '2026-04-01',
    ]);

    expect(substr((string) DB::table('lorry_receipts')->where('id', $lr->id)->value('lr_date'), 0, 10))
        ->toBe('2026-04-01')
        ->and($lr->fresh()?->lr_date?->toDateString())->toBe('2026-04-01');
});

test('password reset tokens remain valid when stored as UTC wall clocks', function () {
    $instant = CarbonImmutable::parse('2026-12-27 11:30:00', 'Asia/Kolkata');
    CarbonImmutable::setTestNow($instant);

    $user = User::factory()->customer()->create();
    $token = app('auth.password.broker')->createToken($user);
    $stored = substr((string) DB::table('password_reset_tokens')->where('email', $user->email)->value('created_at'), 0, 19);

    expect($stored)->toBe('2026-12-27 06:00:00')
        ->and(app('auth.password.broker')->tokenExists($user, $token))->toBeTrue();

    CarbonImmutable::setTestNow();
});

test('query builder datetime writes store the same UTC instant Eloquent reads back', function () {
    $instant = CarbonImmutable::parse('2026-12-27 11:30:00', 'Asia/Kolkata');
    CarbonImmutable::setTestNow($instant);

    $user = User::factory()->customer()->create();
    DB::table('users')->where('id', $user->id)->update([
        'updated_at' => now(),
    ]);

    $stored = substr((string) DB::table('users')->where('id', $user->id)->value('updated_at'), 0, 19);
    $fresh = $user->fresh();

    expect($stored)->toBe('2026-12-27 06:00:00')
        ->and($fresh?->updated_at?->utc()->format('Y-m-d H:i:s'))->toBe('2026-12-27 06:00:00')
        ->and($fresh?->updated_at?->timezone('Asia/Kolkata')->format('Y-m-d H:i:s'))->toBe('2026-12-27 11:30:00');

    CarbonImmutable::setTestNow();
});

test('business scheduled commands run on the Asia/Kolkata clock', function () {
    $commands = [
        'subscription:dispatch-trial-reminders',
        'fleet:dispatch-asset-reminders',
        'subscription:evaluate-lifecycle',
        'subscription:apply-scheduled-changes',
        'subscription:retry-invoice-emails',
        'tax:reset-transporter-declarations',
        'ulip:archive-audit-logs',
    ];

    $events = collect(app(Schedule::class)->events());

    foreach ($commands as $command) {
        $event = $events->first(fn ($scheduled): bool => str_contains((string) $scheduled->command, $command));

        expect($event)->not->toBeNull()
            ->and($event?->timezone)->toBe('Asia/Kolkata');
    }
});
