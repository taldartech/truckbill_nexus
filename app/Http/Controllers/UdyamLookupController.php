<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Ulip\Udyam\UdyamLookupService;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Support\Workspace\WorkspaceSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Authenticated Udyam review lookup. Company and branch come from the server session.
 * Company create has no workspace session yet, so a null company context is allowed.
 */
final class UdyamLookupController extends Controller
{
    public function __invoke(
        Request $request,
        UdyamLookupService $lookup,
        CompanyAccessService $access,
    ): JsonResponse {
        $user = $request->user();
        abort_unless($user instanceof User && $user->isCustomer() && $user->isActive(), 403);

        $validated = $request->validate([
            'udyam_no' => ['required', 'string', 'max:32'],
        ]);

        [$companyId, $branchId] = $this->context($request, $user, $access);

        $payload = $lookup->lookup($user, $validated['udyam_no'], $companyId, $branchId);
        if (($payload['status'] ?? '') === 'forbidden') {
            abort(403, (string) ($payload['message'] ?? 'Udyam lookup is not available for this account.'));
        }

        $status = ($payload['status'] ?? '') === 'invalid' ? 422 : 200;

        return response()->json($payload, $status);
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function context(Request $request, User $user, CompanyAccessService $access): array
    {
        $companyId = WorkspaceSession::companyId($request);
        $branchId = WorkspaceSession::branchId($request);

        if ($companyId === null) {
            return [null, null];
        }

        $company = Company::query()->whereKey($companyId)->whereNull('deleted_at')->first();
        abort_unless($company instanceof Company, 403);

        if ($branchId === null) {
            abort_unless($access->isCompanyOwner($user, $company), 403);

            return [$company->id, null];
        }

        $branch = Branch::query()
            ->whereKey($branchId)
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->first();
        abort_unless($branch instanceof Branch, 403);

        return [$company->id, $branch->id];
    }
}
