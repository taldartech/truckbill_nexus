<?php

namespace App\Http\Controllers\Workspace;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Company\Exceptions\CompanyAccessException;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Support\Workspace\SafeInternalRedirect;
use App\Support\Workspace\WorkspaceSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Explicit, CSRF-protected workspace context switches.
 * Company/branch come from route model binding — never request body tenant IDs.
 */
class WorkspaceContextController extends Controller
{
    public function __construct(
        private readonly CompanyAccessService $access,
    ) {}

    public function company(Request $request, Company $company): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'redirect' => ['nullable', 'string', 'max:500'],
        ]);

        if (! $this->access->isCompanyOwner($user, $company)) {
            abort(403, 'Only the designated company owner may open Owner Panel company resources.');
        }

        if (WorkspaceSession::hasBranch($request)) {
            abort(409, 'Exit the current branch before opening the Owner Panel.');
        }

        return redirect()->to(SafeInternalRedirect::normalize(
            $validated['redirect'] ?? null,
            SafeInternalRedirect::route('owner.companies.settings', ['company' => $company]),
        ));
    }

    public function branch(Request $request, Company $company, Branch $branch): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validate([
            'redirect' => ['nullable', 'string', 'max:500'],
        ]);

        if ($branch->company_id !== $company->id) {
            abort(404);
        }

        $activeBranchId = WorkspaceSession::branchId($request);
        if ($activeBranchId !== null && $activeBranchId !== $branch->id) {
            abort(409, 'Exit the current branch before entering another.');
        }

        try {
            $this->access->activateContext($user, $company, $branch);
        } catch (CompanyAccessException) {
            abort(403, 'Branch access denied.');
        }

        WorkspaceSession::enterBranch($request, $branch->id);

        return redirect()->to(SafeInternalRedirect::normalize(
            $validated['redirect'] ?? null,
            SafeInternalRedirect::route('dashboard'),
        ));
    }

    public function clear(Request $request): RedirectResponse
    {
        WorkspaceSession::clear($request);

        return redirect()->route('workspace.landing');
    }

    /**
     * Exit Branch — owners return to Owner Panel. Employees must not gain Owner Panel access.
     */
    public function leaveBranch(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $ownsCompany = Company::query()
            ->where('owner_user_id', $user->id)
            ->whereNull('deleted_at')
            ->exists();

        if (! $ownsCompany) {
            abort(403, 'Only a company owner may exit to the Owner Panel.');
        }

        $intended = $request->input('intended');
        $auditPath = null;
        if (is_string($intended) && trim($intended) !== '') {
            $path = SafeInternalRedirect::normalize($intended, '/dashboard');
            $onlyPath = parse_url($path, PHP_URL_PATH);
            if (
                ! is_string($onlyPath)
                || ($onlyPath !== '/audit-logs' && ! str_starts_with($onlyPath, '/audit-logs/'))
            ) {
                throw ValidationException::withMessages([
                    'redirect' => 'Leave-branch intended redirect must target Owner audit logs.',
                ]);
            }
            $auditPath = $path;
        }

        WorkspaceSession::clear($request);

        if ($auditPath !== null) {
            return redirect()->to($auditPath);
        }

        return redirect()->route('dashboard');
    }
}
