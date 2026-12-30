<?php

declare(strict_types=1);

namespace App\Domains\OwnFleet\Toll;

use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\OwnFleet\Trip\TripExpenseService;
use App\Models\Company;
use App\Models\OwnerCatalogueItem;
use App\Models\Trip;
use App\Models\TripExpense;
use App\Models\TripTollTransaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Records confirmed toll expenses through the existing trip expense flow.
 */
final class TripTollExpenseService
{
    public function __construct(private readonly TripExpenseService $expenses) {}

    public static function isTollCategory(?string $name): bool
    {
        $name = strtolower((string) $name);

        return str_contains($name, 'toll') || str_contains($name, 'fastag');
    }

    public function category(Company $company): ?OwnerCatalogueItem
    {
        return OwnerCatalogueItem::query()
            ->where('owner_user_id', $company->owner_user_id)
            ->where('catalogue_type', OwnerCatalogueType::ExpenseCategory->value)
            ->where('is_active', true)
            ->where(fn ($query) => $query->whereRaw('LOWER(name) LIKE ?', ['%toll%'])->orWhereRaw('LOWER(name) LIKE ?', ['%fastag%']))
            ->orderByRaw("CASE WHEN LOWER(name) = 'toll / fastag' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->first();
    }

    /**
     * Manually recorded toll expenses on the trip that are not linked to a crossing.
     *
     * @return Collection<int, TripExpense>
     */
    public function unlinkedExpenses(Trip $trip): Collection
    {
        return TripExpense::query()
            ->where('company_id', $trip->company_id)
            ->where('trip_id', $trip->id)
            ->where('is_diesel', false)
            ->whereNotIn('id', TripTollTransaction::query()
                ->where('company_id', $trip->company_id)
                ->whereNotNull('trip_expense_id')
                ->select('trip_expense_id'))
            ->with('category')
            ->orderBy('expense_date')
            ->orderBy('created_at')
            ->get()
            ->filter(fn (TripExpense $expense): bool => self::isTollCategory($expense->category?->name))
            ->values();
    }

    /**
     * @param  list<array{transaction_id: string, amount?: numeric-string|float|int|null, expense_id?: string|null}>  $items
     * @param  array<string, mixed>  $payment
     */
    public function record(Trip $trip, User $actor, array $items, array $payment): int
    {
        $company = Company::query()->findOrFail($trip->company_id);

        try {
            return $this->recordLocked($trip, $company, $actor, $items, $payment);
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), 'ttt_expense_uidx')) {
                throw $e;
            }

            throw ValidationException::withMessages(['toll' => 'This expense is already linked to another toll crossing.']);
        }
    }

    /**
     * @param  list<array{transaction_id: string, amount?: numeric-string|float|int|null, expense_id?: string|null}>  $items
     * @param  array<string, mixed>  $payment
     */
    private function recordLocked(Trip $trip, Company $company, User $actor, array $items, array $payment): int
    {
        return DB::transaction(function () use ($trip, $actor, $items, $payment, $company): int {
            $locked = Trip::query()->whereKey($trip->id)->lockForUpdate()->firstOrFail();
            $transactions = TripTollTransaction::query()
                ->where('company_id', $locked->company_id)
                ->where('trip_id', $locked->id)
                ->whereKey(array_column($items, 'transaction_id'))
                ->with('tripExpense')
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $category = $this->category($company);

            foreach ($items as $item) {
                $transaction = $transactions->get($item['transaction_id']);
                if ($transaction === null) {
                    throw ValidationException::withMessages(['toll' => 'A selected toll crossing is not assigned to this trip.']);
                }
                if ($transaction->activeExpense() !== null) {
                    throw ValidationException::withMessages(['toll' => "An expense is already recorded for {$transaction->toll_plaza_name}."]);
                }

                $expense = filled($item['expense_id'] ?? null)
                    ? $this->linkable($locked, (string) $item['expense_id'])
                    : $this->create($locked, $company, $actor, $transaction, $category, $item['amount'] ?? null, $payment);

                $transaction->forceFill([
                    'assignment_confirmed' => true,
                    'trip_expense_id' => $expense->id,
                    'confirmed_amount' => $expense->amount,
                ])->save();
                $transaction->setRelation('tripExpense', $expense);
            }

            return count($items);
        });
    }

    private function linkable(Trip $trip, string $expenseId): TripExpense
    {
        $expense = $this->unlinkedExpenses($trip)->firstWhere('id', $expenseId);
        if ($expense === null) {
            throw ValidationException::withMessages(['toll' => 'The selected expense is not an unlinked toll expense on this trip.']);
        }

        return $expense;
    }

    /**
     * @param  array<string, mixed>  $payment
     */
    private function create(
        Trip $trip,
        Company $company,
        User $actor,
        TripTollTransaction $transaction,
        ?OwnerCatalogueItem $category,
        mixed $amount,
        array $payment,
    ): TripExpense {
        if ($category === null) {
            throw ValidationException::withMessages(['toll' => 'Add an active Toll / FASTag expense category before recording toll expenses.']);
        }

        $crossedAt = $transaction->crossed_at->timezone('Asia/Kolkata')->format('d-M-Y h:i A');

        return $this->expenses->add($trip, $actor, [
            ...$payment,
            'expense_category_id' => $category->id,
            'expense_date' => $this->expenses->expenseDateFor($trip, $company, $transaction->crossed_at),
            'amount' => $amount,
            'remarks' => "FASTag toll at {$transaction->toll_plaza_name} on {$crossedAt} (ref {$transaction->seq_no})",
        ]);
    }
}
