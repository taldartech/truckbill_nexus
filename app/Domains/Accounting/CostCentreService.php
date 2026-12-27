<?php

namespace App\Domains\Accounting;

use App\Domains\Accounting\Enums\AccountingVoucherStatus;
use App\Domains\Accounting\Enums\CostCentreKind;
use App\Domains\Accounting\Exceptions\AccountingDomainException;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\AccountingVoucherLine;
use App\Models\Company;
use App\Models\CostCentre;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class CostCentreService
{
    public function __construct(
        private readonly AuditedTransaction $audited = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly AccountingPeriodService $periods = new AccountingPeriodService,
    ) {}

    /**
     * @return Collection<int, CostCentre>
     */
    public function listForCompany(Company $company, bool $activeOnly = true): Collection
    {
        $query = CostCentre::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->with('parent')
            ->orderBy('name');

        if ($activeOnly) {
            $query->where('is_active', true);
        }

        return $query->get();
    }

    /**
     * @param  array{name: string, kind: string, code?: string|null, parent_id?: string|null, is_active?: bool|null}  $payload
     */
    public function create(Company $company, User $actor, array $payload): CostCentre
    {
        if (! app(CompanyCapabilityResolver::class)->allowsMutate($company, CompanyCapabilities::ACCOUNTING)) {
            throw new AccountingDomainException('Accounting add-on entitlement is required to manage Cost Centres.');
        }

        $name = trim((string) $payload['name']);
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Enter the Cost Centre name.']);
        }

        $kind = CostCentreKind::tryFrom((string) $payload['kind'])
            ?? throw ValidationException::withMessages(['kind' => 'Select a valid Cost Centre kind.']);

        $parentId = filled($payload['parent_id'] ?? null) ? (string) $payload['parent_id'] : null;
        if ($parentId !== null) {
            $parent = CostCentre::query()
                ->where('company_id', $company->id)
                ->whereKey($parentId)
                ->whereNull('deleted_at')
                ->first();
            if ($parent === null) {
                throw ValidationException::withMessages(['parent_id' => 'Parent Cost Centre was not found.']);
            }
        }

        $duplicate = CostCentre::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['name' => 'A Cost Centre with this name already exists.']);
        }

        return $this->audited->run(function () use ($company, $name, $kind, $parentId, $payload): CostCentre {
            $previous = TenantContextHolder::get();
            TenantContextHolder::inject(new TenantContext(
                companyId: $company->id,
                branchId: null,
                ownerId: (string) $company->owner_user_id,
                isInternal: false,
                isOwnerScope: true,
            ));

            try {
                $centre = CostCentre::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $company->id,
                    'parent_id' => $parentId,
                    'name' => $name,
                    'code' => filled($payload['code'] ?? null) ? trim((string) $payload['code']) : null,
                    'kind' => $kind,
                    'is_active' => (bool) ($payload['is_active'] ?? true),
                ]);

                $this->audit->write(
                    AuditAction::Created,
                    CostCentre::class,
                    $centre->id,
                    remark: 'Create Cost Centre '.$centre->name,
                    before: null,
                    after: $centre->toArray(),
                );

                return $centre;
            } finally {
                if ($previous === null) {
                    TenantContextHolder::clear();
                } else {
                    TenantContextHolder::inject($previous);
                }
            }
        });
    }

    /**
     * @return list<array{cost_centre_id: string, name: string, kind: string, debit: string, credit: string, net: string}>
     */
    public function summary(
        Company $company,
        ?string $fromDate = null,
        ?string $toDate = null,
    ): array {
        $from = filled($fromDate)
            ? CarbonImmutable::parse($fromDate, 'Asia/Kolkata')->toDateString()
            : $this->periods->ensureCurrentFinancialYear($company)->starts_on->toDateString();
        $to = filled($toDate)
            ? CarbonImmutable::parse($toDate, 'Asia/Kolkata')->toDateString()
            : CarbonImmutable::now('Asia/Kolkata')->toDateString();

        $rows = AccountingVoucherLine::query()
            ->join('accounting_vouchers', 'accounting_vouchers.id', '=', 'accounting_voucher_lines.accounting_voucher_id')
            ->join('cost_centres', 'cost_centres.id', '=', 'accounting_voucher_lines.cost_centre_id')
            ->where('accounting_voucher_lines.company_id', $company->id)
            ->whereIn('accounting_vouchers.status', AccountingVoucherStatus::balanceAffectingValues())
            ->whereNull('accounting_vouchers.deleted_at')
            ->whereNull('cost_centres.deleted_at')
            ->whereDate('accounting_vouchers.voucher_date', '>=', $from)
            ->whereDate('accounting_vouchers.voucher_date', '<=', $to)
            ->groupBy('cost_centres.id', 'cost_centres.name', 'cost_centres.kind')
            ->orderBy('cost_centres.name')
            ->selectRaw('cost_centres.id as cost_centre_id, cost_centres.name, cost_centres.kind, coalesce(sum(accounting_voucher_lines.debit_amount),0) as debit_total, coalesce(sum(accounting_voucher_lines.credit_amount),0) as credit_total')
            ->toBase()
            ->get();

        return array_values($rows->map(function (object $row): array {
            $debit = number_format((float) $row->debit_total, 2, '.', '');
            $credit = number_format((float) $row->credit_total, 2, '.', '');

            return [
                'cost_centre_id' => (string) $row->cost_centre_id,
                'name' => (string) $row->name,
                'kind' => (string) $row->kind,
                'debit' => $debit,
                'credit' => $credit,
                'net' => bcsub($debit, $credit, 2),
            ];
        })->all());
    }
}
