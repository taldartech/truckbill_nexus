<?php

declare(strict_types=1);

namespace App\Domains\OwnFleet\ExpenseImport;

use App\Domains\OwnFleet\ExpenseImport\Enums\ExpenseDateFormat;
use App\Domains\OwnFleet\ExpenseImport\Enums\ExpenseImportKind;
use App\Domains\OwnFleet\ExpenseImport\Enums\ExpenseImportRowStatus;
use App\Models\Vehicle;
use App\Support\Money\DecimalMoney;

/**
 * Turns raw statement rows into validated expense candidates for one batch.
 *
 * @phpstan-type EvaluatedRow array{row_number: int, status: ExpenseImportRowStatus, source: array<string, string>, payload: array<string, mixed>, errors: list<string>, fingerprint: string|null, vehicle_id: string|null, trip_id: string|null}
 */
final class ExpenseImportRowEvaluator
{
    private const string MAX_AMOUNT = '9999999999.99';

    private readonly ExpenseValueNormalizer $normalizer;

    private readonly ExpenseVehicleMatcher $vehicleMatcher;

    private readonly ExpenseDuplicateDetector $duplicates;

    /** @var array<string, string> */
    private array $vendorIdsByName = [];

    /**
     * @param  array<string, Vehicle>  $vehicles
     * @param  array<string, string>  $vendors  Party id => vendor name, preferred matches first.
     */
    public function __construct(
        private readonly string $companyId,
        private readonly ExpenseImportKind $kind,
        private readonly string $categoryId,
        private readonly ExpenseDateFormat $dateFormat,
        private readonly string $timezone,
        private readonly array $vehicles,
        private readonly ExpenseTripMatcher $trips,
        private readonly array $vendors = [],
        private readonly ?string $defaultVehicleId = null,
        private readonly ?string $defaultVendorId = null,
    ) {
        $this->normalizer = new ExpenseValueNormalizer;
        $this->vehicleMatcher = new ExpenseVehicleMatcher($vehicles);
        $this->duplicates = new ExpenseDuplicateDetector($kind);
        foreach ($vendors as $id => $name) {
            $this->vendorIdsByName[$this->vendorKey($name)] ??= (string) $id;
        }
    }

    /**
     * @param  array<int, array<string, string>>  $sources  Keyed by row number.
     * @return array<int, EvaluatedRow>
     */
    public function evaluate(array $sources): array
    {
        $rows = [];
        $keys = [];
        $tripIds = [];
        $dates = [];

        foreach ($sources as $rowNumber => $source) {
            $row = $this->evaluateRow($rowNumber, $source);
            $rows[$rowNumber] = $row;
            if ($row['status'] !== ExpenseImportRowStatus::Invalid) {
                array_push($keys, ...$this->duplicates->keys($this->identity($row)));
                if ($row['trip_id'] !== null) {
                    $tripIds[] = $row['trip_id'];
                    $dates[] = (string) $row['payload']['expense_date'];
                }
            }
        }

        $this->duplicates->load($this->companyId, $this->categoryId, $keys, $tripIds, $dates);

        foreach ($rows as $rowNumber => $row) {
            if ($row['status'] === ExpenseImportRowStatus::Invalid) {
                continue;
            }
            $identity = $this->identity($row);
            $rows[$rowNumber]['fingerprint'] = $this->duplicates->fingerprint(
                (string) $identity['reference'],
                (string) $identity['transacted_at'],
                (string) $identity['amount'],
                (string) $identity['vehicle_id'],
            );
            $check = $this->duplicates->inspect($rowNumber, $identity);
            if ($check['status'] === ExpenseImportRowStatus::Duplicate) {
                $rows[$rowNumber]['status'] = $check['status'];
                $rows[$rowNumber]['errors'] = [(string) $check['message']];
            } elseif ($check['status'] === ExpenseImportRowStatus::PotentialDuplicate && $row['status'] === ExpenseImportRowStatus::Valid) {
                $rows[$rowNumber]['status'] = $check['status'];
                $rows[$rowNumber]['errors'] = [(string) $check['message']];
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, string>  $source
     * @return EvaluatedRow
     */
    private function evaluateRow(int $rowNumber, array $source): array
    {
        $errors = [];
        $parsed = $this->normalizer->inspectDateTime(
            $source['transaction_date'] ?? '',
            $source['transaction_time'] ?? '',
            $this->dateFormat,
            $this->timezone,
        );
        if ($parsed['date_error'] !== null) {
            $errors[] = $parsed['date_error'];
        }
        if ($parsed['time_error'] !== null) {
            $errors[] = $parsed['time_error'];
        }
        $date = $parsed['date_error'] === null && $parsed['time_error'] === null && $parsed['at'] !== null
            ? ['at' => $parsed['at'], 'has_time' => $parsed['has_time']]
            : null;

        [$amount, $litres, $rate, $amountErrors] = $this->amounts($source);
        array_push($errors, ...$amountErrors);

        $vehicle = $this->vehicle($source, $errors);

        $location = $this->normalizer->clean($source['location'] ?? '');
        $vendorId = null;
        $vendorDue = false;
        if ($this->kind === ExpenseImportKind::Fuel) {
            $vendorId = $this->vendor($source, $location, $errors);
            if ($location === '' && $vendorId !== null) {
                $location = $this->normalizer->clean($this->vendors[$vendorId]);
            }
            $vendorDue = $this->vendorDue($source['vendor_due'] ?? '', $errors);
            if ($vendorDue && $vendorId === null) {
                $errors[] = $location === ''
                    ? 'Vendor Due needs a vendor. Choose a vendor.'
                    : "No vendor matches \"{$location}\". Choose a vendor for Vendor Due.";
            }
        }

        $payload = [
            'transacted_at' => $date === null ? null : $date['at']->format($date['has_time'] ? 'Y-m-d H:i:s' : 'Y-m-d'),
            'expense_date' => $date === null ? null : $date['at']->toDateString(),
            'vehicle_number' => $vehicle->registration_number ?? $this->normalizer->clean($source['vehicle'] ?? '', 64),
            'amount' => $amount,
            'litres' => $litres,
            'rate' => $rate,
            'reference' => $this->normalizer->clean($source['reference'] ?? '', 120),
            'location' => $location,
            'vendor_party_id' => $vendorId,
            'vendor_name' => $vendorId !== null ? $this->vendors[$vendorId] : null,
            'vendor_due' => $vendorDue,
            'trip_label' => null,
            'trip_options' => [],
        ];

        $status = $errors === [] ? ExpenseImportRowStatus::Valid : ExpenseImportRowStatus::Invalid;
        $tripId = null;

        if ($vehicle !== null && $date !== null) {
            $vehicleId = (string) $vehicle->id;
            $match = $this->trips->match($vehicleId, $date['at'], $date['has_time']);
            $payload['trip_options'] = $match['options'];
            $trip = $match['trip'];
            $chosen = $source['trip_id'] ?? '';
            if ($chosen !== '') {
                $trip = $this->trips->find($vehicleId, $chosen, $date['at']->toDateString());
                if ($trip === null && $status === ExpenseImportRowStatus::Valid) {
                    $status = ExpenseImportRowStatus::Unmatched;
                    $errors[] = 'The selected trip does not cover this vehicle and date. Choose another trip.';
                }
            } elseif ($trip === null && $status === ExpenseImportRowStatus::Valid) {
                $status = ExpenseImportRowStatus::Unmatched;
                $errors[] = $match['options'] === []
                    ? 'No trip for '.$vehicle->registration_number.' covers this date in this branch.'
                    : count($match['options']).' trips overlap this date. Choose the trip.';
            }
            if ($trip !== null) {
                $tripId = (string) $trip->id;
                $payload['trip_label'] = $this->trips->label($trip);
            }
        }

        return [
            'row_number' => $rowNumber,
            'status' => $status,
            'source' => $source,
            'payload' => $payload,
            'errors' => $errors,
            'fingerprint' => null,
            'vehicle_id' => $vehicle !== null ? (string) $vehicle->id : null,
            'trip_id' => $tripId,
        ];
    }

    /**
     * @param  array<string, string>  $source
     * @param  list<string>  $errors
     */
    private function vendor(array $source, string $location, array &$errors): ?string
    {
        $chosen = $source['vendor_party_id'] ?? '';
        if ($chosen !== '') {
            if (! isset($this->vendors[$chosen])) {
                $errors[] = 'The selected vendor is not available.';

                return null;
            }

            return $chosen;
        }

        if ($location === '') {
            return $this->defaultVendorId !== null && isset($this->vendors[$this->defaultVendorId])
                ? $this->defaultVendorId
                : null;
        }

        return $this->vendorIdsByName[$this->vendorKey($location)] ?? null;
    }

    private function vendorKey(string $name): string
    {
        return mb_strtolower($this->normalizer->clean($name));
    }

    /**
     * @param  list<string>  $errors
     */
    private function vendorDue(string $raw, array &$errors): bool
    {
        $value = strtolower(trim($raw));
        if ($value === '' || $value === 'no') {
            return false;
        }
        if ($value === 'yes') {
            return true;
        }

        $errors[] = 'Vendor Due "'.trim($raw).'" is not valid. Use Yes or No.';

        return false;
    }

    /**
     * @param  array<string, string>  $source
     * @param  list<string>  $errors
     */
    private function vehicle(array $source, array &$errors): ?Vehicle
    {
        $chosen = $source['vehicle_id'] ?? '';
        if ($chosen !== '') {
            $vehicle = $this->vehicles[$chosen] ?? null;
            if ($vehicle === null) {
                $errors[] = 'The selected vehicle is not available.';
            }

            return $vehicle;
        }

        $raw = $this->normalizer->clean($source['vehicle'] ?? '', 64);
        if ($raw === '') {
            $vehicle = $this->defaultVehicleId !== null ? ($this->vehicles[$this->defaultVehicleId] ?? null) : null;
            if ($vehicle === null) {
                $errors[] = 'Vehicle number is required.';
            }

            return $vehicle;
        }

        $matches = $this->vehicleMatcher->match($raw);
        if (count($matches) === 1) {
            return $matches[0];
        }

        $errors[] = $matches === []
            ? "Vehicle \"{$raw}\" was not found. Choose a vehicle."
            : "Several vehicles match \"{$raw}\". Choose a vehicle.";

        return null;
    }

    /**
     * @param  array<string, string>  $source
     * @return array{0: numeric-string|null, 1: numeric-string|null, 2: numeric-string|null, 3: list<string>}
     */
    private function amounts(array $source): array
    {
        $errors = [];
        $amount = $this->positive($source['amount'] ?? '', 'Amount', 2, $errors);
        $litres = null;
        $rate = null;

        if ($this->kind === ExpenseImportKind::Fuel) {
            $litres = $this->positive($source['litres'] ?? '', 'Litres', 3, $errors, $amount !== null);
            $rate = $this->positive($source['rate'] ?? '', 'Rate', 4, $errors, $amount !== null);

            if ($errors === []) {
                if ($amount === null && $litres !== null && $rate !== null) {
                    $amount = DecimalMoney::roundHalfUp(bcmul($litres, $rate, 8), 2);
                } elseif ($amount !== null && $litres !== null && $rate === null) {
                    $rate = DecimalMoney::roundHalfUp(bcdiv($amount, $litres, 8), 4);
                } elseif ($amount !== null && $rate !== null && $litres === null) {
                    $litres = DecimalMoney::roundHalfUp(bcdiv($amount, $rate, 8), 3);
                }
                if (($litres !== null && bccomp($litres, '0', 3) !== 1) || ($rate !== null && bccomp($rate, '0', 4) !== 1)) {
                    $errors[] = 'Litres and rate could not be calculated from these values.';
                }
            }
        }

        if ($errors === [] && ($amount === null || bccomp($amount, '0', 2) !== 1)) {
            $errors[] = $this->kind === ExpenseImportKind::Fuel
                ? 'Enter Amount, or both Litres and Rate.'
                : 'Amount is required.';
        }
        if ($amount !== null && bccomp($amount, self::MAX_AMOUNT, 2) === 1) {
            $errors[] = 'Amount is too large.';
        }

        return [$amount, $litres, $rate, $errors];
    }

    /**
     * @param  list<string>  $errors
     * @return numeric-string|null
     */
    private function positive(string $raw, string $label, int $scale, array &$errors, bool $zeroIsBlank = false): ?string
    {
        if ($this->normalizer->isBlank($raw)) {
            return null;
        }
        $value = $this->normalizer->parseDecimal($raw, $scale);
        if ($value === null) {
            $errors[] = "{$label} \"{$raw}\" is not a number.";

            return null;
        }
        if ($zeroIsBlank && bccomp($value, '0', $scale) === 0) {
            return null;
        }
        if (bccomp($value, '0', $scale) !== 1) {
            $errors[] = "{$label} must be greater than zero.";

            return null;
        }

        return $value;
    }

    /**
     * @param  EvaluatedRow  $row
     * @return array<string, mixed>
     */
    private function identity(array $row): array
    {
        return [
            'reference' => $row['payload']['reference'],
            'transacted_at' => $row['payload']['transacted_at'],
            'expense_date' => $row['payload']['expense_date'],
            'amount' => $row['payload']['amount'],
            'vehicle_id' => $row['vehicle_id'],
            'trip_id' => $row['trip_id'],
        ];
    }
}
