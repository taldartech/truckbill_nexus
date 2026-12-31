<?php

declare(strict_types=1);

namespace App\Domains\Crm;

use App\Domains\Rbac\InternalAuthorization;
use App\Domains\Rbac\PermissionCodes;
use App\Models\Crm\Lead;
use App\Models\InternalRoleAssignment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * CRM lead visibility and mutation rules.
 *
 * Sales Executives may only access leads assigned to them. Super Admin, Internal
 * Admin, and CRM Managers retain all-lead access. Read-only Support keeps the
 * existing all-lead view when CRM view is granted.
 */
final class LeadAccess
{
    public function __construct(
        private readonly InternalAuthorization $internalAuth = new InternalAuthorization,
    ) {}

    public function canManageLeads(User $actor): bool
    {
        if ($actor->isSuperAdmin() || $this->internalAuth->allows($actor, PermissionCodes::INTERNAL_CRM_MANAGE)) {
            return true;
        }

        return $this->hasActiveRole($actor, 'internal.admin');
    }

    public function canViewAll(User $actor): bool
    {
        if ($this->canManageLeads($actor)) {
            return true;
        }

        return $this->isReadOnlySupport($actor)
            && $this->internalAuth->allows($actor, PermissionCodes::INTERNAL_CRM_VIEW);
    }

    public function canView(User $actor, Lead $lead): bool
    {
        if ($this->canViewAll($actor)) {
            return true;
        }

        return (int) $lead->assigned_to_user_id === (int) $actor->id;
    }

    public function assertCanView(User $actor, Lead $lead): void
    {
        if (! $this->canView($actor, $lead)) {
            abort(403, 'You may only view leads assigned to you.');
        }
    }

    public function canMutate(User $actor, Lead $lead): bool
    {
        if ($this->canManageLeads($actor)) {
            return true;
        }

        if ($this->isReadOnlySupport($actor)) {
            return false;
        }

        if (! $this->internalAuth->allowsAny($actor, [
            PermissionCodes::INTERNAL_CRM_EDIT,
            PermissionCodes::INTERNAL_CRM_CREATE,
        ])) {
            return false;
        }

        return (int) $lead->assigned_to_user_id === (int) $actor->id;
    }

    public function canAssign(User $actor): bool
    {
        return $this->canManageLeads($actor);
    }

    public function canDelete(User $actor): bool
    {
        return $actor->isSuperAdmin() && $actor->isActive();
    }

    public function canConfigureAssignment(User $actor): bool
    {
        if ($actor->isSuperAdmin()) {
            return true;
        }

        return $this->internalAuth->allowsAny($actor, [
            PermissionCodes::INTERNAL_CRM_CONFIGURE,
            PermissionCodes::INTERNAL_CRM_MANAGE,
        ]);
    }

    /**
     * @param  Builder<Lead>  $query
     * @return Builder<Lead>
     */
    public function scopeVisible(Builder $query, User $actor): Builder
    {
        if ($this->canViewAll($actor)) {
            return $query;
        }

        return $query->where('assigned_to_user_id', $actor->id);
    }

    public function isReadOnlySupport(User $actor): bool
    {
        if (! $this->hasActiveRole($actor, 'internal.support_executive')) {
            return false;
        }

        return ! $this->internalAuth->allowsAny($actor, [
            PermissionCodes::INTERNAL_CRM_CREATE,
            PermissionCodes::INTERNAL_CRM_EDIT,
            PermissionCodes::INTERNAL_CRM_MANAGE,
        ]);
    }

    private function hasActiveRole(User $actor, string $slug): bool
    {
        return InternalRoleAssignment::query()
            ->where('user_id', $actor->id)
            ->whereNull('deactivated_at')
            ->whereHas('role', fn ($query) => $query->where('slug', $slug))
            ->exists();
    }
}
