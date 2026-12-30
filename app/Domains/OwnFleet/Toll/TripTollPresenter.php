<?php

declare(strict_types=1);

namespace App\Domains\OwnFleet\Toll;

use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Ulip\Access\UlipAccessService;
use App\Domains\Ulip\Access\UlipFeatureAvailability;
use App\Domains\Ulip\Enums\TollCategory;
use App\Models\Branch;
use App\Models\Company;
use App\Models\TollPlaza;
use App\Models\Trip;
use App\Models\TripExpense;
use App\Models\TripTollTransaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Builds the Toll Transactions section of a trip.
 */
final class TripTollPresenter
{
    public function __construct(
        private readonly UlipFeatureAvailability $availability,
        private readonly UlipAccessService $access,
        private readonly CompanyCapabilityResolver $capabilities,
        private readonly PermissionAuthorizer $authorizer,
        private readonly TripTollExpenseService $expenses,
    ) {}

    /**
     * @return array<string, mixed>|null
     */
    public function present(User $actor, Company $company, Branch $branch, Trip $trip, bool $maySeeFreight): ?array
    {
        if ($trip->trashed()
            || ! TripTollSyncService::supports($trip)
            || ! $this->availability->featureAvailable(UlipFeatureAvailability::FEATURE_FASTAG_CROSSINGS)) {
            return null;
        }

        $mutable = $this->capabilities->allowsMutate($company, CompanyCapabilities::OWNFLEET_TRIPS);
        $transactions = TripTollSyncService::visibleOn($trip)
            ->with('tripExpense')
            ->orderBy('crossed_at')
            ->orderBy('seq_no')
            ->get();

        $ratesEnabled = $maySeeFreight && $this->availability->featureAvailable(UlipFeatureAvailability::FEATURE_TOLL_RATES);
        $canManageRates = $ratesEnabled && $mutable && $this->access->allowsDedicatedApi($actor, 'TOLL_01', $company, $branch);
        $candidates = $canManageRates
            ? TollPlaza::query()
                ->where('company_id', $company->id)
                ->whereKey($transactions->flatMap(fn (TripTollTransaction $row): array => $row->plaza_candidate_ids ?? [])->unique()->values()->all())
                ->get()
                ->keyBy('id')
            : collect();

        $canRecord = $mutable && $maySeeFreight
            && $this->authorizer->allowsCustomer($actor, PermissionCodes::TRIP_EDIT, $company, $branch);

        $estimated = '0.00';
        $recorded = '0.00';
        $rows = [];
        foreach ($transactions as $transaction) {
            $expense = $transaction->activeExpense();
            if ($transaction->trip_id !== null) {
                $estimated = bcadd($estimated, self::money($transaction->estimated_charge), 2);
                $recorded = bcadd($recorded, self::money($expense?->amount), 2);
            }

            $rows[] = [
                'id' => $transaction->id,
                'crossed_at' => self::display($transaction->crossed_at),
                'toll_plaza_name' => $transaction->toll_plaza_name,
                'vehicle_class' => ($ratesEnabled ? $transaction->toll_category?->label() : null) ?? $transaction->vehicle_type,
                'matched_plaza' => $ratesEnabled && $transaction->matched_toll_code !== null
                    ? implode(' · ', array_filter([$transaction->matched_toll_name, $transaction->matched_toll_code, $transaction->matched_state_name]))
                    : null,
                'is_matched' => $transaction->toll_plaza_id !== null,
                'estimated_charge' => $ratesEnabled ? $transaction->estimated_charge : null,
                'rate_effective_from' => $ratesEnabled ? $transaction->rate_effective_from?->format('d-M-Y') : null,
                'rate_unavailable_reason' => $ratesEnabled && $expense === null ? $transaction->rate_unavailable_reason : null,
                'candidates' => $expense === null ? $this->candidates($transaction, $candidates) : [],
                'actual_expense' => $maySeeFreight && $expense !== null ? self::money($expense->amount) : null,
                'status' => $this->status($transaction),
            ];
        }

        return [
            'rows' => $rows,
            'summary' => [
                'total_crossings' => $transactions->whereNotNull('trip_id')->count(),
                'estimated_total' => $ratesEnabled ? $estimated : null,
                'recorded_total' => $maySeeFreight ? $recorded : null,
                'last_fetched' => $trip->toll_last_fetched_at === null ? null : self::display($trip->toll_last_fetched_at),
            ],
            'history_incomplete' => $this->historyIncomplete($trip),
            'can_view_amounts' => $maySeeFreight,
            'rates_enabled' => $ratesEnabled,
            'can_manage_rates' => $canManageRates,
            'can_record_expenses' => $canRecord,
            'expense_category' => $canRecord ? $this->expenses->category($company)?->name : null,
            'linkable_expenses' => $canRecord
                ? $this->expenses->unlinkedExpenses($trip)->map(fn (TripExpense $expense): array => [
                    'id' => $expense->id,
                    'amount' => self::money($expense->amount),
                    'label' => implode(' · ', array_filter([
                        $expense->expense_date->format('d-M-Y'),
                        $expense->category?->name,
                        $expense->remarks,
                    ])),
                ])->all()
                : [],
            'toll_categories' => $canManageRates ? TollCategory::options() : [],
            'can_fetch' => $mutable && $this->access->allowsDedicatedApi($actor, 'FASTAG_01', $company, $branch),
        ];
    }

    /**
     * @param  Collection<string, TollPlaza>  $plazas
     * @return list<array{id: string, label: string}>
     */
    private function candidates(TripTollTransaction $transaction, Collection $plazas): array
    {
        $options = [];
        foreach ($transaction->plaza_candidate_ids ?? [] as $id) {
            $plaza = $plazas->get($id);
            if ($plaza !== null) {
                $options[] = [
                    'id' => $plaza->id,
                    'label' => implode(' · ', array_filter([$plaza->toll_name, $plaza->toll_code, $plaza->state_name])),
                ];
            }
        }

        return $options;
    }

    private function status(TripTollTransaction $transaction): string
    {
        return match (true) {
            $transaction->trip_id === null => 'review',
            $transaction->activeExpense() !== null => 'recorded',
            default => 'pending',
        };
    }

    private function historyIncomplete(Trip $trip): bool
    {
        if ($trip->toll_history_incomplete) {
            return true;
        }

        $coveredUntil = $trip->toll_last_fetched_at ?? TripTollSyncService::windowStart($trip);
        $windowStart = CarbonImmutable::now('UTC')->subHours(TripTollSyncService::LOOKBACK_HOURS);

        return $coveredUntil !== null
            && $coveredUntil->lt($windowStart)
            && $coveredUntil->lt(TripTollSyncService::windowEnd($trip));
    }

    private static function display(CarbonInterface $value): string
    {
        return CarbonImmutable::instance($value)->timezone('Asia/Kolkata')->format('d-M-Y h:i A');
    }

    /** @return numeric-string */
    private static function money(mixed $value): string
    {
        return is_numeric($value) ? number_format((float) $value, 2, '.', '') : '0.00';
    }
}
