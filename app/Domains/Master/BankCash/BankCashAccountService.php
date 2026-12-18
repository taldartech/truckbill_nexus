<?php

namespace App\Domains\Master\BankCash;

use App\Domains\Accounting\ChartOfAccountsBootstrapService;
use App\Domains\Accounting\Enums\AccountNature;
use App\Domains\Company\CompanyProfileValidator;
use App\Domains\Master\Exceptions\MasterDomainException;
use App\Domains\Master\Support\MasterAccess;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\AccountGroup;
use App\Models\BankCashAccount;
use App\Models\Branch;
use App\Models\Company;
use App\Models\GlLedger;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Database\CaseInsensitiveLike;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class BankCashAccountService
{
    public function __construct(
        private readonly MasterAccess $access = new MasterAccess,
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(User $actor, Company $company, ?Branch $branch, array $attributes, string $remark = 'Create bank/cash account'): BankCashAccount
    {
        $this->access->assertCanMutate($actor, $company, $branch);
        $this->assertBranchBelongs($company, $branch);
        $kind = $this->normalizeKind((string) ($attributes['account_kind'] ?? ''));
        $this->validateKindFields($kind, $attributes);
        $name = trim((string) $attributes['name']);
        $this->assertNameUnique($company, $kind, $name);

        return $this->auditedTransaction->run(function () use ($actor, $company, $branch, $attributes, $kind, $name, $remark): BankCashAccount {
            return $this->access->withTenant($actor, $company, $branch, function () use ($company, $branch, $attributes, $kind, $name, $remark): BankCashAccount {
                $account = BankCashAccount::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'branch_id' => $branch?->id,
                    'account_kind' => $kind,
                    'name' => $name,
                    'bank_name' => $kind === 'bank' ? ($attributes['bank_name'] ?? null) : null,
                    'account_number' => $kind === 'bank' ? ($attributes['account_number'] ?? null) : null,
                    'ifsc' => $kind === 'bank' && filled($attributes['ifsc'] ?? null)
                        ? strtoupper(trim((string) $attributes['ifsc']))
                        : null,
                    'account_holder_name' => $kind === 'bank' ? ($attributes['account_holder_name'] ?? null) : null,
                    'is_active' => $attributes['is_active'] ?? true,
                ]);

                $this->audit->write(
                    AuditAction::Created,
                    BankCashAccount::class,
                    $account->id,
                    remark: $remark,
                    before: null,
                    after: $this->auditablePayload($account),
                );

                $this->syncLinkedLedger($company, $account);

                return $account;
            });
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(User $actor, BankCashAccount $account, array $attributes, string $remark): BankCashAccount
    {
        $company = $account->company()->firstOrFail();
        $branch = $account->branch_id !== null
            ? Branch::query()->where('company_id', $company->id)->whereKey($account->branch_id)->first()
            : null;

        $this->access->assertCanEdit($actor, $company, $branch);
        $mergedKind = $account->account_kind;
        $mergedAttributes = array_merge([
            'name' => $account->name,
            'account_number' => $account->account_number,
            'ifsc' => $account->ifsc,
        ], $attributes);
        $this->validateKindFields($mergedKind, $mergedAttributes, requireBankAccountNumber: false);

        if (array_key_exists('name', $attributes)) {
            $attributes['name'] = trim((string) $attributes['name']);
            $this->assertNameUnique($company, $mergedKind, $attributes['name'], $account->id);
        }

        if (array_key_exists('ifsc', $attributes) && $attributes['ifsc'] !== null) {
            $attributes['ifsc'] = strtoupper(trim((string) $attributes['ifsc'])) ?: null;
        }

        return $this->auditedTransaction->run(function () use ($actor, $company, $branch, $account, $attributes, $remark): BankCashAccount {
            return $this->access->withTenant($actor, $company, $branch, function () use ($company, $account, $attributes, $remark): BankCashAccount {
                $before = $this->auditablePayload($account);
                $account->fill(collect($attributes)->only([
                    'name',
                    'bank_name',
                    'account_number',
                    'ifsc',
                    'account_holder_name',
                    'is_active',
                ])->all());
                $account->save();

                $fresh = $account->fresh() ?? $account;

                $this->audit->write(
                    AuditAction::Updated,
                    BankCashAccount::class,
                    $account->id,
                    remark: $remark,
                    before: $before,
                    after: $this->auditablePayload($fresh),
                );

                $this->syncLinkedLedger($company, $fresh);

                return $fresh;
            });
        });
    }

    public function softDelete(User $actor, BankCashAccount $account, string $remark): void
    {
        $company = $account->company()->firstOrFail();
        $branch = $account->branch_id !== null
            ? Branch::query()->where('company_id', $company->id)->whereKey($account->branch_id)->first()
            : null;

        $this->access->assertCanDelete($actor, $company, $branch);

        $this->auditedTransaction->run(function () use ($actor, $company, $branch, $account, $remark): void {
            $this->access->withTenant($actor, $company, $branch, function () use ($account, $remark): void {
                $before = $this->auditablePayload($account);
                $account->delete();

                $this->audit->write(
                    AuditAction::Deleted,
                    BankCashAccount::class,
                    $account->id,
                    remark: $remark,
                    before: $before,
                    after: null,
                );
            });
        });
    }

    /**
     * @return LengthAwarePaginator<int, BankCashAccount>
     */
    public function search(
        User $actor,
        Company $company,
        Branch $branch,
        ?string $query = null,
        ?string $accountKind = null,
        ?bool $isActive = null,
        int $perPage = 15,
    ): LengthAwarePaginator {
        $this->access->assertCanView($actor, $company, $branch);

        $builder = BankCashAccount::query()
            ->visibleInBranch($company->id, $branch->id)
            ->orderBy('name');

        if ($query !== null && trim($query) !== '') {
            CaseInsensitiveLike::whereAnyContains($builder, [
                'name',
                'bank_name',
                'account_holder_name',
            ], $query);
        }

        if ($accountKind !== null && $accountKind !== '') {
            $builder->where('account_kind', $this->normalizeKind($accountKind));
        }

        if ($isActive !== null) {
            $builder->where('is_active', $isActive);
        }

        return $builder->paginate($perPage);
    }

    /**
     * @return array<string, mixed>
     */
    public function present(BankCashAccount $account): array
    {
        return [
            'id' => $account->id,
            'company_id' => $account->company_id,
            'branch_id' => $account->branch_id,
            'account_kind' => $account->account_kind,
            'name' => $account->name,
            'bank_name' => $account->bank_name,
            'account_number_masked' => $account->maskedAccountNumber(),
            'ifsc' => $account->ifsc,
            'account_holder_name' => $account->account_holder_name,
            'is_active' => $account->is_active,
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function validateKindFields(string $kind, array $attributes, bool $requireBankAccountNumber = true): void
    {
        if (! isset($attributes['name']) || trim((string) $attributes['name']) === '') {
            throw ValidationException::withMessages(['name' => 'Account name is required.']);
        }

        if ($kind === 'bank' && $requireBankAccountNumber && (! isset($attributes['account_number']) || trim((string) $attributes['account_number']) === '')) {
            throw ValidationException::withMessages(['account_number' => 'Bank account number is required.']);
        }

        if ($kind === 'bank' && filled($attributes['ifsc'] ?? null)) {
            $ifsc = strtoupper(trim((string) $attributes['ifsc']));
            if (! preg_match(CompanyProfileValidator::IFSC_PATTERN, $ifsc)) {
                throw ValidationException::withMessages([
                    'ifsc' => 'IFSC Code must follow the 11-character format (e.g. HDFC0001234).',
                ]);
            }
        }
    }

    private function normalizeKind(string $kind): string
    {
        $normalized = strtolower(trim($kind));
        if (! in_array($normalized, ['bank', 'cash'], true)) {
            throw ValidationException::withMessages(['account_kind' => 'Account kind must be bank or cash.']);
        }

        return $normalized;
    }

    private function assertNameUnique(Company $company, string $kind, string $name, ?string $ignoreId = null): void
    {
        $exists = BankCashAccount::query()
            ->where('company_id', $company->id)
            ->where('account_kind', $kind)
            ->where('name', $name)
            ->when($ignoreId !== null, fn ($q) => $q->whereKeyNot($ignoreId))
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'name' => 'An active '.$kind.' account with this name already exists in the company.',
            ]);
        }
    }

    private function assertBranchBelongs(Company $company, ?Branch $branch): void
    {
        if ($branch !== null && $branch->company_id !== $company->id) {
            throw new MasterDomainException('Branch does not belong to company.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function auditablePayload(BankCashAccount $account): array
    {
        $payload = $account->toArray();
        if (isset($payload['account_number']) && is_string($payload['account_number'])) {
            $payload['account_number'] = $account->maskedAccountNumber();
        }

        return $payload;
    }

    private function syncLinkedLedger(Company $company, BankCashAccount $account): void
    {
        if (! app(CompanyCapabilityResolver::class)->allowsMutate($company, CompanyCapabilities::ACCOUNTING)) {
            return;
        }

        app(ChartOfAccountsBootstrapService::class)->ensureDefaults($company);

        $isCash = strtolower((string) $account->account_kind) === 'cash';
        $groupName = $isCash ? 'Cash-in-Hand' : 'Bank Accounts';
        $group = AccountGroup::query()
            ->where('company_id', $company->id)
            ->where('name', $groupName)
            ->whereNull('deleted_at')
            ->first();
        if ($group === null) {
            return;
        }

        $linked = GlLedger::query()
            ->where('company_id', $company->id)
            ->where('bank_cash_account_id', $account->id)
            ->whereNull('deleted_at')
            ->first();

        $baseName = Str::limit(trim((string) $account->name) ?: ($isCash ? 'Cash' : 'Bank'), 140, '');
        if ($linked !== null) {
            $linked->forceFill([
                'is_active' => (bool) $account->is_active,
            ])->save();

            return;
        }

        $sameName = GlLedger::query()
            ->where('company_id', $company->id)
            ->where('name', $baseName)
            ->whereNull('deleted_at')
            ->first();
        if ($sameName !== null) {
            if ($sameName->bank_cash_account_id === null) {
                $sameName->forceFill([
                    'bank_cash_account_id' => $account->id,
                    'is_active' => (bool) $account->is_active,
                ])->save();

                return;
            }
            $baseName = Str::limit($baseName.' ('.substr($account->id, 0, 6).')', 160, '');
        }

        GlLedger::query()->create([
            'id' => (string) Str::uuid(),
            'company_id' => $company->id,
            'account_group_id' => $group->id,
            'name' => $baseName,
            'nature' => AccountNature::Asset,
            'bank_cash_account_id' => $account->id,
            'is_system' => false,
            'is_active' => (bool) $account->is_active,
        ]);
    }
}
