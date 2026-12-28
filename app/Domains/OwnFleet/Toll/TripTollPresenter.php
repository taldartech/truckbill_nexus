<?php

declare(strict_types=1);

namespace App\Domains\OwnFleet\Toll;

use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Ulip\Access\UlipAccessService;
use App\Domains\Ulip\Access\UlipFeatureAvailability;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Trip;
use App\Models\TripTollTransaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Builds the Toll Transactions section of a trip.
 */
final class TripTollPresenter
{
    public function __construct(
        private readonly UlipFeatureAvailability $availability,
        private readonly UlipAccessService $access,
        private readonly CompanyCapabilityResolver $capabilities,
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
                'vehicle_class' => $transaction->toll_category?->label() ?? $transaction->vehicle_type,
                'estimated_charge' => $maySeeFreight ? $transaction->estimated_charge : null,
                'actual_expense' => $maySeeFreight && $expense !== null ? self::money($expense->amount) : null,
                'status' => $this->status($transaction),
            ];
        }

        return [
            'rows' => $rows,
            'summary' => [
                'total_crossings' => $transactions->whereNotNull('trip_id')->count(),
                'estimated_total' => $maySeeFreight ? $estimated : null,
                'recorded_total' => $maySeeFreight ? $recorded : null,
                'last_fetched' => $trip->toll_last_fetched_at === null ? null : self::display($trip->toll_last_fetched_at),
            ],
            'history_incomplete' => $this->historyIncomplete($trip),
            'can_view_amounts' => $maySeeFreight,
            'can_fetch' => $mutable && $this->access->allowsDedicatedApi($actor, 'FASTAG_01', $company, $branch),
        ];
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
