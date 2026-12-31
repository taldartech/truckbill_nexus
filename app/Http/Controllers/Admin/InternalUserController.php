<?php

namespace App\Http\Controllers\Admin;

use App\Domains\Identity\Exceptions\LastSuperAdminProtectedException;
use App\Domains\Identity\InternalUserAdministrationService;
use App\Domains\Rbac\Enums\PermissionDomain;
use App\Domains\Rbac\Exceptions\RbacAuthorizationException;
use App\Domains\Rbac\Exceptions\RbacDomainException;
use App\Domains\Rbac\InternalAuthorization;
use App\Domains\Rbac\InternalSystemRoles;
use App\Domains\Rbac\PermissionCodes;
use App\Http\Controllers\Controller;
use App\Models\InternalRoleAssignment;
use App\Models\Role;
use App\Models\User;
use App\Support\Database\CaseInsensitiveLike;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Internal Team user administration (Users module).
 * Customer identities are managed under company lifecycle — not here.
 */
class InternalUserController extends Controller
{
    public function __construct(
        private readonly InternalUserAdministrationService $users = new InternalUserAdministrationService,
    ) {}

    public function index(Request $request): Response
    {
        $actor = app(InternalAuthorization::class)->authorizeAnyOrAbort($request, [
            PermissionCodes::INTERNAL_USERS_VIEW,
            PermissionCodes::INTERNAL_USERS_MANAGE,
            PermissionCodes::INTERNAL_USERS_EDIT,
        ]);

        $search = trim($request->string('q')->toString());
        $status = trim($request->string('status')->toString());
        $roleFilter = trim($request->string('role')->toString());
        if ($status === '') {
            $status = 'all';
        }
        if ($roleFilter === '') {
            $roleFilter = 'all';
        }

        $query = User::query()
            ->internal()
            ->orderBy('email');

        if ($search !== '') {
            CaseInsensitiveLike::whereAnyContains($query, ['name', 'email'], $search);
        }

        if ($status === 'active') {
            $query->active();
        } elseif ($status === 'inactive' || $status === 'deactivated') {
            $query->deactivated();
        }

        if ($roleFilter === 'super_admin' || $roleFilter === InternalSystemRoles::SUPER_ADMIN) {
            $query->superAdmins();
        } elseif ($roleFilter !== 'all') {
            $role = Role::query()
                ->where('domain', PermissionDomain::Internal)
                ->where(function ($builder) use ($roleFilter): void {
                    $builder->where('id', $roleFilter)->orWhere('slug', $roleFilter);
                })
                ->first();

            $query->whereIn('id', InternalRoleAssignment::query()
                ->whereNull('deactivated_at')
                ->where('role_id', $role instanceof Role ? $role->id : $roleFilter)
                ->select('user_id'));
        }

        $users = $query->paginate(25)->withQueryString();

        $roleNamesByUserId = $this->activeRoleNamesForUsers(
            $users->getCollection()->map(fn (User $user): int => (int) $user->id)->all()
        );
        $roleIdsByUserId = $this->activeRoleIdsForUsers(
            $users->getCollection()->map(fn (User $user): int => (int) $user->id)->all()
        );

        $roles = $this->assignableRoles($actor);

        return Inertia::render('admin/internal-users/index', [
            'users' => $users->getCollection()->map(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role_id' => $roleIdsByUserId[$user->id] ?? null,
                'role_name' => $roleNamesByUserId[$user->id] ?? '—',
                'is_super_admin' => $user->isSuperAdmin(),
                'is_active' => $user->isActive(),
                'deactivated_at' => $user->deactivated_at?->toIso8601String(),
                'show_url' => route('admin.identities.show', $user),
                'edit_url' => route('admin.internal-users.edit', $user),
                'deactivate_url' => route('admin.internal-users.deactivate', $user),
                'reactivate_url' => route('admin.internal-users.reactivate', $user),
                'delete_url' => route('admin.internal-users.destroy', $user),
                'can_edit' => $this->users->canEdit($actor),
                'can_manage_lifecycle' => $this->users->canManageLifecycle($actor) && (int) $actor->id !== (int) $user->id,
            ])->values()->all(),
            'roles' => $roles,
            'filters' => [
                'q' => $search,
                'status' => $status,
                'role' => $roleFilter,
            ],
            'store_url' => route('admin.internal-users.store'),
            'can_create' => $actor->isSuperAdmin()
                || app(InternalAuthorization::class)->allows($actor, PermissionCodes::INTERNAL_USERS_CREATE)
                || app(InternalAuthorization::class)->allows($actor, PermissionCodes::INTERNAL_USERS_MANAGE),
            'urls' => [
                'index' => route('admin.internal-users.index'),
            ],
            'pagination' => [
                'current_page' => $users->currentPage(),
                'last_page' => $users->lastPage(),
                'total' => $users->total(),
                'per_page' => $users->perPage(),
            ],
            'note' => 'Internal Team users only. Customer Owners and Customer Users are managed under Customer identities and company administration.',
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $actor = app(InternalAuthorization::class)->authorizeAnyOrAbort($request, [
            PermissionCodes::INTERNAL_USERS_CREATE,
            PermissionCodes::INTERNAL_USERS_MANAGE,
        ]);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::defaults()],
            'role_id' => ['required', 'uuid', 'exists:roles,id'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        try {
            $this->users->create($actor, [
                'name' => $validated['name'],
                'email' => $validated['email'],
                'password' => $validated['password'],
                'role_id' => $validated['role_id'],
                'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : true,
            ]);
        } catch (RbacAuthorizationException|RbacDomainException|LastSuperAdminProtectedException|InvalidArgumentException $e) {
            throw ValidationException::withMessages(['email' => $e->getMessage()]);
        }

        return redirect()
            ->route('admin.internal-users.index')
            ->with('success', 'Internal Team user created.');
    }

    public function edit(Request $request, User $user): Response
    {
        $actor = $request->user();
        if (! $actor instanceof User || ! $this->users->canEdit($actor)) {
            abort(403, 'You are not authorized to edit Internal users.');
        }
        if (! $user->isInternal() || $user->trashed()) {
            abort(404);
        }

        $roleId = InternalRoleAssignment::query()
            ->where('user_id', $user->id)
            ->whereNull('deactivated_at')
            ->value('role_id');

        return Inertia::render('admin/internal-users/edit', [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role_id' => $roleId,
                'is_active' => $user->isActive(),
                'is_self' => (int) $actor->id === (int) $user->id,
            ],
            'can_manage_lifecycle' => $this->users->canManageLifecycle($actor),
            'roles' => $this->assignableRoles($actor),
            'update_url' => route('admin.internal-users.update', $user),
            'index_url' => route('admin.internal-users.index'),
        ]);
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $actor = $request->user();
        if (! $actor instanceof User || ! $this->users->canEdit($actor)) {
            abort(403, 'You are not authorized to edit Internal users.');
        }

        if (trim((string) $request->input('password', '')) === '') {
            $request->merge(['password' => null, 'password_confirmation' => null]);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'role_id' => ['required', 'uuid', 'exists:roles,id'],
            'password' => ['nullable', 'confirmed', Password::defaults()],
            'is_active' => ['required', 'boolean'],
        ]);

        try {
            $this->users->update($actor, $user, [
                'name' => $validated['name'],
                'email' => $validated['email'],
                'role_id' => $validated['role_id'],
                'password' => $validated['password'] ?? null,
                'is_active' => (bool) $validated['is_active'],
            ]);
        } catch (RbacAuthorizationException|RbacDomainException|LastSuperAdminProtectedException|InvalidArgumentException $e) {
            throw ValidationException::withMessages(['email' => $e->getMessage()]);
        }

        return redirect()
            ->route('admin.internal-users.index')
            ->with('success', 'Internal Team user updated.');
    }

    public function deactivate(Request $request, User $user): RedirectResponse
    {
        $actor = $request->user();
        if (! $actor instanceof User) {
            abort(403);
        }

        $validated = $request->validate([
            'remark' => ['required', 'string', 'max:1000'],
        ]);

        try {
            $this->users->deactivate($actor, $user, $validated['remark']);
        } catch (RbacAuthorizationException|RbacDomainException|LastSuperAdminProtectedException|InvalidArgumentException $e) {
            throw ValidationException::withMessages(['remark' => $e->getMessage()]);
        }

        return redirect()
            ->route('admin.internal-users.index')
            ->with('success', 'Internal Team user deactivated.');
    }

    public function reactivate(Request $request, User $user): RedirectResponse
    {
        $actor = $request->user();
        if (! $actor instanceof User) {
            abort(403);
        }

        $validated = $request->validate([
            'remark' => ['required', 'string', 'max:1000'],
        ]);

        try {
            $this->users->reactivate($actor, $user, $validated['remark']);
        } catch (RbacAuthorizationException|RbacDomainException|InvalidArgumentException $e) {
            throw ValidationException::withMessages(['remark' => $e->getMessage()]);
        }

        return redirect()
            ->route('admin.internal-users.index')
            ->with('success', 'Internal Team user reactivated.');
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        $actor = $request->user();
        if (! $actor instanceof User) {
            abort(403);
        }

        $validated = $request->validate([
            'remark' => ['required', 'string', 'max:1000'],
        ]);

        try {
            $this->users->delete($actor, $user, $validated['remark']);
        } catch (RbacAuthorizationException|RbacDomainException|LastSuperAdminProtectedException|InvalidArgumentException $e) {
            throw ValidationException::withMessages(['remark' => $e->getMessage()]);
        }

        return redirect()
            ->route('admin.internal-users.index')
            ->with('success', 'Internal Team user deleted.');
    }

    /**
     * @return list<array{id: string, name: string, slug: string}>
     */
    private function assignableRoles(User $actor): array
    {
        $roles = Role::query()
            ->where('domain', PermissionDomain::Internal)
            ->whereNull('deactivated_at')
            ->orderBy('name')
            ->get(['id', 'name', 'slug'])
            ->filter(fn (Role $role): bool => $actor->isSuperAdmin() || ! InternalSystemRoles::isSuperAdminSlug($role->slug))
            ->map(fn (Role $role): array => [
                'id' => $role->id,
                'name' => $role->name,
                'slug' => $role->slug,
            ])
            ->values()
            ->all();

        return array_values($roles);
    }

    /**
     * @param  array<int, int>  $userIds
     * @return array<int, string>
     */
    private function activeRoleNamesForUsers(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $assignments = InternalRoleAssignment::query()
            ->whereIn('user_id', $userIds)
            ->whereNull('deactivated_at')
            ->with('role:id,name')
            ->get();

        $map = [];
        foreach ($assignments as $assignment) {
            $name = $assignment->role?->name;
            if ($name === null) {
                continue;
            }
            $map[$assignment->user_id] = $name;
        }

        return $map;
    }

    /**
     * @param  array<int, int>  $userIds
     * @return array<int, string>
     */
    private function activeRoleIdsForUsers(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        return InternalRoleAssignment::query()
            ->whereIn('user_id', $userIds)
            ->whereNull('deactivated_at')
            ->pluck('role_id', 'user_id')
            ->all();
    }
}
