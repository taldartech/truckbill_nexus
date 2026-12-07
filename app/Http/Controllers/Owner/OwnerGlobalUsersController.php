<?php

namespace App\Http\Controllers\Owner;

use App\Domains\Company\Exceptions\CompanyDomainException;
use App\Domains\Company\OwnerGlobalPanelService;
use App\Domains\Company\OwnerUserManagementService;
use App\Domains\Company\OwnerUserProvisioningService;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Owner\Concerns\AuthorizesOwnerPanel;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Cross-company membership listing and global user create for Customer Owners.
 */
class OwnerGlobalUsersController extends Controller
{
    use AuthorizesOwnerPanel;

    public function __construct(
        private readonly OwnerGlobalPanelService $panel,
        private readonly OwnerUserProvisioningService $provisioning,
        private readonly OwnerUserManagementService $userManagement,
    ) {}

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $this->panel->assertOwnsAtLeastOneCompany($user);

        $search = trim((string) $request->query('q', ''));
        $status = (string) $request->query('status', 'active');
        $companyId = $request->query('company');
        $companyId = is_string($companyId) ? $companyId : null;

        $paginator = $this->panel->paginateOwnedMemberships(
            $user,
            $companyId,
            $search,
            $status,
        );

        return Inertia::render('owner/users/all', [
            'filters' => [
                'q' => $search,
                'status' => $status,
                'company' => $companyId ?? '',
            ],
            'companyOptions' => $this->panel->ownedCompanyFilterOptions($user),
            'memberships' => [
                'data' => $paginator->getCollection()->map(
                    fn (CompanyMembership $membership): array => $this->panel->presentMembershipRow($membership),
                )->values(),
                'links' => $paginator->linkCollection()->toArray(),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'total' => $paginator->total(),
                ],
            ],
            'links' => [
                'index' => route('owner.users.all'),
                'companies' => route('owner.companies.index'),
                'create' => route('owner.users.create.global'),
            ],
            'canManage' => true,
        ]);
    }

    public function createGlobal(Request $request): Response|RedirectResponse
    {
        $user = $this->authorizeOwnerIdentity($request);
        $companyOptions = $this->eligibleCompanyOptions($user);

        if ($companyOptions === []) {
            return redirect()
                ->route('owner.companies.create')
                ->with('info', 'Create a company before creating users.');
        }

        $requestedId = $request->query('company');
        $requestedId = is_string($requestedId) && $requestedId !== '' ? $requestedId : null;

        if ($requestedId !== null && ! collect($companyOptions)->contains(fn (array $row): bool => $row['id'] === $requestedId)) {
            abort(403, 'You do not own the selected company.');
        }

        $preselectedCompanyId = $requestedId;
        if ($preselectedCompanyId === null && count($companyOptions) === 1) {
            $preselectedCompanyId = $companyOptions[0]['id'];
        }

        return Inertia::render('owner/users/create', [
            'preselectedCompanyId' => $preselectedCompanyId,
            'companyOptions' => $companyOptions,
            'customerRoles' => $this->provisioning->assignableCustomerRoles(),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
            'links' => [
                'index' => route('owner.users.all'),
                'store' => route('owner.users.store.global'),
                'create' => route('owner.users.create.global'),
            ],
        ]);
    }

    public function manage(Request $request, User $user): Response
    {
        $owner = $this->authorizeOwnerIdentity($request);
        $workspace = $this->userManagement->presentManagedUser($owner, $user);

        return Inertia::render('owner/users/manage', [
            ...$workspace,
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
            'links' => [
                'index' => route('owner.users.all'),
                'create' => route('owner.users.create.global'),
                'assign_company' => route('owner.users.assign-company', ['user' => $user]),
                'update_profile' => route('owner.users.manage.profile', ['user' => $user]),
                'deactivate' => route('owner.users.manage.deactivate', ['user' => $user]),
                'reactivate' => route('owner.users.manage.reactivate', ['user' => $user]),
                'invalidate_sessions' => route('owner.users.manage.invalidate-sessions', ['user' => $user]),
            ],
        ]);
    }

    public function assignCompanyForm(Request $request, User $user): Response
    {
        $owner = $this->authorizeOwnerIdentity($request);
        $this->panel->assertOwnsAtLeastOneCompany($owner);
        $this->userManagement->assertOwnerCanManageUser($owner, $user);

        $workspace = $this->userManagement->presentManagedUser($owner, $user);

        $assignedCompanyIds = CompanyMembership::query()
            ->where('user_id', $user->id)
            ->whereNull('deactivated_at')
            ->whereNull('deleted_at')
            ->pluck('company_id')
            ->all();

        $ownerManagedCompanyIds = Company::query()
            ->where('owner_user_id', $user->id)
            ->whereNull('deleted_at')
            ->pluck('id')
            ->all();

        $excludedCompanyIds = array_values(array_unique([
            ...$assignedCompanyIds,
            ...$ownerManagedCompanyIds,
        ]));

        $companyOptions = array_values(array_filter(
            $this->eligibleCompanyOptions($owner),
            fn (array $row): bool => ! in_array($row['id'], $excludedCompanyIds, true),
        ));

        return Inertia::render('owner/users/assign-company', [
            'targetUser' => $workspace['user'],
            'assignedCompanies' => $workspace['memberships'],
            'companyOptions' => $companyOptions,
            'customerRoles' => $this->provisioning->assignableCustomerRoles(),
            'links' => [
                'back' => route('owner.users.manage', ['user' => $user]),
                'index' => route('owner.users.all'),
                'store' => route('owner.users.assign-company.store', ['user' => $user]),
            ],
        ]);
    }

    public function storeCompanyAssignment(Request $request, User $user): RedirectResponse
    {
        $owner = $this->authorizeOwnerIdentity($request);
        $this->panel->assertOwnsAtLeastOneCompany($owner);
        $this->userManagement->assertOwnerCanManageUser($owner, $user);

        $validated = $request->validate([
            'companies' => ['required', 'array', 'min:1'],
            'companies.*.company_id' => ['required', 'uuid'],
            'companies.*.assignments' => ['required', 'array', 'min:1'],
            'companies.*.assignments.*.branch_id' => ['required', 'uuid'],
            'companies.*.assignments.*.role_id' => ['required', 'uuid'],
        ]);

        try {
            $result = $this->provisioning->assignCompaniesToExistingUser(
                $owner,
                $user,
                $validated['companies'],
                'Owner company assignment',
            );
        } catch (CompanyDomainException|InvalidArgumentException $e) {
            throw ValidationException::withMessages(['companies' => $e->getMessage()]);
        }

        $message = $result['messages'] !== [] ? implode(' ', $result['messages']) : 'Company access assigned.';

        return redirect()
            ->route('owner.users.manage', ['user' => $user])
            ->with('success', $message);
    }

    public function updateProfile(Request $request, User $user): RedirectResponse
    {
        $owner = $this->authorizeOwnerIdentity($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'remark' => ['required', 'string', 'max:2000'],
            'password' => ['nullable', 'required_with:password_confirmation', 'string', 'confirmed', Password::defaults()],
            'password_confirmation' => ['nullable', 'required_with:password', 'string'],
        ]);

        $password = isset($validated['password']) && is_string($validated['password']) && $validated['password'] !== ''
            ? $validated['password']
            : null;

        try {
            $this->userManagement->updateProfile(
                $owner,
                $user,
                $validated['name'],
                $validated['remark'],
                $password,
            );
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['remark' => $e->getMessage()]);
        }

        return redirect()
            ->route('owner.users.manage', ['user' => $user])
            ->with('success', $password !== null ? 'User profile and password updated.' : 'User profile updated.');
    }

    public function deactivateAccount(Request $request, User $user): RedirectResponse
    {
        $owner = $this->authorizeOwnerIdentity($request);

        $validated = $request->validate([
            'remark' => ['required', 'string', 'max:2000'],
        ]);

        try {
            $this->userManagement->deactivateAccount($owner, $user, $validated['remark']);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['remark' => $e->getMessage()]);
        }

        return redirect()
            ->route('owner.users.manage', ['user' => $user])
            ->with('success', 'User account deactivated.');
    }

    public function reactivateAccount(Request $request, User $user): RedirectResponse
    {
        $owner = $this->authorizeOwnerIdentity($request);

        $validated = $request->validate([
            'remark' => ['required', 'string', 'max:2000'],
        ]);

        try {
            $this->userManagement->reactivateAccount($owner, $user, $validated['remark']);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['remark' => $e->getMessage()]);
        }

        return redirect()
            ->route('owner.users.manage', ['user' => $user])
            ->with('success', 'User account reactivated.');
    }

    public function invalidateSessions(Request $request, User $user): RedirectResponse
    {
        $owner = $this->authorizeOwnerIdentity($request);

        $validated = $request->validate([
            'remark' => ['required', 'string', 'max:2000'],
        ]);

        try {
            $this->userManagement->invalidateSessions($owner, $user, $validated['remark']);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['remark' => $e->getMessage()]);
        }

        return redirect()
            ->route('owner.users.manage', ['user' => $user])
            ->with('success', 'Active sessions invalidated.');
    }

    public function storeGlobal(Request $request): RedirectResponse
    {
        $user = $this->authorizeOwnerIdentity($request);
        $this->panel->assertOwnsAtLeastOneCompany($user);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'confirmed', Password::defaults()],
            'companies' => ['required', 'array', 'min:1'],
            'companies.*.company_id' => ['required', 'uuid'],
            'companies.*.assignments' => ['required', 'array', 'min:1'],
            'companies.*.assignments.*.branch_id' => ['required', 'uuid'],
            'companies.*.assignments.*.role_id' => ['required', 'uuid'],
        ]);

        try {
            $result = $this->provisioning->provision(
                $user,
                $validated['email'],
                $validated['name'],
                $validated['companies'],
                'Owner user access grant',
                $validated['password'],
            );
        } catch (CompanyDomainException|InvalidArgumentException $e) {
            throw ValidationException::withMessages(['email' => $e->getMessage()]);
        }

        $message = $result['messages'] !== [] ? implode(' ', $result['messages']) : 'User access updated.';

        $companyFilter = $validated['companies'][0]['company_id'] ?? null;

        return redirect()
            ->route('owner.users.all', array_filter([
                'company' => is_string($companyFilter) ? $companyFilter : null,
            ]))
            ->with('success', $message);
    }

    /**
     * @return list<array{
     *     id: string,
     *     name: string,
     *     status: string,
     *     available_user_capacity: int,
     *     branches: list<array{id: string, name: string}>
     * }>
     */
    private function eligibleCompanyOptions(User $user): array
    {
        $companies = Company::query()
            ->where('owner_user_id', $user->id)
            ->whereNull('deleted_at')
            ->whereNull('deactivated_at')
            ->orderBy('name')
            ->get();

        if ($companies->isEmpty()) {
            return [];
        }

        $capacities = $this->provisioning->seatCapacitySnapshots($companies);
        $branchesByCompany = Branch::query()
            ->whereIn('company_id', $companies->pluck('id')->all())
            ->whereNull('deactivated_at')
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'company_id', 'name'])
            ->groupBy('company_id');

        /** @var list<array{id: string, name: string, status: string, available_user_capacity: int, branches: list<array{id: string, name: string}>}> $options */
        $options = [];

        foreach ($companies as $company) {
            $capacity = $capacities[$company->id] ?? ['available_user_capacity' => 0];
            $branches = array_values($branchesByCompany
                ->get($company->id, collect())
                ->map(fn (Branch $branch): array => [
                    'id' => $branch->id,
                    'name' => $branch->name,
                ])
                ->all());

            $options[] = [
                'id' => $company->id,
                'name' => $company->name,
                'status' => 'Active',
                'available_user_capacity' => (int) $capacity['available_user_capacity'],
                'branches' => $branches,
            ];
        }

        return $options;
    }
}
