<?php

declare(strict_types=1);

use App\Domains\OwnFleet\Toll\TollPlazaMatcher;
use App\Models\TollPlaza;
use App\Models\TollPlazaMapping;
use App\Models\TripExpense;
use App\Models\TripTollTransaction;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;

require_once __DIR__.'/../../Support/TripTollHelpers.php';

beforeEach(function () {
    $this->ctx = tripTollSetUp();
    $this->now = CarbonImmutable::now('UTC')->startOfMinute();
    $this->trip = tripTollTrip($this->ctx, $this->now->subHours(8));
    ulipFakeTollPlazas([tripTollPlaza()], true);
    tripTollCrossings(['one' => $this->now->subHours(4)]);
});

afterEach(function () {
    TenantContextHolder::clear();
});

test('plaza names are normalized across spelling variants', function () {
    expect(TollPlazaMatcher::normalize('Jamli Toll Pllaza  (Sendhwa )'))->toBe('jamli sendhwa')
        ->and(TollPlazaMatcher::normalize('TUNDLA-TOLL PLAZA'))->toBe('tundla')
        ->and(TollPlazaMatcher::searchTerm('GMR Chillakallu Toll Plaza'))->toBe('chillakallu');
});

test('a matched plaza is priced with the single journey rate of the vehicle category', function (string $category, string $amount) {
    tripTollClassify($this->ctx, $category);
    tripTollFetch($this->ctx, $this->trip);

    $row = TripTollTransaction::query()->sole();
    expect($row->matched_toll_code)->toBe('180001')
        ->and($row->toll_category?->value)->toBe($category)
        ->and($row->estimated_charge)->toBe($amount)
        ->and($row->rate_snapshot['single'])->toBe($amount)
        ->and($row->rate_effective_from)->not->toBeNull()
        ->and(TripExpense::query()->count())->toBe(0);
})->with([
    ['bus_truck', '365.00'],
    ['multi_axle', '400.00'],
    ['seven_or_more_axle', '695.00'],
]);

test('an unverified vehicle class needs a manual category', function () {
    tripTollFetch($this->ctx, $this->trip);
    $row = TripTollTransaction::query()->sole();
    expect($row->estimated_charge)->toBeNull()
        ->and($row->rate_unavailable_reason)->toBe('Select the vehicle toll category.');

    tripTollAs($this->ctx)->post(route('branch.trips.tolls.category', $this->trip), ['toll_category' => 'light_commercial'])
        ->assertSessionHasNoErrors();
    tripTollAs($this->ctx)->post(route('branch.trips.tolls.rates', $this->trip))->assertSessionHasNoErrors();

    expect($row->fresh()->estimated_charge)->toBe('175.00');
});

test('a crossing class that differs from the selected FASTag is not priced automatically', function () {
    tripTollClassify($this->ctx);
    ulipFakeFastagTransactions([
        ulipFakeFastagTransaction('other', $this->now->subHours(3)->timezone('Asia/Kolkata')->format('Y-m-d H:i:s'), TRIP_TOLL_VEHICLE, vehicleType: 'VC7'),
    ], true);

    tripTollFetch($this->ctx, $this->trip);

    expect(TripTollTransaction::query()->sole()->toll_category)->toBeNull();
});

test('ambiguous plazas wait for confirmation and the confirmed mapping is reused', function () {
    tripTollClassify($this->ctx);
    ulipFakeTollPlazas([tripTollPlaza(), tripTollPlaza(['tollCode' => 180002, 'tollName' => 'Tundla East', 'busRateSingle' => 500])], true);
    tripTollFetch($this->ctx, $this->trip);

    $row = TripTollTransaction::query()->sole();
    expect($row->toll_plaza_id)->toBeNull()->and($row->plaza_candidate_ids)->toHaveCount(2);

    $plaza = TollPlaza::query()->where('toll_code', '180002')->sole();
    tripTollAs($this->ctx)->post(route('branch.trips.tolls.plaza', [$this->trip, $row->id]), ['toll_plaza_id' => $plaza->id])
        ->assertSessionHasNoErrors();

    tripTollCrossings(['two' => $this->now->subHours(2)]);
    tripTollFetch($this->ctx, $this->trip);

    expect(TollPlazaMapping::query()->count())->toBe(1)
        ->and(TripTollTransaction::query()->pluck('estimated_charge')->all())->toBe(['500.00', '500.00']);
});

test('an unmatched plaza can be found by code', function () {
    tripTollCrossings(['odd' => $this->now->subHours(3)], 'Unknown Crossing', '10.0,70.0');
    tripTollFetch($this->ctx, $this->trip);
    $row = TripTollTransaction::query()->sole();
    expect($row->plaza_candidate_ids)->toBe([]);

    tripTollAs($this->ctx)->post(route('branch.trips.tolls.plaza-search', [$this->trip, $row->id]), ['field' => 'toll_code', 'term' => '180001'])
        ->assertSessionHasNoErrors();

    expect($row->fresh()->plaza_candidate_ids)->toHaveCount(1);
});

test('the available tariff is used regardless of its validity dates', function (array $overrides, ?string $effective) {
    tripTollClassify($this->ctx);
    ulipFakeTollPlazas([tripTollPlaza($overrides)], true);
    tripTollFetch($this->ctx, $this->trip);

    $row = TripTollTransaction::query()->sole();
    expect($row->estimated_charge)->toBe('365.00')
        ->and($row->rate_unavailable_reason)->toBeNull()
        ->and($row->rate_effective_from?->toDateString())->toBe($effective);
})->with([
    [['dtEffectiveRates' => '01-01-2099', 'dtRateRevision' => '31-12-2099'], '2099-01-01'],
    [['dtEffectiveRates' => '01-10-2020', 'dtRateRevision' => '31-03-2021'], '2020-10-01'],
    [['dtEffectiveRates' => null], null],
]);

test('a missing single journey rate is marked unavailable', function () {
    tripTollClassify($this->ctx);
    ulipFakeTollPlazas([tripTollPlaza(['busRateSingle' => 0])], true);
    tripTollFetch($this->ctx, $this->trip);

    $row = TripTollTransaction::query()->sole();
    expect($row->estimated_charge)->toBeNull()
        ->and($row->rate_unavailable_reason)->toBe('No single journey rate is published for this category.');
});
