<?php

declare(strict_types=1);

use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Rbac\PermissionCodes;
use App\Models\TripExpense;
use App\Models\TripTollTransaction;
use App\Models\Ulip\UlipApi;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;

require_once __DIR__.'/../../Support/TripTollHelpers.php';

beforeEach(function () {
    $this->ctx = tripTollSetUp();
    $this->category = tripOwnerExpenseCategory($this->ctx, 'Toll / FASTag');
    $now = CarbonImmutable::now('UTC')->startOfMinute();
    $this->trip = tripTollTrip($this->ctx, $now->subHours(8));
    ulipFakeTollPlazas([tripTollPlaza()], true);
    tripTollCrossings(['one' => $now->subHours(4)]);
    tripTollClassify($this->ctx);
    tripTollFetch($this->ctx, $this->trip);
    $this->row = TripTollTransaction::query()->sole();
    $this->payload = ['items' => [['transaction_id' => $this->row->id, 'amount' => '365']]];
});

afterEach(function () {
    TenantContextHolder::clear();
});

test('toll actions require their dedicated permissions', function () {
    tripTollAs($this->ctx, $this->ctx['viewer'])->post(route('branch.trips.tolls.fetch', $this->trip))->assertForbidden();
    tripTollAs($this->ctx, $this->ctx['viewer'])->post(route('branch.trips.tolls.expenses', $this->trip), $this->payload)->assertForbidden();

    tripRevoke('customer.admin', [PermissionCodes::TRIP_TOLL_FETCH, PermissionCodes::TRIP_TOLL_RATES]);
    tripTollAs($this->ctx)->post(route('branch.trips.tolls.fetch', $this->trip))->assertForbidden();
    tripTollAs($this->ctx)->post(route('branch.trips.tolls.rates', $this->trip))->assertForbidden();
    tripTollAs($this->ctx)->get(route('branch.trips.show', $this->trip))
        ->assertInertia(fn ($page) => $page
            ->where('tollTransactions.can_fetch', false)
            ->where('tollTransactions.can_manage_rates', false));
});

test('users without freight visibility see no toll amounts', function () {
    tripRevoke('customer.admin', PermissionCodes::PLATFORM_VIEW_FREIGHT);

    tripTollAs($this->ctx)->get(route('branch.trips.show', $this->trip))
        ->assertInertia(fn ($page) => $page
            ->where('tollTransactions.can_view_amounts', false)
            ->where('tollTransactions.can_record_expenses', false)
            ->where('tollTransactions.summary.estimated_total', null)
            ->where('tollTransactions.summary.recorded_total', null)
            ->where('tollTransactions.rows.0.estimated_charge', null));
    tripTollAs($this->ctx)->post(route('branch.trips.tolls.rates', $this->trip))->assertForbidden();
    tripTollAs($this->ctx)->post(route('branch.trips.tolls.expenses', $this->trip), $this->payload)->assertForbidden();
});

test('toll transactions stay isolated by company and branch', function () {
    $other = tripTollSetUp();
    tripTollAs($other)->post(route('branch.trips.tolls.fetch', $this->trip))->assertNotFound();
    tripTollAs($other)->post(route('branch.trips.tolls.expenses', $this->trip), $this->payload)->assertNotFound();

    $otherTrip = tripTollTrip($other, CarbonImmutable::now('UTC')->subHours(8));
    tripTollAs($other)->post(route('branch.trips.tolls.expenses', $otherTrip), $this->payload)->assertSessionHasErrors('toll');

    $branch = app(CompanyWorkspaceService::class)->createBranch($this->ctx['company'], 'North Branch');
    tripTollAs([...$this->ctx, 'branch' => $branch], $this->ctx['owner'])
        ->post(route('branch.trips.tolls.fetch', $this->trip))
        ->assertNotFound();

    expect(TripExpense::query()->count())->toBe(0);
});

test('disabling ULIP hides toll features and keeps manual expenses working', function () {
    UlipApi::query()->where('code', 'TOLL_01')->update(['is_enabled' => false]);
    tripTollAs($this->ctx)->post(route('branch.trips.tolls.rates', $this->trip))->assertNotFound();
    tripTollAs($this->ctx)->post(route('branch.vehicles.fastag.toll-category', $this->ctx['vehicle']), ['toll_category' => 'bus_truck'])->assertNotFound();
    tripTollAs($this->ctx)->get(route('branch.trips.show', $this->trip))
        ->assertInertia(fn ($page) => $page
            ->where('tollTransactions.rates_enabled', false)
            ->where('tollTransactions.rows.0.estimated_charge', null));

    config(['ulip.enabled' => false]);
    tripTollAs($this->ctx)->post(route('branch.trips.tolls.fetch', $this->trip))->assertNotFound();
    tripTollAs($this->ctx)->post(route('branch.trips.tolls.expenses', $this->trip), $this->payload)->assertNotFound();
    tripTollAs($this->ctx)->get(route('branch.trips.show', $this->trip))
        ->assertInertia(fn ($page) => $page->where('tollTransactions', null));

    tripTollAs($this->ctx)->post(route('branch.trips.expenses.store', $this->trip), [
        'expense_category_id' => $this->category->id,
        'expense_date' => tripExpenseDate($this->ctx),
        'amount' => '200',
    ])->assertSessionHasNoErrors();
    expect(TripExpense::query()->count())->toBe(1);
});
