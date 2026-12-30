<?php

namespace App\Http\Controllers;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Company\Exceptions\CompanyAccessException;
use App\Http\Controllers\Branch\BranchDashboardController;
use App\Http\Controllers\Owner\OwnerHomeController;
use App\Http\Controllers\Workspace\WorkspaceLandingController;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Support\Workspace\WorkspaceSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Single /dashboard entry. Panel identity comes from session context, not the URL.
 */
class DashboardController extends Controller
{
    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly OwnerHomeController $ownerHome,
        private readonly BranchDashboardController $branchDashboard,
        private readonly WorkspaceLandingController $workspaceLanding,
    ) {}

    public function __invoke(Request $request): Response|RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->isInternal()) {
            return Inertia::render('dashboard');
        }

        if (! $user->isCustomer() || ! $user->isActive()) {
            return redirect()->route('workspace.no-access');
        }

        if (WorkspaceSession::hasBranch($request)) {
            $branch = WorkspaceSession::branch($request);
            $company = $branch instanceof Branch
                ? Company::query()->whereKey($branch->company_id)->whereNull('deleted_at')->first()
                : null;

            if ($branch instanceof Branch && $company !== null) {
                try {
                    $this->access->activateContext($user, $company, $branch);

                    return ($this->branchDashboard)($request, $company, $branch);
                } catch (CompanyAccessException) {
                    WorkspaceSession::clear($request);
                }
            } else {
                WorkspaceSession::clear($request);
            }
        }

        $ownsCompany = Company::query()
            ->where('owner_user_id', $user->id)
            ->whereNull('deleted_at')
            ->exists();

        if ($ownsCompany) {
            return ($this->ownerHome)($request);
        }

        return ($this->workspaceLanding)($request);
    }
}
