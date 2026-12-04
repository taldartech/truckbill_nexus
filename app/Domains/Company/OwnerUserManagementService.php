<?php

declare(strict_types=1);

namespace App\Domains\Company;

use App\Domains\Auth\WebSessionService;
use App\Domains\Communications\OperationalNotificationBridge;
use App\Domains\Company\Exceptions\CompanyDomainException;
use App\Domains\Identity\IdentityLifecycleService;
use App\Models\Branch;
use App\Models\BranchAssignment;
use App\Models\BranchRoleAssignment;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\CustomerWebSession;
use App\Models\User;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditEntry;
use App\Support\Workspace\SafeInternalRedirect;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Owner Panel user-centric workspace: one User across owned Company memberships.
 */
final class OwnerUserManagementService
{
    public function __construct(
        private readonly IdentityLifecycleService $identities = new IdentityLifecycleService,
        private readonly OwnerUserProvisioningService $provisioning = new OwnerUserProvisioningService,
        private readonly WebSessionService $webSessions = new WebSessionService,
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
    ) {}

    public function assertOwnerCanManageUser(User $owner, User $target): void
    {
        if (! $owner->isCustomer() || ! $owner->isActive()) {
            abort(403, 'Owner Panel requires an active Customer identity.');
        }

        if (! $target->isCustomer()) {
            abort(404);
        }

        $ownsTarget = CompanyMembership::query()
            ->where('user_id', $target->id)
            ->whereNull('deleted_at')
            ->whereHas('company', fn ($query) => $query
                ->where('owner_user_id', $owner->id)
                ->whereNull('deleted_at'))
            ->exists();

        if (! $ownsTarget) {
            abort(403, 'You do not manage this user.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function presentManagedUser(User $owner, User $target): array
    {
        $this->assertOwnerCanManageUser($owner, $target);

        $memberships = CompanyMembership::query()
            ->where('user_id', $target->id)
            ->whereNull('deleted_at')
            ->with(['company:id,name,owner_user_id,deactivated_at', 'branchAssignments.branch:id,name'])
            ->orderBy('created_at')
            ->get()
            ->filter(fn (CompanyMembership $membership): bool => $membership->company !== null
                && (int) $membership->company->owner_user_id === (int) $owner->id);

        $membershipIds = $memberships->pluck('id')->all();

        $companyBlocks = $memberships->map(function (CompanyMembership $membership): array {
            $company = $membership->company;
            assert($company instanceof Company);

            $roleAssignments = BranchRoleAssignment::query()
                ->where('company_membership_id', $membership->id)
                ->whereNull('deactivated_at')
                ->with(['role:id,name,slug', 'branch:id,name'])
                ->get();

            $snapshot = $this->provisioning->seatCapacitySnapshot($company);
            $firstBranchId = Branch::query()
                ->where('company_id', $company->id)
                ->whereNull('deactivated_at')
                ->whereNull('deleted_at')
                ->orderBy('name')
                ->value('id');

            return [
                'membership_id' => $membership->id,
                'status' => $membership->isActive() ? 'Active' : 'Inactive',
                'is_company_owner' => (int) $membership->user_id === (int) $company->owner_user_id,
                'company' => [
                    'id' => $company->id,
                    'name' => $company->name,
                    'status' => $company->isActive() ? 'Active' : 'Deactivated',
                ],
                'seat_capacity' => [
                    'included_seats' => $snapshot['included_seats'],
                    'additional_purchased_seats' => max(0, (int) $snapshot['seat_limit'] - (int) $snapshot['included_seats']),
                    'used_seats' => $snapshot['used_billable_seats'],
                    'available_seats' => $snapshot['available_user_capacity'],
                ],
                'branches' => $membership->branchAssignments
                    ->filter(fn (BranchAssignment $a): bool => $a->isActive())
                    ->map(fn (BranchAssignment $a): array => [
                        'id' => $a->branch?->id,
                        'name' => $a->branch?->name,
                    ])->values()->all(),
                'roles' => $roleAssignments->map(fn (BranchRoleAssignment $a): array => [
                    'id' => $a->id,
                    'role' => $a->role?->name,
                    'branch' => $a->branch?->name,
                    'status' => $a->isActive() ? 'Active' : 'Inactive',
                ])->values()->all(),
                'urls' => [
                    'membership' => SafeInternalRedirect::route('owner.companies.users.show', [
                        'company' => $company,
                        'membership' => $membership,
                    ]),
                    'invite_branch' => $firstBranchId !== null
                        ? route('owner.companies.users.invite-for-branch', [
                            'company' => $company,
                            'branch' => $firstBranchId,
                        ])
                        : null,
                ],
            ];
        })->values()->all();

        $permissions = $this->aggregatePermissionLabels($memberships);

        $activeSession = CustomerWebSession::query()->where('user_id', $target->id)->first();
        $sessions = [
            [
                'status' => $activeSession === null ? 'None' : 'Active',
                'session_id' => $activeSession?->session_id,
                'updated_at' => $activeSession?->updated_at?->toIso8601String(),
            ],
        ];

        $activity = AuditEntry::query()
            ->where(function ($query) use ($target, $membershipIds): void {
                $query->where(function ($inner) use ($target): void {
                    $inner->where('subject_type', User::class)
                        ->where('subject_id', (string) $target->id);
                });

                if ($membershipIds !== []) {
                    $query->orWhere(function ($inner) use ($membershipIds): void {
                        $inner->where('subject_type', CompanyMembership::class)
                            ->whereIn('subject_id', $membershipIds);
                    });
                }
            })
            ->orderByDesc('created_at')
            ->limit(30)
            ->get(['id', 'action', 'remark', 'created_at', 'actor_id'])
            ->map(fn (AuditEntry $entry): array => [
                'id' => $entry->id,
                'action' => $entry->action,
                'remark' => $entry->remark,
                'created_at' => $entry->created_at->toIso8601String(),
                'actor_id' => $entry->actor_id,
            ])->values()->all();

        return [
            'user' => [
                'id' => $target->id,
                'name' => $target->name,
                'email' => $target->email,
                'status' => $target->isActive() ? 'Active' : 'Deactivated',
                'email_verified_at' => $target->email_verified_at?->toIso8601String(),
                'created_at' => $target->created_at?->toIso8601String(),
            ],
            'account' => [
                'identity_type' => $target->identity_type?->value,
                'deactivated_at' => $target->deactivated_at?->toIso8601String(),
            ],
            'memberships' => $companyBlocks,
            'permissions_summary' => $permissions,
            'sessions' => $sessions,
            'activity' => $activity,
            'can_manage_account' => $this->canOwnerMutateGlobalAccount($owner, $target),
        ];
    }

    public function updateProfile(User $owner, User $target, ?string $name, string $remark): User
    {
        $this->assertOwnerCanManageUser($owner, $target);

        if (trim($remark) === '') {
            throw new InvalidArgumentException('A remark is required.');
        }

        $normalized = is_string($name) ? trim($name) : '';
        if ($normalized === '') {
            throw new InvalidArgumentException('Name is required.');
        }

        $target->forceFill(['name' => $normalized])->save();

        return $target->refresh();
    }

    public function deactivateAccount(User $owner, User $target, string $remark): User
    {
        $this->assertOwnerCanManageUser($owner, $target);
        $this->assertCanOwnerMutateGlobalAccount($owner, $target);

        return $this->identities->deactivate($target, $remark);
    }

    public function reactivateAccount(User $owner, User $target, string $remark): User
    {
        $this->assertOwnerCanManageUser($owner, $target);
        $this->assertCanOwnerMutateGlobalAccount($owner, $target);

        return $this->auditedTransaction->run(function () use ($owner, $target, $remark): User {
            $memberships = CompanyMembership::query()
                ->where('user_id', $target->id)
                ->whereNull('deactivated_at')
                ->whereNull('deleted_at')
                ->whereHas('company', fn ($q) => $q->where('owner_user_id', $owner->id)->whereNull('deleted_at'))
                ->get();

            foreach ($memberships as $membership) {
                $company = Company::query()->whereKey($membership->company_id)->lockForUpdate()->first();
                if ($company === null) {
                    continue;
                }
                $snapshot = $this->provisioning->seatCapacitySnapshot($company);
                if (! $snapshot['owner_is_billable_seat'] && (int) $target->id === (int) $company->owner_user_id) {
                    continue;
                }
                $hasBranchSeat = BranchAssignment::query()
                    ->where('company_membership_id', $membership->id)
                    ->whereNull('deactivated_at')
                    ->whereNull('deleted_at')
                    ->exists();
                if (! $hasBranchSeat) {
                    continue;
                }
                if (! $snapshot['seats_unlimited'] && $snapshot['available_user_capacity'] < 1) {
                    throw new CompanyDomainException(
                        'Cannot reactivate user: seat capacity limit reached in '.$company->name.' ('.$snapshot['used_billable_seats'].'/'.$snapshot['seat_limit'].').'
                    );
                }
            }

            $reactivated = $this->identities->reactivate($target, $remark);
            foreach ($memberships as $membership) {
                $company = Company::query()->whereKey($membership->company_id)->first();
                if ($company !== null) {
                    app(OperationalNotificationBridge::class)->membershipChanged(
                        $company,
                        $reactivated,
                        sprintf('Account reactivated (%s).', $remark),
                        $owner,
                    );
                }
            }

            return $reactivated;
        });
    }

    public function softDeleteAccount(User $owner, User $target, string $remark): User
    {
        $this->assertOwnerCanManageUser($owner, $target);
        $this->assertCanOwnerMutateGlobalAccount($owner, $target);

        return $this->identities->softDelete($target, $remark);
    }

    public function invalidateSessions(User $owner, User $target, string $remark): void
    {
        $this->assertOwnerCanManageUser($owner, $target);

        if (trim($remark) === '') {
            throw new InvalidArgumentException('A remark is required.');
        }

        $this->webSessions->revokeAllSessionsForSecurityEvent($target, $remark);
    }

    private function canOwnerMutateGlobalAccount(User $owner, User $target): bool
    {
        if ((int) $target->id === (int) $owner->id) {
            return false;
        }

        $ownsOtherCompany = Company::query()
            ->where('owner_user_id', $target->id)
            ->whereNull('deleted_at')
            ->exists();

        return ! $ownsOtherCompany;
    }

    private function assertCanOwnerMutateGlobalAccount(User $owner, User $target): void
    {
        if (! $this->canOwnerMutateGlobalAccount($owner, $target)) {
            throw new InvalidArgumentException('Global account changes are not permitted for this user.');
        }
    }

    /**
     * @param  Collection<int, CompanyMembership>  $memberships
     * @return list<string>
     */
    private function aggregatePermissionLabels(Collection $memberships): array
    {
        $roles = BranchRoleAssignment::query()
            ->whereIn('company_membership_id', $memberships->pluck('id'))
            ->whereNull('deactivated_at')
            ->with('role:id,name')
            ->get()
            ->map(fn (BranchRoleAssignment $assignment): ?string => $assignment->role?->name)
            ->filter()
            ->unique()
            ->values()
            ->all();

        return array_values($roles);
    }
}
