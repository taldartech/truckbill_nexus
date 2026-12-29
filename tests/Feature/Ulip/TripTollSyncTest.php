<?php

declare(strict_types=1);

use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\OwnFleet\Toll\TripTollAutoSync;
use App\Domains\OwnFleet\Trip\TripService;
use App\Jobs\SyncTripTollTransactionsJob;
use App\Models\TripTollTransaction;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/../../Support/TripTollHelpers.php';

beforeEach(function () {
    $this->ctx = tripTollSetUp();
    $this->now = CarbonImmutable::now('UTC')->startOfMinute();
});

afterEach(function () {
    TenantContextHolder::clear();
});

test('crossings inside an ongoing trip are assigned once and shown in IST', function () {
    $trip = tripTollTrip($this->ctx, $this->now->subHours(6));
    $crossing = $this->now->subHours(4);
    tripTollCrossings([
        'before' => $this->now->subHours(7),
        'out' => $crossing,
        'back' => $this->now->subHours(2),
    ]);

    tripTollFetch($this->ctx, $trip);
    tripTollFetch($this->ctx, $trip);

    $rows = TripTollTransaction::query()->orderBy('crossed_at')->get();
    expect($rows->pluck('seq_no')->all())->toBe(['out', 'back'])
        ->and($rows->pluck('trip_id')->unique()->all())->toBe([$trip->id])
        ->and($rows->first()->crossed_at->equalTo($crossing))->toBeTrue();

    tripTollAs($this->ctx)->get(route('branch.trips.show', $trip))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('tollTransactions.summary.total_crossings', 2)
            ->where('tollTransactions.history_incomplete', false)
            ->where('tollTransactions.rows.0.crossed_at', $crossing->timezone('Asia/Kolkata')->format('d-M-Y h:i A')));
});

test('completed trips only take crossings between departure and arrival', function (string $type) {
    $trip = tripTollTrip($this->ctx, $this->now->subHours(10), $this->now->subHours(5), $type);
    tripTollCrossings(['inside' => $this->now->subHours(8), 'after' => $this->now->subHours(4)]);

    tripTollFetch($this->ctx, $trip);

    expect(TripTollTransaction::query()->pluck('trip_id', 'seq_no')->all())->toBe(['inside' => $trip->id]);
})->with(['one_way', 'round_trip', 'multi_point']);

test('crossings of one vehicle are split across its trips', function () {
    $first = tripTollTrip($this->ctx, $this->now->subHours(20), $this->now->subHours(12));
    $second = tripTollTrip($this->ctx, $this->now->subHours(10));
    tripTollCrossings(['a' => $this->now->subHours(15), 'b' => $this->now->subHours(5)]);

    tripTollFetch($this->ctx, $second);

    expect(TripTollTransaction::query()->pluck('trip_id', 'seq_no')->all())
        ->toEqual(['a' => $first->id, 'b' => $second->id])
        ->and($first->fresh()->toll_last_fetched_at)->not->toBeNull();
});

test('overlapping trips leave a crossing for review until it is confirmed', function () {
    $first = tripTollTrip($this->ctx, $this->now->subHours(10), $this->now->subHours(2));
    $second = tripTollTrip($this->ctx, $this->now->subHours(6));
    tripTollCrossings(['shared' => $this->now->subHours(4)]);

    tripTollFetch($this->ctx, $first);
    $transaction = TripTollTransaction::query()->sole();
    expect($transaction->trip_id)->toBeNull();

    tripTollAs($this->ctx)->get(route('branch.trips.expenses', $second))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('tollTransactions.rows.0.status', 'review'));

    tripTollAs($this->ctx)->post(route('branch.trips.tolls.assign', [$second, $transaction->id]))->assertSessionHasNoErrors();
    tripTollFetch($this->ctx, $first);

    expect($transaction->fresh()->trip_id)->toBe($second->id);
});

test('long trips keep earlier crossings and flag gaps beyond 72 hours', function () {
    $trip = tripTollTrip($this->ctx, $this->now->subHours(100));
    tripTollCrossings(['early' => $this->now->subHours(10)]);
    tripTollFetch($this->ctx, $trip);

    tripTollCrossings(['late' => $this->now->subHours(1)]);
    tripTollFetch($this->ctx, $trip);

    expect(TripTollTransaction::query()->where('trip_id', $trip->id)->count())->toBe(2)
        ->and($trip->fresh()->toll_history_incomplete)->toBeTrue();
});

test('regular fetching keeps a trip longer than 72 hours complete', function () {
    $trip = tripTollTrip($this->ctx, $this->now->subHours(100));
    $trip->forceFill(['toll_last_fetched_at' => $this->now->subHours(40)])->save();
    tripTollCrossings(['mid' => $this->now->subHours(20)]);

    tripTollFetch($this->ctx, $trip);

    expect($trip->fresh()->toll_history_incomplete)->toBeFalse();
});

test('an old completed trip warns that its history is unavailable', function () {
    $trip = tripTollTrip($this->ctx, $this->now->subDays(60), $this->now->subDays(59));

    tripTollAs($this->ctx)->get(route('branch.trips.show', $trip))
        ->assertInertia(fn ($page) => $page->where('tollTransactions.history_incomplete', true));

    tripTollFetch($this->ctx, $trip);
    expect($trip->fresh()->toll_history_incomplete)->toBeTrue();
});

test('automatic sync stays off until approved and then queues once per vehicle', function () {
    Queue::fake();
    tripTollTrip($this->ctx, $this->now->subHours(20), $this->now->subHours(10));
    $trip = tripTollTrip($this->ctx, $this->now->subHours(3));

    $this->artisan('ulip:sync-trip-tolls')->assertSuccessful();
    Queue::assertNothingPushed();

    config(['ulip.fastag_auto_sync_enabled' => true]);
    expect(app(TripTollAutoSync::class)->dispatchDue())->toBe(1);
    Queue::assertPushed(SyncTripTollTransactionsJob::class, 1);

    tripTollCrossings(['auto' => $this->now->subHours(2)->subMinutes(30)]);
    TenantContextHolder::clear();
    app()->call([new SyncTripTollTransactionsJob($trip->id, $trip->vehicle_id), 'handle']);

    expect(TripTollTransaction::query()->sole()->trip_id)->toBe($trip->id);
});

test('completing a trip drops later crossings and queues a final fetch', function () {
    $trip = tripTollDispatched($this->ctx);
    $trip->forceFill(['departure_at' => $this->now->subHours(5)])->save();
    tripTollCrossings(['during' => $this->now->subHours(3), 'later' => $this->now->subHour()]);
    tripTollFetch($this->ctx, $trip);

    Queue::fake();
    config(['ulip.fastag_auto_sync_enabled' => true]);
    tripActivate($this->ctx['company'], $this->ctx['branch']);
    $completed = app(TripService::class)->complete($trip->fresh(), $this->ctx['member'], [
        'ending_odometer' => '1150',
        'actual_arrival_at' => $this->now->subHours(2)->timezone('Asia/Kolkata')->format('Y-m-d H:i:s'),
    ]);

    expect($completed->status)->toBe(TripStatus::Completed)
        ->and(TripTollTransaction::query()->pluck('trip_id', 'seq_no')->all())->toEqual(['during' => $trip->id, 'later' => null]);
    Queue::assertPushed(SyncTripTollTransactionsJob::class, fn (SyncTripTollTransactionsJob $job) => $job->final);
});
