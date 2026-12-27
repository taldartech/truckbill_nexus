<?php

namespace App\Http\Controllers\Branch;

use App\Domains\Company\BranchDashboardService;
use App\Domains\Company\CompanyAccessService;
use App\Domains\Company\DashboardFilter;
use App\Domains\Company\Exceptions\CompanyAccessException;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Support\Workspace\WorkspaceSession;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class BranchDashboardController extends Controller
{
    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly ?CompanyCapabilityResolver $capabilities = null,
        private readonly BranchDashboardService $dashboard = new BranchDashboardService,
    ) {}

    private function capabilities(): CompanyCapabilityResolver
    {
        return $this->capabilities ?? app(CompanyCapabilityResolver::class);
    }

    public function __invoke(Request $request, Company $company, Branch $branch): Response
    {
        if ($branch->company_id !== $company->id) {
            abort(404);
        }

        /** @var User $user */
        $user = $request->user();

        try {
            $this->access->activateContext($user, $company, $branch);
        } catch (CompanyAccessException) {
            abort(403, 'Branch Panel access denied.');
        }

        if (! $this->access->canViewBranchOperationsPanel($user, $company, $branch, $this->authorizer)) {
            abort(403, 'Not authorized to view Branch Panel.');
        }

        WorkspaceSession::syncBranch($request, $branch->id);

        $filter = DashboardFilter::fromRequest($request, $company);
        $insights = $this->dashboard->forBranch($company, $branch, $user, $filter->period, $filter);
        $nav = $this->capabilities()->navigationForUser($user, $company, $branch, $this->authorizer, $this->access);

        return Inertia::render('branch/dashboard', [
            'branch' => [
                'id' => $branch->id,
                'name' => $branch->name,
                'status' => $branch->isActive() ? 'Active' : 'Deactivated',
            ],
            'insights' => $insights,
            'links' => [
                'settings' => route('branch.settings', absolute: false),
                'create_bilty' => $nav['create_bilty'] && $branch->isActive()
                    ? route('branch.lorry-receipts.create', absolute: false)
                    : null,
            ],
        ]);
    }
}
