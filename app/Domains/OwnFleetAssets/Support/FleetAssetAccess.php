<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Support;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FleetStore;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

final class FleetAssetAccess
{
    public function __construct(
        private readonly CompanyAccessService $access = new CompanyAccessService,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly CompanyCapabilityResolver $capabilities = new CompanyCapabilityResolver,
    ) {}

    public function resolveContext(User $actor, Company $company, ?Branch $branch = null): Branch
    {
        $resolved = $branch ?? $this->firstAccessibleBranch($actor, $company);
        if ($resolved->company_id !== $company->id) {
            throw new AuthorizationException('Branch does not belong to company.');
        }

        if (! $company->isActive()) {
            throw new AuthorizationException('Company is not active.');
        }

        if (! $this->access->isCompanyOwner($actor, $company)
            && $this->access->activeMembership($actor, $company) === null) {
            throw new AuthorizationException('Company access denied.');
        }

        if (! $this->access->canAccessBranch($actor, $company, $resolved)) {
            throw new AuthorizationException('Branch access denied.');
        }

        return $resolved;
    }

    public function assertCapabilityAndPermission(
        User $actor,
        Company $company,
        ?Branch $branch,
        string $permissionCode,
        ?string $capabilityFlag = null,
        bool $requireMutation = false,
    ): Branch {
        $resolvedBranch = $this->resolveContext($actor, $company, $branch);

        $ownFleetAllowed = $requireMutation
            ? $this->capabilities->allowsMutate($company, CompanyCapabilities::OWNFLEET_LR)
            : $this->capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_LR);

        if (! $ownFleetAllowed) {
            throw new AuthorizationException('OwnFleet capability is not active for this company.');
        }

        if ($capabilityFlag !== null) {
            $capKey = $this->resolveCapabilityKey($capabilityFlag);
            $capAllowed = $requireMutation
                ? $this->capabilities->allowsMutate($company, $capKey)
                : $this->capabilities->allowsRead($company, $capKey);

            if (! $capAllowed) {
                throw new AuthorizationException('Required OwnFleet Asset capability is not active for this subscription.');
            }
        }

        if (! $this->access->isCompanyOwner($actor, $company)
            && ! $this->authorizer->allowsCustomer($actor, $permissionCode, $company, $resolvedBranch)) {
            throw new AuthorizationException("Missing required permission [{$permissionCode}].");
        }

        return $resolvedBranch;
    }

    public function hasPermission(User $actor, Company $company, Branch $branch, string $permissionCode): bool
    {
        if ($this->access->isCompanyOwner($actor, $company)) {
            return true;
        }

        return $this->authorizer->allowsCustomer($actor, $permissionCode, $company, $branch);
    }

    public function assertStoreAccessible(User $actor, Company $company, ?Branch $branch, FleetStore $store): void
    {
        if ($store->company_id !== $company->id) {
            throw new AuthorizationException('Store does not belong to this company.');
        }

        if ($store->branch_id === null) {
            return;
        }

        if (! $this->access->isCompanyOwner($actor, $company)) {
            $storeBranch = Branch::query()->where('company_id', $company->id)->find($store->branch_id);
            if ($storeBranch === null || ! $this->access->canAccessBranch($actor, $company, $storeBranch)) {
                throw new AuthorizationException('Store belongs to an unauthorized branch.');
            }
        }
    }

    /**
     * @return list<string>|null null means unrestricted across all branches in company
     */
    public function accessibleBranchIds(User $actor, Company $company): ?array
    {
        if ($this->access->isCompanyOwner($actor, $company)) {
            return null;
        }

        $membership = $this->access->activeMembership($actor, $company);
        if ($membership === null) {
            return [];
        }

        /** @var list<string> $ids */
        $ids = $company->branches()
            ->whereNull('deactivated_at')
            ->get()
            ->filter(fn (Branch $b): bool => $this->access->canAccessBranch($actor, $company, $b))
            ->map(static fn (Branch $b): string => $b->id)
            ->values()
            ->all();

        return $ids;
    }

    private function firstAccessibleBranch(User $actor, Company $company): Branch
    {
        if ($this->access->isCompanyOwner($actor, $company)) {
            $b = $company->branches()->whereNull('deactivated_at')->orderBy('name')->first();
            if ($b !== null) {
                return $b;
            }
        } else {
            $b = $company->branches()->whereNull('deactivated_at')->get()
                ->first(fn (Branch $branch): bool => $this->access->canAccessBranch($actor, $company, $branch));
            if ($b !== null) {
                return $b;
            }
        }

        throw new AuthorizationException('No accessible branch found for user in this company.');
    }

    private function resolveCapabilityKey(string $flag): string
    {
        return match ($flag) {
            'vehicle_documents' => CompanyCapabilities::OWNFLEET_VEHICLE_DOCUMENTS,
            'tyre_management' => CompanyCapabilities::OWNFLEET_TYRES,
            'battery_management' => CompanyCapabilities::OWNFLEET_BATTERIES,
            'maintenance_management' => CompanyCapabilities::OWNFLEET_MAINTENANCE,
            'workshop_job_cards' => CompanyCapabilities::OWNFLEET_WORKSHOP_JOB_CARDS,
            'spare_parts_inventory' => CompanyCapabilities::OWNFLEET_INVENTORY,
            'accounting' => CompanyCapabilities::ACCOUNTING,
            default => $flag,
        };
    }
}
