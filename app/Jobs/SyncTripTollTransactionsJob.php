<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domains\OwnFleet\Toll\TripTollAutoSync;
use App\Domains\OwnFleet\Toll\TripTollRateService;
use App\Domains\OwnFleet\Toll\TripTollSyncService;
use App\Models\Company;
use App\Models\Trip;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * One automatic FASTAG_01 fetch for a vehicle. Failures are not retried to limit API usage.
 */
class SyncTripTollTransactionsJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 3600;

    public function __construct(
        public readonly string $tripId,
        public readonly string $vehicleId,
        public readonly bool $final = false,
    ) {}

    public function uniqueId(): string
    {
        return $this->vehicleId.($this->final ? ':final:'.$this->tripId : '');
    }

    public function handle(TripTollAutoSync $autoSync, TripTollSyncService $sync, TripTollRateService $rates): void
    {
        if (! $autoSync->enabled()) {
            return;
        }

        $trip = Trip::query()->whereKey($this->tripId)->first();
        if ($trip === null || ! TripTollSyncService::supports($trip)) {
            return;
        }

        $dueBefore = CarbonImmutable::now('UTC')->subHours(TripTollAutoSync::intervalHours());
        if (! $this->final && $trip->toll_last_fetched_at?->gt($dueBefore)) {
            return;
        }

        $company = Company::query()->whereKey($trip->company_id)->whereNull('deleted_at')->first();
        $owner = $company?->owner;
        if ($company === null || ! $owner instanceof User || ! TripTollAutoSync::companyEligible($company)) {
            return;
        }

        try {
            $sync->sync($trip, $owner);
            $rates->estimateAfterFetch($trip, $owner);
        } catch (ValidationException $e) {
            Log::warning('Automatic toll transaction sync failed.', [
                'trip_id' => $trip->id,
                'reason' => $e->getMessage(),
            ]);
        }
    }
}
