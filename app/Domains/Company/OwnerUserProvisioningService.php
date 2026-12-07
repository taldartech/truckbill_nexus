<?php

namespace App\Domains\Company;

use App\Domains\Company\Exceptions\CompanyDomainException;
use App\Domains\Identity\Enums\IdentityType;
use App\Domains\Identity\IdentityLifecycleService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\Exceptions\RbacAuthorizationException;
use App\Domains\Rbac\Exceptions\RbacDomainException;
use App\Domains\Rbac\RoleAssignmentService;
use App\Domains\Subscription\Capacity\CompanyCapacityService;
use App\Models\Branch;
use App\Models\BranchAssignment;
use App\Models\BranchRoleAssignment;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\CompanySubscription;
use App\Models\Role;
use App\Models\User;
use App\Support\Audit\AuditedTransaction;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Owner Panel user create: direct Customer identity creation with owner-set password,
 * or direct access grant for existing active Customer identities.
 */
final class OwnerUserProvisioningService
{
    /**
     * @var list<string>
     */
    public const APPROVED_CUSTOMER_ROLE_SLUGS = [
        'customer.admin',
        'customer.operator',
        'customer.viewer',
        'customer.operator_no_freight',
        'customer.viewer_no_freight',
    ];

    public function __construct(
        private readonly CompanyAccessService $access = new CompanyAccessService,
        private readonly CompanyWorkspaceService $workspace = new CompanyWorkspaceService,
        private readonly IdentityLifecycleService $identities = new IdentityLifecycleService,
        private readonly RoleAssignmentService $roles = new RoleAssignmentService,
        private readonly CompanyCapacityService $capacity = new CompanyCapacityService,
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
    ) {}

    /**
     * @param  list<array{
     *     company_id: string,
     *     assignments: list<array{branch_id: string, role_id: string}>
     * }>  $companyBlocks
     * @return array{
     *     outcome: string,
     *     user_id: int,
     *     membership_ids: list<string>,
     *     messages: list<string>
     * }
     */
    public function provision(
        User $actor,
        string $email,
        ?string $name,
        array $companyBlocks,
        string $remark,
        ?string $password = null,
    ): array {
        $this->assertOwnerActor($actor);

        $email = strtolower(trim($email));
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('A valid email address is required.');
        }

        if (trim($remark) === '') {
            throw new InvalidArgumentException('A remark is required for user access changes.');
        }

        if (User::withTrashed()->where('email', $email)->exists()) {
            throw ValidationException::withMessages([
                'email' => 'This email already exists.',
            ]);
        }

        $trimmedName = trim((string) $name);
        $missingErrors = [];
        if ($trimmedName === '') {
            $missingErrors['name'] = 'Name is required when creating a new user.';
        }
        if ($password === null || $password === '') {
            $missingErrors['password'] = 'Password is required when creating a new user.';
        }
        if ($missingErrors !== []) {
            throw ValidationException::withMessages($missingErrors);
        }

        $resolvedBlocks = $this->resolveCompanyBlocks($actor, $companyBlocks);

        return $this->auditedTransaction->run(function () use ($actor, $email, $trimmedName, $password, $resolvedBlocks, $remark): array {
            $targetUser = $this->identities->create([
                'name' => $trimmedName,
                'email' => $email,
                'password' => (string) $password,
                'identity_type' => IdentityType::Customer,
            ]);

            [$membershipIds, $messages] = $this->applyCompanyBlocks($actor, $targetUser, $resolvedBlocks, $remark, true);

            return [
                'outcome' => 'created',
                'user_id' => (int) $targetUser->id,
                'membership_ids' => $membershipIds,
                'messages' => $messages,
            ];
        });
    }

    /**
     * Assign an existing active Customer user to one or more additional owned companies
     * without modifying their profile, password, or existing company memberships.
     *
     * @param  list<array{
     *     company_id: string,
     *     assignments: list<array{branch_id: string, role_id: string}>
     * }>  $companyBlocks
     * @return array{
     *     outcome: string,
     *     user_id: int,
     *     membership_ids: list<string>,
     *     messages: list<string>
     * }
     */
    public function assignCompaniesToExistingUser(
        User $actor,
        User $targetUser,
        array $companyBlocks,
        string $remark,
    ): array {
        $this->assertOwnerActor($actor);

        if (trim($remark) === '') {
            throw new InvalidArgumentException('A remark is required for user access changes.');
        }

        if ($targetUser->trashed() || ! $targetUser->isActive() || ! $targetUser->isCustomer()) {
            throw new CompanyDomainException('Existing identity is not eligible for company access assignment.');
        }

        $resolvedBlocks = $this->resolveCompanyBlocks($actor, $companyBlocks);

        foreach ($resolvedBlocks as $block) {
            $company = $block['company'];
            if ((int) $targetUser->id === (int) $company->owner_user_id) {
                throw new CompanyDomainException('Company Owner access is managed automatically.');
            }
            if ($this->access->activeMembership($targetUser, $company) !== null) {
                throw new CompanyDomainException('User is already assigned to '.$company->name.'.');
            }
        }

        return $this->auditedTransaction->run(function () use ($actor, $targetUser, $resolvedBlocks, $remark): array {
            [$membershipIds, $messages] = $this->applyCompanyBlocks($actor, $targetUser, $resolvedBlocks, $remark, false);

            return [
                'outcome' => 'assigned',
                'user_id' => (int) $targetUser->id,
                'membership_ids' => $membershipIds,
                'messages' => $messages,
            ];
        });
    }

    /**
     * @param  list<array{
     *     company_id: string,
     *     assignments: list<array{branch_id: string, role_id: string}>
     * }>  $companyBlocks
     * @return list<array{company: Company, assignments: list<array{branch_id: string, role_id: string}>}>
     */
    private function resolveCompanyBlocks(User $actor, array $companyBlocks): array
    {
        $seenCompanies = [];
        $resolvedBlocks = [];

        foreach ($companyBlocks as $block) {
            $companyId = (string) $block['company_id'];
            if (isset($seenCompanies[$companyId])) {
                throw new InvalidArgumentException('Duplicate company assignments are not allowed.');
            }
            $seenCompanies[$companyId] = true;

            $company = $this->resolveOwnedCompany($actor, $companyId);
            $assignments = $this->normalizeAssignments($company, $block['assignments']);
            $resolvedBlocks[] = [
                'company' => $company,
                'assignments' => $assignments,
            ];
        }

        return $resolvedBlocks;
    }

    /**
     * @param  list<array{company: Company, assignments: list<array{branch_id: string, role_id: string}>}>  $resolvedBlocks
     * @return array{0: list<string>, 1: list<string>}
     */
    private function applyCompanyBlocks(
        User $actor,
        User $targetUser,
        array $resolvedBlocks,
        string $remark,
        bool $createdNewUser,
    ): array {
        $membershipIds = [];
        $messages = [];

        foreach ($resolvedBlocks as $block) {
            $company = $block['company'];
            $assignments = $block['assignments'];

            Company::query()->whereKey($company->id)->lockForUpdate()->firstOrFail();
            $this->assertSeatCapacityForAssignments($company, $targetUser);

            $membership = $this->access->activeMembership($targetUser, $company);
            if ($membership === null) {
                $membership = $this->workspace->addMembership($company, $targetUser, $remark);
            }

            $this->applyAssignmentsToMembership($actor, $company, $membership, $assignments, $remark);

            $membershipIds[] = $membership->id;
            $messages[] = $createdNewUser
                ? 'User created and access granted for '.$company->name.'.'
                : 'Assigned to '.$company->name.'.';
        }

        return [$membershipIds, $messages];
    }

    /**
     * @return list<array{id: string, name: string, slug: string}>
     */
    public function assignableCustomerRoles(): array
    {
        /** @var list<array{id: string, name: string, slug: string}> $roles */
        $roles = array_values(Role::query()
            ->where('domain', PermissionDomain::Customer)
            ->whereIn('slug', self::APPROVED_CUSTOMER_ROLE_SLUGS)
            ->whereNull('deactivated_at')
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name', 'slug'])
            ->map(fn (Role $role): array => [
                'id' => $role->id,
                'name' => $role->name,
                'slug' => $role->slug,
            ])
            ->all());

        return $roles;
    }

    /**
     * @param  Collection<int, Company>  $companies
     * @return array<string, array{
     *     included_seats: int,
     *     seat_limit: int,
     *     used_billable_seats: int,
     *     available_user_capacity: int,
     *     seats_unlimited: bool,
     *     owner_is_billable_seat: bool
     * }>
     */
    public function seatCapacitySnapshots(Collection $companies): array
    {
        $batch = $this->capacity->evaluateBatch($companies);
        $snapshots = [];

        foreach ($companies as $company) {
            $capacity = $batch[$company->id] ?? $this->seatCapacitySnapshot($company);
            $snapshots[$company->id] = [
                'included_seats' => $capacity['included_seats'],
                'seat_limit' => $capacity['seat_limit'],
                'used_billable_seats' => $capacity['used_billable_seats'],
                'available_user_capacity' => $capacity['available_user_capacity'],
                'seats_unlimited' => $capacity['seats_unlimited'],
                'owner_is_billable_seat' => $capacity['owner_is_billable_seat'],
            ];
        }

        return $snapshots;
    }

    /**
     * @return array{
     *     included_seats: int,
     *     seat_limit: int,
     *     used_billable_seats: int,
     *     available_user_capacity: int,
     *     seats_unlimited: bool,
     *     owner_is_billable_seat: bool
     * }
     */
    public function seatCapacitySnapshot(Company $company): array
    {
        [$purchasedBranches, $purchasedSeats] = $this->purchasedCapacity($company);
        $capacity = $this->capacity->evaluate($company, $purchasedBranches, $purchasedSeats);

        return [
            'included_seats' => $capacity['included_seats'],
            'seat_limit' => $capacity['seat_limit'],
            'used_billable_seats' => $capacity['used_billable_seats'],
            'available_user_capacity' => $capacity['available_user_capacity'],
            'seats_unlimited' => $capacity['seats_unlimited'],
            'owner_is_billable_seat' => $capacity['owner_is_billable_seat'],
        ];
    }

    private function assertOwnerActor(User $actor): void
    {
        if (! $actor->isCustomer() || ! $actor->isActive()) {
            throw new CompanyDomainException('Only active Customer Owners may provision users.');
        }
    }

    private function resolveOwnedCompany(User $actor, string $companyId): Company
    {
        $company = Company::query()
            ->whereKey($companyId)
            ->where('owner_user_id', $actor->id)
            ->whereNull('deleted_at')
            ->first();

        if ($company === null) {
            throw new CompanyDomainException('You do not own the selected company.');
        }

        if (! $company->isActive()) {
            throw new CompanyDomainException('Cannot provision users for an inactive company.');
        }

        return $company;
    }

    /**
     * @param  list<array{branch_id?: mixed, role_id?: mixed}|mixed>  $raw
     * @return list<array{branch_id: string, role_id: string}>
     */
    private function normalizeAssignments(Company $company, array $raw): array
    {
        if ($raw === []) {
            throw new InvalidArgumentException('At least one branch and role assignment is required per company.');
        }

        $seenBranches = [];
        /** @var list<array{branch_id: string, role_id: string}> $normalized */
        $normalized = [];

        foreach ($raw as $row) {
            if (! is_array($row)) {
                continue;
            }

            $branchId = (string) ($row['branch_id'] ?? '');
            $roleId = (string) ($row['role_id'] ?? '');

            if ($branchId === '' || $roleId === '') {
                throw new InvalidArgumentException('Each assignment requires a branch and role.');
            }

            if (isset($seenBranches[$branchId])) {
                throw new InvalidArgumentException('Duplicate branch assignments are not allowed.');
            }

            $branch = Branch::query()
                ->whereKey($branchId)
                ->where('company_id', $company->id)
                ->whereNull('deactivated_at')
                ->whereNull('deleted_at')
                ->first();

            if ($branch === null) {
                throw new CompanyDomainException('Branch must be active and belong to the selected company.');
            }

            $role = Role::query()
                ->whereKey($roleId)
                ->where('domain', PermissionDomain::Customer)
                ->whereIn('slug', self::APPROVED_CUSTOMER_ROLE_SLUGS)
                ->whereNull('deactivated_at')
                ->whereNull('deleted_at')
                ->first();

            if ($role === null) {
                throw new CompanyDomainException('Role must be an approved active Customer role.');
            }

            $seenBranches[$branchId] = true;
            $normalized[] = [
                'branch_id' => $branchId,
                'role_id' => $roleId,
            ];
        }

        if (count($normalized) === 0) {
            throw new InvalidArgumentException('At least one branch and role assignment is required per company.');
        }

        return $normalized;
    }

    private function assertSeatCapacityForAssignments(Company $company, ?User $existing): void
    {
        $seatsNeeded = 0;
        $membership = null;

        if ($existing !== null && $existing->isActive() && $existing->isCustomer()) {
            $membership = $this->access->activeMembership($existing, $company);
        }

        $alreadyBillable = $membership !== null && $this->membershipConsumesBillableSeat($company, $membership);

        if ($membership === null || ! $alreadyBillable) {
            $seatsNeeded = 1;
        }

        $snapshot = $this->seatCapacitySnapshot($company);

        if (! $snapshot['seats_unlimited'] && $snapshot['available_user_capacity'] < $seatsNeeded) {
            throw new CompanyDomainException(
                'User seat capacity limit reached ('.$snapshot['used_billable_seats'].'/'.$snapshot['seat_limit'].'). Purchase additional seats before adding users.'
            );
        }
    }

    private function membershipConsumesBillableSeat(Company $company, CompanyMembership $membership): bool
    {
        $ownerBillable = $this->capacity->ownerIsBillableSeatForCompany($company);

        if (! $ownerBillable && (int) $membership->user_id === (int) $company->owner_user_id) {
            return false;
        }

        return BranchAssignment::query()
            ->where('company_membership_id', $membership->id)
            ->whereNull('deactivated_at')
            ->whereNull('deleted_at')
            ->exists();
    }

    /**
     * @param  list<array{branch_id: string, role_id: string}>  $assignments
     */
    private function applyAssignmentsToMembership(
        User $actor,
        Company $company,
        CompanyMembership $membership,
        array $assignments,
        string $remark,
    ): void {
        if ((int) $membership->user_id === (int) $company->owner_user_id) {
            throw new CompanyDomainException('Company Owner access is managed automatically.');
        }

        $this->auditedTransaction->run(function () use ($actor, $membership, $assignments, $remark): void {
            foreach ($assignments as $assignment) {
                $branch = Branch::query()->findOrFail($assignment['branch_id']);
                $role = Role::query()->findOrFail($assignment['role_id']);

                $branchAssignment = BranchAssignment::query()
                    ->where('company_membership_id', $membership->id)
                    ->where('branch_id', $branch->id)
                    ->whereNull('deactivated_at')
                    ->whereNull('deleted_at')
                    ->first();

                if ($branchAssignment === null) {
                    $branchAssignment = $this->workspace->assignBranch($membership, $branch, $remark);
                }

                $hasActiveRole = BranchRoleAssignment::query()
                    ->where('company_membership_id', $membership->id)
                    ->where('branch_id', $branch->id)
                    ->whereNull('deactivated_at')
                    ->whereNull('deleted_at')
                    ->exists();

                if (! $hasActiveRole) {
                    try {
                        $this->roles->assignCustomerBranchRole(
                            $actor,
                            $membership,
                            $branch,
                            $branchAssignment,
                            $role,
                            $remark,
                        );
                    } catch (RbacDomainException|RbacAuthorizationException $e) {
                        throw new CompanyDomainException($e->getMessage());
                    }
                }
            }
        });
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function purchasedCapacity(Company $company): array
    {
        $subscription = CompanySubscription::query()
            ->where('company_id', $company->id)
            ->where('status', 'active')
            ->whereNull('deleted_at')
            ->orderByDesc('activated_at')
            ->first();

        return $this->capacity->purchasedCapacityFromSubscription($subscription);
    }
}
