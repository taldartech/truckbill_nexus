<?php

namespace App\Domains\Master\Support;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Master\Exceptions\MasterDomainException;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Models\BankCashAccount;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Party;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;

/**
 * Shared company/branch permission gates for Phase 3 master services.
 * Mirrors PartyService authorization semantics.
 *
 * Owner-scoped masters are shared across an Owner's companies — they are not
 * Owner-exclusive to create/edit/delete. Ordinary management uses PLATFORM_* RBAC.
 */
final class MasterAccess
{
    public function __construct(
        private readonly CompanyAccessService $access = new CompanyAccessService,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
    ) {}

    public function assertCanView(User $actor, Company $company, Branch $branch): void
    {
        $this->assertCompanyBranchAccess($actor, $company, $branch);

        if ($this->access->isCompanyOwner($actor, $company)) {
            return;
        }

        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::PLATFORM_VIEW, $company, $branch)) {
            throw new MasterDomainException('Not authorized to view master data.');
        }
    }

    public function assertCanCreate(User $actor, Company $company, ?Branch $branch): void
    {
        $this->assertBranchOrCompanyPermission(
            $actor,
            $company,
            $branch,
            [PermissionCodes::PLATFORM_CREATE],
            'Not authorized to create master data.',
        );
    }

    /**
     * @deprecated Prefer assertCanCreate / assertCanEdit for separate create vs edit gates.
     */
    public function assertCanMutate(User $actor, Company $company, ?Branch $branch): void
    {
        $this->assertBranchOrCompanyPermission(
            $actor,
            $company,
            $branch,
            [PermissionCodes::PLATFORM_CREATE, PermissionCodes::PLATFORM_EDIT],
            'Not authorized to manage master data.',
        );
    }

    public function assertCanEdit(User $actor, Company $company, ?Branch $branch): void
    {
        $this->assertBranchOrCompanyPermission(
            $actor,
            $company,
            $branch,
            [PermissionCodes::PLATFORM_EDIT],
            'Not authorized to edit master data.',
        );
    }

    public function assertCanDelete(User $actor, Company $company, ?Branch $branch): void
    {
        $this->assertBranchOrCompanyPermission(
            $actor,
            $company,
            $branch,
            [PermissionCodes::PLATFORM_DELETE],
            'Not authorized to delete master data.',
        );
    }

    /**
     * Reserved for true Owner-exclusive administration (company ownership transfer,
     * subscription ownership, etc.). Do not use for ordinary owner-scoped master CRUD.
     */
    public function assertOwnsCompany(User $actor, Company $company): void
    {
        if (! $company->isOwnedBy($actor) || ! $company->isActive()) {
            throw new MasterDomainException('Only the company owner may perform this owner-exclusive action.');
        }
    }

    public function resolveActorBranch(User $actor, Company $company): Branch
    {
        if ($this->access->isCompanyOwner($actor, $company)) {
            $branch = $company->branches()->whereNull('deactivated_at')->orderBy('name')->first();
        } else {
            $branch = $company->branches()->whereNull('deactivated_at')->get()
                ->first(fn (Branch $b) => $this->access->canAccessBranch($actor, $company, $b));
        }

        if ($branch === null) {
            throw new MasterDomainException('No accessible branch for actor.');
        }

        return $branch;
    }

    public function assertCompanyBranchAccess(User $actor, Company $company, Branch $branch): void
    {
        if ($branch->company_id !== $company->id) {
            throw new MasterDomainException('Branch does not belong to company.');
        }

        if (! $company->isActive()) {
            throw new MasterDomainException('Company is not active.');
        }

        if (! $this->access->isCompanyOwner($actor, $company)
            && $this->access->activeMembership($actor, $company) === null) {
            throw new MasterDomainException('Company access denied.');
        }

        if (! $this->access->canAccessBranch($actor, $company, $branch)) {
            throw new MasterDomainException('Branch access denied.');
        }
    }

    /**
     * Index filters are not authorization — every direct record access must
     * prove the master is visible in the active Branch (Shared null or matching).
     *
     * @param  class-string<Party|Vehicle|BankCashAccount>  $modelClass
     */
    public function assertRecordVisibleInBranch(
        Company $company,
        Branch $branch,
        string $modelClass,
        string $recordId,
    ): void {
        if ($branch->company_id !== $company->id) {
            throw new MasterDomainException('Branch does not belong to company.');
        }

        $visible = $modelClass::query()
            ->visibleInBranch($company->id, $branch->id)
            ->whereKey($recordId)
            ->exists();

        if (! $visible) {
            throw new MasterDomainException('Record is not visible in this branch.');
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function withTenant(User $actor, Company $company, ?Branch $branch, callable $callback): mixed
    {
        $previous = TenantContextHolder::get();
        TenantContextHolder::set(new TenantContext(
            companyId: $company->id,
            branchId: $branch?->id,
            ownerId: (string) $company->owner_user_id,
            isInternal: $actor->isInternal(),
            isOwnerScope: $this->access->isCompanyOwner($actor, $company),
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
     * @param  list<string>  $allowedCodes
     */
    private function assertBranchOrCompanyPermission(
        User $actor,
        Company $company,
        ?Branch $branch,
        array $allowedCodes,
        string $errorMessage,
    ): void {
        if ($branch === null) {
            if ($this->access->isCompanyOwner($actor, $company) && $company->isActive()) {
                return;
            }

            $membership = $this->access->activeMembership($actor, $company);
            if ($membership === null || ! $company->isActive()) {
                throw new MasterDomainException($errorMessage);
            }

            $anyBranch = $company->branches()->whereNull('deactivated_at')->get()
                ->first(fn (Branch $b): bool => $this->actorHasAnyPermission($actor, $company, $b, $allowedCodes));

            if ($anyBranch === null) {
                throw new MasterDomainException($errorMessage);
            }

            return;
        }

        $this->assertCompanyBranchAccess($actor, $company, $branch);

        if ($this->access->isCompanyOwner($actor, $company)) {
            return;
        }

        if (! $this->actorHasAnyPermission($actor, $company, $branch, $allowedCodes)) {
            throw new MasterDomainException($errorMessage);
        }
    }

    /**
     * @param  list<string>  $codes
     */
    private function actorHasAnyPermission(User $actor, Company $company, Branch $branch, array $codes): bool
    {
        foreach ($codes as $code) {
            if ($this->authorizer->allowsCustomer($actor, $code, $company, $branch)) {
                return true;
            }
        }

        return false;
    }
}
