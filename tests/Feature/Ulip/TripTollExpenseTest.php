<?php

declare(strict_types=1);

use App\Domains\OwnFleet\Trip\TripExpenseService;
use App\Models\AccountingPostingLink;
use App\Models\BankCashAccount;
use App\Models\TripExpense;
use App\Models\TripTollTransaction;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;

require_once __DIR__.'/../../Support/TripTollHelpers.php';

beforeEach(function () {
    $this->ctx = tripTollSetUp(['accounting']);
    $this->category = tripOwnerExpenseCategory($this->ctx, 'Toll / FASTag');
    $now = CarbonImmutable::now('UTC')->startOfMinute();
    $this->trip = tripTollTrip($this->ctx, $now->subHours(8));
    ulipFakeTollPlazas([tripTollPlaza()], true);
    tripTollCrossings(['one' => $now->subHours(4), 'two' => $now->subHours(2)]);
    tripTollClassify($this->ctx);
    tripTollFetch($this->ctx, $this->trip);
    [$this->first, $this->second] = TripTollTransaction::query()->orderBy('crossed_at')->get()->all();
});

afterEach(function () {
    TenantContextHolder::clear();
});

test('bulk toll expenses post through the trip expense and accounting flow', function () {
    $account = BankCashAccount::query()->create([
        'company_id' => $this->ctx['company']->id,
        'branch_id' => $this->ctx['branch']->id,
        'name' => 'FASTag Wallet',
        'account_kind' => 'cash',
        'is_active' => true,
    ]);

    tripTollAs($this->ctx)->post(route('branch.trips.tolls.expenses', $this->trip), [
        'items' => [
            ['transaction_id' => $this->first->id, 'amount' => '365.00', 'expense_id' => null],
            ['transaction_id' => $this->second->id, 'amount' => '350.00', 'expense_id' => null],
        ],
        'paid_from_bank_cash_account_id' => $account->id,
    ])->assertSessionHasNoErrors();

    $second = $this->second->fresh('tripExpense.category');
    expect($second->confirmed_amount)->toBe('350.00')
        ->and($second->tripExpense->category->name)->toBe('Toll / FASTag')
        ->and($second->tripExpense->paid_from_bank_cash_account_id)->toBe($account->id)
        ->and($second->tripExpense->remarks)->toContain('Tundla Toll Plaza')
        ->and(AccountingPostingLink::query()->where('source_type', TripExpense::class)->where('source_id', $second->trip_expense_id)->exists())->toBeTrue()
        ->and(app(TripExpenseService::class)->profitSummary($this->trip)['total_expenses'])->toBe('715.00');

    tripTollAs($this->ctx)->get(route('branch.trips.expenses', $this->trip))
        ->assertInertia(fn ($page) => $page
            ->where('tollTransactions.summary.recorded_total', '715.00')
            ->where('tollTransactions.rows.0.status', 'recorded'));
});

test('a crossing cannot be recorded twice and history survives refetches', function () {
    $payload = ['items' => [['transaction_id' => $this->first->id, 'amount' => '365']]];
    tripTollAs($this->ctx)->post(route('branch.trips.tolls.expenses', $this->trip), $payload)->assertSessionHasNoErrors();
    tripTollAs($this->ctx)->post(route('branch.trips.tolls.expenses', $this->trip), [
        'items' => [['transaction_id' => $this->second->id, 'amount' => '365'], ...$payload['items']],
    ])->assertSessionHasErrors('toll');

    ulipFakeTollPlazas([tripTollPlaza(['busRateSingle' => 999])], true);
    tripTollFetch($this->ctx, $this->trip);
    tripTollAs($this->ctx)->post(route('branch.trips.tolls.rates', $this->trip))->assertSessionHasNoErrors();

    expect(TripExpense::query()->count())->toBe(1)
        ->and($this->first->fresh()->estimated_charge)->toBe('365.00')
        ->and($this->first->fresh()->confirmed_amount)->toBe('365.00')
        ->and($this->second->fresh()->estimated_charge)->toBe('999.00');
});

test('a manual toll expense can be reconciled with a crossing', function () {
    tripActivate($this->ctx['company'], $this->ctx['branch']);
    $manual = app(TripExpenseService::class)->add($this->trip, $this->ctx['member'], [
        'expense_category_id' => $this->category->id,
        'expense_date' => tripExpenseDate($this->ctx),
        'amount' => '360',
    ]);

    tripTollAs($this->ctx)->get(route('branch.trips.show', $this->trip))
        ->assertInertia(fn ($page) => $page->where('tollTransactions.linkable_expenses.0.id', $manual->id));

    tripTollAs($this->ctx)->post(route('branch.trips.tolls.expenses', $this->trip), [
        'items' => [['transaction_id' => $this->first->id, 'expense_id' => $manual->id]],
    ])->assertSessionHasNoErrors();
    tripTollAs($this->ctx)->post(route('branch.trips.tolls.expenses', $this->trip), [
        'items' => [['transaction_id' => $this->second->id, 'expense_id' => $manual->id]],
    ])->assertSessionHasErrors('toll');

    expect(TripExpense::query()->count())->toBe(1)
        ->and($this->first->fresh()->confirmed_amount)->toBe('360.00');
});

test('deleting a linked expense makes the crossing recordable again', function () {
    $payload = ['items' => [['transaction_id' => $this->first->id, 'amount' => '365']]];
    tripTollAs($this->ctx)->post(route('branch.trips.tolls.expenses', $this->trip), $payload)->assertSessionHasNoErrors();

    tripActivate($this->ctx['company'], $this->ctx['branch']);
    app(TripExpenseService::class)->softDelete($this->trip, $this->ctx['member'], TripExpense::query()->sole());

    tripTollAs($this->ctx)->post(route('branch.trips.tolls.expenses', $this->trip), $payload)->assertSessionHasNoErrors();
    expect(TripExpense::query()->count())->toBe(1)
        ->and(TripExpense::withTrashed()->count())->toBe(2);
});
