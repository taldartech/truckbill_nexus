<?php

namespace App\Domains\Document;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Document\Exceptions\DocumentDomainException;
use App\Domains\Master\Exceptions\MasterDomainException;
use App\Domains\Master\Support\MasterAccess;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;

/**
 * Parent-type authorization for document attachments.
 *
 * Master parents continue to use PLATFORM_* via MasterAccess.
 * Operational parents (LR / Trip / Broker Delivery) require their own
 * permission codes — Party Master edit must not imply Trip/POD mutate.
 */
final class DocumentParentAccess
{
    public function __construct(
        private readonly MasterAccess $masters = new MasterAccess,
        private readonly CompanyAccessService $companyAccess = new CompanyAccessService,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly ?CompanyCapabilityResolver $capabilities = null,
    ) {}

    public function assertCanView(User $actor, Company $company, Branch $branch, string $parentType): void
    {
        $this->assertParentCapability($company, $parentType, forMutation: false);

        if (DocumentParentTypes::isMasterParent($parentType)) {
            $this->masters->assertCanView($actor, $company, $branch);

            return;
        }

        $this->assertOperationalMembership($actor, $company, $branch);
        $code = $this->viewCode($parentType);
        if (! $this->authorizer->allowsCustomer($actor, $code, $company, $branch)) {
            throw new DocumentDomainException('Not authorized to view documents for this parent.');
        }
    }

    public function assertCanMutate(User $actor, Company $company, ?Branch $branch, string $parentType): void
    {
        $this->assertParentCapability($company, $parentType, forMutation: true);

        if (DocumentParentTypes::isMasterParent($parentType)) {
            $this->masters->assertCanMutate($actor, $company, $branch);

            return;
        }

        if ($branch === null) {
            throw new DocumentDomainException('Branch context is required for operational documents.');
        }

        $this->assertOperationalMembership($actor, $company, $branch);
        $code = $this->mutateCode($parentType);
        if (! $this->authorizer->allowsCustomer($actor, $code, $company, $branch)) {
            throw new DocumentDomainException('Not authorized to modify documents for this parent.');
        }
    }

    public function assertCanEdit(User $actor, Company $company, ?Branch $branch, string $parentType): void
    {
        if (DocumentParentTypes::isMasterParent($parentType)) {
            $this->masters->assertCanEdit($actor, $company, $branch);

            return;
        }

        $this->assertCanMutate($actor, $company, $branch, $parentType);
    }

    public function assertCanDelete(User $actor, Company $company, ?Branch $branch, string $parentType): void
    {
        if (DocumentParentTypes::isMasterParent($parentType)) {
            $this->masters->assertCanDelete($actor, $company, $branch);

            return;
        }

        $this->assertCanMutate($actor, $company, $branch, $parentType);
    }

    /**
     * @return array{can_view: bool, can_create: bool, can_edit: bool, can_delete: bool}
     */
    public function permissionFlags(User $actor, Company $company, Branch $branch, string $parentType): array
    {
        try {
            $this->assertCanView($actor, $company, $branch, $parentType);
            $canView = true;
        } catch (DocumentDomainException|MasterDomainException) {
            $canView = false;
        }

        if (DocumentParentTypes::isRetired($parentType)) {
            return [
                'can_view' => $canView,
                'can_create' => false,
                'can_edit' => false,
                'can_delete' => false,
            ];
        }

        try {
            $this->assertCanMutate($actor, $company, $branch, $parentType);
            $canMutate = true;
        } catch (DocumentDomainException|MasterDomainException) {
            $canMutate = false;
        }

        try {
            $this->assertCanDelete($actor, $company, $branch, $parentType);
            $canDelete = true;
        } catch (DocumentDomainException|MasterDomainException) {
            $canDelete = false;
        }

        return [
            'can_view' => $canView,
            'can_create' => $canMutate,
            'can_edit' => $canMutate,
            'can_delete' => $canDelete,
        ];
    }

    private function assertOperationalMembership(User $actor, Company $company, Branch $branch): void
    {
        if (! $actor->isActive() || ! $company->isActive()) {
            throw new DocumentDomainException('Not authorized for document access.');
        }

        if ($this->companyAccess->activeMembership($actor, $company) === null) {
            throw new DocumentDomainException('Not authorized for document access.');
        }

        if (! $this->companyAccess->canAccessBranch($actor, $company, $branch)) {
            throw new DocumentDomainException('Not authorized for this branch.');
        }
    }

    private function viewCode(string $parentType): string
    {
        return match ($parentType) {
            DocumentParentTypes::LORRY_RECEIPT => PermissionCodes::LR_VIEW,
            DocumentParentTypes::TRIP => PermissionCodes::TRIP_VIEW,
            DocumentParentTypes::BROKER_DELIVERY => PermissionCodes::BROKER_DELIVERY_VIEW,
            DocumentParentTypes::VEHICLE_DOCUMENT => PermissionCodes::FLEET_DOCUMENT_VIEW,
            DocumentParentTypes::INVENTORY_PURCHASE => PermissionCodes::FLEET_INVENTORY_VIEW,
            DocumentParentTypes::TYRE_ASSET => PermissionCodes::FLEET_TYRE_VIEW,
            DocumentParentTypes::BATTERY_ASSET => PermissionCodes::FLEET_BATTERY_VIEW,
            DocumentParentTypes::VEHICLE_MAINTENANCE => PermissionCodes::FLEET_MAINTENANCE_VIEW,
            DocumentParentTypes::JOB_CARD => PermissionCodes::FLEET_MAINTENANCE_VIEW,
            default => throw new DocumentDomainException('Unsupported document parent type.'),
        };
    }

    private function mutateCode(string $parentType): string
    {
        return match ($parentType) {
            DocumentParentTypes::LORRY_RECEIPT => PermissionCodes::LR_EDIT,
            DocumentParentTypes::TRIP => PermissionCodes::TRIP_EDIT,
            DocumentParentTypes::BROKER_DELIVERY => PermissionCodes::BROKER_DELIVERY_MANAGE,
            DocumentParentTypes::VEHICLE_DOCUMENT => PermissionCodes::FLEET_DOCUMENT_MANAGE,
            DocumentParentTypes::INVENTORY_PURCHASE => PermissionCodes::FLEET_INVENTORY_PURCHASE,
            DocumentParentTypes::TYRE_ASSET => PermissionCodes::FLEET_TYRE_MANAGE,
            DocumentParentTypes::BATTERY_ASSET => PermissionCodes::FLEET_BATTERY_MANAGE,
            DocumentParentTypes::VEHICLE_MAINTENANCE => PermissionCodes::FLEET_MAINTENANCE_SCHEDULE,
            DocumentParentTypes::JOB_CARD => PermissionCodes::FLEET_JOB_CARD_MANAGE,
            default => throw new DocumentDomainException('Unsupported document parent type.'),
        };
    }

    private function assertParentCapability(Company $company, string $parentType, bool $forMutation): void
    {
        $resolver = $this->capabilities ?? app(CompanyCapabilityResolver::class);

        if ($parentType === DocumentParentTypes::LORRY_RECEIPT) {
            $lrCapabilities = [CompanyCapabilities::LR_UNIFIED, CompanyCapabilities::PARTLOAD_LR];
            foreach ($lrCapabilities as $cap) {
                $allowed = $forMutation
                    ? $resolver->allowsMutate($company, $cap)
                    : $resolver->allowsRead($company, $cap);
                if ($allowed) {
                    return;
                }
            }

            throw new DocumentDomainException($resolver->denyMessage($company, CompanyCapabilities::LR_UNIFIED));
        }

        $capability = match ($parentType) {
            DocumentParentTypes::PARTY => CompanyCapabilities::MASTERS_PARTIES,
            DocumentParentTypes::VEHICLE => CompanyCapabilities::MASTERS_VEHICLES,
            DocumentParentTypes::BANK_CASH_ACCOUNT => CompanyCapabilities::MASTERS_BANK_CASH,
            DocumentParentTypes::STATION => CompanyCapabilities::MASTERS_STATIONS,
            DocumentParentTypes::TRIP => CompanyCapabilities::OWNFLEET_TRIPS,
            DocumentParentTypes::BROKER_DELIVERY => CompanyCapabilities::BROKER_DELIVERIES,
            DocumentParentTypes::COMPANY_RECORD => CompanyCapabilities::DOCUMENTS,
            DocumentParentTypes::VEHICLE_DOCUMENT => CompanyCapabilities::OWNFLEET_VEHICLE_DOCUMENTS,
            DocumentParentTypes::INVENTORY_PURCHASE => CompanyCapabilities::OWNFLEET_INVENTORY,
            DocumentParentTypes::TYRE_ASSET => CompanyCapabilities::OWNFLEET_TYRES,
            DocumentParentTypes::BATTERY_ASSET => CompanyCapabilities::OWNFLEET_BATTERIES,
            DocumentParentTypes::VEHICLE_MAINTENANCE => CompanyCapabilities::OWNFLEET_MAINTENANCE,
            DocumentParentTypes::JOB_CARD => CompanyCapabilities::OWNFLEET_WORKSHOP_JOB_CARDS,
            default => throw new DocumentDomainException('Unsupported document parent type.'),
        };

        $allowed = $forMutation
            ? $resolver->allowsMutate($company, $capability)
            : $resolver->allowsRead($company, $capability);

        if (! $allowed) {
            throw new DocumentDomainException($resolver->denyMessage($company, $capability));
        }
    }
}
