<?php

declare(strict_types=1);

namespace App\Domains\OwnFleet\ExpenseImport;

use App\Domains\Accounting\Exceptions\AccountingDomainException;
use App\Domains\OwnFleet\ExpenseImport\Enums\ExpenseImportBatchStatus;
use App\Domains\OwnFleet\ExpenseImport\Enums\ExpenseImportKind;
use App\Domains\OwnFleet\ExpenseImport\Enums\ExpenseImportRowStatus;
use App\Domains\OwnFleet\ExpenseImport\Exceptions\ExpenseImportDomainException;
use App\Domains\OwnFleet\Trip\Exceptions\TripAuthorizationException;
use App\Domains\OwnFleet\Trip\Exceptions\TripDomainException;
use App\Domains\OwnFleet\Trip\TripExpenseService;
use App\Jobs\ProcessExpenseImportBatchJob;
use App\Models\BankCashAccount;
use App\Models\Branch;
use App\Models\Company;
use App\Models\ExpenseImportBatch;
use App\Models\ExpenseImportFingerprint;
use App\Models\ExpenseImportRow;
use App\Models\PaymentMode;
use App\Models\Trip;
use App\Models\TripExpense;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditWriter;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class ExpenseImportCommitService
{
    private const int QUEUE_THRESHOLD = 50;

    public function __construct(
        private readonly ExpenseImportAccess $access = new ExpenseImportAccess,
        private readonly ExpenseImportPreviewService $preview = new ExpenseImportPreviewService,
        private readonly TripExpenseService $tripExpenses = new TripExpenseService,
        private readonly AuditWriter $audit = new AuditWriter,
    ) {}

    /**
     * @param  list<string>  $rowIds
     * @return array<string, mixed>
     */
    public function submit(
        User $actor,
        Company $company,
        Branch $branch,
        ExpenseImportBatch $batch,
        array $rowIds,
        ?string $accountId,
    ): array {
        $this->preview->assertBatch($company, $branch, $batch);
        $this->access->assertCanImport($actor, $company, $branch);

        if ($accountId !== null && ! $this->preview->accounts($company, $branch)->contains('id', $accountId)) {
            throw ValidationException::withMessages(['paid_from_bank_cash_account_id' => 'The selected account is not available.']);
        }

        [$locked, $confirmed, $count] = DB::transaction(function () use ($batch, $rowIds, $accountId): array {
            $locked = ExpenseImportBatch::query()->whereKey($batch->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === ExpenseImportBatchStatus::Processing) {
                throw new ExpenseImportDomainException('This import is already being processed.');
            }

            $rows = ExpenseImportRow::query()->where('expense_import_batch_id', $locked->id);
            (clone $rows)->where('selected', true)->update(['selected' => false]);

            $confirmed = [];
            $count = 0;
            foreach (array_chunk($rowIds, 500) as $chunk) {
                $selectable = (clone $rows)
                    ->whereIn('id', $chunk)
                    ->whereIn('status', [
                        ExpenseImportRowStatus::Valid->value,
                        ExpenseImportRowStatus::PotentialDuplicate->value,
                        ExpenseImportRowStatus::Failed->value,
                    ]);
                foreach ((clone $selectable)->where('status', ExpenseImportRowStatus::PotentialDuplicate->value)->pluck('id') as $id) {
                    $confirmed[] = (string) $id;
                }
                $count += $selectable->update(['selected' => true]);
            }

            foreach (array_chunk($this->preview->reimportableRowIds($locked, $rowIds), 500) as $chunk) {
                $count += (clone $rows)->whereIn('id', $chunk)->update(['selected' => true]);
            }

            if ($count === 0) {
                throw new ExpenseImportDomainException('Select at least one ready row to import.');
            }

            $locked->forceFill([
                'status' => ExpenseImportBatchStatus::Processing,
                'defaults' => [...($locked->defaults ?? []), 'paid_from_bank_cash_account_id' => $accountId],
            ])->save();

            return [$locked, $confirmed, $count];
        });

        if ($count > self::QUEUE_THRESHOLD) {
            ProcessExpenseImportBatchJob::dispatch($locked->id, $actor->id, $confirmed);

            return $this->preview->present($locked->refresh());
        }

        try {
            $this->process($locked, $actor, $confirmed);
        } catch (Throwable $e) {
            $locked->forceFill(['status' => ExpenseImportBatchStatus::Failed])->save();
            throw $e;
        }

        return $this->preview->present($locked->refresh());
    }

    /**
     * @param  list<string>  $confirmedDuplicateIds
     */
    public function process(ExpenseImportBatch $batch, User $actor, array $confirmedDuplicateIds): void
    {
        $lock = Cache::lock('expense-import:'.$batch->id, 360);
        if (! $lock->get()) {
            return;
        }

        try {
            $this->processLocked($batch, $actor, $confirmedDuplicateIds);
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  list<string>  $confirmedDuplicateIds
     */
    private function processLocked(ExpenseImportBatch $batch, User $actor, array $confirmedDuplicateIds): void
    {
        $batch->refresh();
        if ($batch->status !== ExpenseImportBatchStatus::Processing) {
            return;
        }

        $company = Company::query()->findOrFail($batch->company_id);
        $branch = Branch::query()->findOrFail($batch->branch_id);
        $this->access->assertCanImport($actor, $company, $branch);
        $confirmedDuplicateIds = [...$confirmedDuplicateIds, ...$this->reopenDeletedRows($batch)];
        $this->preview->revalidate($company, $branch, $batch);

        $rows = ExpenseImportRow::query()
            ->where('expense_import_batch_id', $batch->id)
            ->where('selected', true)
            ->orderBy('row_number')
            ->get();

        $trips = Trip::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereIn('id', $rows->pluck('trip_id')->filter()->unique()->values()->all())
            ->get()
            ->keyBy('id');

        $shared = [
            'expense_category_id' => $this->preview->categoryId($company, $batch->kind),
            ...$this->payment($batch),
        ];
        $confirmed = array_flip($confirmedDuplicateIds);
        $duplicates = new ExpenseDuplicateDetector($batch->kind);

        foreach ($rows as $row) {
            $importable = $row->status === ExpenseImportRowStatus::Valid
                || ($row->status === ExpenseImportRowStatus::PotentialDuplicate && isset($confirmed[$row->id]));
            if (! $importable) {
                continue;
            }
            $this->importRow($batch, $row, $trips->get((string) $row->trip_id), $actor, $shared, $duplicates);
        }

        ExpenseImportRow::query()->where('expense_import_batch_id', $batch->id)->where('selected', true)->update(['selected' => false]);
        $batch->forceFill([
            'status' => ExpenseImportBatchStatus::Completed,
            'processed_at' => now(),
        ]);
        $this->preview->refreshSummary($batch);

        $this->audit->write(
            AuditAction::Created,
            ExpenseImportBatch::class,
            $batch->id,
            remark: 'Commit bulk expense upload',
            after: [
                'imported' => $batch->imported_records,
                'failed' => $batch->failed_records,
            ],
        );
    }

    /**
     * Selected rows whose expense was deleted go through validation again.
     *
     * @return list<string>
     */
    private function reopenDeletedRows(ExpenseImportBatch $batch): array
    {
        $selected = array_values(array_map(strval(...), ExpenseImportRow::query()
            ->where('expense_import_batch_id', $batch->id)
            ->where('selected', true)
            ->where('status', ExpenseImportRowStatus::Imported->value)
            ->pluck('id')
            ->all()));

        $reopened = $this->preview->reimportableRowIds($batch, $selected);
        foreach (array_chunk($reopened, 500) as $chunk) {
            ExpenseImportRow::query()->whereIn('id', $chunk)->update(['status' => ExpenseImportRowStatus::Valid->value]);
        }

        return $reopened;
    }

    /**
     * @param  array<string, string|null>  $shared
     */
    private function importRow(
        ExpenseImportBatch $batch,
        ExpenseImportRow $row,
        ?Trip $trip,
        User $actor,
        array $shared,
        ExpenseDuplicateDetector $duplicates,
    ): void {
        $payload = $row->payload ?? [];
        $isDiesel = $batch->kind === ExpenseImportKind::Fuel && filled($payload['litres'] ?? null) && filled($payload['rate'] ?? null);

        try {
            DB::transaction(function () use ($batch, $row, $trip, $actor, $shared, $duplicates, $payload, $isDiesel): void {
                if ($trip === null) {
                    throw new TripDomainException('Trip is not available in this branch.');
                }

                $expense = $this->tripExpenses->add($trip, $actor, [
                    ...$shared,
                    'expense_date' => $payload['expense_date'],
                    'amount' => $payload['amount'],
                    'vendor_party_id' => $payload['vendor_party_id'] ?? null,
                    'is_credit_payable' => $batch->kind === ExpenseImportKind::Fuel && (bool) ($payload['vendor_due'] ?? false),
                    'remarks' => $this->remarks($payload),
                    'is_diesel' => $isDiesel,
                    'diesel_litres' => $isDiesel ? $payload['litres'] : null,
                    'diesel_rate_per_litre' => $isDiesel ? $payload['rate'] : null,
                ], keepStatementAmount: true);

                $this->recordFingerprint($batch, (string) $row->fingerprint, (string) $expense->id);
                if (filled($payload['reference'] ?? null)) {
                    $overlap = $duplicates->overlap((string) $payload['transacted_at'], (string) $payload['amount'], (string) $row->vehicle_id);
                    $existing = ExpenseImportFingerprint::query()
                        ->where('company_id', $batch->company_id)
                        ->where('fingerprint', $overlap)
                        ->value('expense_id');
                    if ($existing === null) {
                        ExpenseImportFingerprint::query()->insertOrIgnore([
                            'id' => (string) Str::uuid(),
                            'company_id' => $batch->company_id,
                            'fingerprint' => $overlap,
                            'kind' => $batch->kind->value,
                            'expense_id' => $expense->id,
                            'expense_type' => TripExpense::class,
                            'expense_import_batch_id' => $batch->id,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    } elseif (! TripExpense::query()->whereKey($existing)->exists()) {
                        $this->recordFingerprint($batch, $overlap, (string) $expense->id);
                    }
                }

                $row->forceFill([
                    'status' => ExpenseImportRowStatus::Imported,
                    'selected' => false,
                    'payload' => [
                        ...$payload,
                        'vendor_party_id' => $expense->vendor_party_id,
                        'vendor_due' => (bool) $expense->is_credit_payable,
                    ],
                    'created_expense_id' => $expense->id,
                    'created_expense_type' => TripExpense::class,
                    'errors' => [],
                ])->save();
            });
        } catch (UniqueConstraintViolationException) {
            $this->markFailed($row, ExpenseImportRowStatus::Duplicate, [ExpenseDuplicateDetector::ALREADY_IMPORTED]);
        } catch (ValidationException $e) {
            $this->markFailed($row, ExpenseImportRowStatus::Failed, array_values(collect($e->errors())->flatten()->all()));
        } catch (TripDomainException|TripAuthorizationException|AccountingDomainException $e) {
            $this->markFailed($row, ExpenseImportRowStatus::Failed, [$e->getMessage()]);
        }
    }

    /**
     * A fingerprint whose expense was since deleted is reused for the new expense.
     */
    private function recordFingerprint(ExpenseImportBatch $batch, string $fingerprint, string $expenseId): void
    {
        $stale = ExpenseImportFingerprint::query()
            ->where('company_id', $batch->company_id)
            ->where('fingerprint', $fingerprint)
            ->lockForUpdate()
            ->first();

        if ($stale !== null && ! TripExpense::query()->whereKey($stale->expense_id)->exists()) {
            $stale->forceFill([
                'expense_id' => $expenseId,
                'expense_type' => TripExpense::class,
                'expense_import_batch_id' => $batch->id,
            ])->save();

            return;
        }

        ExpenseImportFingerprint::query()->create([
            'company_id' => $batch->company_id,
            'fingerprint' => $fingerprint,
            'kind' => $batch->kind->value,
            'expense_id' => $expenseId,
            'expense_type' => TripExpense::class,
            'expense_import_batch_id' => $batch->id,
        ]);
    }

    /**
     * @param  list<string>  $errors
     */
    private function markFailed(ExpenseImportRow $row, ExpenseImportRowStatus $status, array $errors): void
    {
        $row->refresh()->forceFill([
            'status' => $status,
            'selected' => false,
            'errors' => $errors,
        ])->save();
    }

    /**
     * @return array{paid_from_bank_cash_account_id: string|null, payment_mode_id: string|null}
     */
    private function payment(ExpenseImportBatch $batch): array
    {
        $accountId = $batch->defaults['paid_from_bank_cash_account_id'] ?? null;
        $account = is_string($accountId)
            ? BankCashAccount::query()->where('company_id', $batch->company_id)->whereKey($accountId)->first()
            : null;
        if ($account === null) {
            return ['paid_from_bank_cash_account_id' => null, 'payment_mode_id' => null];
        }

        $code = strtolower((string) $account->account_kind) === 'cash' ? 'cash' : 'bank_transfer';
        $modeId = PaymentMode::query()->where('code', $code)->where('is_active', true)->value('id');

        return [
            'paid_from_bank_cash_account_id' => (string) $account->id,
            'payment_mode_id' => $modeId !== null ? (string) $modeId : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function remarks(array $payload): ?string
    {
        $at = (string) ($payload['transacted_at'] ?? '');
        $parts = array_filter([
            (string) ($payload['location'] ?? ''),
            strlen($at) > 10 ? substr($at, 11, 5) : '',
            filled($payload['reference'] ?? null) ? 'Ref: '.$payload['reference'] : '',
        ]);

        return $parts === [] ? null : implode(' · ', $parts);
    }
}
