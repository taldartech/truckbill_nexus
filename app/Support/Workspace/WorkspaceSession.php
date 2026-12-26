<?php

namespace App\Support\Workspace;

use App\Models\Branch;
use Illuminate\Http\Request;

/**
 * Server-managed branch workspace context.
 *
 * The selected branch ID is the only operational tenant key. Company is always
 * resolved from that branch. Owner Panel administration does not store a company
 * in session. Never accept client-supplied tenant IDs as authority.
 *
 * CONTEXT_VERSION supports multi-tab stale-context rejection on mutations.
 */
final class WorkspaceSession
{
    public const COMPANY_KEY = 'workspace.company_id';

    public const BRANCH_KEY = 'workspace.branch_id';

    public const VERSION_KEY = 'workspace.context_version';

    /**
     * Enter Branch Panel. Company is derived from the branch; it is not stored
     * as an independent session authority.
     */
    public static function enterBranch(Request $request, string $branchId): void
    {
        $request->session()->forget(self::COMPANY_KEY);
        $request->session()->put(self::BRANCH_KEY, $branchId);
        $request->attributes->remove('workspace.resolved_branch');
        self::bumpVersion($request);
    }

    /**
     * Persist branch only when the active context actually changes.
     * Ordinary GET navigation must not bump context_version.
     */
    public static function syncBranch(Request $request, string $branchId): void
    {
        if (self::branchId($request) === $branchId) {
            $request->session()->forget(self::COMPANY_KEY);

            return;
        }

        self::enterBranch($request, $branchId);
    }

    public static function companyId(Request $request): ?string
    {
        return self::branch($request)?->company_id;
    }

    public static function branchId(Request $request): ?string
    {
        $value = $request->session()->get(self::BRANCH_KEY);

        return is_string($value) && $value !== '' ? $value : null;
    }

    public static function branch(Request $request): ?Branch
    {
        $branchId = self::branchId($request);
        if ($branchId === null) {
            return null;
        }

        $cached = $request->attributes->get('workspace.resolved_branch');
        if ($cached instanceof Branch && $cached->id === $branchId) {
            return $cached;
        }

        $branch = Branch::query()->whereKey($branchId)->whereNull('deleted_at')->first();
        if ($branch instanceof Branch) {
            $request->attributes->set('workspace.resolved_branch', $branch);
        }

        return $branch;
    }

    public static function hasBranch(Request $request): bool
    {
        return self::branchId($request) !== null;
    }

    public static function version(Request $request): int
    {
        return (int) $request->session()->get(self::VERSION_KEY, 0);
    }

    public static function bumpVersion(Request $request): void
    {
        $request->session()->put(self::VERSION_KEY, self::version($request) + 1);
    }

    public static function clear(Request $request): void
    {
        $request->session()->forget([self::COMPANY_KEY, self::BRANCH_KEY]);
        $request->attributes->remove('workspace.resolved_branch');
        self::bumpVersion($request);
    }

    /**
     * Compare client-submitted context version with the session (multi-tab safety).
     */
    public static function matchesSubmittedVersion(Request $request): bool
    {
        $submitted = $request->header('X-Workspace-Context-Version');
        if ($submitted === null || $submitted === '') {
            $submitted = $request->input('_workspace_context_version');
        }

        if ($submitted === null || $submitted === '') {
            // Allow uninstrumented clients during rollout; instrumented clients
            // that send a version are protected against multi-tab races.
            return true;
        }

        return (int) $submitted === self::version($request);
    }
}
