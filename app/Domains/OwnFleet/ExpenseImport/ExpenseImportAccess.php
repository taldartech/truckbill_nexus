<?php

declare(strict_types=1);

namespace App\Domains\OwnFleet\ExpenseImport;

use App\Domains\OwnFleet\ExpenseImport\Exceptions\ExpenseImportAuthorizationException;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;

final class ExpenseImportAccess
{
    public function __construct(
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly CompanyCapabilityResolver $capabilities = new CompanyCapabilityResolver,
    ) {}

    public function assertCanView(User $actor, Company $company, Branch $branch): void
    {
        if (! $this->capabilities->allowsRead($company, CompanyCapabilities::OWNFLEET_TRIP_EXPENSES)
            || ! $this->authorizer->allowsCustomer($actor, PermissionCodes::TRIP_VIEW, $company, $branch)) {
            throw new ExpenseImportAuthorizationException('Not authorized to view bulk expense upload.');
        }
    }

    public function assertCanImport(User $actor, Company $company, Branch $branch): void
    {
        if (! $this->canImport($actor, $company, $branch)) {
            throw new ExpenseImportAuthorizationException('Not authorized to import trip expenses.');
        }
    }

    public function canImport(User $actor, Company $company, Branch $branch): bool
    {
        return $this->capabilities->allowsMutate($company, CompanyCapabilities::OWNFLEET_TRIP_EXPENSES)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::TRIP_EDIT, $company, $branch);
    }
}
