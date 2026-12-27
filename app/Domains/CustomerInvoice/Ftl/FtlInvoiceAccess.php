<?php

declare(strict_types=1);

namespace App\Domains\CustomerInvoice\Ftl;

use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\CustomerInvoice\Ftl\Exceptions\FtlInvoiceAuthorizationException;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;

/**
 * Per-workflow authority over unified FTL invoices.
 *
 * Broker Bilties require the Broker Invoice add-on and Broker invoice permissions.
 * OwnFleet Bilties require OwnFleet invoicing entitlement and OwnFleet invoice permissions.
 * Shared invoice screens must not gate OwnFleet work behind the Broker Invoice add-on.
 */
final class FtlInvoiceAccess
{
    private const CREATE = [
        LrWorkflowContext::Broker->value => [CompanyCapabilities::BROKER_INVOICES, PermissionCodes::BROKER_INVOICE_CREATE],
        LrWorkflowContext::OwnFleet->value => [CompanyCapabilities::OWNFLEET_INVOICES, PermissionCodes::INVOICE_CREATE],
        LrWorkflowContext::Partload->value => [CompanyCapabilities::PARTLOAD_INVOICES, PermissionCodes::INVOICE_CREATE],
    ];

    private const EDIT = [
        LrWorkflowContext::Broker->value => [CompanyCapabilities::BROKER_INVOICES, PermissionCodes::BROKER_INVOICE_EDIT],
        LrWorkflowContext::OwnFleet->value => [CompanyCapabilities::OWNFLEET_INVOICES, PermissionCodes::INVOICE_EDIT],
        LrWorkflowContext::Partload->value => [CompanyCapabilities::PARTLOAD_INVOICES, PermissionCodes::INVOICE_EDIT],
    ];

    private const VIEW = [
        LrWorkflowContext::Broker->value => [CompanyCapabilities::BROKER_INVOICES, PermissionCodes::BROKER_INVOICE_VIEW],
        LrWorkflowContext::OwnFleet->value => [CompanyCapabilities::OWNFLEET_INVOICES, PermissionCodes::INVOICE_VIEW],
        LrWorkflowContext::Partload->value => [CompanyCapabilities::PARTLOAD_INVOICES, PermissionCodes::INVOICE_VIEW],
    ];

    private const PAY = [
        LrWorkflowContext::Broker->value => [CompanyCapabilities::BROKER_INVOICES, PermissionCodes::BROKER_INVOICE_CREATE],
        LrWorkflowContext::OwnFleet->value => [CompanyCapabilities::OWNFLEET_INVOICES, PermissionCodes::PAYMENT_CREATE],
        LrWorkflowContext::Partload->value => [CompanyCapabilities::PARTLOAD_INVOICES, PermissionCodes::PAYMENT_CREATE],
    ];

    private const CANCEL = [
        LrWorkflowContext::Broker->value => [CompanyCapabilities::BROKER_INVOICES, PermissionCodes::BROKER_INVOICE_CANCEL],
        LrWorkflowContext::OwnFleet->value => [CompanyCapabilities::OWNFLEET_INVOICES, PermissionCodes::INVOICE_CANCEL],
        LrWorkflowContext::Partload->value => [CompanyCapabilities::PARTLOAD_INVOICES, PermissionCodes::INVOICE_CANCEL],
    ];

    private const DELETE = [
        LrWorkflowContext::Broker->value => [CompanyCapabilities::BROKER_INVOICES, PermissionCodes::PLATFORM_DELETE],
        LrWorkflowContext::OwnFleet->value => [CompanyCapabilities::OWNFLEET_INVOICES, PermissionCodes::INVOICE_DELETE],
        LrWorkflowContext::Partload->value => [CompanyCapabilities::PARTLOAD_INVOICES, PermissionCodes::INVOICE_DELETE],
    ];

    private const PRINT = [
        LrWorkflowContext::Broker->value => [CompanyCapabilities::BROKER_INVOICES, PermissionCodes::BROKER_INVOICE_PRINT],
        LrWorkflowContext::OwnFleet->value => [CompanyCapabilities::OWNFLEET_INVOICES, PermissionCodes::INVOICE_PRINT],
        LrWorkflowContext::Partload->value => [CompanyCapabilities::PARTLOAD_INVOICES, PermissionCodes::INVOICE_PRINT],
    ];

    public function __construct(
        private readonly CompanyCapabilityResolver $capabilities,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
    ) {}

    /**
     * Workflows whose Delivered Bilties the actor may put on a new invoice.
     *
     * @return list<LrWorkflowContext>
     */
    public function creatableContexts(User $actor, Company $company, Branch $branch): array
    {
        return $this->allowedContexts(self::CREATE, $actor, $company, $branch);
    }

    public function allowsCreate(User $actor, Company $company, Branch $branch, LrWorkflowContext $context): bool
    {
        return in_array($context, $this->creatableContexts($actor, $company, $branch), true);
    }

    /**
     * @return list<LrWorkflowContext>
     */
    public function editableContexts(User $actor, Company $company, Branch $branch): array
    {
        return $this->allowedContexts(self::EDIT, $actor, $company, $branch);
    }

    /**
     * Workflows whose issued FTL invoices the actor may view or print.
     *
     * @return list<LrWorkflowContext>
     */
    public function viewableContexts(User $actor, Company $company, Branch $branch): array
    {
        return $this->allowedContexts(self::VIEW, $actor, $company, $branch, mutate: false);
    }

    /**
     * Workflows whose issued FTL invoices the actor may record or reverse payments on.
     *
     * @return list<LrWorkflowContext>
     */
    public function payableContexts(User $actor, Company $company, Branch $branch): array
    {
        return $this->allowedContexts(self::PAY, $actor, $company, $branch, mutate: true);
    }

    /**
     * Workflows whose issued FTL invoices the actor may cancel or soft-delete.
     *
     * @return list<LrWorkflowContext>
     */
    public function cancellableContexts(User $actor, Company $company, Branch $branch): array
    {
        return $this->allowedContexts(self::CANCEL, $actor, $company, $branch, mutate: true);
    }

    /**
     * Workflows whose issued FTL invoices the actor may soft-delete.
     * Delete stays explicit and is not implied by cancel.
     *
     * @return list<LrWorkflowContext>
     */
    public function deletableContexts(User $actor, Company $company, Branch $branch): array
    {
        return $this->allowedContexts(self::DELETE, $actor, $company, $branch, mutate: true);
    }

    /**
     * Workflows whose issued FTL invoices / payment receipts the actor may print.
     *
     * @return list<LrWorkflowContext>
     */
    public function printableContexts(User $actor, Company $company, Branch $branch): array
    {
        return $this->allowedContexts(self::PRINT, $actor, $company, $branch, mutate: false);
    }

    /**
     * @param  list<LrWorkflowContext>  $required
     * @param  list<LrWorkflowContext>  $allowed
     */
    public function assertCovers(array $required, array $allowed, string $operation): void
    {
        if ($required === []) {
            throw new FtlInvoiceAuthorizationException(
                'Invoice source workflow cannot be determined for '.$operation.'.',
            );
        }

        foreach ($required as $context) {
            if (! in_array($context, $allowed, true)) {
                $label = match ($context) {
                    LrWorkflowContext::Broker => 'Broker',
                    LrWorkflowContext::OwnFleet => 'OwnFleet',
                    LrWorkflowContext::Partload => 'Partload',
                };

                throw new FtlInvoiceAuthorizationException(
                    'Not authorized to '.$operation.' invoices for '.$label.' Bilties.',
                );
            }
        }
    }

    /**
     * @param  array<string, array{0: string, 1: string}>  $rules
     * @return list<LrWorkflowContext>
     */
    private function allowedContexts(
        array $rules,
        User $actor,
        Company $company,
        Branch $branch,
        bool $mutate = true,
    ): array {
        $allowed = [];

        foreach ($rules as $context => [$capability, $permission]) {
            $capabilityOk = $mutate
                ? $this->capabilities->allowsMutate($company, $capability)
                : $this->capabilities->allowsRead($company, $capability);

            if ($capabilityOk && $this->authorizer->allowsCustomer($actor, $permission, $company, $branch)) {
                $allowed[] = LrWorkflowContext::from($context);
            }
        }

        return $allowed;
    }
}
