<?php

declare(strict_types=1);

namespace App\Domains\OwnFleet\Toll;

use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Ulip\Access\UlipFeatureAvailability;
use App\Jobs\SyncTripTollTransactionsJob;
use App\Models\Company;
use App\Models\Trip;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Queues automatic toll crossing fetches when scheduled ULIP usage is approved.
 */
final class TripTollAutoSync
{
    public function __construct(private readonly UlipFeatureAvailability $availability) {}

    public function enabled(): bool
    {
        return (bool) config('ulip.fastag_auto_sync_enabled', false)
            && $this->availability->featureAvailable(UlipFeatureAvailability::FEATURE_FASTAG_CROSSINGS);
    }

    public function dispatchDue(): int
    {
        if (! $this->enabled()) {
            return 0;
        }

        $dueBefore = CarbonImmutable::now('UTC')->subHours(self::intervalHours());
        $queuedVehicles = [];

        Trip::query()
            ->where('status', TripStatus::InProgress->value)
            ->where(function (Builder $due) use ($dueBefore): void {
                $due->whereNull('toll_last_fetched_at')->orWhere('toll_last_fetched_at', '<=', $dueBefore);
            })
            ->orderBy('id')
            ->each(function (Trip $trip) use (&$queuedVehicles): void {
                $vehicleId = (string) $trip->vehicle_id;
                if (isset($queuedVehicles[$vehicleId]) || ! TripTollSyncService::supports($trip)) {
                    return;
                }

                $queuedVehicles[$vehicleId] = true;
                SyncTripTollTransactionsJob::dispatch((string) $trip->id, $vehicleId);
            });

        return count($queuedVehicles);
    }

    /**
     * Runs after the completion commits so toll handling never blocks the trip.
     */
    public function afterCompletion(Trip $trip): void
    {
        if (($trip->toll_last_fetched_at === null && ! (bool) config('ulip.fastag_auto_sync_enabled', false))) {
            return;
        }

        DB::afterCommit(function () use ($trip): void {
            try {
                app(TripTollSyncService::class)->reassignStored($trip);
                if ($this->enabled()) {
                    SyncTripTollTransactionsJob::dispatch((string) $trip->id, (string) $trip->vehicle_id, true);
                }
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    public static function companyEligible(Company $company): bool
    {
        return app(CompanyCapabilityResolver::class)->allowsMutate($company, CompanyCapabilities::OWNFLEET_TRIPS);
    }

    public static function intervalHours(): int
    {
        return max(1, min(48, (int) config('ulip.fastag_auto_sync_interval_hours', 12)));
    }
}
