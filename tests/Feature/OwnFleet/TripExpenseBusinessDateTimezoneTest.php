<?php

declare(strict_types=1);

use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\OwnFleet\Trip\TripExpenseService;
use App\Domains\OwnFleet\Trip\TripService;
use App\Models\OwnerCatalogueItem;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../../Support/OwnFleetTripHelpers.php';

beforeEach(function () {
    require_once __DIR__.'/../../Support/RbacPersonaHelpers.php';
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

dataset('utc_ist_midnight_boundaries', [
    '18:29:59 UTC (still prior IST day)' => ['2026-06-10 18:29:59'],
    '18:30:00 UTC (IST midnight)' => ['2026-06-10 18:30:00'],
    '00:00:01 IST (stored instant)' => ['2026-06-10 18:30:01'],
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
