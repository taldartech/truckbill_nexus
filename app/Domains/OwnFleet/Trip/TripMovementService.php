<?php

namespace App\Domains\OwnFleet\Trip;

use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\OwnFleet\Trip\Exceptions\TripAuthorizationException;
use App\Domains\OwnFleet\Trip\Exceptions\TripConflictException;
use App\Domains\OwnFleet\Trip\Exceptions\TripDomainException;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Party;
use App\Models\PartyRole;
use App\Models\Station;
use App\Models\Trip;
use App\Models\TripDrop;
use App\Models\TripDropPickupAllocation;
use App\Models\TripPickup;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * OwnFleet multi-point pickup / drop / allocation engine (Rules §9).
 */
final class TripMovementService
{
    public function __construct(
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
    ) {}

    /**
     * @param  array{
     *     station_id: string,
     *     consignor_party_id?: string|null,
     *     goods_description?: string|null,
     *     weight: string|float|int,
     *     pickup_date: string
     * }  $payload
     */
    public function addPickup(Trip $trip, User $actor, array $payload): TripPickup
    {
        $this->assertEditable($trip, $actor);

        $stationId = $payload['station_id'];
        $weight = $this->requirePositiveDecimal($payload['weight'], 'weight', 3);
        $rawPickupDate = trim((string) $payload['pickup_date']);
        if ($rawPickupDate === '') {
            throw ValidationException::withMessages(['pickup_date' => 'Pickup date is required.']);
        }
        try {
            $parsedPickup = CarbonImmutable::createFromFormat('!Y-m-d', $rawPickupDate);
            if ($parsedPickup === null) {
                throw ValidationException::withMessages(['pickup_date' => 'Pickup date must be a valid YYYY-MM-DD date.']);
            }
            $pickupDate = $parsedPickup->toDateString();
        } catch (InvalidFormatException) {
            throw ValidationException::withMessages(['pickup_date' => 'Pickup date must be a valid YYYY-MM-DD date.']);
        }

        $company = Company::query()->findOrFail($trip->company_id);
        $branch = Branch::query()->findOrFail($trip->branch_id);
        $this->assertStation($stationId);
        $consignorId = filled($payload['consignor_party_id'] ?? null) ? (string) $payload['consignor_party_id'] : null;
        if ($consignorId !== null) {
            $this->assertPartyRole($company, $branch, $consignorId, PartyRoleType::Customer, 'consignor_party_id');
        }

        return $this->auditedTransaction->run(function () use ($trip, $company, $branch, $stationId, $consignorId, $payload, $weight, $pickupDate): TripPickup {
            return $this->withTenant($company, $branch, function () use ($trip, $company, $stationId, $consignorId, $payload, $weight, $pickupDate): TripPickup {
                $locked = Trip::query()->whereKey($trip->id)->lockForUpdate()->firstOrFail();
                $this->assertTripMutable($locked);

                $priorPickupDate = TripPickup::query()
                    ->where('trip_id', $locked->id)
                    ->whereNull('deleted_at')
                    ->max('pickup_date');
                if ($priorPickupDate !== null) {
                    $priorDateStr = $priorPickupDate instanceof CarbonInterface
                        ? $priorPickupDate->toDateString()
                        : CarbonImmutable::parse((string) $priorPickupDate)->toDateString();
                    if ($pickupDate < $priorDateStr) {
                        throw ValidationException::withMessages([
                            'pickup_date' => "Pickup date cannot be earlier than the previous pickup date ({$priorDateStr}).",
                        ]);
                    }
                }

                if ($locked->actual_arrival_at !== null) {
                    $timezone = $company->timezone ?: 'Asia/Kolkata';
                    $tripEndDate = CarbonImmutable::instance($locked->actual_arrival_at)->timezone($timezone)->toDateString();
                    if ($pickupDate > $tripEndDate) {
                        throw ValidationException::withMessages([
                            'pickup_date' => "Pickup date cannot be later than Trip arrival date ({$tripEndDate}).",
                        ]);
                    }
                }

                $position = (int) TripPickup::query()
                    ->where('trip_id', $locked->id)
                    ->whereNull('deleted_at')
                    ->max('position') + 1;

                $pickup = TripPickup::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $locked->company_id,
                    'trip_id' => $locked->id,
                    'position' => $position,
                    'station_id' => $stationId,
                    'consignor_party_id' => $consignorId,
                    'goods_description' => filled($payload['goods_description'] ?? null)
                        ? trim((string) $payload['goods_description'])
                        : null,
                    'weight' => $weight,
                    'pickup_date' => $pickupDate,
                ]);

                $this->audit->write(
                    AuditAction::Created,
                    TripPickup::class,
                    $pickup->id,
                    remark: 'Add trip pickup',
                    before: null,
                    after: $pickup->toArray(),
                );

                return $pickup;
            });
        });
    }

    /**
     * @param  array{
     *     station_id: string,
     *     consignee_party_id?: string|null
     * }  $payload
     */
    public function addDrop(Trip $trip, User $actor, array $payload): TripDrop
    {
        $this->assertEditable($trip, $actor);

        $stationId = $payload['station_id'];
        $company = Company::query()->findOrFail($trip->company_id);
        $branch = Branch::query()->findOrFail($trip->branch_id);
        $this->assertStation($stationId);
        $consigneeId = filled($payload['consignee_party_id'] ?? null) ? (string) $payload['consignee_party_id'] : null;
        if ($consigneeId !== null) {
            $this->assertPartyRole($company, $branch, $consigneeId, PartyRoleType::Customer, 'consignee_party_id');
        }

        return $this->auditedTransaction->run(function () use ($trip, $company, $branch, $stationId, $consigneeId): TripDrop {
            return $this->withTenant($company, $branch, function () use ($trip, $stationId, $consigneeId): TripDrop {
                $locked = Trip::query()->whereKey($trip->id)->lockForUpdate()->firstOrFail();
                $this->assertTripMutable($locked);

                $position = (int) TripDrop::query()
                    ->where('trip_id', $locked->id)
                    ->whereNull('deleted_at')
                    ->max('position') + 1;

                $drop = TripDrop::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $locked->company_id,
                    'trip_id' => $locked->id,
                    'position' => $position,
                    'station_id' => $stationId,
                    'consignee_party_id' => $consigneeId,
                ]);

                $this->audit->write(
                    AuditAction::Created,
                    TripDrop::class,
                    $drop->id,
                    remark: 'Add trip drop',
                    before: null,
                    after: $drop->toArray(),
                );

                return $drop;
            });
        });
    }

    /**
     * Soft-delete a pickup and its allocations while the Trip remains mutable (Rules §9).
     */
    public function removePickup(Trip $trip, User $actor, TripPickup $pickup): void
    {
        $this->assertEditable($trip, $actor);

        if ($pickup->trip_id !== $trip->id || $pickup->company_id !== $trip->company_id) {
            throw new TripDomainException('Pickup does not belong to this Trip.');
        }

        $company = Company::query()->findOrFail($trip->company_id);
        $branch = Branch::query()->findOrFail($trip->branch_id);

        $this->auditedTransaction->run(function () use ($trip, $company, $branch, $pickup): void {
            $this->withTenant($company, $branch, function () use ($trip, $pickup): void {
                $locked = Trip::query()->whereKey($trip->id)->lockForUpdate()->firstOrFail();
                $this->assertTripMutable($locked);

                $row = TripPickup::query()
                    ->whereKey($pickup->id)
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->first();

                if ($row === null) {
                    throw new TripDomainException('Pickup not found.');
                }

                $allocations = TripDropPickupAllocation::query()
                    ->where('trip_pickup_id', $row->id)
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->get();

                foreach ($allocations as $allocation) {
                    $beforeAllocation = $allocation->toArray();
                    $allocation->delete();
                    $this->audit->write(
                        AuditAction::Deleted,
                        TripDropPickupAllocation::class,
                        $allocation->id,
                        remark: 'Remove allocation with trip pickup',
                        before: $beforeAllocation,
                        after: null,
                    );
                }

                $before = $row->toArray();
                $row->delete();

                $this->audit->write(
                    AuditAction::Deleted,
                    TripPickup::class,
                    $row->id,
                    remark: 'Remove trip pickup',
                    before: $before,
                    after: null,
                );
            });
        });
    }

    /**
     * Soft-delete a drop and its allocations while the Trip remains mutable (Rules §9).
     */
    public function removeDrop(Trip $trip, User $actor, TripDrop $drop): void
    {
        $this->assertEditable($trip, $actor);

        if ($drop->trip_id !== $trip->id || $drop->company_id !== $trip->company_id) {
            throw new TripDomainException('Drop does not belong to this Trip.');
        }

        $company = Company::query()->findOrFail($trip->company_id);
        $branch = Branch::query()->findOrFail($trip->branch_id);

        $this->auditedTransaction->run(function () use ($trip, $company, $branch, $drop): void {
            $this->withTenant($company, $branch, function () use ($trip, $drop): void {
                $locked = Trip::query()->whereKey($trip->id)->lockForUpdate()->firstOrFail();
                $this->assertTripMutable($locked);

                $row = TripDrop::query()
                    ->whereKey($drop->id)
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->first();

                if ($row === null) {
                    throw new TripDomainException('Drop not found.');
                }

                $allocations = TripDropPickupAllocation::query()
                    ->where('trip_drop_id', $row->id)
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->get();

                foreach ($allocations as $allocation) {
                    $beforeAllocation = $allocation->toArray();
                    $allocation->delete();
                    $this->audit->write(
                        AuditAction::Deleted,
                        TripDropPickupAllocation::class,
                        $allocation->id,
                        remark: 'Remove allocation with trip drop',
                        before: $beforeAllocation,
                        after: null,
                    );
                }

                $before = $row->toArray();
                $row->delete();

                $this->audit->write(
                    AuditAction::Deleted,
                    TripDrop::class,
                    $row->id,
                    remark: 'Remove trip drop',
                    before: $before,
                    after: null,
                );
            });
        });
    }

    /**
     * @param  array{
     *     trip_pickup_id: string,
     *     trip_drop_id: string,
     *     allocation_weight: string|float|int,
     *     rate?: string|float|int|null,
     *     freight?: string|float|int|null,
     *     distance?: string|float|int|null,
     *     package_count?: string|float|int|null,
     *     ewb_number?: string|null,
     *     goods_value?: string|float|int|null
     * }  $payload
     */
    public function upsertAllocation(Trip $trip, User $actor, array $payload): TripDropPickupAllocation
    {
        $this->assertEditable($trip, $actor);

        $pickupId = $payload['trip_pickup_id'];
        $dropId = $payload['trip_drop_id'];
        $weight = $this->requirePositiveDecimal($payload['allocation_weight'], 'allocation_weight', 3);
        $rate = $this->optionalNonNegativeDecimal($payload['rate'] ?? null, 'rate', 4) ?? '0.0000';
        $freight = $this->optionalNonNegativeDecimal($payload['freight'] ?? null, 'freight', 2) ?? '0.00';
        $distance = $this->optionalNonNegativeDecimal($payload['distance'] ?? null, 'distance', 1);
        $packageCount = $this->optionalNonNegativeDecimal($payload['package_count'] ?? null, 'package_count', 3);
        $goodsValue = $this->optionalNonNegativeDecimal($payload['goods_value'] ?? null, 'goods_value', 2);
        $ewb = filled($payload['ewb_number'] ?? null) ? trim((string) $payload['ewb_number']) : null;

        $company = Company::query()->findOrFail($trip->company_id);
        $branch = Branch::query()->findOrFail($trip->branch_id);

        try {
            return $this->auditedTransaction->run(function () use (
                $trip,
                $company,
                $branch,
                $pickupId,
                $dropId,
                $weight,
                $rate,
                $freight,
                $distance,
                $packageCount,
                $goodsValue,
                $ewb,
            ): TripDropPickupAllocation {
                return $this->withTenant($company, $branch, function () use (
                    $trip,
                    $pickupId,
                    $dropId,
                    $weight,
                    $rate,
                    $freight,
                    $distance,
                    $packageCount,
                    $goodsValue,
                    $ewb,
                ): TripDropPickupAllocation {
                    $locked = Trip::query()->whereKey($trip->id)->lockForUpdate()->firstOrFail();
                    $this->assertTripMutable($locked);

                    $pickup = TripPickup::query()
                        ->where('company_id', $locked->company_id)
                        ->where('trip_id', $locked->id)
                        ->whereKey($pickupId)
                        ->whereNull('deleted_at')
                        ->lockForUpdate()
                        ->first();

                    $drop = TripDrop::query()
                        ->where('company_id', $locked->company_id)
                        ->where('trip_id', $locked->id)
                        ->whereKey($dropId)
                        ->whereNull('deleted_at')
                        ->lockForUpdate()
                        ->first();

                    if ($pickup === null) {
                        throw ValidationException::withMessages(['trip_pickup_id' => 'Pickup not found on this Trip.']);
                    }
                    if ($drop === null) {
                        throw ValidationException::withMessages(['trip_drop_id' => 'Drop not found on this Trip.']);
                    }

                    $existing = TripDropPickupAllocation::query()
                        ->where('trip_drop_id', $drop->id)
                        ->where('trip_pickup_id', $pickup->id)
                        ->whereNull('deleted_at')
                        ->lockForUpdate()
                        ->first();

                    $otherRows = TripDropPickupAllocation::query()
                        ->where('trip_pickup_id', $pickup->id)
                        ->whereNull('deleted_at')
                        ->when($existing !== null, fn ($q) => $q->where('id', '!=', $existing->id))
                        ->lockForUpdate()
                        ->get(['allocation_weight']);

                    $otherAllocated = bcadd('0', '0', 3);
                    foreach ($otherRows as $otherRow) {
                        $otherAllocated = bcadd($otherAllocated, $this->storedDecimal($otherRow->allocation_weight, 3), 3);
                    }

                    $remaining = bcsub($this->storedDecimal($pickup->weight, 3), $otherAllocated, 3);
                    if (bccomp($weight, $remaining, 3) === 1) {
                        throw ValidationException::withMessages([
                            'allocation_weight' => 'Allocation exceeds remaining pickup weight ('.$remaining.').',
                        ]);
                    }

                    if ($existing !== null) {
                        $before = $existing->toArray();
                        $existing->fill([
                            'allocation_weight' => $weight,
                            'rate' => $rate,
                            'freight' => $freight,
                            'distance' => $distance,
                            'package_count' => $packageCount,
                            'ewb_number' => $ewb,
                            'goods_value' => $goodsValue,
                            'lock_version' => ((int) $existing->lock_version) + 1,
                        ]);
                        $existing->save();

                        $this->audit->write(
                            AuditAction::Updated,
                            TripDropPickupAllocation::class,
                            $existing->id,
                            remark: 'Update trip allocation',
                            before: $before,
                            after: $existing->fresh()?->toArray(),
                        );

                        return $existing->fresh() ?? $existing;
                    }

                    $allocation = TripDropPickupAllocation::query()->create([
                        'id' => (string) Str::uuid(),
                        'company_id' => $locked->company_id,
                        'trip_id' => $locked->id,
                        'trip_drop_id' => $drop->id,
                        'trip_pickup_id' => $pickup->id,
                        'allocation_weight' => $weight,
                        'rate' => $rate,
                        'freight' => $freight,
                        'distance' => $distance,
                        'package_count' => $packageCount,
                        'ewb_number' => $ewb,
                        'goods_value' => $goodsValue,
                        'lock_version' => 0,
                    ]);

                    $this->audit->write(
                        AuditAction::Created,
                        TripDropPickupAllocation::class,
                        $allocation->id,
                        remark: 'Create trip allocation',
                        before: null,
                        after: $allocation->toArray(),
                    );

                    return $allocation;
                });
            });
        } catch (UniqueConstraintViolationException $e) {
            throw new TripConflictException('Allocation already exists for this pickup and drop.', previous: $e);
        }
    }

    public function removeAllocation(Trip $trip, User $actor, TripDropPickupAllocation $allocation): void
    {
        $this->assertEditable($trip, $actor);

        if ($allocation->trip_id !== $trip->id || $allocation->company_id !== $trip->company_id) {
            throw new TripDomainException('Allocation does not belong to this Trip.');
        }

        $company = Company::query()->findOrFail($trip->company_id);
        $branch = Branch::query()->findOrFail($trip->branch_id);

        $this->auditedTransaction->run(function () use ($trip, $company, $branch, $allocation): void {
            $this->withTenant($company, $branch, function () use ($trip, $allocation): void {
                $locked = Trip::query()->whereKey($trip->id)->lockForUpdate()->firstOrFail();
                $this->assertTripMutable($locked);

                $row = TripDropPickupAllocation::query()
                    ->whereKey($allocation->id)
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->first();

                if ($row === null) {
                    throw new TripDomainException('Allocation not found.');
                }

                $before = $row->toArray();
                $row->delete();

                $this->audit->write(
                    AuditAction::Deleted,
                    TripDropPickupAllocation::class,
                    $row->id,
                    remark: 'Remove trip allocation',
                    before: $before,
                    after: null,
                );
            });
        });
    }

    /**
     * @return array{
     *     pickups: list<array{id: string, weight: string, allocated: string, remaining: string, reconciled: bool}>,
     *     total_freight: string,
     *     all_reconciled: bool,
     *     freight_positive: bool,
     *     completion_ready: bool
     * }
     */
    public function reconciliationSummary(Trip $trip): array
    {
        $pickups = TripPickup::query()
            ->where('trip_id', $trip->id)
            ->whereNull('deleted_at')
            ->orderBy('position')
            ->get();

        $rows = [];
        $allReconciled = $pickups->isNotEmpty();
        $totalFreight = bcadd('0', '0', 2);

        foreach ($pickups as $pickup) {
            $allocated = TripDropPickupAllocation::query()
                ->where('trip_pickup_id', $pickup->id)
                ->whereNull('deleted_at')
                ->sum('allocation_weight');
            $allocatedStr = $this->numericString((string) $allocated, 3);
            $remaining = bcsub($this->storedDecimal($pickup->weight, 3), $allocatedStr, 3);
            $reconciled = bccomp($remaining, '0.000', 3) === 0;
            if (! $reconciled) {
                $allReconciled = false;
            }
            $rows[] = [
                'id' => $pickup->id,
                'weight' => (string) $pickup->weight,
                'allocated' => $allocatedStr,
                'remaining' => $remaining,
                'reconciled' => $reconciled,
            ];
        }

        if ($pickups->isEmpty()) {
            $allReconciled = false;
        }

        $totalFreight = $this->numericString((string) TripDropPickupAllocation::query()
            ->where('trip_id', $trip->id)
            ->whereNull('deleted_at')
            ->sum('freight'), 2);

        $freightPositive = bccomp($totalFreight, '0.00', 2) === 1;

        return [
            'pickups' => $rows,
            'total_freight' => $totalFreight,
            'all_reconciled' => $allReconciled,
            'freight_positive' => $freightPositive,
            'completion_ready' => $allReconciled && $freightPositive,
        ];
    }

    public function assertCompletionReconciliation(Trip $trip): void
    {
        if ($trip->trip_type === 'round_trip' && $trip->routeLegs()->whereNull('deleted_at')->exists()) {
            $loadedFreight = '0.00';
            foreach ($trip->routeLegs()->whereNull('deleted_at')->where('is_empty_leg', false)->pluck('freight_amount') as $amount) {
                $loadedFreight = bcadd($loadedFreight, $this->storedDecimal($amount), 2);
            }
            if (bccomp($loadedFreight, '0.00', 2) === 1) {
                return;
            }
        }

        $summary = $this->reconciliationSummary($trip);
        if (! $summary['all_reconciled']) {
            throw ValidationException::withMessages([
                'allocations' => 'Every pickup weight must be fully allocated before completion.',
            ]);
        }
        if (! $summary['freight_positive']) {
            throw ValidationException::withMessages([
                'allocations' => 'Total allocation freight must be greater than zero before completion.',
            ]);
        }
    }

    private function assertEditable(Trip $trip, User $actor): void
    {
        $company = Company::query()->findOrFail($trip->company_id);
        $branch = Branch::query()->findOrFail($trip->branch_id);

        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::TRIP_EDIT, $company, $branch)) {
            throw new TripAuthorizationException('Not authorized to edit OwnFleet Trip movements.');
        }

        $this->assertTripMutable($trip);
    }

    private function assertTripMutable(Trip $trip): void
    {
        if ($trip->trashed()) {
            throw new TripDomainException('Cannot modify a deleted Trip.');
        }

        if (! in_array($trip->status, [TripStatus::Pending, TripStatus::InProgress], true)) {
            throw new TripDomainException('Pickups and allocations can only change on Pending or In Progress Trips.');
        }
    }

    private function assertStation(string $stationId): void
    {
        $exists = Station::query()->whereKey($stationId)->whereNull('deleted_at')->where('is_active', true)->exists();
        if (! $exists) {
            throw ValidationException::withMessages(['station_id' => 'Station is not available.']);
        }
    }

    private function assertPartyRole(
        Company $company,
        Branch $branch,
        string $partyId,
        PartyRoleType $role,
        string $field,
    ): void {
        $party = Party::query()
            ->where('company_id', $company->id)
            ->whereKey($partyId)
            ->whereNull('deleted_at')
            ->first();

        if ($party === null) {
            throw ValidationException::withMessages([$field => 'Party was not found.']);
        }

        if ($party->branch_id !== null && $party->branch_id !== $branch->id) {
            throw ValidationException::withMessages([$field => 'Party is not visible in this branch.']);
        }

        $hasRole = PartyRole::query()
            ->where('company_id', $company->id)
            ->where('party_id', $party->id)
            ->where('role', $role->value)
            ->whereNull('deleted_at')
            ->whereNull('deactivated_at')
            ->exists();

        if (! $hasRole) {
            throw ValidationException::withMessages([$field => 'Party must have an active '.$role->value.' role.']);
        }
    }

    /**
     * @return numeric-string
     */
    private function requirePositiveDecimal(mixed $value, string $field, int $scale): string
    {
        $normalized = $this->requireDecimal($value, $field, $scale);
        if (bccomp($normalized, $this->zero($scale), $scale) !== 1) {
            throw ValidationException::withMessages([$field => ucfirst(str_replace('_', ' ', $field)).' must be greater than zero.']);
        }

        return $normalized;
    }

    /**
     * @return numeric-string|null
     */
    private function optionalNonNegativeDecimal(mixed $value, string $field, int $scale): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $normalized = $this->requireDecimal($value, $field, $scale);
        if (bccomp($normalized, $this->zero($scale), $scale) === -1) {
            throw ValidationException::withMessages([$field => ucfirst(str_replace('_', ' ', $field)).' cannot be negative.']);
        }

        return $normalized;
    }

    /**
     * @return numeric-string
     */
    private function requireDecimal(mixed $value, string $field, int $scale): string
    {
        if (! is_numeric($value)) {
            throw ValidationException::withMessages([$field => 'A valid number is required.']);
        }

        return number_format((float) $value, $scale, '.', '');
    }

    /**
     * @return numeric-string
     */
    private function numericString(string $value, int $scale): string
    {
        if (! is_numeric($value)) {
            throw new TripDomainException('Numeric string value is not numeric.');
        }

        return number_format((float) $value, $scale, '.', '');
    }

    /**
     * @return numeric-string
     */
    private function zero(int $scale): string
    {
        return bcadd('0', '0', $scale);
    }

    /**
     * @return numeric-string
     */
    private function storedDecimal(mixed $value, int $scale = 2): string
    {
        if (! is_numeric($value)) {
            throw new TripDomainException('Stored decimal value is not numeric.');
        }

        return number_format((float) $value, $scale, '.', '');
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function withTenant(Company $company, Branch $branch, callable $callback): mixed
    {
        $previous = TenantContextHolder::get();
        TenantContextHolder::inject(new TenantContext(
            companyId: $company->id,
            branchId: $branch->id,
            ownerId: (string) $company->owner_user_id,
            isInternal: false,
            isOwnerScope: false,
        ));

        try {
            return $callback();
        } finally {
            if ($previous === null) {
                TenantContextHolder::clear();
            } else {
                TenantContextHolder::inject($previous);
            }
        }
    }
}
