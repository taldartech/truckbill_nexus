<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branch;

use App\Domains\Company\CompanyAccessService;
use App\Domains\OwnFleet\Toll\TripTollSyncService;
use App\Domains\OwnFleet\Trip\Exceptions\TripDomainException;
use App\Domains\OwnFleet\Trip\TripService;
use App\Domains\Ulip\Access\UlipAccessService;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class TripTollController extends Controller
{
    use AuthorizesBranchPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly UlipAccessService $ulipAccess,
        private readonly TripService $trips,
        private readonly TripTollSyncService $sync,
    ) {}

    public function fetch(Request $request, Trip $trip, Company $company, Branch $branch): RedirectResponse
    {
        [$actor, $trip] = $this->authorizeTrip($request, $trip, $company, $branch, 'FASTAG_01');
        $count = $this->sync->sync($trip, $actor);

        return back()->with('success', $count === 0
            ? 'No new toll crossings were found.'
            : "Fetched {$count} new toll ".($count === 1 ? 'crossing' : 'crossings').'.');
    }

    public function confirmAssignment(Request $request, Trip $trip, string $transaction, Company $company, Branch $branch): RedirectResponse
    {
        [, $trip] = $this->authorizeTrip($request, $trip, $company, $branch, 'FASTAG_01');
        $this->sync->confirmAssignment($trip, $transaction);

        return back()->with('success', 'Toll crossing assigned to this trip.');
    }

    /**
     * @return array{0: User, 1: Trip}
     */
    private function authorizeTrip(Request $request, Trip $trip, Company $company, Branch $branch, string $apiCode): array
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        abort_unless($this->ulipAccess->allowsDedicatedApi($actor, $apiCode, $company, $branch), 403);

        try {
            $trip = $this->trips->findForBranch($company, $branch, $trip->id);
        } catch (TripDomainException) {
            abort(404);
        }
        abort_unless(TripTollSyncService::supports($trip), 404);

        return [$actor, $trip];
    }
}
