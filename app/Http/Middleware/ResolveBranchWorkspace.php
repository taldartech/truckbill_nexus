<?php

namespace App\Http\Middleware;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Company\Exceptions\CompanyAccessException;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Support\Workspace\WorkspaceSession;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolve Company + Branch from the session branch ID and inject route parameters
 * so Branch Panel controllers keep type-hinted models without UUIDs in the URL.
 */
final class ResolveBranchWorkspace
{
    public function __construct(
        private readonly CompanyAccessService $access,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        /** @var User|null $user */
        $user = $request->user();
        if ($user === null || ! $user->isCustomer() || ! $user->isActive()) {
            abort(403, 'Branch Panel requires an active Customer identity.');
        }

        $branchId = WorkspaceSession::branchId($request);
        if ($branchId === null) {
            return $this->missingContext($request, $user);
        }

        $branch = Branch::query()->whereKey($branchId)->whereNull('deleted_at')->first();
        $company = $branch instanceof Branch
            ? Company::query()->whereKey($branch->company_id)->whereNull('deleted_at')->first()
            : null;

        if (! $branch instanceof Branch || $company === null) {
            WorkspaceSession::clear($request);

            return $this->missingContext($request, $user);
        }

        try {
            $this->access->activateContext($user, $company, $branch);
        } catch (CompanyAccessException) {
            WorkspaceSession::clear($request);

            return $this->missingContext($request, $user);
        }

        if (! $request->isMethodSafe() && ! WorkspaceSession::matchesSubmittedVersion($request)) {
            abort(409, 'Workspace context changed in another tab. Reload and try again.');
        }

        $route = $request->route();
        if ($route !== null) {
            $route->setParameter('company', $company);
            $route->setParameter('branch', $branch);
        }

        WorkspaceSession::syncBranch($request, $branch->id);

        return $next($request);
    }

    private function missingContext(Request $request, User $user): Response
    {
        Log::notice('branch_workspace_context_missing', [
            'correlation_id' => $request->attributes->get('correlation_id'),
            'user_id' => $user->id,
            'route' => $request->route()?->getName(),
            'method' => $request->method(),
            'has_branch' => WorkspaceSession::branchId($request) !== null,
            'redirect_reason' => 'missing_branch_workspace_context',
        ]);

        if ($request->isMethodSafe() && ! $request->expectsJson()) {
            $ownsCompany = Company::query()
                ->where('owner_user_id', $user->id)
                ->whereNull('deleted_at')
                ->exists();

            if ($ownsCompany) {
                return redirect()
                    ->route('dashboard')
                    ->with('error', 'Enter a branch to continue.');
            }

            return redirect()
                ->route('workspace.landing')
                ->with('error', 'Select a branch to continue.');
        }

        abort(409, 'Branch workspace context is required.');
    }
}
