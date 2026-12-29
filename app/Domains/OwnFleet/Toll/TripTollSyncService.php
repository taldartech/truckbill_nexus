<?php

declare(strict_types=1);

namespace App\Domains\OwnFleet\Toll;

use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\Ulip\Enums\UlipResultStatus;
use App\Domains\Ulip\Fastag\FastagLookup;
use App\Domains\Ulip\Support\FastagIdentifier;
use App\Domains\Ulip\UlipService;
use App\Models\Trip;
use App\Models\TripTollTransaction;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Fetches FASTAG_01 crossings for a vehicle and assigns them to the vehicle's trips.
 */
final class TripTollSyncService
{
    public const LOOKBACK_HOURS = 72;

    public function __construct(private readonly UlipService $ulip) {}

    public static function supports(Trip $trip): bool
    {
        return in_array($trip->status, [TripStatus::InProgress, TripStatus::Completed], true)
            && self::windowStart($trip) !== null
            && ($trip->status !== TripStatus::Completed || $trip->actual_arrival_at !== null);
    }

    public static function windowStart(Trip $trip): ?CarbonImmutable
    {
        $start = $trip->departure_at ?? $trip->start_at;

        return $start === null ? null : CarbonImmutable::instance($start)->utc();
    }

    public static function windowEnd(Trip $trip): CarbonImmutable
    {
        if ($trip->status === TripStatus::Completed && $trip->actual_arrival_at !== null) {
            return CarbonImmutable::instance($trip->actual_arrival_at)->utc();
        }

        return CarbonImmutable::now('UTC');
    }

    public static function covers(Trip $trip, CarbonImmutable $crossedAt): bool
    {
        if (! self::supports($trip)) {
            return false;
        }

        $start = self::windowStart($trip);

        return $start !== null && $crossedAt->betweenIncluded($start, self::windowEnd($trip));
    }

    /**
     * Crossings shown on a trip: assigned ones plus unassigned ones inside its window.
     *
     * @return Builder<TripTollTransaction>
     */
    public static function visibleOn(Trip $trip): Builder
    {
        $query = TripTollTransaction::query()->where('company_id', $trip->company_id);
        $start = self::windowStart($trip);

        return $query->where(function (Builder $scope) use ($trip, $start): void {
            $scope->where('trip_id', $trip->id);
            if ($start !== null && self::supports($trip)) {
                $scope->orWhere(function (Builder $review) use ($trip, $start): void {
                    $review->whereNull('trip_id')
                        ->where('vehicle_id', $trip->vehicle_id)
                        ->whereBetween('crossed_at', [$start, self::windowEnd($trip)]);
                });
            }
        });
    }

    /**
     * @return int Number of new crossings stored for the vehicle.
     */
    public function sync(Trip $trip, User $actor): int
    {
        if (! self::supports($trip)) {
            throw ValidationException::withMessages(['toll' => 'Toll transactions can be fetched only for dispatched trips with a vehicle.']);
        }

        $vehicle = Vehicle::withTrashed()
            ->whereKey($trip->vehicle_id)
            ->where('company_id', $trip->company_id)
            ->firstOrFail();

        $lock = Cache::lock('trip-toll-sync:'.$vehicle->id, 90);
        if (! $lock->get()) {
            throw ValidationException::withMessages(['toll' => 'Toll transactions for this vehicle are already being fetched.']);
        }

        try {
            $fetchedAt = CarbonImmutable::now('UTC');
            $result = $this->ulip->fastag01(
                FastagLookup::context($actor, 'business_fastag_crossings', (string) $trip->company_id, (string) $trip->branch_id, 'trip:'.$trip->id),
                FastagIdentifier::normalize($vehicle->registration_number),
            );

            if ($result->status === UlipResultStatus::NoData) {
                return $this->store($trip, $vehicle, [], true, $fetchedAt);
            }

            if ($result->status !== UlipResultStatus::Success || ! is_array($result->data)) {
                FastagLookup::fail($result, 'toll', 'Toll transactions could not be fetched.');
            }

            /** @var list<array<string, mixed>> $crossings */
            $crossings = $result->data['transactions'];

            return $this->store($trip, $vehicle, $crossings, (bool) $result->data['is_complete'], $fetchedAt);
        } finally {
            $lock->release();
        }
    }

    public function confirmAssignment(Trip $trip, string $transactionId): void
    {
        DB::transaction(function () use ($trip, $transactionId): void {
            $this->vehicleTrips($trip);

            $transaction = self::visibleOn($trip)->whereKey($transactionId)->whereNull('trip_id')->lockForUpdate()->first();
            if ($transaction === null) {
                throw ValidationException::withMessages(['toll' => 'This toll transaction is no longer awaiting review.']);
            }

            $transaction->forceFill(['trip_id' => $trip->id, 'assignment_confirmed' => true])->save();
        });
    }

    /**
     * Re-evaluate stored assignments after a trip window changes, without calling ULIP.
     */
    public function reassignStored(Trip $trip): void
    {
        DB::transaction(function () use ($trip): void {
            $trips = $this->vehicleTrips($trip);

            $stored = TripTollTransaction::query()
                ->where('company_id', $trip->company_id)
                ->where('vehicle_id', $trip->vehicle_id)
                ->where('trip_id', $trip->id)
                ->with('tripExpense')
                ->get();

            foreach ($stored as $transaction) {
                $this->assign($transaction, $trips);
                $transaction->save();
            }
        });
    }

    /**
     * @param  list<array<string, mixed>>  $crossings
     */
    private function store(Trip $trip, Vehicle $vehicle, array $crossings, bool $isComplete, CarbonImmutable $fetchedAt): int
    {
        return DB::transaction(function () use ($trip, $vehicle, $crossings, $isComplete, $fetchedAt): int {
            $trips = $this->vehicleTrips($trip);

            $existing = TripTollTransaction::query()
                ->where('company_id', $vehicle->company_id)
                ->where('vehicle_id', $vehicle->id)
                ->whereIn('seq_no', array_column($crossings, 'seq_no'))
                ->with('tripExpense')
                ->get()
                ->keyBy('seq_no');

            $created = 0;
            foreach ($crossings as $crossing) {
                $transaction = $existing->get($crossing['seq_no']);
                if ($transaction === null) {
                    $crossedAt = CarbonImmutable::parse((string) $crossing['crossed_at'])->utc();
                    if (! $trips->contains(fn (Trip $candidate): bool => self::covers($candidate, $crossedAt))) {
                        continue;
                    }

                    $transaction = new TripTollTransaction([
                        ...$crossing,
                        'crossed_at' => $crossedAt,
                        'company_id' => $vehicle->company_id,
                        'vehicle_id' => $vehicle->id,
                    ]);
                    $created++;
                }

                $this->assign($transaction, $trips);
                $transaction->last_fetched_at = $fetchedAt;
                $transaction->save();
            }

            $windowStart = $fetchedAt->subHours(self::LOOKBACK_HOURS);
            foreach ($trips as $candidate) {
                if ($candidate->id === $trip->id || self::windowEnd($candidate)->gte($windowStart)) {
                    $this->recordCoverage($candidate, $windowStart, $fetchedAt, $isComplete);
                }
            }

            return $created;
        });
    }

    /**
     * @param  Collection<int, Trip>  $trips
     */
    private function assign(TripTollTransaction $transaction, Collection $trips): void
    {
        if ($transaction->exists && $transaction->activeExpense() !== null) {
            return;
        }

        $candidates = $trips->filter(fn (Trip $trip): bool => self::covers($trip, $transaction->crossed_at));

        if ($transaction->assignment_confirmed && $candidates->contains('id', $transaction->trip_id)) {
            return;
        }

        $transaction->assignment_confirmed = false;
        $transaction->trip_id = $candidates->count() === 1 ? $candidates->first()?->id : null;
    }

    private function recordCoverage(Trip $trip, CarbonImmutable $windowStart, CarbonImmutable $fetchedAt, bool $isComplete): void
    {
        $coveredUntil = $trip->toll_last_fetched_at ?? self::windowStart($trip);
        $hasGap = $coveredUntil !== null
            && $coveredUntil->lt($windowStart)
            && $coveredUntil->lt(self::windowEnd($trip));

        $trip->forceFill([
            'toll_last_fetched_at' => $fetchedAt,
            'toll_history_incomplete' => $trip->toll_history_incomplete || $hasGap || ! $isComplete,
        ])->saveQuietly();
    }

    /**
     * @return Collection<int, Trip>
     */
    private function vehicleTrips(Trip $trip): Collection
    {
        $lookback = CarbonImmutable::now('UTC')->subHours(self::LOOKBACK_HOURS + 1);
        $start = self::windowStart($trip) ?? $lookback;
        $from = $start->lt($lookback) ? $start : $lookback;

        $trips = Trip::query()
            ->where('company_id', $trip->company_id)
            ->where('vehicle_id', $trip->vehicle_id)
            ->whereIn('status', [TripStatus::InProgress->value, TripStatus::Completed->value])
            ->where(function (Builder $recent) use ($trip, $from): void {
                $recent->whereKey($trip->id)
                    ->orWhere('status', TripStatus::InProgress->value)
                    ->orWhere('actual_arrival_at', '>=', $from);
            })
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->filter(fn (Trip $candidate): bool => self::supports($candidate))
            ->values();

        Vehicle::query()->whereKey($trip->vehicle_id)->lockForUpdate()->first();

        return $trips;
    }
}
