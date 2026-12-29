<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branch;

use App\Domains\Company\CompanyAccessService;
use App\Domains\Master\Exceptions\MasterDomainException;
use App\Domains\Master\Support\MasterAccess;
use App\Domains\Ulip\Access\UlipAccessService;
use App\Domains\Ulip\Enums\TollCategory;
use App\Domains\Ulip\Fastag\VehicleFastagService;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class VehicleFastagController extends Controller
{
    use AuthorizesBranchPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly UlipAccessService $ulipAccess,
        private readonly VehicleFastagService $fastags,
    ) {}

    public function fetch(Request $request, Vehicle $vehicle, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->authorizeVehicle($request, $vehicle, $company, $branch);
        $this->fastags->fetch($actor, $vehicle, $branch);

        return back()->with('success', 'FASTag details updated.');
    }

    public function select(Request $request, Vehicle $vehicle, Company $company, Branch $branch): RedirectResponse
    {
        $this->authorizeVehicle($request, $vehicle, $company, $branch);
        $validated = $request->validate(['fastag_id' => ['required', 'uuid']]);
        $this->fastags->select($vehicle, (string) $validated['fastag_id']);

        return back()->with('success', 'FASTag selected.');
    }

    public function updateTollCategory(Request $request, Vehicle $vehicle, Company $company, Branch $branch): RedirectResponse
    {
        $this->authorizeVehicle($request, $vehicle, $company, $branch);
        $validated = $request->validate(['toll_category' => ['nullable', Rule::enum(TollCategory::class)]]);
        $this->fastags->setTollCategory($vehicle, TollCategory::tryFrom((string) ($validated['toll_category'] ?? '')));

        return back()->with('success', 'Toll category saved.');
    }

    private function authorizeVehicle(Request $request, Vehicle $vehicle, Company $company, Branch $branch): User
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        abort_unless($vehicle->company_id === $company->id, 404);

        try {
            app(MasterAccess::class)->assertRecordVisibleInBranch($company, $branch, Vehicle::class, $vehicle->id);
        } catch (MasterDomainException) {
            abort(404);
        }

        abort_unless($this->ulipAccess->allowsDedicatedApi($actor, 'FASTAG_02', $company, $branch), 403);

        return $actor;
    }
}
