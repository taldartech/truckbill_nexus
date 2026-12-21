<?php

namespace App\Domains\Master\Catalogue;

use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Catalogue\Enums\ProtectedExpenseCategory;
use App\Domains\Master\Exceptions\MasterDomainException;
use App\Domains\Master\Support\MasterAccess;
use App\Models\Branch;
use App\Models\Company;
use App\Models\OwnerCatalogueItem;
use App\Models\PaymentMode;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Database\CaseInsensitiveLike;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class OwnerCatalogueService
{
    public function __construct(
        private readonly MasterAccess $access = new MasterAccess,
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(
        User $actor,
        Company $company,
        OwnerCatalogueType $type,
        array $attributes,
        string $remark = 'Create catalogue item',
    ): OwnerCatalogueItem {
        $branch = $this->access->resolveActorBranch($actor, $company);
        $this->access->assertCanCreate($actor, $company, $branch);

        $name = trim((string) ($attributes['name'] ?? ''));
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Name is required.']);
        }

        $code = null;
        if ($type->usesCode()) {
            $code = strtoupper(trim((string) ($attributes['code'] ?? '')));
            if ($code === '') {
                throw ValidationException::withMessages(['code' => 'Code is required.']);
            }
        }

        try {
            return $this->auditedTransaction->run(function () use ($actor, $company, $branch, $type, $attributes, $code, $name, $remark): OwnerCatalogueItem {
                return $this->access->withTenant($actor, $company, $branch, function () use ($company, $type, $attributes, $code, $name, $remark): OwnerCatalogueItem {
                    $this->assertUniqueName($company, $type, $name);
                    if ($code !== null) {
                        $this->assertUniqueCode($company, $type, $code);
                    }

                    $item = OwnerCatalogueItem::query()->create([
                        'id' => (string) Str::uuid(),
                        'owner_user_id' => $company->owner_user_id,
                        'catalogue_type' => $type->value,
                        'system_key' => $this->systemKeyForNewExpenseCategory($company, $type, $name),
                        'code' => $code,
                        'name' => $name,
                        'hsn_code' => $type === OwnerCatalogueType::GoodsType
                            ? HsnCode::normalize($attributes['hsn_code'] ?? null)
                            : null,
                        'attributes' => $attributes['attributes'] ?? null,
                        'is_active' => $attributes['is_active'] ?? true,
                        'sort_order' => $attributes['sort_order'] ?? 0,
                    ]);

                    $this->audit->write(
                        AuditAction::Created,
                        OwnerCatalogueItem::class,
                        $item->id,
                        remark: $remark,
                        before: null,
                        after: $item->toArray(),
                    );

                    return $item;
                });
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                $type->usesCode() ? 'code' : 'name' => $type->usesCode()
                    ? 'Catalogue code already exists for this owner and type.'
                    : 'Catalogue name already exists for this owner and type.',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(
        User $actor,
        OwnerCatalogueItem $item,
        Company $company,
        array $attributes,
        string $remark,
    ): OwnerCatalogueItem {
        $this->assertItemBelongsToCompanyOwner($company, $item);
        $branch = $this->access->resolveActorBranch($actor, $company);
        $this->access->assertCanEdit($actor, $company, $branch);

        try {
            return $this->auditedTransaction->run(function () use ($actor, $company, $branch, $item, $attributes, $remark): OwnerCatalogueItem {
                return $this->access->withTenant($actor, $company, $branch, function () use ($company, $item, $attributes, $remark): OwnerCatalogueItem {
                    $before = $item->toArray();
                    unset($attributes['system_key']);
                    $this->bindProtectedSystemKey($item);
                    $protected = $this->protectedExpenseCategory($item);

                    if (array_key_exists('name', $attributes)) {
                        $name = trim((string) $attributes['name']);
                        if ($name === '') {
                            throw ValidationException::withMessages(['name' => 'Name is required.']);
                        }
                        if ($protected !== null && $name !== $protected->displayName()) {
                            throw ValidationException::withMessages([
                                'name' => "The {$protected->displayName()} expense category cannot be renamed.",
                            ]);
                        }
                        $type = OwnerCatalogueType::from($item->catalogue_type);
                        $this->assertUniqueName($company, $type, $name, $item);
                        $item->name = $name;
                    }

                    $item->fill(collect($attributes)->only(['attributes', 'is_active', 'sort_order'])->all());
                    if ($item->catalogue_type === OwnerCatalogueType::GoodsType->value
                        && array_key_exists('hsn_code', $attributes)) {
                        $item->hsn_code = HsnCode::normalize($attributes['hsn_code']);
                    }
                    $item->save();

                    $this->audit->write(
                        AuditAction::Updated,
                        OwnerCatalogueItem::class,
                        $item->id,
                        remark: $remark,
                        before: $before,
                        after: $item->fresh()?->toArray(),
                    );

                    return $item->fresh() ?? $item;
                });
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'name' => 'Catalogue name already exists for this owner and type.',
            ]);
        }
    }

    public function softDelete(User $actor, OwnerCatalogueItem $item, Company $company, string $remark): void
    {
        $this->assertItemBelongsToCompanyOwner($company, $item);
        $branch = $this->access->resolveActorBranch($actor, $company);
        $this->access->assertCanDelete($actor, $company, $branch);

        $protected = $this->protectedExpenseCategory($item);
        if ($protected !== null) {
            throw ValidationException::withMessages([
                'catalogue' => "The {$protected->displayName()} expense category cannot be deleted.",
            ]);
        }

        $this->auditedTransaction->run(function () use ($actor, $company, $branch, $item, $remark): void {
            $this->access->withTenant($actor, $company, $branch, function () use ($item, $remark): void {
                $before = $item->toArray();
                $item->delete();

                $this->audit->write(
                    AuditAction::Deleted,
                    OwnerCatalogueItem::class,
                    $item->id,
                    remark: $remark,
                    before: $before,
                    after: null,
                );
            });
        });
    }

    private function protectedExpenseCategory(OwnerCatalogueItem $item): ?ProtectedExpenseCategory
    {
        if ($item->catalogue_type !== OwnerCatalogueType::ExpenseCategory->value) {
            return null;
        }

        $stored = ProtectedExpenseCategory::tryFrom((string) $item->system_key);
        if ($stored !== null) {
            return $stored;
        }

        return ProtectedExpenseCategory::fromDisplayName((string) $item->name);
    }

    private function bindProtectedSystemKey(OwnerCatalogueItem $item): void
    {
        $protected = $this->protectedExpenseCategory($item);
        if ($protected === null || $item->system_key === $protected->value) {
            return;
        }

        $heldByOther = OwnerCatalogueItem::query()
            ->where('owner_user_id', $item->owner_user_id)
            ->where('catalogue_type', OwnerCatalogueType::ExpenseCategory->value)
            ->where('system_key', $protected->value)
            ->whereKeyNot($item->id)
            ->exists();

        if ($heldByOther) {
            return;
        }

        $item->system_key = $protected->value;
    }

    private function systemKeyForNewExpenseCategory(Company $company, OwnerCatalogueType $type, string $name): ?string
    {
        if ($type !== OwnerCatalogueType::ExpenseCategory) {
            return null;
        }

        $protected = ProtectedExpenseCategory::fromDisplayName($name);
        if ($protected === null) {
            return null;
        }

        $held = OwnerCatalogueItem::query()
            ->where('owner_user_id', $company->owner_user_id)
            ->where('catalogue_type', $type->value)
            ->where('system_key', $protected->value)
            ->lockForUpdate()
            ->exists();

        return $held ? null : $protected->value;
    }

    /**
     * @return LengthAwarePaginator<int, OwnerCatalogueItem>
     */
    public function search(
        User $actor,
        Company $company,
        Branch $branch,
        OwnerCatalogueType $type,
        ?string $query = null,
        int $perPage = 15,
    ): LengthAwarePaginator {
        $this->access->assertCanView($actor, $company, $branch);

        $builder = OwnerCatalogueItem::query()
            ->where('owner_user_id', $company->owner_user_id)
            ->where('catalogue_type', $type->value)
            ->orderBy('sort_order')
            ->orderBy('name');

        if ($query !== null && trim($query) !== '') {
            $searchColumns = $type->usesCode() ? ['name', 'code'] : ['name'];
            CaseInsensitiveLike::whereAnyContains($builder, $searchColumns, $query);
        }

        return $builder->paginate($perPage);
    }

    /**
     * Centrally seeded payment modes (Rules §5) — read-only for customers.
     *
     * @return Collection<int, PaymentMode>
     */
    public function listPaymentModes(User $actor, Company $company, Branch $branch, bool $activeOnly = true): Collection
    {
        $this->access->assertCanView($actor, $company, $branch);

        $builder = PaymentMode::query()->orderBy('sort_order');
        if ($activeOnly) {
            $builder->where('is_active', true);
        }

        return $builder->get();
    }

    private function assertItemBelongsToCompanyOwner(Company $company, OwnerCatalogueItem $item): void
    {
        if ((int) $item->owner_user_id !== (int) $company->owner_user_id) {
            throw new MasterDomainException('Catalogue item does not belong to this company owner.');
        }
    }

    private function assertUniqueName(
        Company $company,
        OwnerCatalogueType $type,
        string $name,
        ?OwnerCatalogueItem $ignore = null,
    ): void {
        if ($type->usesCode()) {
            return;
        }

        $exists = OwnerCatalogueItem::query()
            ->where('owner_user_id', $company->owner_user_id)
            ->where('catalogue_type', $type->value)
            ->when($ignore !== null, fn ($q) => $q->whereKeyNot($ignore->id))
            ->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->lockForUpdate()
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages(['name' => 'Catalogue name already exists for this owner and type.']);
        }
    }

    private function assertUniqueCode(Company $company, OwnerCatalogueType $type, string $code): void
    {
        if (OwnerCatalogueItem::query()
            ->where('owner_user_id', $company->owner_user_id)
            ->where('catalogue_type', $type->value)
            ->where('code', $code)
            ->lockForUpdate()
            ->exists()) {
            throw ValidationException::withMessages(['code' => 'Catalogue code already exists for this owner and type.']);
        }
    }
}
