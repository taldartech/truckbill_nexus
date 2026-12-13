<?php

declare(strict_types=1);

namespace App\Domains\Master\Catalogue;

use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Catalogue\Enums\ProtectedExpenseCategory;
use App\Models\Company;
use App\Models\OwnerCatalogueItem;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditWriter;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Owner-shared OwnFleet expense defaults.
 *
 * Categories belong to the company owner, not to a company or the employee who
 * happens to create a workspace. Re-running the initialiser reuses active rows,
 * leaves soft-deleted history untouched, and does not reactivate anything.
 */
final class DefaultExpenseCategoryCatalogue
{
    public function __construct(
        private readonly AuditWriter $audit = new AuditWriter,
    ) {}

    public function ensureForCompany(Company $company): void
    {
        $ownerUserId = (int) $company->owner_user_id;

        DB::transaction(function () use ($company, $ownerUserId): void {
            User::query()->whereKey($ownerUserId)->lockForUpdate()->firstOrFail();

            foreach ($this->defaults() as $default) {
                $this->ensureOne($company, $ownerUserId, $default);
            }
        });
    }

    /**
     * @param  array{name: string, system_key: string|null, sort_order: int}  $default
     */
    private function ensureOne(Company $company, int $ownerUserId, array $default): void
    {
        $active = $this->findActive($ownerUserId, $default['name'], $default['system_key']);
        if ($active !== null) {
            $this->bindSystemKey($company, $active, $default['system_key']);

            return;
        }

        if ($this->trashedMatchExists($ownerUserId, $default['name'], $default['system_key'])) {
            return;
        }

        try {
            // Savepoint: a unique-key race must not abort the owner lock transaction.
            $item = DB::transaction(function () use ($ownerUserId, $default): OwnerCatalogueItem {
                return OwnerCatalogueItem::query()->create([
                    'owner_user_id' => $ownerUserId,
                    'catalogue_type' => OwnerCatalogueType::ExpenseCategory->value,
                    'name' => $default['name'],
                    'system_key' => $default['system_key'],
                    'code' => null,
                    'attributes' => null,
                    'is_active' => true,
                    'sort_order' => $default['sort_order'],
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            return;
        }

        $this->auditCreated($company, $item);
    }

    private function findActive(int $ownerUserId, string $name, ?string $systemKey): ?OwnerCatalogueItem
    {
        if ($systemKey !== null) {
            $byKey = $this->activeQuery($ownerUserId)
                ->where('system_key', $systemKey)
                ->lockForUpdate()
                ->first();
            if ($byKey !== null) {
                return $byKey;
            }
        }

        return $this->activeQuery($ownerUserId)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->lockForUpdate()
            ->first();
    }

    private function trashedMatchExists(int $ownerUserId, string $name, ?string $systemKey): bool
    {
        return OwnerCatalogueItem::onlyTrashed()
            ->where('owner_user_id', $ownerUserId)
            ->where('catalogue_type', OwnerCatalogueType::ExpenseCategory->value)
            ->where(function (Builder $query) use ($name, $systemKey): void {
                $query->whereRaw('LOWER(name) = ?', [mb_strtolower($name)]);
                if ($systemKey !== null) {
                    $query->orWhere('system_key', $systemKey);
                }
            })
            ->exists();
    }

    /**
     * @return Builder<OwnerCatalogueItem>
     */
    private function activeQuery(int $ownerUserId): Builder
    {
        return OwnerCatalogueItem::query()
            ->where('owner_user_id', $ownerUserId)
            ->where('catalogue_type', OwnerCatalogueType::ExpenseCategory->value);
    }

    private function bindSystemKey(Company $company, OwnerCatalogueItem $item, ?string $systemKey): void
    {
        if ($systemKey === null || $item->system_key === $systemKey || $item->system_key !== null) {
            return;
        }

        $before = $item->toArray();
        $item->forceFill(['system_key' => $systemKey])->save();
        $this->auditUpdated($company, $item, $before, 'Protect expense category');
    }

    /**
     * @param  array<string, mixed>  $before
     */
    private function auditUpdated(Company $company, OwnerCatalogueItem $item, array $before, string $remark): void
    {
        $this->withOwnerContext($company, function () use ($item, $before, $remark): void {
            $this->audit->write(
                AuditAction::Updated,
                OwnerCatalogueItem::class,
                $item->id,
                remark: $remark,
                before: $before,
                after: $item->fresh()?->toArray(),
            );
        });
    }

    private function auditCreated(Company $company, OwnerCatalogueItem $item): void
    {
        $this->withOwnerContext($company, function () use ($item): void {
            $this->audit->write(
                AuditAction::Created,
                OwnerCatalogueItem::class,
                $item->id,
                remark: 'Default expense category',
                before: null,
                after: $item->toArray(),
            );
        });
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function withOwnerContext(Company $company, callable $callback): mixed
    {
        $previous = TenantContextHolder::get();
        TenantContextHolder::set(new TenantContext(
            companyId: $company->id,
            branchId: null,
            ownerId: (string) $company->owner_user_id,
            isInternal: false,
            isOwnerScope: true,
        ));

        try {
            return $callback();
        } finally {
            if ($previous === null) {
                TenantContextHolder::clear();
            } else {
                TenantContextHolder::set($previous);
            }
        }
    }

    /**
     * @return list<array{name: string, system_key: string|null, sort_order: int}>
     */
    private function defaults(): array
    {
        return [
            ['name' => ProtectedExpenseCategory::Fuel->displayName(), 'system_key' => ProtectedExpenseCategory::Fuel->value, 'sort_order' => 0],
            ['name' => 'Toll / FASTag', 'system_key' => null, 'sort_order' => 1],
            ['name' => 'Driver Allowance', 'system_key' => null, 'sort_order' => 2],
            ['name' => 'Loading / Unloading', 'system_key' => null, 'sort_order' => 3],
            ['name' => 'Repairs & Maintenance', 'system_key' => null, 'sort_order' => 4],
            ['name' => ProtectedExpenseCategory::Rto->displayName(), 'system_key' => ProtectedExpenseCategory::Rto->value, 'sort_order' => 5],
            ['name' => 'Other', 'system_key' => null, 'sort_order' => 6],
        ];
    }
}
