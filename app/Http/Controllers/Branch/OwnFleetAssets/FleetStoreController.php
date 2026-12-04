<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branch\OwnFleetAssets;

use App\Domains\Company\CompanyAccessService;
use App\Domains\OwnFleetAssets\Inventory\FleetStoreService;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyMembership;
use App\Models\FleetStore;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class FleetStoreController extends Controller
{
    use AuthorizesBranchPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer,
        private readonly FleetStoreService $stores,
    ) {}

    public function index(Request $request, Company $company, Branch $branch): Response
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanView($actor, $company, $branch);

        $filters = [
            'search' => $request->string('search')->toString(),
            'active_only' => $request->boolean('active_only'),
        ];

        $stores = $this->stores->listAccessible($actor, $company, $branch, $filters);

        $branches = Branch::query()
            ->where('company_id', $company->id)
            ->whereNull('deactivated_at')
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(static fn (Branch $b): array => ['id' => $b->id, 'name' => $b->name])
            ->values()
            ->all();

        $memberUserIds = CompanyMembership::query()
            ->where('company_id', $company->id)
            ->whereNull('deactivated_at')
            ->pluck('user_id')
            ->push((int) $company->owner_user_id)
            ->unique()
            ->values()
            ->all();

        $users = User::query()
            ->whereIn('id', $memberUserIds)
            ->orderBy('name')
            ->get(['id', 'name', 'email'])
            ->map(static fn (User $u): array => [
                'id' => (int) $u->id,
                'name' => $u->name,
                'email' => $u->email,
            ])
            ->values()
            ->all();

        $canManage = $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_STORE_MANAGE, $company, $branch);

        return Inertia::render('branch/fleet/inventory/stores/index', [
            'company' => $this->companyPayload($company),
            'branch' => $this->branchPayload($branch),
            'permissions' => [
                'can_manage' => $canManage,
            ],
            'filters' => $filters,
            'stores' => $stores->map(function (FleetStore $store): array {
                return [
                    'id' => $store->id,
                    'store_code' => $store->store_code,
                    'name' => $store->name,
                    'branch_id' => $store->branch_id,
                    'branch_name' => $store->branch !== null ? $store->branch->name : 'Company Shared',
                    'location' => $store->location,
                    'responsible_user_id' => $store->responsible_user_id,
                    'responsible_name' => $store->responsibleUser !== null ? $store->responsibleUser->name : $store->responsible_name,
                    'is_active' => (bool) $store->is_active,
                    'links' => [
                        'update' => route('branch.fleet.stores.update', ['store' => $store], absolute: false),
                        'destroy' => route('branch.fleet.stores.destroy', ['store' => $store], absolute: false),
                    ],
                ];
            })->values()->all(),
            'branches' => $branches,
            'users' => $users,
            'storeRoute' => route('branch.fleet.stores.store', absolute: false),
        ]);
    }

    public function store(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanManage($actor, $company, $branch);

        $validated = $request->validate([
            'store_code' => ['required', 'string', 'max:40'],
            'name' => ['required', 'string', 'max:120'],
            'store_branch_id' => ['nullable', 'uuid'],
            'location' => ['nullable', 'string', 'max:255'],
            'responsible_user_id' => ['nullable', 'integer'],
            'responsible_name' => ['nullable', 'string', 'max:120'],
            'is_active' => ['sometimes', 'boolean'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ]);

        $this->stores->create($actor, $company, $branch, [
            ...$validated,
            'branch_id' => $validated['store_branch_id'] ?? null,
        ]);

        return back()->with('success', 'Store created.');
    }

    public function update(Request $request, FleetStore $store, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanManage($actor, $company, $branch);

        if ($store->company_id !== $company->id) {
            abort(404);
        }

        $validated = $request->validate([
            'store_code' => ['required', 'string', 'max:40'],
            'name' => ['required', 'string', 'max:120'],
            'store_branch_id' => ['nullable', 'uuid'],
            'location' => ['nullable', 'string', 'max:255'],
            'responsible_user_id' => ['nullable', 'integer'],
            'responsible_name' => ['nullable', 'string', 'max:120'],
            'is_active' => ['sometimes', 'boolean'],
            'remark' => ['required', 'string', 'max:500'],
        ]);

        $this->stores->update($actor, $company, $branch, $store, [
            ...$validated,
            'branch_id' => $validated['store_branch_id'] ?? null,
        ], (string) $validated['remark']);

        return back()->with('success', 'Store updated.');
    }

    public function destroy(Request $request, FleetStore $store, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        $this->assertCanManage($actor, $company, $branch);

        if ($store->company_id !== $company->id) {
            abort(404);
        }

        $validated = $request->validate([
            'remark' => ['required', 'string', 'max:500'],
        ]);

        $this->stores->softDelete($actor, $company, $branch, $store, (string) $validated['remark']);

        return back()->with('success', 'Store deleted.');
    }

    private function assertCanView(User $actor, Company $company, Branch $branch): void
    {
        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_INVENTORY_VIEW, $company, $branch)
            && ! $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_STORE_MANAGE, $company, $branch)) {
            abort(403);
        }
    }

    private function assertCanManage(User $actor, Company $company, Branch $branch): void
    {
        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_STORE_MANAGE, $company, $branch)) {
            abort(403);
        }
    }
}
