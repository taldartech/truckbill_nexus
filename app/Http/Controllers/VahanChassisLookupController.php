<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Ulip\Vahan\VahanLookupService;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Workspace\WorkspaceSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Authenticated VAHAN/05 review lookup. Company and branch come from the server session.
 */
final class VahanChassisLookupController extends Controller
{
    public function __invoke(
        Request $request,
        VahanLookupService $lookup,
        CompanyAccessService $access,
    ): JsonResponse {
        $user = $request->user();
        abort_unless($user instanceof User && $user->isCustomer() && $user->isActive(), 403);

        $validated = $request->validate([
            'chassis_number' => ['required', 'string', 'max:32'],
            'engine_number' => ['required', 'string', 'max:32'],
            'vehicle_id' => ['nullable', 'uuid'],
            'company_id' => ['nullable', 'uuid'],
        ]);

        [$companyId, $branchId] = $this->context($request, $user, $access);
        abort_unless($companyId !== null, 403);

        $vehicle = null;
        $vehicleId = trim((string) ($validated['vehicle_id'] ?? ''));
        if ($vehicleId !== '') {
            $vehicle = $this->vehicle($companyId, $branchId, $vehicleId);
        }

        $payload = $lookup->lookupByChassisAndEngine(
            $user,
            $validated['chassis_number'],
            $validated['engine_number'],
            $companyId,
            $branchId,
            $vehicle,
        );
        if (($payload['status'] ?? '') === 'forbidden') {
            abort(403, (string) ($payload['message'] ?? 'VAHAN lookup is not available for this account.'));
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
            $requested = trim((string) $request->input('company_id', ''));
            if ($requested === '') {
                return [null, null];
            }

            $company = Company::query()->whereKey($requested)->whereNull('deleted_at')->first();
            abort_unless($company instanceof Company && $access->isCompanyOwner($user, $company), 403);

            return [$company->id, null];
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

    private function vehicle(string $companyId, ?string $branchId, string $vehicleId): Vehicle
    {
        $query = Vehicle::query()
            ->whereKey($vehicleId)
            ->where('company_id', $companyId)
            ->whereNull('deleted_at');

        if ($branchId !== null) {
            $query->visibleInBranch($companyId, $branchId);
        }

        $vehicle = $query->first();
        abort_unless($vehicle instanceof Vehicle, 404);

        return $vehicle;
    }
}
