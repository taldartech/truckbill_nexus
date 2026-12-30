<?php

declare(strict_types=1);

namespace App\Http\Controllers\Branch;

use App\Domains\Company\CompanyAccessService;
use App\Domains\OwnFleet\Toll\TripTollExpenseService;
use App\Domains\OwnFleet\Toll\TripTollRateService;
use App\Domains\OwnFleet\Toll\TripTollSyncService;
use App\Domains\OwnFleet\Trip\Exceptions\TripAuthorizationException;
use App\Domains\OwnFleet\Trip\Exceptions\TripDomainException;
use App\Domains\OwnFleet\Trip\TripService;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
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
use Illuminate\Validation\ValidationException;

final class TripTollController extends Controller
{
    use AuthorizesBranchPanel;

    public function __construct(
        private readonly CompanyAccessService $access,
        private readonly UlipAccessService $ulipAccess,
        private readonly TripService $trips,
        private readonly TripTollSyncService $sync,
        private readonly TripTollRateService $rates,
        private readonly TripTollExpenseService $expenses,
        private readonly PermissionAuthorizer $authorizer,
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

    public function recordExpenses(Request $request, Trip $trip, Company $company, Branch $branch): RedirectResponse
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        abort_unless(
            $this->authorizer->allowsCustomer($actor, PermissionCodes::TRIP_VIEW, $company, $branch)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::TRIP_EDIT, $company, $branch)
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::PLATFORM_VIEW_FREIGHT, $company, $branch),
            403,
        );
        $trip = $this->findTrip($trip, $company, $branch);

        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.transaction_id' => ['required', 'uuid', 'distinct'],
            'items.*.expense_id' => ['nullable', 'uuid', 'distinct'],
            'items.*.amount' => ['required_without:items.*.expense_id', 'nullable', 'numeric', 'gt:0', 'max:9999999'],
            'payment_mode_id' => ['nullable', 'uuid'],
            'paid_from_bank_cash_account_id' => ['nullable', 'uuid'],
            'vendor_party_id' => ['nullable', 'uuid'],
            'is_credit_payable' => ['sometimes', 'boolean'],
        ]);

        /** @var list<array{transaction_id: string, amount?: numeric-string|null, expense_id?: string|null}> $items */
        $items = array_values($validated['items']);
        unset($validated['items']);

        try {
            $count = $this->expenses->record($trip, $actor, $items, $validated);
        } catch (TripAuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (TripDomainException $e) {
            throw ValidationException::withMessages(['toll' => $e->getMessage()]);
        }

        return back()->with('success', $count === 1 ? 'Toll expense recorded.' : "{$count} toll expenses recorded.");
    }

    /**
     * @return array{0: User, 1: Trip}
     */
    private function authorizeTrip(Request $request, Trip $trip, Company $company, Branch $branch, string $apiCode): array
    {
        $actor = $this->activateBranchPanel($request, $company, $branch, $this->access);
        abort_unless($this->ulipAccess->allowsDedicatedApi($actor, $apiCode, $company, $branch), 403);

        return [$actor, $this->findTrip($trip, $company, $branch)];
    }

    private function findTrip(Trip $trip, Company $company, Branch $branch): Trip
    {
        try {
            $trip = $this->trips->findForBranch($company, $branch, $trip->id);
        } catch (TripDomainException) {
            abort(404);
        }
        abort_unless(TripTollSyncService::supports($trip), 404);

        return $trip;
    }
}
