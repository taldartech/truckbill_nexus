<?php

namespace App\Domains\Master\Vehicle;

use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\OwnFleetAssets\Documents\VehicleDocumentComplianceService;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Trip;
use App\Models\Vehicle;
use App\Support\Database\CaseInsensitiveLike;

/**
 * Branch-visible Vehicle options for operational selectors.
 */
final class VehicleOptionQuery
{
    /**
     * @param  list<VehicleOwnership|string>|null  $ownerships
     * @return list<array{
     *     id: string,
     *     registration_number: string,
     *     ownership: string|null,
     *     ownership_label: string|null,
     *     label: string,
     *     owner_party_id: string|null,
     *     owner_name: string|null,
     *     owner_declaration_missing: bool,
     *     primary_driver_party_id: string|null,
     *     primary_driver_name: string|null,
     *     has_active_trip?: bool,
     *     selectable?: bool,
     *     ineligible_reason?: string|null
     * }>
     */
    public function forBranch(
        Company $company,
        Branch $branch,
        int $limit = 200,
        ?string $query = null,
        ?string $selectedId = null,
        ?array $ownerships = null,
        bool $activeOnly = true,
        bool $withTripEligibility = false,
    ): array {
        $limit = max(1, min(300, $limit));

        $busyVehicleMap = [];
        if ($withTripEligibility) {
            /** @var list<string> $busyVehicleIds */
            $busyVehicleIds = Trip::query()
                ->where('company_id', $company->id)
                ->whereNull('deleted_at')
                ->whereIn('status', [TripStatus::Pending->value, TripStatus::InProgress->value])
                ->pluck('vehicle_id')
                ->all();
            $busyVehicleMap = array_fill_keys($busyVehicleIds, true);
        }

        $builder = Vehicle::query()
            ->visibleInBranch($company->id, $branch->id)
            ->whereNull('deleted_at')
            ->with([
                'ownerParty.roles' => fn ($roleQuery) => $roleQuery
                    ->where('role', PartyRoleType::TruckOwner->value)
                    ->whereNull('deleted_at'),
                'primaryDriver.roles' => fn ($roleQuery) => $roleQuery
                    ->where('role', PartyRoleType::Driver->value)
                    ->whereNull('deleted_at')
                    ->whereNull('deactivated_at'),
            ])
            ->orderBy('registration_number')
            ->limit($limit);

        if ($activeOnly) {
            $builder->where('is_active', true);
        }

        if ($ownerships !== null && $ownerships !== []) {
            $values = array_map(
                static fn (VehicleOwnership|string $ownership): string => $ownership instanceof VehicleOwnership
                    ? $ownership->value
                    : (string) $ownership,
                $ownerships,
            );
            $builder->whereIn('ownership', $values);
        }

        if ($query !== null && trim($query) !== '') {
            CaseInsensitiveLike::whereAnyContains($builder, [
                'registration_number',
                'make',
                'model',
            ], $query);
        }

        $vehicles = $builder->get();
        $lastOdometerMap = $this->lastOdometerByVehicle($company);
        /** @var list<string> $vehicleIds */
        $vehicleIds = array_values(array_map('strval', $vehicles->pluck('id')->all()));
        if ($selectedId !== null && $selectedId !== '' && ! in_array($selectedId, $vehicleIds, true)) {
            $vehicleIds[] = $selectedId;
        }
        $complianceMap = app(VehicleDocumentComplianceService::class)->evaluateForVehicles($company, $vehicleIds);

        $options = [];
        $seen = [];
        foreach ($vehicles as $vehicle) {
            $options[] = $this->optionPayload($vehicle, $withTripEligibility, $busyVehicleMap, $lastOdometerMap, $complianceMap);
            $seen[$vehicle->id] = true;
        }

        if ($withTripEligibility) {
            usort($options, static function (array $a, array $b): int {
                $selA = (bool) ($a['selectable'] ?? true);
                $selB = (bool) ($b['selectable'] ?? true);
                if ($selA !== $selB) {
                    return $selA ? -1 : 1;
                }

                return strcmp($a['registration_number'], $b['registration_number']);
            });
        }

        if ($selectedId !== null && $selectedId !== '' && ! isset($seen[$selectedId])) {
            $selected = Vehicle::query()
                ->visibleInBranch($company->id, $branch->id)
                ->whereNull('deleted_at')
                ->whereKey($selectedId)
                ->with([
                    'ownerParty.roles' => fn ($roleQuery) => $roleQuery
                        ->where('role', PartyRoleType::TruckOwner->value)
                        ->whereNull('deleted_at'),
                    'primaryDriver.roles' => fn ($roleQuery) => $roleQuery
                        ->where('role', PartyRoleType::Driver->value)
                        ->whereNull('deleted_at')
                        ->whereNull('deactivated_at'),
                ])
                ->first();

            if ($selected !== null) {
                array_unshift($options, $this->optionPayload($selected, $withTripEligibility, $busyVehicleMap, $lastOdometerMap, $complianceMap));
            }
        }

        return $options;
    }

    /**
     * @return array<string, string>
     */
    private function lastOdometerByVehicle(Company $company): array
    {
        $rows = Trip::query()
            ->where('company_id', $company->id)
            ->whereNull('deleted_at')
            ->where(function ($query): void {
                $query->whereNotNull('ending_odometer')
                    ->orWhereNotNull('starting_odometer');
            })
            ->orderByDesc('actual_arrival_at')
            ->orderByDesc('departure_at')
            ->orderByDesc('created_at')
            ->get(['vehicle_id', 'ending_odometer', 'starting_odometer']);

        $map = [];
        foreach ($rows as $row) {
            $vehicleId = (string) $row->vehicle_id;
            if ($vehicleId === '' || isset($map[$vehicleId])) {
                continue;
            }
            $value = $row->ending_odometer ?? $row->starting_odometer;
            if ($value !== null) {
                $map[$vehicleId] = (string) $value;
            }
        }

        return $map;
    }

    /**
     * @param  array<string, bool>  $busyVehicleMap
     * @param  array<string, string>  $lastOdometerMap
     * @param  array<string, array{warnings: list<string>, blocking_issues: list<string>, expiring_count: int, expired_count: int}>  $complianceMap
     * @return array{
     *     id: string,
     *     registration_number: string,
     *     ownership: string|null,
     *     ownership_label: string|null,
     *     label: string,
     *     owner_party_id: string|null,
     *     owner_name: string|null,
     *     owner_declaration_missing: bool,
     *     primary_driver_party_id: string|null,
     *     primary_driver_name: string|null,
     *     primary_driver_type: string|null,
     *     primary_driver_license_expiry: string|null,
     *     capacity_mt: string|null,
     *     default_mileage_km_per_liter: string|null,
     *     fuel_tank_capacity_ltr: string|null,
     *     last_odometer_km: string|null,
     *     operational_status?: string|null,
     *     operational_status_label?: string|null,
     *     document_warnings?: list<string>,
     *     document_blocking_issues?: list<string>,
     *     document_expiring_count?: int,
     *     document_expired_count?: int,
     *     has_active_trip?: bool,
     *     selectable?: bool,
     *     ineligible_reason?: string|null
     * }
     */
    private function optionPayload(
        Vehicle $vehicle,
        bool $withTripEligibility = false,
        array $busyVehicleMap = [],
        array $lastOdometerMap = [],
        array $complianceMap = [],
    ): array {
        $ownership = $vehicle->ownership;
        $owner = $vehicle->ownerParty;
        $declarationMissing = false;
        if ($owner !== null) {
            $attrs = $owner->roles->first()?->role_attributes;
            $declarationMissing = ! filter_var(
                is_array($attrs) ? ($attrs['declaration'] ?? false) : false,
                FILTER_VALIDATE_BOOLEAN,
            );
        }

        $driverAttrs = $vehicle->primaryDriver?->roles->first()?->role_attributes;
        $driverType = is_array($driverAttrs) && isset($driverAttrs['driver_type'])
            ? (string) $driverAttrs['driver_type']
            : null;
        $driverLicenseExpiry = is_array($driverAttrs) && filled($driverAttrs['license_expiry'] ?? null)
            ? (string) $driverAttrs['license_expiry']
            : null;

        $compliance = $complianceMap[$vehicle->id] ?? [
            'warnings' => [],
            'blocking_issues' => [],
            'expiring_count' => 0,
            'expired_count' => 0,
        ];

        $payload = [
            'id' => $vehicle->id,
            'registration_number' => (string) $vehicle->registration_number,
            'ownership' => $ownership?->value,
            'ownership_label' => $ownership?->label(),
            'label' => trim($vehicle->registration_number.' · '.($ownership?->label() ?? 'Unclassified')),
            'owner_party_id' => $vehicle->owner_party_id,
            'owner_name' => $owner?->name,
            'owner_declaration_missing' => $declarationMissing,
            'primary_driver_party_id' => $vehicle->primaryDriver?->id,
            'primary_driver_name' => $vehicle->primaryDriver?->name,
            'primary_driver_type' => $driverType,
            'primary_driver_license_expiry' => $driverLicenseExpiry,
            'capacity_mt' => $vehicle->capacity_mt !== null ? (string) $vehicle->capacity_mt : null,
            'default_mileage_km_per_liter' => $vehicle->default_mileage_km_per_liter !== null ? (string) $vehicle->default_mileage_km_per_liter : null,
            'fuel_tank_capacity_ltr' => $vehicle->fuel_tank_capacity_ltr !== null ? (string) $vehicle->fuel_tank_capacity_ltr : null,
            'last_odometer_km' => $vehicle->current_odometer_km !== null
                ? (string) $vehicle->current_odometer_km
                : ($lastOdometerMap[$vehicle->id] ?? null),
            'operational_status' => $vehicle->operational_status->value,
            'operational_status_label' => $vehicle->operational_status->label(),
            'document_warnings' => $compliance['warnings'],
            'document_blocking_issues' => $compliance['blocking_issues'],
            'document_expiring_count' => $compliance['expiring_count'],
            'document_expired_count' => $compliance['expired_count'],
        ];

        if ($withTripEligibility) {
            $hasActiveTrip = $ownership === VehicleOwnership::Own && isset($busyVehicleMap[$vehicle->id]);
            $blockingMaintenance = $ownership === VehicleOwnership::Own && $vehicle->isBlockingMaintenance();
            $blockingDocs = $ownership === VehicleOwnership::Own && $compliance['blocking_issues'] !== [];
            $payload['has_active_trip'] = $hasActiveTrip;
            $payload['selectable'] = ! $hasActiveTrip && ! $blockingMaintenance && ! $blockingDocs;
            $payload['ineligible_reason'] = $hasActiveTrip
                ? 'Vehicle already has an active OwnFleet Trip in this company.'
                : ($blockingMaintenance
                    ? 'Vehicle is currently '.$vehicle->operational_status->label().'.'
                    : ($blockingDocs
                        ? 'Expired blocking document(s): '.implode('; ', $compliance['blocking_issues'])
                        : null));
        }

        return $payload;
    }
}
