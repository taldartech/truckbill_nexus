<?php

declare(strict_types=1);

use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\OwnFleet\Trip\TripExpenseService;
use App\Domains\OwnFleet\Trip\TripService;
use App\Models\OwnerCatalogueItem;
use App\Models\TripExpense;
use Carbon\CarbonImmutable;
use Database\Seeders\RbacSeeder;
use Database\Seeders\SubscriptionCatalogueSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';

beforeEach(function () {
    Cache::flush();
    (new RbacSeeder)->run();
    (new SubscriptionCatalogueSeeder)->run();
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

dataset('utc_ist_midnight_boundaries', [
    '18:29:59 UTC (still prior IST day)' => ['2026-06-10 18:29:59'],
    '18:30:00 UTC (IST midnight)' => ['2026-06-10 18:30:00'],
    '00:00:01 IST (stored instant)' => ['2026-06-10 18:30:01'],
]);

dataset('december_utc_ist_day_rollover', [
    '2026-12-02 18:29:59 UTC → 2026-12-02 IST' => ['2026-12-02 18:29:59', '2026-12-02'],
    '2026-12-02 18:30:00 UTC → 2026-12-03 IST' => ['2026-12-02 18:30:00', '2026-12-03'],
    '2026-12-02 19:30:00 UTC → 2026-12-03 IST' => ['2026-12-02 19:30:00', '2026-12-03'],
]);

test('trip expense on bilty business date is accepted at UTC/IST day boundary', function (string $frozenUtc) {
    CarbonImmutable::setTestNow(CarbonImmutable::parse($frozenUtc, 'UTC'));

    $ctx = tripWorkspace();
    $ctx['company']->forceFill(['timezone' => 'Asia/Kolkata'])->save();
    tripActivate($ctx['company'], $ctx['branch']);

    $companyDay = tripCompanyToday($ctx);

    $fuelCat = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $ctx['owner']->id,
        'catalogue_type' => OwnerCatalogueType::ExpenseCategory->value,
        'name' => 'Boundary Diesel',
        'code' => 'BDZ-'.substr(uniqid(), -4),
        'is_active' => true,
    ]);

    $lr = tripCreateOwnFleetLr($ctx, $companyDay);
    $trip = app(TripService::class)->createFromLorryReceipt($lr, $ctx['member'], [
        'vehicle_id' => $ctx['vehicle']->id,
    ]);
    $trip = app(TripService::class)->dispatch($trip->fresh(), $ctx['member'], [
        'starting_odometer' => '1000',
    ]);

    $expense = app(TripExpenseService::class)->add($trip->fresh(), $ctx['member'], [
        'expense_category_id' => $fuelCat->id,
        'expense_date' => $companyDay,
        'amount' => '100.00',
    ]);

    expect($expense->expense_date->toDateString())->toBe($companyDay);
})->with('utc_ist_midnight_boundaries');

test('december UTC/IST boundary bilty and expense share company business date', function (string $frozenUtc, string $expectedIstDay) {
    CarbonImmutable::setTestNow(CarbonImmutable::parse($frozenUtc, 'UTC'));

    $ctx = tripWorkspace();
    $ctx['company']->forceFill(['timezone' => 'Asia/Kolkata'])->save();
    tripActivate($ctx['company'], $ctx['branch']);

    expect(tripCompanyToday($ctx))->toBe($expectedIstDay);

    $fuelCat = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $ctx['owner']->id,
        'catalogue_type' => OwnerCatalogueType::ExpenseCategory->value,
        'name' => 'Dec Diesel',
        'code' => 'DDZ-'.substr(uniqid(), -4),
        'is_active' => true,
    ]);

    $lr = tripCreateOwnFleetLr($ctx);
    expect($lr->lr_date->toDateString())->toBe($expectedIstDay);

    $trip = app(TripService::class)->createFromLorryReceipt($lr, $ctx['member'], [
        'vehicle_id' => $ctx['vehicle']->id,
    ]);

    $expense = app(TripExpenseService::class)->add($trip, $ctx['member'], [
        'expense_category_id' => $fuelCat->id,
        'expense_date' => tripExpenseDate($ctx),
        'amount' => '250.00',
    ]);

    expect($expense->expense_date->toDateString())->toBe($expectedIstDay);
})->with('december_utc_ist_day_rollover');

test('expense before bilty date is rejected on IST company timezone', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-06-10 19:00:00', 'UTC'));

    $ctx = tripWorkspace();
    $ctx['company']->forceFill(['timezone' => 'Asia/Kolkata'])->save();
    tripActivate($ctx['company'], $ctx['branch']);

    $companyDay = tripCompanyToday($ctx);

    $otherCat = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $ctx['owner']->id,
        'catalogue_type' => OwnerCatalogueType::ExpenseCategory->value,
        'name' => 'Boundary Toll',
        'code' => 'BTL-'.substr(uniqid(), -4),
        'is_active' => true,
    ]);

    $lr = tripCreateOwnFleetLr($ctx, $companyDay);
    $trip = app(TripService::class)->createFromLorryReceipt($lr, $ctx['member'], [
        'vehicle_id' => $ctx['vehicle']->id,
    ]);
    $trip = app(TripService::class)->dispatch($trip->fresh(), $ctx['member'], [
        'starting_odometer' => '1000',
    ]);

    $previousDay = CarbonImmutable::parse($companyDay, 'Asia/Kolkata')->subDay()->toDateString();

    expect(fn () => app(TripExpenseService::class)->add($trip->fresh(), $ctx['member'], [
        'expense_category_id' => $otherCat->id,
        'expense_date' => $previousDay,
        'amount' => '50.00',
    ]))->toThrow(ValidationException::class);
});

test('pending trip expense cancellation preserves business date after dispatch boundary', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-02 18:30:00', 'UTC'));

    $ctx = tripWorkspace();
    $ctx['company']->forceFill(['timezone' => 'Asia/Kolkata'])->save();
    tripActivate($ctx['company'], $ctx['branch']);
    $companyDay = tripCompanyToday($ctx);

    $cat = OwnerCatalogueItem::factory()->create([
        'owner_user_id' => $ctx['owner']->id,
        'catalogue_type' => OwnerCatalogueType::ExpenseCategory->value,
        'name' => 'Parking',
        'code' => 'PRK-'.substr(uniqid(), -4),
        'is_active' => true,
    ]);

    $trip = tripCreatePendingTrip($ctx);
    $expenses = app(TripExpenseService::class);
    $row = $expenses->add($trip, $ctx['member'], [
        'expense_category_id' => $cat->id,
        'expense_date' => tripExpenseDate($ctx),
        'amount' => '75.00',
    ]);

    expect($row->expense_date->toDateString())->toBe($companyDay);

    $trip = app(TripService::class)->dispatch($trip->fresh(), $ctx['member'], ['starting_odometer' => '500']);
    $expenses->add($trip->fresh(), $ctx['member'], [
        'expense_category_id' => $cat->id,
        'expense_date' => tripExpenseDate($ctx),
        'amount' => '25.00',
    ]);

    expect(TripExpense::query()->where('trip_id', $trip->id)->whereNull('deleted_at')->count())->toBe(2);
});
