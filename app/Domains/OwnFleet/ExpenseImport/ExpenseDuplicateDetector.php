<?php

declare(strict_types=1);

namespace App\Domains\OwnFleet\ExpenseImport;

use App\Domains\OwnFleet\ExpenseImport\Enums\ExpenseImportKind;
use App\Domains\OwnFleet\ExpenseImport\Enums\ExpenseImportRowStatus;
use App\Models\ExpenseImportFingerprint;
use App\Models\TripExpense;
use App\Support\Money\DecimalMoney;

final class ExpenseDuplicateDetector
{
    public const string ALREADY_IMPORTED = 'This transaction was already imported.';

    /** @var array<string, true> */
    private array $known = [];

    /** @var array<string, int> */
    private array $seen = [];

    /** @var array<string, true> */
    private array $manualExpenses = [];

    public function __construct(private readonly ExpenseImportKind $kind) {}

    public function fingerprint(string $reference, string $transactedAt, string $amount, string $vehicleId): string
    {
        if ($reference !== '') {
            return hash('sha256', implode('|', ['ref', $this->kind->value, mb_strtolower($reference)]));
        }

        return $this->signature('txn', $transactedAt, $amount, $vehicleId);
    }

    /**
     * Secondary key recorded for referenced transactions so an unreferenced re-upload is still caught.
     */
    public function overlap(string $transactedAt, string $amount, string $vehicleId): string
    {
        return $this->signature('ovl', $transactedAt, $amount, $vehicleId);
    }

    /**
     * @param  list<string>  $fingerprints
     * @param  list<string>  $tripIds
     * @param  list<string>  $dates
     */
    public function load(string $companyId, string $categoryId, array $fingerprints, array $tripIds, array $dates): void
    {
        foreach (array_chunk(array_values(array_unique($fingerprints)), 500) as $chunk) {
            $stored = ExpenseImportFingerprint::query()
                ->where('company_id', $companyId)
                ->whereIn('fingerprint', $chunk)
                ->get(['fingerprint', 'expense_id']);
            $live = TripExpense::query()
                ->where('company_id', $companyId)
                ->whereIn('id', $stored->pluck('expense_id')->unique()->values()->all())
                ->pluck('id')
                ->flip();
            foreach ($stored as $fingerprint) {
                if ($live->has($fingerprint->expense_id)) {
                    $this->known[(string) $fingerprint->fingerprint] = true;
                }
            }
        }

        if ($tripIds === [] || $dates === []) {
            return;
        }

        $expenses = TripExpense::query()
            ->where('company_id', $companyId)
            ->where('expense_category_id', $categoryId)
            ->whereIn('trip_id', array_values(array_unique($tripIds)))
            ->whereDate('expense_date', '>=', min($dates))
            ->whereDate('expense_date', '<=', max($dates))
            ->get(['id', 'trip_id', 'expense_date', 'amount']);
        if ($expenses->isEmpty()) {
            return;
        }

        $imported = [];
        foreach (array_chunk($expenses->pluck('id')->all(), 500) as $chunk) {
            foreach (ExpenseImportFingerprint::query()->where('company_id', $companyId)->whereIn('expense_id', $chunk)->pluck('expense_id') as $id) {
                $imported[(string) $id] = true;
            }
        }

        foreach ($expenses as $expense) {
            if (! isset($imported[(string) $expense->id])) {
                $this->manualExpenses[$this->expenseKey(
                    (string) $expense->trip_id,
                    $expense->expense_date->toDateString(),
                    DecimalMoney::normalize((string) $expense->amount),
                )] = true;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    public function keys(array $payload): array
    {
        $reference = (string) ($payload['reference'] ?? '');
        $at = (string) $payload['transacted_at'];
        $amount = (string) $payload['amount'];
        $vehicleId = (string) $payload['vehicle_id'];

        return [
            $this->signature('txn', $at, $amount, $vehicleId),
            $reference !== '' ? $this->fingerprint($reference, $at, $amount, $vehicleId) : $this->overlap($at, $amount, $vehicleId),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: ExpenseImportRowStatus, message: string|null}
     */
    public function inspect(int $rowNumber, array $payload): array
    {
        $reference = (string) ($payload['reference'] ?? '');
        $at = (string) $payload['transacted_at'];
        $amount = (string) $payload['amount'];
        $vehicleId = (string) $payload['vehicle_id'];
        $primary = $this->fingerprint($reference, $at, $amount, $vehicleId);

        foreach ($this->keys($payload) as $key) {
            if (isset($this->seen[$key])) {
                return ['status' => ExpenseImportRowStatus::Duplicate, 'message' => 'Duplicate of row '.$this->seen[$key].' in this file.'];
            }
            if (isset($this->known[$key])) {
                return ['status' => ExpenseImportRowStatus::Duplicate, 'message' => self::ALREADY_IMPORTED];
            }
        }

        $this->seen[$primary] = $rowNumber;
        if ($reference !== '') {
            $this->seen[$this->overlap($at, $amount, $vehicleId)] ??= $rowNumber;
        }

        $tripId = (string) ($payload['trip_id'] ?? '');
        if ($tripId !== '' && isset($this->manualExpenses[$this->expenseKey($tripId, (string) $payload['expense_date'], $amount)])) {
            return [
                'status' => ExpenseImportRowStatus::PotentialDuplicate,
                'message' => 'A similar expense was already entered manually on this trip. Select it only if it is a separate transaction.',
            ];
        }

        return ['status' => ExpenseImportRowStatus::Valid, 'message' => null];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function isImported(array $payload): bool
    {
        foreach ($this->keys($payload) as $key) {
            if (isset($this->known[$key])) {
                return true;
            }
        }

        return false;
    }

    private function signature(string $prefix, string $transactedAt, string $amount, string $vehicleId): string
    {
        return hash('sha256', implode('|', [$prefix, $this->kind->value, $transactedAt, $amount, $vehicleId]));
    }

    private function expenseKey(string $tripId, string $date, string $amount): string
    {
        return $tripId.'|'.$date.'|'.$amount;
    }
}
