<?php

namespace App\Http\Controllers\Owner;

use App\Domains\Communications\CommunicationEventDispatcher;
use App\Domains\Company\CompanyAccessService;
use App\Domains\Company\CompanyWorkspaceService;
use App\Domains\Company\Exceptions\CompanyDomainException;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\Exceptions\RbacAuthorizationException;
use App\Domains\Rbac\Exceptions\RbacDomainException;
use App\Domains\Rbac\RoleAssignmentService;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Owner\Concerns\AuthorizesOwnerPanel;
use App\Models\Branch;
use App\Models\BranchAssignment;
use App\Models\BranchRoleAssignment;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\Role;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Owner users, memberships, and branch role assignment UI.
 */
class OwnerUsersController extends Controller
{
    use AuthorizesOwnerPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly CompanyWorkspaceService $workspace,
        private readonly RoleAssignmentService $roles,
    ) {}

    public function index(Request $request, Company $company): RedirectResponse
    {
        $this->authorizeOwnerPanel($request, $company, $this->access);

        return redirect()->route('owner.users.all', array_filter([
            'company' => $company->id,
            'q' => $request->query('q'),
            'status' => $request->query('status'),
        ]));
    }

    public function show(Request $request): Response
    {
        $company = $this->routeCompany($request);
        $membership = $this->routeMembership($request);
        ['scope' => $scope] = $this->authorizeOwnerPanel($request, $company, $this->access);
        $this->assertMembershipBelongsToCompany($company, $membership);

        $membership->load([
            'user',
            'branchAssignments.branch',
        ]);

        $roleAssignments = BranchRoleAssignment::query()
            ->where('company_membership_id', $membership->id)
            ->whereNull('deleted_at')
            ->with(['role:id,name,slug', 'branch:id,name'])
            ->orderByDesc('created_at')
            ->get();

        $customerRoles = Role::query()
            ->where('domain', PermissionDomain::Customer)
            ->whereNull('deactivated_at')
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name', 'slug']);

        $activeBranches = Branch::query()
            ->where('company_id', $company->id)
            ->whereNull('deactivated_at')
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name']);

        $assignedBranchIds = $membership->branchAssignments
            ->filter(fn (BranchAssignment $assignment): bool => $assignment->isActive())
            ->pluck('branch_id')
            ->all();

        return Inertia::render('owner/users/show', [
            'company' => $this->companyPayload($company),
            'ownerPanelScope' => $scope,
            'canManage' => $scope === CompanyAccessService::OWNER_PANEL_FULL,
            'membership' => [
                'id' => $membership->id,
                'status' => $membership->isActive() ? 'Active' : 'Inactive',
                'is_owner' => (int) $membership->user_id === (int) $company->owner_user_id,
                'user' => [
                    'id' => $membership->user?->id,
                    'name' => $membership->user?->name,
                    'email' => $membership->user?->email,
                ],
                'branch_assignments' => $membership->branchAssignments->map(function (BranchAssignment $assignment): array {
                    return [
                        'id' => $assignment->id,
                        'status' => $assignment->isActive() ? 'Active' : 'Inactive',
                        'branch' => [
                            'id' => $assignment->branch?->id,
                            'name' => $assignment->branch?->name,
                        ],
                    ];
                })->values(),
                'role_assignments' => $roleAssignments->map(function (BranchRoleAssignment $assignment): array {
                    return [
                        'id' => $assignment->id,
                        'status' => $assignment->isActive() ? 'Active' : 'Inactive',
                        'role' => [
                            'id' => $assignment->role?->id,
                            'name' => $assignment->role?->name,
                            'slug' => $assignment->role?->slug,
                        ],
                        'branch' => [
                            'id' => $assignment->branch?->id,
                            'name' => $assignment->branch?->name,
                        ],
                    ];
                })->values(),
            ],
            'assignableBranches' => $activeBranches
                ->reject(fn (Branch $branch): bool => in_array($branch->id, $assignedBranchIds, true))
                ->map(fn (Branch $branch): array => [
                    'id' => $branch->id,
                    'name' => $branch->name,
                ])
                ->values(),
            'customerRoles' => $customerRoles->map(fn (Role $role): array => [
                'id' => $role->id,
                'name' => $role->name,
                'slug' => $role->slug,
            ])->values(),
            'links' => [
                'index' => route('owner.users.all', ['company' => $company->id]),
                'dashboard' => route('owner.home'),
                'deactivate' => route('owner.companies.users.deactivate', [
                    'company' => $company,
                    'membership' => $membership,
                ]),
                'manage_user' => $membership->user === null
                    ? null
                    : route('owner.users.manage', ['user' => $membership->user]),
            ],
        ]);
    }

    public function deactivateMembership(Request $request): RedirectResponse
    {
        $company = $this->routeCompany($request);
        $membership = $this->routeMembership($request);
        $this->authorizeOwnerPanel($request, $company, $this->access, requireFullScope: true);
        $this->assertMembershipBelongsToCompany($company, $membership);

        $validated = $request->validate([
            'remark' => ['required', 'string', 'max:1000'],
        ]);

        try {
            $this->workspace->deactivateMembership($membership, $validated['remark']);
        } catch (CompanyDomainException|InvalidArgumentException $e) {
            throw ValidationException::withMessages(['remark' => $e->getMessage()]);
        }

        $membership->loadMissing('user');
        if ($membership->user !== null) {
            app(CommunicationEventDispatcher::class)->dispatchInAppAfterCommit(
                recipients: [$membership->user],
                eventCode: 'user.membership.deactivated',
                category: 'user_management',
                title: 'Company access deactivated',
                body: sprintf('Your access to %s was deactivated.', $company->name),
                company: $company,
                routeName: 'owner.users.manage',
                routeParams: ['user' => $membership->user->id],
                dedupeKey: 'membership-deactivate:'.$membership->id,
            );
        }

        return $this->redirectAfterMembershipChange($company, $membership, 'Membership deactivated.');
    }

    public function assignBranch(Request $request): RedirectResponse
    {
        $company = $this->routeCompany($request);
        $membership = $this->routeMembership($request);
        $branch = $request->route('branch');
        if (! $branch instanceof Branch) {
            abort(404);
        }

        $this->authorizeOwnerPanel($request, $company, $this->access, requireFullScope: true);
        $this->assertMembershipBelongsToCompany($company, $membership);

        if ($branch->company_id !== $company->id) {
            abort(404);
        }

        $validated = $request->validate([
            'remark' => ['required', 'string', 'max:1000'],
        ]);

        try {
            $this->workspace->assignBranch($membership, $branch, $validated['remark']);
        } catch (CompanyDomainException|InvalidArgumentException $e) {
            throw ValidationException::withMessages(['remark' => $e->getMessage()]);
        }

        return $this->redirectAfterMembershipChange($company, $membership, 'Branch access assigned.');
    }

    public function assignRole(Request $request): RedirectResponse
    {
        $company = $this->routeCompany($request);
        $membership = $this->routeMembership($request);
        $branch = $request->route('branch');
        if (! $branch instanceof Branch) {
            abort(404);
        }

        ['user' => $user] = $this->authorizeOwnerPanel($request, $company, $this->access, requireFullScope: true);
        $this->assertMembershipBelongsToCompany($company, $membership);

        if ($branch->company_id !== $company->id) {
            abort(404);
        }

        $validated = $request->validate([
            'role_id' => ['required', 'uuid', 'exists:roles,id'],
            'remark' => ['required', 'string', 'max:1000'],
        ]);

        $branchAssignment = BranchAssignment::query()
            ->where('company_membership_id', $membership->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deactivated_at')
            ->whereNull('deleted_at')
            ->first();

        if ($branchAssignment === null) {
            throw ValidationException::withMessages([
                'role_id' => 'An active branch assignment is required before assigning a role.',
            ]);
        }

        $role = Role::query()->whereKey($validated['role_id'])->firstOrFail();

        try {
            $this->roles->assignCustomerBranchRole(
                $user,
                $membership,
                $branch,
                $branchAssignment,
                $role,
                $validated['remark'],
            );
        } catch (RbacDomainException|RbacAuthorizationException|InvalidArgumentException $e) {
            throw ValidationException::withMessages(['role_id' => $e->getMessage()]);
        }

        return $this->redirectAfterMembershipChange($company, $membership, 'Branch role assigned.');
    }

    public function revokeRole(Request $request): RedirectResponse
    {
        $company = $this->routeCompany($request);
        $roleAssignment = $request->route('roleAssignment');
        if (! $roleAssignment instanceof BranchRoleAssignment) {
            abort(404);
        }

        ['user' => $user] = $this->authorizeOwnerPanel($request, $company, $this->access, requireFullScope: true);

        if ($roleAssignment->company_id !== $company->id) {
            abort(404);
        }

        $validated = $request->validate([
            'remark' => ['required', 'string', 'max:1000'],
        ]);

        try {
            $this->roles->revokeCustomerBranchRole($user, $roleAssignment, $validated['remark']);
        } catch (RbacDomainException|RbacAuthorizationException|InvalidArgumentException $e) {
            throw ValidationException::withMessages(['remark' => $e->getMessage()]);
        }

        $membershipId = $roleAssignment->company_membership_id;
        $membership = CompanyMembership::query()->findOrFail($membershipId);

        return $this->redirectAfterMembershipChange($company, $membership, 'Branch role revoked.');
    }

    private function redirectAfterMembershipChange(
        Company $company,
        CompanyMembership $membership,
        string $message,
    ): RedirectResponse {
        $membership->loadMissing('user');
        $managedUser = $membership->user;

        if ($managedUser !== null) {
            return redirect()
                ->route('owner.users.manage', ['user' => $managedUser])
                ->with('success', $message);
        }

        return redirect()
            ->route('owner.companies.users.show', ['company' => $company, 'membership' => $membership])
            ->with('success', $message);
    }

    private function assertMembershipBelongsToCompany(Company $company, CompanyMembership $membership): void
    {
        if ($membership->company_id !== $company->id) {
            abort(404);
        }
    }

    private function routeCompany(Request $request): Company
    {
        $company = $request->route('company');
        if ($company instanceof Company) {
            return $company;
        }

        if (is_string($company) && $company !== '') {
            return Company::query()->whereKey($company)->firstOrFail();
        }

        abort(404);
    }

    private function routeMembership(Request $request): CompanyMembership
    {
        $membership = $request->route('membership');
        if ($membership instanceof CompanyMembership) {
            return $membership;
        }

        if (is_string($membership) && $membership !== '') {
            return CompanyMembership::query()->whereKey($membership)->firstOrFail();
        }

        abort(404);
    }
}
