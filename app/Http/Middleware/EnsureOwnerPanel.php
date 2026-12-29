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
use Symfony\Component\HttpFoundation\Response;

/**
 * Owner Panel is available only when no valid Branch Panel session is active.
 */
final class EnsureOwnerPanel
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
            abort(403, 'Owner Panel requires an active Customer identity.');
        }

        if (! Company::query()->where('owner_user_id', $user->id)->whereNull('deleted_at')->exists()) {
            abort(403, 'Owner Panel management requires company ownership.');
        }

        if (WorkspaceSession::hasBranch($request)) {
            $branch = WorkspaceSession::branch($request);
            $company = $branch instanceof Branch
                ? Company::query()->whereKey($branch->company_id)->whereNull('deleted_at')->first()
                : null;

            $valid = false;
            if ($branch instanceof Branch && $company !== null) {
                try {
                    $this->access->activateContext($user, $company, $branch);
                    $valid = true;
                } catch (CompanyAccessException) {
                    $valid = false;
                }
            }

            if ($valid) {
                abort(403, 'Exit the current branch before opening the Owner Panel.');
            }

            WorkspaceSession::clear($request);
        }

        if (! $request->isMethodSafe() && ! WorkspaceSession::matchesSubmittedVersion($request)) {
            abort(409, 'Workspace context changed in another tab. Reload and try again.');
        }

        return $next($request);
    }
}
