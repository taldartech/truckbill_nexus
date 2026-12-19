<?php

declare(strict_types=1);

namespace App\Domains\OwnFleet\GeneralExpense;

use App\Domains\Accounting\OperationalAccountingPoster;
use App\Domains\OwnFleet\GeneralExpense\Exceptions\GeneralExpenseAuthorizationException;
use App\Domains\OwnFleet\GeneralExpense\Exceptions\GeneralExpenseDomainException;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\BankCashAccount;
use App\Models\Branch;
use App\Models\Company;
use App\Models\GeneralExpense;
use App\Models\PaymentMode;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Database\CaseInsensitiveLike;
use App\Support\Money\DecimalMoney;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class GeneralExpenseService
{
    public function __construct(
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly OperationalAccountingPoster $accounting = new OperationalAccountingPoster,
        private readonly ?CompanyCapabilityResolver $capabilities = null,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, GeneralExpense>
     */
    public function search(
        User $actor,
        Company $company,
        Branch $branch,
        array $filters,
        int $perPage = 25,
    ): LengthAwarePaginator {
        $this->assertEntitled($company, mutate: false);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::GENERAL_EXPENSE_VIEW);

        return $this->filteredQuery($company, $branch, $filters)
            ->with(['paymentMode', 'paidFromAccount'])
            ->orderByDesc('expense_date')
            ->orderByDesc('created_at')
            ->paginate(max(1, min(100, $perPage)));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<GeneralExpense>
     */
    public function listForExport(User $actor, Company $company, Branch $branch, array $filters): array
    {
        $this->assertEntitled($company, mutate: false);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::GENERAL_EXPENSE_VIEW);

        return array_values($this->filteredQuery($company, $branch, $filters)
            ->with(['paymentMode', 'paidFromAccount'])
            ->orderByDesc('expense_date')
            ->orderByDesc('created_at')
            ->limit(100000)
            ->get()
            ->all());
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{entries: int, total_amount: string}
     */
    public function summarize(Company $company, Branch $branch, array $filters): array
    {
        $query = $this->filteredQuery($company, $branch, $filters);

        $total = (clone $query)->selectRaw('COALESCE(SUM(amount), 0) as total_amount')->value('total_amount');

        return [
            'entries' => (clone $query)->count(),
            'total_amount' => DecimalMoney::normalize($total ?? '0'),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function add(User $actor, Company $company, Branch $branch, array $payload): GeneralExpense
    {
        $this->assertEntitled($company, mutate: true);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::GENERAL_EXPENSE_CREATE);

        if ($branch->company_id !== $company->id) {
            throw new GeneralExpenseDomainException('Branch does not belong to company.');
        }

        $normalized = $this->normalizePayload($company, $branch, $payload);

        return $this->auditedTransaction->run(function () use ($actor, $company, $branch, $normalized): GeneralExpense {
            return $this->withTenant($company, $branch, function () use ($actor, $company, $branch, $normalized): GeneralExpense {
                $expense = GeneralExpense::query()->create([
                    ...$normalized,
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'branch_id' => $branch->id,
                    'created_by_user_id' => $actor->id,
                ]);

                $this->audit->write(
                    AuditAction::Created,
                    GeneralExpense::class,
                    $expense->id,
                    remark: 'Create general expense',
                    before: null,
                    after: $expense->toArray(),
                );

                $fresh = $expense->fresh(['paymentMode', 'paidFromAccount']) ?? $expense;
                $this->accounting->postGeneralExpense($fresh, $actor);

                return $fresh;
            });
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function update(
        User $actor,
        Company $company,
        Branch $branch,
        GeneralExpense $expense,
        array $payload,
    ): GeneralExpense {
        $this->assertEntitled($company, mutate: true);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::GENERAL_EXPENSE_EDIT);
        $this->assertRowScope($company, $branch, $expense);

        $normalized = $this->normalizePayload($company, $branch, $payload);

        return $this->auditedTransaction->run(function () use ($actor, $company, $branch, $expense, $normalized): GeneralExpense {
            return $this->withTenant($company, $branch, function () use ($actor, $expense, $normalized): GeneralExpense {
                $row = GeneralExpense::query()
                    ->whereKey($expense->id)
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->first();

                if ($row === null) {
                    throw new GeneralExpenseDomainException('General expense not found.');
                }

                $before = $row->toArray();
                $this->accounting->postGeneralExpenseDeleted($row, $actor);

                $row->forceFill($normalized)->save();

                $fresh = $row->fresh(['paymentMode', 'paidFromAccount']) ?? $row;

                $this->audit->write(
                    AuditAction::Updated,
                    GeneralExpense::class,
                    $fresh->id,
                    remark: 'Update general expense',
                    before: $before,
                    after: $fresh->toArray(),
                );

                $this->accounting->postGeneralExpense($fresh, $actor);

                return $fresh;
            });
        });
    }

    public function softDelete(User $actor, Company $company, Branch $branch, GeneralExpense $expense): void
    {
        $this->assertEntitled($company, mutate: true);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::GENERAL_EXPENSE_DELETE);
        $this->assertRowScope($company, $branch, $expense);

        $this->auditedTransaction->run(function () use ($actor, $company, $branch, $expense): void {
            $this->withTenant($company, $branch, function () use ($actor, $expense): void {
                $row = GeneralExpense::query()
                    ->whereKey($expense->id)
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->first();

                if ($row === null) {
                    throw new GeneralExpenseDomainException('General expense not found.');
                }

                $before = $row->toArray();
                $row->delete();

                $this->audit->write(
                    AuditAction::Deleted,
                    GeneralExpense::class,
                    $row->id,
                    remark: 'Soft-delete general expense',
                    before: $before,
                    after: null,
                );

                $this->accounting->postGeneralExpenseDeleted($row, $actor);
            });
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function present(GeneralExpense $expense): array
    {
        $expense->loadMissing(['paymentMode', 'paidFromAccount']);

        return [
            'id' => $expense->id,
            'expense_date' => $expense->expense_date->toDateString(),
            'amount' => (string) $expense->amount,
            'paid_to' => $expense->paid_to,
            'remarks' => $expense->remarks,
            'payment_mode_id' => $expense->payment_mode_id,
            'paid_from_bank_cash_account_id' => $expense->paid_from_bank_cash_account_id,
            'payment_mode' => $expense->paymentMode !== null ? [
                'id' => $expense->paymentMode->id,
                'name' => $expense->paymentMode->name,
            ] : null,
            'paid_from_account' => $expense->paidFromAccount !== null ? [
                'id' => $expense->paidFromAccount->id,
                'name' => $expense->paidFromAccount->name,
                'account_kind' => $expense->paidFromAccount->account_kind,
            ] : null,
            'links' => [
                'edit' => route('branch.general-expenses.edit', [$expense], absolute: false),
                'update' => route('branch.general-expenses.update', [$expense], absolute: false),
                'destroy' => route('branch.general-expenses.destroy', [$expense], absolute: false),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<GeneralExpense>
     */
    private function filteredQuery(Company $company, Branch $branch, array $filters): Builder
    {
        $dateFrom = filled($filters['date_from'] ?? null) ? (string) $filters['date_from'] : null;
        $dateTo = filled($filters['date_to'] ?? null) ? (string) $filters['date_to'] : null;
        $paymentModeId = filled($filters['payment_mode_id'] ?? null) ? (string) $filters['payment_mode_id'] : null;
        $bankCashAccountId = filled($filters['paid_from_bank_cash_account_id'] ?? null)
            ? (string) $filters['paid_from_bank_cash_account_id']
            : null;
        $paidTo = filled($filters['paid_to'] ?? null) ? trim((string) $filters['paid_to']) : null;

        return GeneralExpense::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->when($dateFrom !== null, fn (Builder $q) => $q->whereDate('expense_date', '>=', $dateFrom))
            ->when($dateTo !== null, fn (Builder $q) => $q->whereDate('expense_date', '<=', $dateTo))
            ->when($paymentModeId !== null, fn (Builder $q) => $q->where('payment_mode_id', $paymentModeId))
            ->when($bankCashAccountId !== null, fn (Builder $q) => $q->where('paid_from_bank_cash_account_id', $bankCashAccountId))
            ->when($paidTo !== null, fn (Builder $q) => CaseInsensitiveLike::whereContains($q, 'paid_to', $paidTo));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function normalizePayload(Company $company, Branch $branch, array $payload): array
    {
        $date = trim((string) ($payload['expense_date'] ?? ''));
        if ($date === '') {
            throw ValidationException::withMessages(['expense_date' => 'Expense date is required.']);
        }
        try {
            $parsedDate = CarbonImmutable::createFromFormat('!Y-m-d', $date);
            if ($parsedDate === null) {
                throw ValidationException::withMessages(['expense_date' => 'Expense date must be a valid YYYY-MM-DD date.']);
            }
            $date = $parsedDate->toDateString();
        } catch (InvalidFormatException) {
            throw ValidationException::withMessages(['expense_date' => 'Expense date must be a valid YYYY-MM-DD date.']);
        }

        $amount = $this->requirePositive($payload['amount'] ?? null, 'amount', 2);

        $paymentModeId = filled($payload['payment_mode_id'] ?? null) ? (string) $payload['payment_mode_id'] : '';
        if ($paymentModeId === '') {
            throw ValidationException::withMessages(['payment_mode_id' => 'Payment mode is required.']);
        }
        $paymentMode = PaymentMode::query()->whereKey($paymentModeId)->where('is_active', true)->first();
        if ($paymentMode === null) {
            throw ValidationException::withMessages(['payment_mode_id' => 'Payment mode is invalid.']);
        }

        $paidFromId = filled($payload['paid_from_bank_cash_account_id'] ?? null)
            ? (string) $payload['paid_from_bank_cash_account_id']
            : '';
        if ($paidFromId === '') {
            throw ValidationException::withMessages(['paid_from_bank_cash_account_id' => 'Bank/Cash account is required.']);
        }
        $account = BankCashAccount::query()
            ->where('company_id', $company->id)
            ->whereKey($paidFromId)
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->first();
        if ($account === null) {
            throw ValidationException::withMessages([
                'paid_from_bank_cash_account_id' => 'Bank/Cash account is not available.',
            ]);
        }
        if ($account->branch_id !== null && $account->branch_id !== $branch->id) {
            throw ValidationException::withMessages([
                'paid_from_bank_cash_account_id' => 'Bank/Cash account is not visible in this branch.',
            ]);
        }
        $this->assertPaymentAccountKind($paymentMode, $account);

        $paidTo = trim((string) ($payload['paid_to'] ?? ''));
        if ($paidTo !== '' && mb_strlen($paidTo) > 20) {
            throw ValidationException::withMessages(['paid_to' => 'Paid to must not exceed 20 characters.']);
        }

        $remarks = filled($payload['remarks'] ?? null) ? trim((string) $payload['remarks']) : null;

        return [
            'expense_date' => $date,
            'amount' => $amount,
            'payment_mode_id' => $paymentModeId,
            'paid_from_bank_cash_account_id' => $paidFromId,
            'paid_to' => $paidTo === '' ? null : $paidTo,
            'remarks' => $remarks,
        ];
    }

    private function assertPaymentAccountKind(PaymentMode $paymentMode, BankCashAccount $account): void
    {
        $modeCode = strtolower((string) $paymentMode->code);
        $kind = strtolower((string) $account->account_kind);

        if ($modeCode === 'cash' && $kind !== 'cash') {
            throw ValidationException::withMessages([
                'paid_from_bank_cash_account_id' => 'Select a cash account for Cash payments.',
            ]);
        }

        if ($modeCode !== 'cash' && $modeCode !== 'other' && $kind !== 'bank') {
            throw ValidationException::withMessages([
                'paid_from_bank_cash_account_id' => 'Select a bank account for this payment mode.',
            ]);
        }
    }

    private function assertRowScope(Company $company, Branch $branch, GeneralExpense $expense): void
    {
        if ($expense->company_id !== $company->id || $expense->branch_id !== $branch->id) {
            throw new GeneralExpenseDomainException('General expense does not belong to this branch.');
        }
    }

    private function assertEntitled(Company $company, bool $mutate): void
    {
        $resolver = $this->capabilities ?? app(CompanyCapabilityResolver::class);
        $capability = CompanyCapabilities::OWNFLEET_GENERAL_EXPENSES;
        $allowed = $mutate
            ? $resolver->allowsMutate($company, $capability)
            : $resolver->allowsRead($company, $capability);

        if (! $allowed) {
            throw new GeneralExpenseAuthorizationException($resolver->denyMessage($company, $capability));
        }
    }

    private function assertPermission(User $actor, Company $company, Branch $branch, string $code): void
    {
        if ((int) $actor->id === (int) $company->owner_user_id) {
            return;
        }

        if (! $this->authorizer->allowsCustomer($actor, $code, $company, $branch)) {
            throw new GeneralExpenseAuthorizationException('Not authorized for general expenses.');
        }
    }

    /**
     * @return numeric-string
     */
    private function requirePositive(mixed $value, string $field, int $scale): string
    {
        try {
            $normalized = DecimalMoney::normalize($value, $scale);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages([$field => 'A valid number is required.']);
        }

        if (bccomp($normalized, DecimalMoney::zero($scale), $scale) !== 1) {
            throw ValidationException::withMessages([$field => 'Value must be greater than zero.']);
        }

        return $normalized;
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function withTenant(Company $company, Branch $branch, callable $callback): mixed
    {
        $previous = TenantContextHolder::get();
        TenantContextHolder::inject(new TenantContext(
            companyId: $company->id,
            branchId: $branch->id,
            ownerId: (string) $company->owner_user_id,
            isInternal: false,
            isOwnerScope: false,
        ));

        try {
            return $callback();
        } finally {
            if ($previous === null) {
                TenantContextHolder::clear();
            } else {
                TenantContextHolder::inject($previous);
            }
        }
    }
}
