<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branch;

use App\Domains\Company\CompanyAccessService;
use App\Domains\OwnFleet\Toll\TripTollRateService;
use App\Domains\OwnFleet\Toll\TripTollSyncService;
use App\Domains\OwnFleet\Trip\Exceptions\TripDomainException;
use App\Domains\OwnFleet\Trip\TripService;
use App\Domains\Ulip\Access\UlipAccessService;
use App\Domains\Ulip\Enums\TollCategory;
use App\Http\Controllers\Branch\Concerns\AuthorizesBranchPanel;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class TripTollController extends Controller
{
    use AuthorizesBranchPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly UlipAccessService $ulipAccess,
        private readonly TripService $trips,
        private readonly TripTollSyncService $sync,
        private readonly TripTollRateService $rates,
    ) {}

    public function fetch(Request $request, Trip $trip, Company $company, Branch $branch): RedirectResponse
    {
        [$actor, $trip] = $this->authorizeTrip($request, $trip, $company, $branch, 'FASTAG_01');
        $count = $this->sync->sync($trip, $actor);
        $this->rates->estimateAfterFetch($trip, $actor);

        return back()->with('success', $count === 0
            ? 'No new toll crossings were found.'
            : "Fetched {$count} new toll ".($count === 1 ? 'crossing' : 'crossings').'.');
    }

    public function confirmAssignment(Request $request, Trip $trip, string $transaction, Company $company, Branch $branch): RedirectResponse
    {
        [$actor, $trip] = $this->authorizeTrip($request, $trip, $company, $branch, 'FASTAG_01');
        $this->sync->confirmAssignment($trip, $transaction);
        $this->rates->estimateAfterFetch($trip, $actor);

        return back()->with('success', 'Toll crossing assigned to this trip.');
    }

    public function refreshRates(Request $request, Trip $trip, Company $company, Branch $branch): RedirectResponse
    {
        [$actor, $trip] = $this->authorizeTrip($request, $trip, $company, $branch, 'TOLL_01');
        $this->rates->refresh($trip, $actor);

        return back()->with('success', 'Toll rates refreshed.');
    }

    public function searchPlaza(Request $request, Trip $trip, string $transaction, Company $company, Branch $branch): RedirectResponse
    {
        [$actor, $trip] = $this->authorizeTrip($request, $trip, $company, $branch, 'TOLL_01');
        $validated = $request->validate([
            'field' => ['required', Rule::in(['toll_code', 'toll_name', 'state_name'])],
            'term' => ['required', 'string', 'max:200'],
        ]);
        $found = $this->rates->search($trip, $actor, $transaction, (string) $validated['field'], (string) $validated['term']);

        return back()->with('success', $found === 0 ? 'No toll plazas were found.' : "Found {$found} toll ".($found === 1 ? 'plaza' : 'plazas').'.');
    }

    public function confirmPlaza(Request $request, Trip $trip, string $transaction, Company $company, Branch $branch): RedirectResponse
    {
        [$actor, $trip] = $this->authorizeTrip($request, $trip, $company, $branch, 'TOLL_01');
        $validated = $request->validate(['toll_plaza_id' => ['required', 'uuid']]);
        $this->rates->confirmPlaza($trip, $actor, $transaction, (string) $validated['toll_plaza_id']);

        return back()->with('success', 'Toll plaza confirmed.');
    }

    public function confirmCategory(Request $request, Trip $trip, Company $company, Branch $branch): RedirectResponse
    {
        [, $trip] = $this->authorizeTrip($request, $trip, $company, $branch, 'TOLL_01');
        $validated = $request->validate(['toll_category' => ['required', Rule::enum(TollCategory::class)]]);
        $this->rates->confirmCategory($trip, TollCategory::from((string) $validated['toll_category']));

        return back()->with('success', 'Toll category applied to pending crossings.');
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
