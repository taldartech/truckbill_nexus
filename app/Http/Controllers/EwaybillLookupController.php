<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Ulip\Ewaybill\EwaybillLookupService;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Support\Workspace\WorkspaceSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Authenticated E-Way Bill review lookup. Company and branch come from the server session.
 */
final class EwaybillLookupController extends Controller
{
    public function __invoke(
        Request $request,
        EwaybillLookupService $lookup,
        CompanyAccessService $access,
    ): JsonResponse {
        $user = $request->user();
        abort_unless($user instanceof User && $user->isCustomer() && $user->isActive(), 403);

        $validated = $request->validate([
            'ewb_no' => ['required', 'string', 'max:32'],
        ]);

        [$companyId, $branchId] = $this->context($request, $user, $access);

        $payload = $lookup->lookup($user, $validated['ewb_no'], $companyId, $branchId);
        if (($payload['status'] ?? '') === 'forbidden') {
            abort(403, (string) ($payload['message'] ?? 'E-Way Bill lookup is not available for this account.'));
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

        abort_unless(is_string($companyId) && $companyId !== '', 403);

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
