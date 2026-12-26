<?php

namespace App\Http\Middleware;

use App\Models\Branch;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Deactivated branches remain available to the Company Owner for resolving existing work.
 * New operational documents cannot be started while the branch is deactivated.
 */
final class DenyNewOperationsOnDeactivatedBranch
{
    /**
     * @var list<string>
     */
    private const BLOCKED_ROUTE_NAMES = [
        'branch.lorry-receipts.create',
        'branch.lorry-receipts.store',
        'branch.partload.bilties.create',
        'branch.partload.bilties.store',
        'branch.enquiries.create',
        'branch.enquiries.store',
        'branch.enquiries.convert',
    ];

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $branch = $request->route('branch');
        if (! $branch instanceof Branch || $branch->isActive()) {
            return $next($request);
        }

        $routeName = $request->route()?->getName();
        if (is_string($routeName) && in_array($routeName, self::BLOCKED_ROUTE_NAMES, true)) {
            abort(403, 'This branch is deactivated. New transactions cannot be created. Complete or cancel existing work, or reactivate the branch.');
        }

        return $next($request);
    }
}
