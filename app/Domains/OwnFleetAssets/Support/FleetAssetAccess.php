<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Support;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Battery;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FleetStore;
use App\Models\JobCard;
use App\Models\Tyre;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Models\VehicleMaintenanceRecord;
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
     * Store must be accessible AND the actor must hold the given permission in the store's branch
     * (or the active panel branch for company-shared stores).
     */
    public function assertStorePermission(
        User $actor,
        Company $company,
        Branch $panelBranch,
        FleetStore $store,
        string $permissionCode,
    ): void {
        $this->assertStoreAccessible($actor, $company, $panelBranch, $store);

        if ($this->access->isCompanyOwner($actor, $company)) {
            return;
        }

        $permissionBranch = $panelBranch;
        if ($store->branch_id !== null) {
            $storeBranch = Branch::query()->where('company_id', $company->id)->find($store->branch_id);
            if ($storeBranch !== null) {
                $permissionBranch = $storeBranch;
            }
        }

        if (! $this->authorizer->allowsCustomer($actor, $permissionCode, $company, $permissionBranch)) {
            throw new AuthorizationException("Missing required permission [{$permissionCode}] for store branch.");
        }
    }

    public function assertVehicleAccessible(User $actor, Company $company, Branch $panelBranch, Vehicle $vehicle): void
    {
        if ($vehicle->company_id !== $company->id) {
            throw new AuthorizationException('Vehicle does not belong to this company.');
        }

        if ($this->access->isCompanyOwner($actor, $company)) {
            return;
        }

        if (! Vehicle::query()
            ->visibleInBranch($company->id, $panelBranch->id)
            ->whereKey($vehicle->id)
            ->exists()) {
            throw new AuthorizationException('Vehicle is not accessible in this branch context.');
        }
    }

    /**
     * Branch-scoped fleet operational resource (Job Card, Maintenance, Document, Workshop, etc.).
     * Company-shared resources (null branch_id) remain visible to entitled company members.
     */
    public function assertBranchResourceAccessible(
        User $actor,
        Company $company,
        Branch $panelBranch,
        ?string $resourceBranchId,
        string $message = 'Resource belongs to an unauthorized branch.',
    ): void {
        if ($this->access->isCompanyOwner($actor, $company)) {
            return;
        }

        if ($resourceBranchId === null || $resourceBranchId === $panelBranch->id) {
            return;
        }

        $accessible = $this->accessibleBranchIds($actor, $company) ?? [];
        if (! in_array($resourceBranchId, $accessible, true)) {
            throw new AuthorizationException($message);
        }
    }

    public function assertTyreAccessible(User $actor, Company $company, Branch $branch, Tyre $tyre): void
    {
        if ($tyre->company_id !== $company->id) {
            throw new AuthorizationException('Tyre does not belong to this company.');
        }

        if ($this->access->isCompanyOwner($actor, $company)) {
            return;
        }

        if ($tyre->branch_id !== null) {
            $this->assertBranchResourceAccessible($actor, $company, $branch, $tyre->branch_id, 'Tyre belongs to an unauthorized branch.');
        }

        if ($tyre->store_id !== null) {
            $store = FleetStore::query()->where('company_id', $company->id)->find($tyre->store_id);
            if ($store !== null) {
                $this->assertStoreAccessible($actor, $company, $branch, $store);
            }
        }

        if ($tyre->current_vehicle_id !== null) {
            $vehicle = Vehicle::query()->where('company_id', $company->id)->find($tyre->current_vehicle_id);
            if ($vehicle !== null) {
                $this->assertVehicleAccessible($actor, $company, $branch, $vehicle);
            }
        }
    }

    public function assertBatteryAccessible(User $actor, Company $company, Branch $branch, Battery $battery): void
    {
        if ($battery->company_id !== $company->id) {
            throw new AuthorizationException('Battery does not belong to this company.');
        }

        if ($this->access->isCompanyOwner($actor, $company)) {
            return;
        }

        if ($battery->branch_id !== null) {
            $this->assertBranchResourceAccessible($actor, $company, $branch, $battery->branch_id, 'Battery belongs to an unauthorized branch.');
        }

        if ($battery->store_id !== null) {
            $store = FleetStore::query()->where('company_id', $company->id)->find($battery->store_id);
            if ($store !== null) {
                $this->assertStoreAccessible($actor, $company, $branch, $store);
            }
        }

        if ($battery->current_vehicle_id !== null) {
            $vehicle = Vehicle::query()->where('company_id', $company->id)->find($battery->current_vehicle_id);
            if ($vehicle !== null) {
                $this->assertVehicleAccessible($actor, $company, $branch, $vehicle);
            }
        }
    }

    public function assertJobCardAccessible(User $actor, Company $company, Branch $branch, JobCard $jobCard): void
    {
        if ($jobCard->company_id !== $company->id) {
            throw new AuthorizationException('Job Card does not belong to this company.');
        }

        $this->assertBranchResourceAccessible(
            $actor,
            $company,
            $branch,
            $jobCard->branch_id,
            'Job Card belongs to an unauthorized branch.',
        );
    }

    public function assertMaintenanceAccessible(
        User $actor,
        Company $company,
        Branch $branch,
        VehicleMaintenanceRecord $record,
    ): void {
        if ($record->company_id !== $company->id) {
            throw new AuthorizationException('Maintenance record does not belong to this company.');
        }

        $this->assertBranchResourceAccessible(
            $actor,
            $company,
            $branch,
            $record->branch_id,
            'Maintenance record belongs to an unauthorized branch.',
        );
    }

    public function assertDocumentAccessible(User $actor, Company $company, Branch $branch, VehicleDocument $document): void
    {
        if ($document->company_id !== $company->id) {
            throw new AuthorizationException('Vehicle document does not belong to this company.');
        }

        $this->assertBranchResourceAccessible(
            $actor,
            $company,
            $branch,
            $document->branch_id,
            'Vehicle document belongs to an unauthorized branch.',
        );
    }

    /**
     * Whether the actor may see monetary fleet figures (No-Freight View / expense permission).
     */
    public function canViewFinancialFigures(User $actor, Company $company, Branch $branch): bool
    {
        if ($this->access->isCompanyOwner($actor, $company)) {
            return true;
        }

        return $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_EXPENSE_VIEW, $company, $branch);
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
