<?php

namespace App\Support\Audit;

use App\Models\Company;
use App\Models\LorryHire;
use App\Models\LorryReceipt;
use App\Models\TransporterVoucher;
use App\Models\User;
use App\Support\Database\CaseInsensitiveLike;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Shared authorized audit listing / export query builder.
 */
final class AuditQueryService
{
    public function __construct(
        private readonly AuditSubjectCatalog $catalog = new AuditSubjectCatalog,
    ) {}

    /**
     * Owner-scoped query: only companies owned by the actor.
     *
     * @return LengthAwarePaginator<int, AuditEntry>
     */
    public function paginateForOwner(User $owner, AuditQueryFilters $filters, int $perPage = 25): LengthAwarePaginator
    {
        return $this->baseOwnerQuery($owner, $filters)
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * @return Builder<AuditEntry>
     */
    public function baseOwnerQuery(User $owner, AuditQueryFilters $filters): Builder
    {
        $ownedCompanyIds = Company::query()
            ->where('owner_user_id', $owner->id)
            ->whereNull('deleted_at')
            ->pluck('id');

        $query = AuditEntry::query()
            ->whereIn('company_id', $ownedCompanyIds)
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $scopeCompanyIds = $ownedCompanyIds;
        if ($filters->companyId !== null) {
            if (! $ownedCompanyIds->contains($filters->companyId)) {
                abort(403, 'Company filter is outside Owner designation.');
            }
            $query->where('company_id', $filters->companyId);
            $scopeCompanyIds = collect([$filters->companyId]);
        }

        $this->applyCommonFilters($query, $filters, $scopeCompanyIds);

        return $query;
    }

    /**
     * Internal platform query — broader filters; caller must authorize.
     *
     * @return LengthAwarePaginator<int, AuditEntry>
     */
    public function paginateForInternal(AuditQueryFilters $filters, int $perPage = 25): LengthAwarePaginator
    {
        return $this->baseInternalQuery($filters)
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * @return Builder<AuditEntry>
     */
    public function baseInternalQuery(AuditQueryFilters $filters): Builder
    {
        $query = AuditEntry::query()
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $scopeCompanyIds = null;
        if ($filters->companyId !== null) {
            $query->where('company_id', $filters->companyId);
            $scopeCompanyIds = collect([$filters->companyId]);
        }

        if ($filters->ownerId !== null) {
            $query->where('owner_id', $filters->ownerId);
        }

        if ($filters->isInternal !== null) {
            $query->where('is_internal', $filters->isInternal);
        }

        if ($filters->correlationId !== null) {
            $query->where('correlation_id', $filters->correlationId);
        }

        if ($filters->scope === 'platform') {
            $query->where(function (Builder $scoped): void {
                $scoped->whereNull('company_id')
                    ->orWhere('is_internal', true);
            });
        } elseif ($filters->scope === 'company') {
            $query->whereNotNull('company_id')->where('is_internal', false);
        }

        $this->applyCommonFilters($query, $filters, $scopeCompanyIds);

        return $query;
    }

    public function findOwnedEntryOrFail(User $owner, string $uuid): AuditEntry
    {
        $ownedCompanyIds = Company::query()
            ->where('owner_user_id', $owner->id)
            ->whereNull('deleted_at')
            ->pluck('id');

        /** @var AuditEntry $entry */
        $entry = AuditEntry::query()
            ->where('uuid', $uuid)
            ->whereIn('company_id', $ownedCompanyIds)
            ->firstOrFail();

        return $entry;
    }

    public function findInternalEntryOrFail(string $uuid): AuditEntry
    {
        /** @var AuditEntry $entry */
        $entry = AuditEntry::query()->where('uuid', $uuid)->firstOrFail();

        return $entry;
    }

    /**
     * @param  Builder<AuditEntry>  $query
     * @param  Collection<int, string>|null  $scopeCompanyIds
     */
    private function applyCommonFilters(Builder $query, AuditQueryFilters $filters, ?Collection $scopeCompanyIds): void
    {
        if ($filters->dateFrom !== null) {
            $query->where('created_at', '>=', $filters->dateFrom.' 00:00:00');
        }

        if ($filters->dateTo !== null) {
            $query->where('created_at', '<=', $filters->dateTo.' 23:59:59');
        }

        if ($filters->branchId !== null) {
            $query->where('branch_id', $filters->branchId);
        }

        if ($filters->module !== null) {
            $query->where('module', $filters->module);
        }

        if ($filters->submodule !== null) {
            $query->where('submodule', $filters->submodule);
        }

        if ($filters->action !== null) {
            $query->where('action', $filters->action);
        }

        if ($filters->actorType !== null) {
            $query->where('actor_type', $filters->actorType);
        }

        if ($filters->actor !== null) {
            $pattern = CaseInsensitiveLike::containsPattern($filters->actor);
            $driver = DB::connection()->getDriverName();
            $query->where(function (Builder $scoped) use ($pattern, $driver, $filters): void {
                $scoped->where('actor_id', $filters->actor);
                if ($driver === 'pgsql') {
                    $scoped->orWhere('actor_label', 'ilike', $pattern)
                        ->orWhere('actor_role_snapshot', 'ilike', $pattern);
                } else {
                    $scoped->orWhereRaw('LOWER(`actor_label`) LIKE ?', [$pattern])
                        ->orWhereRaw('LOWER(`actor_role_snapshot`) LIKE ?', [$pattern]);
                }
            });
        }

        if ($filters->recordNumber !== null) {
            $pattern = CaseInsensitiveLike::containsPattern($filters->recordNumber);
            $driver = DB::connection()->getDriverName();
            if ($driver === 'pgsql') {
                $query->where('record_number', 'ilike', $pattern);
            } else {
                $query->whereRaw('LOWER(`record_number`) LIKE ?', [$pattern]);
            }
        }

        if ($filters->subjectType !== null) {
            $aliases = $this->catalog->aliasesForSubjectFilter($filters->subjectType);
            $query->whereIn('subject_type', $aliases);
        }

        if ($filters->changedField !== null) {
            $pattern = CaseInsensitiveLike::containsPattern($filters->changedField);
            $driver = DB::connection()->getDriverName();
            $query->where(function (Builder $scoped) use ($pattern, $driver): void {
                if ($driver === 'pgsql') {
                    $scoped->whereRaw('CAST("before" AS TEXT) ILIKE ?', [$pattern])
                        ->orWhereRaw('CAST("after" AS TEXT) ILIKE ?', [$pattern]);

                    return;
                }

                $scoped->whereRaw('LOWER(CAST(`before` AS CHAR)) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(CAST(`after` AS CHAR)) LIKE ?', [$pattern]);
            });
        }

        if ($filters->remark !== null) {
            $pattern = CaseInsensitiveLike::containsPattern($filters->remark);
            $driver = DB::connection()->getDriverName();
            $query->where(function (Builder $scoped) use ($pattern, $driver): void {
                if ($driver === 'pgsql') {
                    $scoped->where('remark', 'ilike', $pattern)
                        ->orWhere('cancellation_reason', 'ilike', $pattern);

                    return;
                }

                $scoped->whereRaw('LOWER(`remark`) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(`cancellation_reason`) LIKE ?', [$pattern]);
            });
        }

        $this->applyLrNumberFilter($query, $filters->lrNumber, $scopeCompanyIds);
        $this->applySearchFilter($query, $filters->search);
    }

    /**
     * @param  Builder<AuditEntry>  $query
     * @param  Collection<int, string>|null  $scopeCompanyIds
     */
    private function applyLrNumberFilter(Builder $query, ?string $lrNumber, ?Collection $scopeCompanyIds): void
    {
        $trimmedLr = $lrNumber !== null ? trim($lrNumber) : '';
        if ($trimmedLr === '') {
            return;
        }

        $lrQuery = LorryReceipt::withTrashed()->where('lr_number', $trimmedLr);
        if ($scopeCompanyIds !== null) {
            $lrQuery->whereIn('company_id', $scopeCompanyIds);
        }
        $lrIds = $lrQuery->pluck('id')->all();

        if ($lrIds === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $hireQuery = LorryHire::withTrashed()->whereIn('lorry_receipt_id', $lrIds);
        if ($scopeCompanyIds !== null) {
            $hireQuery->whereIn('company_id', $scopeCompanyIds);
        }
        $hireIds = $hireQuery->pluck('id')->all();

        $voucherIds = [];
        if ($hireIds !== []) {
            $voucherQuery = TransporterVoucher::withTrashed()->whereIn('lorry_hire_id', $hireIds);
            if ($scopeCompanyIds !== null) {
                $voucherQuery->whereIn('company_id', $scopeCompanyIds);
            }
            $voucherIds = $voucherQuery->pluck('id')->all();
        }

        $query->where(function (Builder $scoped) use ($lrIds, $hireIds, $voucherIds): void {
            $scoped->where(function (Builder $inner) use ($lrIds): void {
                $inner->whereIn('subject_type', [LorryReceipt::class, 'lorry_receipt', 'partload_bilty'])
                    ->whereIn('subject_id', $lrIds);
            });

            if ($hireIds !== []) {
                $scoped->orWhere(function (Builder $inner) use ($hireIds): void {
                    $inner->whereIn('subject_type', [LorryHire::class, 'lorry_hire', 'freight_booking'])
                        ->whereIn('subject_id', $hireIds);
                });
            }

            if ($voucherIds !== []) {
                $scoped->orWhere(function (Builder $inner) use ($voucherIds): void {
                    $inner->whereIn('subject_type', [TransporterVoucher::class, 'transporter_voucher', 'voucher_payment'])
                        ->whereIn('subject_id', $voucherIds);
                });
            }
        });
    }

    /**
     * @param  Builder<AuditEntry>  $query
     */
    private function applySearchFilter(Builder $query, ?string $search): void
    {
        $trimmedSearch = $search !== null ? trim($search) : '';
        if ($trimmedSearch === '') {
            return;
        }

        $pattern = CaseInsensitiveLike::containsPattern($trimmedSearch);
        $driver = DB::connection()->getDriverName();

        $query->where(function (Builder $scoped) use ($pattern, $driver): void {
            if ($driver === 'pgsql') {
                $scoped->where('action', 'ilike', $pattern)
                    ->orWhere('subject_type', 'ilike', $pattern)
                    ->orWhere('subject_id', 'ilike', $pattern)
                    ->orWhere('remark', 'ilike', $pattern)
                    ->orWhere('cancellation_reason', 'ilike', $pattern)
                    ->orWhere('module', 'ilike', $pattern)
                    ->orWhere('submodule', 'ilike', $pattern)
                    ->orWhere('record_number', 'ilike', $pattern)
                    ->orWhere('actor_label', 'ilike', $pattern)
                    ->orWhereRaw('CAST("before" AS TEXT) ILIKE ?', [$pattern])
                    ->orWhereRaw('CAST("after" AS TEXT) ILIKE ?', [$pattern]);

                return;
            }

            $scoped->whereRaw('LOWER(`action`) LIKE ?', [$pattern])
                ->orWhereRaw('LOWER(`subject_type`) LIKE ?', [$pattern])
                ->orWhereRaw('LOWER(`subject_id`) LIKE ?', [$pattern])
                ->orWhereRaw('LOWER(`remark`) LIKE ?', [$pattern])
                ->orWhereRaw('LOWER(`cancellation_reason`) LIKE ?', [$pattern])
                ->orWhereRaw('LOWER(`module`) LIKE ?', [$pattern])
                ->orWhereRaw('LOWER(`submodule`) LIKE ?', [$pattern])
                ->orWhereRaw('LOWER(`record_number`) LIKE ?', [$pattern])
                ->orWhereRaw('LOWER(`actor_label`) LIKE ?', [$pattern])
                ->orWhereRaw('LOWER(CAST(`before` AS CHAR)) LIKE ?', [$pattern])
                ->orWhereRaw('LOWER(CAST(`after` AS CHAR)) LIKE ?', [$pattern]);
        });
    }
}
