<?php

declare(strict_types=1);

namespace App\Domains\OwnFleetAssets\Odometer;

use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleOdometerLog;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Authoritative Own-Vehicle Odometer service (§126).
 *
 * Enforces forward odometer progression for routine asset/maintenance events while
 * supporting explicit audited meter replacements/corrections without corrupting
 * historical asset fitment snapshots.
 */
final class VehicleOdometerService
{
    public function __construct(
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
    ) {}

    /**
     * Resolve the authoritative known odometer (km) for a vehicle across stored
     * vehicle odometer and Trip records.
     *
     * @return numeric-string|null
     */
    public function currentOdometer(Vehicle $vehicle): ?string
    {
        $candidates = [];
        if ($vehicle->current_odometer_km !== null) {
            $candidates[] = $this->km($vehicle->current_odometer_km);
        }

        $latestTripOdo = Trip::query()
            ->where('company_id', $vehicle->company_id)
            ->where('vehicle_id', $vehicle->id)
            ->whereNull('deleted_at')
            ->where(function ($query): void {
                $query->whereNotNull('ending_odometer')
                    ->orWhereNotNull('starting_odometer');
            })
            ->orderByDesc('actual_arrival_at')
            ->orderByDesc('departure_at')
            ->orderByDesc('created_at')
            ->first(['ending_odometer', 'starting_odometer']);

        if ($latestTripOdo !== null) {
            $val = $latestTripOdo->ending_odometer ?? $latestTripOdo->starting_odometer;
            if ($val !== null) {
                $candidates[] = $this->km($val);
            }
        }

        if ($candidates === []) {
            return null;
        }

        $max = $candidates[0];
        foreach ($candidates as $candidate) {
            if (bccomp($candidate, $max, 1) === 1) {
                $max = $candidate;
            }
        }

        return $max;
    }

    /**
     * Record an operational odometer reading inside or outside an outer DB transaction.
     * Rejects backward readings unless explicitly marked as an audited correction/replacement.
     */
    public function recordReading(
        Company $company,
        ?Branch $branch,
        Vehicle $vehicle,
        User $actor,
        string|float|int $odometerKm,
        string $eventType,
        ?string $sourceType = null,
        ?string $sourceId = null,
        bool $isMeterCorrection = false,
        ?string $remark = null,
        ?CarbonImmutable $recordedAt = null,
    ): VehicleOdometerLog {
        if ($vehicle->company_id !== $company->id) {
            throw ValidationException::withMessages(['vehicle_id' => 'Vehicle does not belong to active Company.']);
        }

        if ($vehicle->ownership !== VehicleOwnership::Own) {
            throw ValidationException::withMessages(['vehicle_id' => 'Odometer asset tracking applies to Own vehicles only.']);
        }

        $normalized = $this->requireNonNegativeKm($odometerKm);
        $remarkTrimmed = filled($remark) ? trim((string) $remark) : null;

        if ($isMeterCorrection && $remarkTrimmed === null) {
            throw ValidationException::withMessages([
                'remark' => 'A mandatory remark is required for odometer correction or meter replacement.',
            ]);
        }

        return $this->auditedTransaction->run(function () use (
            $company,
            $branch,
            $vehicle,
            $actor,
            $normalized,
            $eventType,
            $sourceType,
            $sourceId,
            $isMeterCorrection,
            $remarkTrimmed,
            $recordedAt,
        ): VehicleOdometerLog {
            /** @var Vehicle $locked */
            $locked = Vehicle::query()->whereKey($vehicle->id)->lockForUpdate()->firstOrFail();
            $previous = $locked->current_odometer_km !== null
                ? $this->km($locked->current_odometer_km)
                : $this->currentOdometer($locked);

            if (! $isMeterCorrection && $previous !== null && bccomp($normalized, $previous, 1) === -1) {
                throw ValidationException::withMessages([
                    'odometer_km' => "Odometer ({$normalized} km) cannot be less than vehicle current odometer ({$previous} km). Use an audited meter correction if odometer was replaced.",
                ]);
            }

            $delta = $previous !== null ? bcsub($normalized, $previous, 1) : null;
            $timestamp = $recordedAt ?? CarbonImmutable::now('UTC');

            $log = VehicleOdometerLog::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $company->id,
                'branch_id' => $branch?->id,
                'vehicle_id' => $locked->id,
                'event_type' => $eventType,
                'previous_odometer_km' => $previous,
                'odometer_km' => $normalized,
                'delta_km' => $delta,
                'is_meter_correction' => $isMeterCorrection,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'recorded_at' => $timestamp,
                'recorded_by_user_id' => $actor->id,
                'remark' => $remarkTrimmed,
            ]);

            $before = $locked->toArray();
            $locked->forceFill([
                'current_odometer_km' => $normalized,
                'odometer_updated_at' => $timestamp,
            ])->save();

            $this->audit->write(
                AuditAction::Updated,
                Vehicle::class,
                $locked->id,
                remark: $isMeterCorrection
                    ? 'Audited odometer correction/replacement: '.$remarkTrimmed
                    : "Update vehicle odometer ({$eventType})",
                before: $before,
                after: $locked->fresh()?->toArray(),
            );

            return $log;
        });
    }

    /**
     * Synchronize Trip dispatch/completion odometer forward without rejecting
     * historical/out-of-sequence backdated Trip completions.
     */
    public function syncFromTripIfHigher(
        Company $company,
        Branch $branch,
        Vehicle $vehicle,
        User $actor,
        string|float|int $odometerKm,
        string $eventType,
        Trip $trip,
    ): void {
        if ($vehicle->ownership !== VehicleOwnership::Own) {
            return;
        }

        $normalized = $this->requireNonNegativeKm($odometerKm);
        /** @var Vehicle $locked */
        $locked = Vehicle::query()->whereKey($vehicle->id)->lockForUpdate()->firstOrFail();
        $previous = $locked->current_odometer_km !== null ? $this->km($locked->current_odometer_km) : null;

        if ($previous !== null && bccomp($normalized, $previous, 1) === -1) {
            return;
        }

        $delta = $previous !== null ? bcsub($normalized, $previous, 1) : null;
        $now = CarbonImmutable::now('UTC');

        VehicleOdometerLog::query()->create([
            'id' => (string) Str::uuid(),
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'vehicle_id' => $locked->id,
            'event_type' => $eventType,
            'previous_odometer_km' => $previous,
            'odometer_km' => $normalized,
            'delta_km' => $delta,
            'is_meter_correction' => false,
            'source_type' => Trip::class,
            'source_id' => $trip->id,
            'recorded_at' => $now,
            'recorded_by_user_id' => $actor->id,
            'remark' => 'Trip odometer sync',
        ]);

        $locked->forceFill([
            'current_odometer_km' => $normalized,
            'odometer_updated_at' => $now,
        ])->save();
    }

    /**
     * @return numeric-string
     */
    private function requireNonNegativeKm(string|float|int $value): string
    {
        if (! is_numeric($value)) {
            throw ValidationException::withMessages(['odometer_km' => 'A valid odometer reading is required.']);
        }

        $normalized = number_format((float) $value, 1, '.', '');
        if (bccomp($normalized, '0.0', 1) === -1) {
            throw ValidationException::withMessages(['odometer_km' => 'Odometer reading cannot be negative.']);
        }

        return $normalized;
    }

    /**
     * @return numeric-string
     */
    private function km(mixed $value): string
    {
        return number_format((float) $value, 1, '.', '');
    }
}
