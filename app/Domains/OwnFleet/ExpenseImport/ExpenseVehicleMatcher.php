<?php

declare(strict_types=1);

namespace App\Domains\OwnFleet\ExpenseImport;

use App\Models\Vehicle;

final class ExpenseVehicleMatcher
{
    /** @var array<string, Vehicle> */
    private array $byRegistration = [];

    /** @var array<array-key, list<Vehicle>> */
    private array $bySuffix = [];

    /**
     * @param  iterable<Vehicle>  $vehicles
     */
    public function __construct(iterable $vehicles)
    {
        foreach ($vehicles as $vehicle) {
            $registration = self::normalize((string) $vehicle->registration_number);
            if ($registration === '') {
                continue;
            }
            $this->byRegistration[$registration] = $vehicle;
            if (preg_match('/(\d{4})$/', $registration, $match) === 1) {
                $this->bySuffix[$match[1]][] = $vehicle;
            }
        }
    }

    /**
     * @return list<Vehicle>
     */
    public function match(string $raw): array
    {
        $value = self::normalize($raw);
        if ($value === '') {
            return [];
        }
        if (isset($this->byRegistration[$value])) {
            return [$this->byRegistration[$value]];
        }
        if (preg_match('/^\d{4}$/', $value) === 1) {
            return $this->bySuffix[$value] ?? [];
        }

        // Masked registrations such as MH12XX1234 or ****1234.
        if (preg_match('/^(?:[A-Z]{2}\d{0,2})?[X*]{2,}(\d{4})$/', strtoupper(preg_replace('/[^A-Za-z0-9*]/', '', $raw) ?? ''), $match) === 1) {
            return $this->bySuffix[$match[1]] ?? [];
        }

        return $this->embedded($raw);
    }

    /**
     * Finds a known registration inside free text, such as a statement header or card name.
     *
     * @return list<Vehicle>
     */
    public function embedded(string $text): array
    {
        $value = self::normalize($text);
        $found = [];
        foreach ($this->byRegistration as $registration => $vehicle) {
            if (strlen((string) $registration) >= 6 && str_contains($value, (string) $registration)) {
                $found[] = $vehicle;
            }
        }

        return $found;
    }

    private static function normalize(string $value): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper($value)) ?? '';
    }
}
