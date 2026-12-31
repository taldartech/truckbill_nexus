<?php

declare(strict_types=1);

namespace App\Domains\OwnFleet\ExpenseImport;

use App\Domains\OwnFleet\Enums\TripStatus;
use App\Models\Trip;
use Carbon\CarbonImmutable;

/**
 * @phpstan-type TripWindow array{trip: Trip, from: string|null, to: string|null, start: CarbonImmutable|null, end: CarbonImmutable|null, expected: CarbonImmutable|null, label: string}
 */
final class ExpenseTripMatcher
{
    /** @var array<string, list<TripWindow>> */
    private array $byVehicle = [];

    /**
     * @param  iterable<Trip>  $trips
     */
    public function __construct(iterable $trips, private readonly string $timezone)
    {
        foreach ($trips as $trip) {
            if ($trip->status === TripStatus::Cancelled) {
                continue;
            }
            $this->byVehicle[(string) $trip->vehicle_id][] = $this->window($trip);
        }
    }

    /**
     * Returns the automatically matched trip, if unique, and every trip that may legally hold the expense.
     *
     * @return array{trip: Trip|null, options: list<array{id: string, label: string}>}
     */
    public function match(string $vehicleId, CarbonImmutable $at, bool $hasTime): array
    {
        $eligible = $this->eligible($vehicleId, $at->toDateString());
        $options = array_map(static fn (array $window): array => [
            'id' => (string) $window['trip']->id,
            'label' => $window['label'],
        ], $eligible);

        if (count($eligible) === 1) {
            return ['trip' => $eligible[0]['trip'], 'options' => $options];
        }

        $narrowed = $this->narrow($eligible, $at, $hasTime);

        return [
            'trip' => count($narrowed) === 1 ? $narrowed[0]['trip'] : null,
            'options' => $options,
        ];
    }

    public function find(string $vehicleId, string $tripId, string $date): ?Trip
    {
        foreach ($this->eligible($vehicleId, $date) as $window) {
            if ((string) $window['trip']->id === $tripId) {
                return $window['trip'];
            }
        }

        return null;
    }

    public function label(Trip $trip): string
    {
        foreach ($this->byVehicle[(string) $trip->vehicle_id] ?? [] as $window) {
            if ($window['trip']->id === $trip->id) {
                return $window['label'];
            }
        }

        return $this->window($trip)['label'];
    }

    /**
     * @return list<TripWindow>
     */
    private function eligible(string $vehicleId, string $date): array
    {
        return array_values(array_filter(
            $this->byVehicle[$vehicleId] ?? [],
            static fn (array $window): bool => ($window['from'] === null || $date >= $window['from'])
                && ($window['to'] === null || $date <= $window['to']),
        ));
    }

    /**
     * @param  list<TripWindow>  $windows
     * @return list<TripWindow>
     */
    private function narrow(array $windows, CarbonImmutable $at, bool $hasTime): array
    {
        if ($hasTime) {
            $running = array_values(array_filter(
                $windows,
                static fn (array $window): bool => ($window['start'] === null || $at->gte($window['start']))
                    && ($window['end'] === null || $at->lte($window['end'])),
            ));
            if ($running !== []) {
                $windows = $running;
            }
            if (count($windows) === 1) {
                return $windows;
            }
        }

        $planned = array_values(array_filter(
            $windows,
            static fn (array $window): bool => $window['end'] !== null
                || $window['expected'] === null
                || $at->toDateString() <= $window['expected']->toDateString(),
        ));
        if ($planned !== []) {
            $windows = $planned;
        }
        if (count($windows) === 1) {
            return $windows;
        }

        $active = array_values(array_filter(
            $windows,
            static fn (array $window): bool => $window['trip']->status !== TripStatus::Pending,
        ));

        return $active !== [] ? $active : $windows;
    }

    /**
     * @return TripWindow
     */
    private function window(Trip $trip): array
    {
        $start = $this->local($trip->departure_at ?? $trip->start_at);
        $end = $this->local($trip->actual_arrival_at);
        $from = $trip->lorryReceipt?->lr_date?->toDateString() ?? $start?->toDateString();
        $to = $end?->toDateString();

        $period = $from !== null ? CarbonImmutable::parse($from)->format('d M Y') : 'Open';
        if ($to !== null && $to !== $from) {
            $period .= ' – '.CarbonImmutable::parse($to)->format('d M Y');
        }
        $label = implode(' · ', array_filter([
            $trip->lorryReceipt?->lr_number,
            $period,
            $trip->status->label(),
        ]));

        return [
            'trip' => $trip,
            'from' => $from,
            'to' => $to,
            'start' => $start,
            'end' => $end,
            'expected' => $this->local($trip->expected_end_at),
            'label' => $label,
        ];
    }

    private function local(mixed $value): ?CarbonImmutable
    {
        return $value instanceof \DateTimeInterface
            ? CarbonImmutable::instance($value)->timezone($this->timezone)
            : null;
    }
}
