<?php

declare(strict_types=1);

namespace App\Domains\Support;

use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Support\Exceptions\SupportDomainException;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Support\SupportTicket;
use App\Models\Support\SupportTicketMessage;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Authorization and tenant isolation for platform support tickets.
 */
final class SupportTicketAccess
{
    public function __construct(
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
    ) {}

    public function assertCustomerCanView(User $actor, Company $company, ?Branch $branch, SupportTicket $ticket): void
    {
        $this->assertTicketTenant($company, $branch, $ticket);

        $permissionBranch = $this->permissionBranch($company, $branch);
        if ($permissionBranch === null
            || ! $this->authorizer->allowsCustomer($actor, PermissionCodes::SUPPORT_VIEW, $company, $permissionBranch)
        ) {
            throw new SupportDomainException('Support ticket view is not permitted.');
        }

        if ($actor->isSuperAdmin()) {
            return;
        }

        if ((int) $ticket->requester_user_id === (int) $actor->id) {
            return;
        }

        if ((int) $company->owner_user_id === (int) $actor->id) {
            return;
        }

        if ($branch !== null && $ticket->branch_id === $branch->id) {
            return;
        }

        throw new SupportDomainException('Support ticket view is restricted to authorized workspace members.');
    }

    public function assertCustomerCanCreate(User $actor, Company $company, ?Branch $branch): void
    {
        $permissionBranch = $this->permissionBranch($company, $branch);
        if ($permissionBranch === null
            || ! $this->authorizer->allowsCustomer($actor, PermissionCodes::SUPPORT_CREATE, $company, $permissionBranch)
        ) {
            throw new SupportDomainException('Support ticket creation is not permitted.');
        }
    }

    public function assertCustomerCanReply(User $actor, Company $company, ?Branch $branch, SupportTicket $ticket): void
    {
        $this->assertTicketTenant($company, $branch, $ticket);

        $permissionBranch = $this->permissionBranch($company, $branch);
        if ($permissionBranch === null
            || ! $this->authorizer->allowsCustomer($actor, PermissionCodes::SUPPORT_REPLY, $company, $permissionBranch)
        ) {
            throw new SupportDomainException('Support ticket reply is not permitted.');
        }
    }

    private function permissionBranch(Company $company, ?Branch $branch): ?Branch
    {
        if ($branch !== null) {
            return $branch;
        }

        return $company->branches()->whereNull('deactivated_at')->orderBy('created_at')->first();
    }

    public function assertInternalCanView(User $actor): void
    {
        if ($actor->isSuperAdmin()) {
            return;
        }

        if (! $this->authorizer->allowsInternal($actor, PermissionCodes::INTERNAL_SUPPORT_VIEW)) {
            throw new SupportDomainException('Internal support view is not permitted.');
        }
    }

    public function assertInternalCanManage(User $actor): void
    {
        if ($actor->isSuperAdmin()) {
            return;
        }

        if (! $this->authorizer->allowsInternal($actor, PermissionCodes::INTERNAL_SUPPORT_MANAGE)) {
            throw new SupportDomainException('Internal support management is not permitted.');
        }
    }

    public function assertInternalCanAssign(User $actor): void
    {
        if ($actor->isSuperAdmin()) {
            return;
        }

        if (! $this->authorizer->allowsInternal($actor, PermissionCodes::INTERNAL_SUPPORT_ASSIGN)) {
            throw new SupportDomainException('Internal support assignment is not permitted.');
        }
    }

    public function assertInternalCanConfigure(User $actor): void
    {
        if ($actor->isSuperAdmin()) {
            return;
        }

        if (! $this->authorizer->allowsInternal($actor, PermissionCodes::INTERNAL_SUPPORT_CONFIGURE)) {
            throw new SupportDomainException('Internal support configuration is not permitted.');
        }
    }

    public function assertInternalCanViewReports(User $actor): void
    {
        if ($actor->isSuperAdmin()) {
            return;
        }

        if (! $this->authorizer->allowsInternal($actor, PermissionCodes::INTERNAL_SUPPORT_REPORTS)) {
            throw new SupportDomainException('Internal support reports are not permitted.');
        }
    }

    /**
     * @return Builder<SupportTicketMessage>
     */
    public function customerVisibleMessagesQuery(SupportTicket $ticket, bool $includeInternal): Builder
    {
        $query = SupportTicketMessage::query()->where('ticket_id', $ticket->id);

        if (! $includeInternal) {
            $query->where('visibility', 'customer');
        }

        return $query->orderBy('created_at');
    }

    private function assertTicketTenant(Company $company, ?Branch $branch, SupportTicket $ticket): void
    {
        if ($ticket->company_id !== $company->id) {
            throw new SupportDomainException('Support ticket does not belong to this company.');
        }

        if ($branch !== null && $ticket->branch_id !== null && $ticket->branch_id !== $branch->id) {
            throw new SupportDomainException('Support ticket does not belong to this branch.');
        }
    }
}
