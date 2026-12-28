<?php

namespace App\Domains\OwnFleet\Trip;

use App\Domains\Accounting\CostCentreProvisioningService;
use App\Domains\Communications\OperationalNotificationBridge;
use App\Domains\Company\CompanyAccessService;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Master\Vehicle\Enums\VehicleOwnership;
use App\Domains\OwnFleet\Driver\DriverAdvanceService;
use App\Domains\OwnFleet\Driver\VehicleDriverAssignmentService;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\OwnFleet\Enums\TripTimingPerformance;
use App\Domains\OwnFleet\Toll\TripTollAutoSync;
use App\Domains\OwnFleet\Trip\Exceptions\TripAuthorizationException;
use App\Domains\OwnFleet\Trip\Exceptions\TripConflictException;
use App\Domains\OwnFleet\Trip\Exceptions\TripDomainException;
use App\Domains\OwnFleetAssets\Documents\VehicleDocumentComplianceService;
use App\Domains\OwnFleetAssets\Odometer\VehicleOdometerService;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CoreModuleEntitlementResolver;
use App\Domains\Subscription\Entitlement\SubscriptionEntitlementGate;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\Branch;
use App\Models\Company;
use App\Models\DriverAdvanceEntry;
use App\Models\LorryReceipt;
use App\Models\Party;
use App\Models\PartyRole;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Database\CaseInsensitiveLike;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * OwnFleet Trip orchestration — 1 OwnFleet LR = 1 Trip (Rules §9 / PRD §11).
 */
final class TripService
{
    public function __construct(
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly CoreModuleEntitlementResolver $entitlements = new CoreModuleEntitlementResolver,
        private readonly SubscriptionEntitlementGate $entitlementGate = new SubscriptionEntitlementGate,
        private readonly ?TripMovementService $movements = null,
        private readonly ?DriverAdvanceService $driverAdvances = null,
        private readonly CompanyAccessService $access = new CompanyAccessService,
    ) {}

    private function movements(): TripMovementService
    {
        return $this->movements ?? app(TripMovementService::class);
    }

    private function driverAdvances(): DriverAdvanceService
    {
        return $this->driverAdvances ?? app(DriverAdvanceService::class);
    }

    /**
     * @return LengthAwarePaginator<int, Trip>
     */
    public function search(
        Company $company,
        Branch $branch,
        ?string $status = null,
        int $perPage = 15,
        ?string $query = null,
        ?string $fromDate = null,
        ?string $toDate = null,
    ): LengthAwarePaginator {
        $this->ensureTenantMatches($company, $branch);

        $builder = Trip::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->with([
                'lorryReceipt.fromStation',
                'lorryReceipt.toStation',
                'vehicle',
                'driver',
                'primaryDriver',
                'substituteDriver',
            ])
            ->orderByDesc('created_at');

        $this->applySearchFilters($builder, $company, $status, $query, $fromDate, $toDate, includeTrashedRelations: false);

        return $builder->paginate($perPage);
    }

    /**
     * Search soft-deleted (archived) OwnFleet Trips for read-only review.
     *
     * @return LengthAwarePaginator<int, Trip>
     */
    /**
     * @return array<int|string, mixed>
     */
    public function archivedListRelations(): array
    {
        return [
            'lorryReceipt' => fn ($q) => $q->withTrashed()->with([
                'fromStation',
                'toStation',
                'billingCustomer' => fn ($bq) => $bq->withTrashed(),
            ]),
            'lorryReceipts' => fn ($q) => $q->withTrashed()->with(['fromStation', 'toStation']),
            'vehicle' => fn ($q) => $q->withTrashed(),
            'driver' => fn ($q) => $q->withTrashed(),
            'primaryDriver' => fn ($q) => $q->withTrashed(),
            'substituteDriver' => fn ($q) => $q->withTrashed(),
            'pickups' => fn ($q) => $q->withTrashed()->with('station'),
            'drops' => fn ($q) => $q->withTrashed()->with('station'),
            'routeLegs' => fn ($q) => $q->withTrashed()->with(['fromStation', 'toStation']),
        ];
    }

    /**
     * @return Builder<Trip>
     */
    public function buildArchivedSearchQuery(
        Company $company,
        Branch $branch,
        ?string $status = null,
        ?string $query = null,
        ?string $fromDate = null,
        ?string $toDate = null,
    ): Builder {
        $this->ensureTenantMatches($company, $branch);

        $builder = Trip::onlyTrashed()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id);

        $this->applySearchFilters($builder, $company, $status, $query, $fromDate, $toDate, includeTrashedRelations: true);

        return $builder;
    }

    /**
     * @return LengthAwarePaginator<int, Trip>
     */
    public function searchArchived(
        Company $company,
        Branch $branch,
        ?string $status = null,
        int $perPage = 15,
        ?string $query = null,
        ?string $fromDate = null,
        ?string $toDate = null,
    ): LengthAwarePaginator {
        return $this->buildArchivedSearchQuery(
            company: $company,
            branch: $branch,
            status: $status,
            query: $query,
            fromDate: $fromDate,
            toDate: $toDate,
        )
            ->with($this->archivedListRelations())
            ->orderByDesc('deleted_at')
            ->orderByDesc('created_at')
            ->paginate($perPage);
    }

    /**
     * @param  Builder<Trip>  $builder
     */
    private function applySearchFilters(
        Builder $builder,
        Company $company,
        ?string $status,
        ?string $query,
        ?string $fromDate,
        ?string $toDate,
        bool $includeTrashedRelations,
    ): void {
        if (filled($status)) {
            $builder->where('status', $status);
        }

        $q = trim((string) $query);
        if ($q !== '') {
            $builder->where(function (Builder $match) use ($q, $includeTrashedRelations): void {
                $match
                    ->whereHas('lorryReceipt', function (Builder $lr) use ($q, $includeTrashedRelations): void {
                        if ($includeTrashedRelations) {
                            $lr->withTrashed();
                        }
                        CaseInsensitiveLike::whereContains($lr, 'lr_number', $q);
                    })
                    ->orWhereHas('vehicle', function (Builder $v) use ($q, $includeTrashedRelations): void {
                        if ($includeTrashedRelations) {
                            $v->withTrashed();
                        }
                        CaseInsensitiveLike::whereContains($v, 'registration_number', $q);
                    })
                    ->orWhereHas('driver', function (Builder $d) use ($q, $includeTrashedRelations): void {
                        if ($includeTrashedRelations) {
                            $d->withTrashed();
                        }
                        CaseInsensitiveLike::whereContains($d, 'name', $q);
                    })
                    ->orWhereHas('primaryDriver', function (Builder $d) use ($q, $includeTrashedRelations): void {
                        if ($includeTrashedRelations) {
                            $d->withTrashed();
                        }
                        CaseInsensitiveLike::whereContains($d, 'name', $q);
                    })
                    ->orWhereHas('substituteDriver', function (Builder $d) use ($q, $includeTrashedRelations): void {
                        if ($includeTrashedRelations) {
                            $d->withTrashed();
                        }
                        CaseInsensitiveLike::whereContains($d, 'name', $q);
                    });
            });
        }

        $fromYmd = filled($fromDate) ? $this->parseSearchDate((string) $fromDate, 'from_date') : null;
        $toYmd = filled($toDate) ? $this->parseSearchDate((string) $toDate, 'to_date') : null;
        if ($fromYmd !== null && $toYmd !== null && $fromYmd > $toYmd) {
            throw ValidationException::withMessages(['to_date' => 'To date cannot be earlier than from date.']);
        }

        if ($fromYmd !== null || $toYmd !== null) {
            $timezone = $this->companyTimezone($company);
            $fromUtc = $fromYmd !== null
                ? CarbonImmutable::createFromFormat('!Y-m-d', $fromYmd, $timezone)->startOfDay()->utc()
                : null;
            $toUtc = $toYmd !== null
                ? CarbonImmutable::createFromFormat('!Y-m-d', $toYmd, $timezone)->endOfDay()->utc()
                : null;

            $builder->where(function (Builder $window) use ($fromUtc, $toUtc, $fromYmd, $toYmd, $includeTrashedRelations): void {
                $window->where(function (Builder $dispatched) use ($fromUtc, $toUtc): void {
                    $dispatched->whereNotNull('departure_at');
                    if ($toUtc !== null) {
                        $dispatched->where('departure_at', '<=', $toUtc);
                    }
                    if ($fromUtc !== null) {
                        $dispatched->where(function (Builder $end) use ($fromUtc): void {
                            $end->whereNull('actual_arrival_at')
                                ->orWhere('actual_arrival_at', '>=', $fromUtc);
                        });
                    }
                })->orWhere(function (Builder $pending) use ($fromYmd, $toYmd, $includeTrashedRelations): void {
                    $pending->whereNull('departure_at')
                        ->whereHas('lorryReceipt', function (Builder $lr) use ($fromYmd, $toYmd, $includeTrashedRelations): void {
                            if ($includeTrashedRelations) {
                                $lr->withTrashed();
                            }
                            if ($fromYmd !== null) {
                                $lr->whereDate('lr_date', '>=', $fromYmd);
                            }
                            if ($toYmd !== null) {
                                $lr->whereDate('lr_date', '<=', $toYmd);
                            }
                        });
                });
            });
        }
    }

    private function parseSearchDate(string $raw, string $field): string
    {
        try {
            $parsed = CarbonImmutable::createFromFormat('!Y-m-d', trim($raw));
            if ($parsed === null) {
                throw ValidationException::withMessages([$field => 'Invalid date format (expected YYYY-MM-DD).']);
            }

            return $parsed->toDateString();
        } catch (InvalidFormatException) {
            throw ValidationException::withMessages([$field => 'Invalid date format (expected YYYY-MM-DD).']);
        }
    }

    /**
     * @param  array{
     *     vehicle_id: string,
     *     driver_party_id?: string|null,
     *     use_substitute_driver?: bool,
     *     substitute_driver_party_id?: string|null,
     *     trip_type?: string|null,
     *     start_at?: string|null,
     *     expected_end_at?: string|null,
     *     planned_starting_odometer?: string|float|int|null,
     *     ending_odometer?: string|float|int|null,
     *     expected_distance?: string|float|int|null,
     *     planned_diesel_liters?: string|float|int|null,
     *     diesel_rate_per_liter?: string|float|int|null,
     *     diesel_budget?: string|float|int|null,
     *     planned_mileage_km_per_liter?: string|float|int|null,
     *     planned_driver_advance?: string|float|int|null,
     *     planning_notes?: string|null,
     *     driver_advance_payment_mode?: string|null,
     *     driver_advance_bank_cash_account_id?: string|null,
     *     multi_point_pickups?: array<int, array<string, mixed>>,
     *     multi_point_drops?: array<int, array<string, mixed>>,
     * }  $payload
     */
    public function createFromLorryReceipt(
        LorryReceipt $lorryReceipt,
        User $actor,
        array $payload,
    ): Trip {
        $company = Company::query()->findOrFail($lorryReceipt->company_id);
        $branch = Branch::query()->findOrFail($lorryReceipt->branch_id);

        $this->assertCanCreate($actor, $company, $branch);
        $this->assertOwnFleetEntitled($company);
        $this->assertLorryReceiptEligible($lorryReceipt);

        $submittedVehicleId = (string) $payload['vehicle_id'];
        $vehicle = $this->resolveOwnVehicleFromLorryReceipt(
            $lorryReceipt,
            $company,
            $branch,
            $submittedVehicleId,
        );

        [$driverId, $primaryDriverId, $substituteId] = $this->resolveTripDrivers(
            $company,
            $branch,
            $vehicle,
            $payload,
        );

        $timezone = $this->companyTimezone($company);
        $planning = $this->normalizePlanningAttributes($payload, $timezone);

        try {
            return $this->auditedTransaction->run(function () use (
                $lorryReceipt,
                $actor,
                $company,
                $branch,
                $vehicle,
                $driverId,
                $primaryDriverId,
                $substituteId,
                $planning,
                $payload,
            ): Trip {
                return $this->withTenant($company, $branch, function () use (
                    $lorryReceipt,
                    $actor,
                    $company,
                    $branch,
                    $vehicle,
                    $driverId,
                    $primaryDriverId,
                    $substituteId,
                    $planning,
                    $payload,
                ): Trip {
                    LorryReceipt::query()
                        ->where('company_id', $company->id)
                        ->whereKey($lorryReceipt->id)
                        ->whereNull('deleted_at')
                        ->lockForUpdate()
                        ->firstOrFail();

                    $lockedVehicle = Vehicle::query()
                        ->where('company_id', $company->id)
                        ->whereKey($vehicle->id)
                        ->whereNull('deleted_at')
                        ->lockForUpdate()
                        ->firstOrFail();

                    $existing = Trip::query()
                        ->where('company_id', $company->id)
                        ->where('lorry_receipt_id', $lorryReceipt->id)
                        ->whereNull('deleted_at')
                        ->lockForUpdate()
                        ->exists();

                    if ($existing) {
                        throw new TripConflictException('This OwnFleet LR already has a Trip.');
                    }

                    $this->assertVehicleHasNoActiveTrip($company, $vehicle, $actor);
                    $this->assertVehicleOperationalAvailability($company, $branch, $lockedVehicle, $actor, $payload);
                    app(VehicleDocumentComplianceService::class)->assertOperationalCompliance(
                        $company,
                        $branch,
                        $lockedVehicle,
                        $actor,
                        $payload,
                    );

                    $trip = Trip::query()->create([
                        'id' => (string) Str::uuid(),
                        'company_id' => $company->id,
                        'branch_id' => $branch->id,
                        'lorry_receipt_id' => $lorryReceipt->id,
                        'status' => TripStatus::Pending,
                        'trip_type' => $planning['trip_type'],
                        'vehicle_id' => $vehicle->id,
                        'driver_party_id' => $driverId,
                        'primary_driver_party_id' => $primaryDriverId,
                        'substitute_driver_party_id' => $substituteId,
                        'start_at' => $planning['start_at'],
                        'expected_end_at' => $planning['expected_end_at'],
                        'planned_starting_odometer' => $planning['planned_starting_odometer'],
                        'ending_odometer' => $planning['ending_odometer'],
                        'expected_distance' => $planning['expected_distance'],
                        'planned_diesel_liters' => $planning['planned_diesel_liters'],
                        'diesel_rate_per_liter' => $planning['diesel_rate_per_liter'],
                        'diesel_budget' => $planning['diesel_budget'],
                        'planned_mileage_km_per_liter' => $planning['planned_mileage_km_per_liter'],
                        'planned_driver_advance' => $planning['planned_driver_advance'],
                        'planning_notes' => $planning['planning_notes'],
                        'created_by_user_id' => $actor->id,
                    ]);

                    app(CostCentreProvisioningService::class)->syncTripIfEnabled($company, $trip);

                    if ($lorryReceipt->driver_party_id !== $driverId) {
                        $lorryReceipt->forceFill(['driver_party_id' => $driverId])->save();
                    }

                    $this->syncInitialMultiPointStops($trip, $actor, $planning['trip_type'], $payload);
                    $this->recordOptionalInitialDriverAdvance($trip, $company, $branch, $actor, $driverId, $planning['planned_driver_advance'], $payload);

                    $this->audit->write(
                        AuditAction::Created,
                        Trip::class,
                        $trip->id,
                        remark: 'Create OwnFleet Trip from LR '.$lorryReceipt->lr_number,
                        before: null,
                        after: [
                            'lorry_receipt_id' => $lorryReceipt->id,
                            'vehicle_id' => $vehicle->id,
                            'driver_party_id' => $driverId,
                            'trip_type' => $planning['trip_type'],
                            'status' => TripStatus::Pending->value,
                        ],
                    );

                    $fresh = $trip->fresh(['lorryReceipt', 'vehicle', 'driver', 'pickups.station', 'drops.station']) ?? $trip;
                    if ($fresh->driver !== null) {
                        app(OperationalNotificationBridge::class)->ownFleetDriverAssigned(
                            $company,
                            $branch,
                            $fresh,
                            $fresh->driver->name,
                            $actor,
                        );
                    }

                    return $fresh;
                });
            });
        } catch (UniqueConstraintViolationException $e) {
            throw new TripConflictException('This OwnFleet LR already has a Trip.', previous: $e);
        }
    }

    /**
     * Update planning & operational driver on a Pending OwnFleet Trip via Bilty Edit (no separate trip update endpoint).
     *
     * @param  array<string, mixed>  $payload
     */
    public function updatePendingFromLorryReceipt(
        Trip $trip,
        User $actor,
        array $payload,
    ): Trip {
        $company = Company::query()->findOrFail($trip->company_id);
        $branch = Branch::query()->findOrFail($trip->branch_id);

        $this->assertOwnFleetEntitled($company);
        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::LR_EDIT, $company, $branch)
            && ! $this->authorizer->allowsCustomer($actor, PermissionCodes::TRIP_EDIT, $company, $branch)) {
            throw new TripAuthorizationException('Not authorized to edit OwnFleet Trip planning.');
        }

        $vehicle = Vehicle::query()
            ->where('company_id', $company->id)
            ->whereKey($trip->vehicle_id)
            ->whereNull('deleted_at')
            ->firstOrFail();

        [$driverId, $primaryDriverId, $substituteId] = $this->resolveTripDrivers(
            $company,
            $branch,
            $vehicle,
            $payload,
        );

        $timezone = $this->companyTimezone($company);
        $planning = $this->normalizePlanningAttributes($payload, $timezone);

        return $this->auditedTransaction->run(function () use (
            $trip,
            $company,
            $branch,
            $actor,
            $driverId,
            $primaryDriverId,
            $substituteId,
            $planning,
            $payload,
        ): Trip {
            return $this->withTenant($company, $branch, function () use (
                $trip,
                $company,
                $branch,
                $actor,
                $driverId,
                $primaryDriverId,
                $substituteId,
                $planning,
                $payload,
            ): Trip {
                $locked = Trip::query()->whereKey($trip->id)->whereNull('deleted_at')->lockForUpdate()->firstOrFail();
                if ($locked->status !== TripStatus::Pending) {
                    throw new TripConflictException('Only Pending Trips can be updated through Bilty Edit.');
                }

                $before = $locked->toArray();
                $locked->forceFill([
                    'trip_type' => $planning['trip_type'],
                    'driver_party_id' => $driverId,
                    'primary_driver_party_id' => $primaryDriverId,
                    'substitute_driver_party_id' => $substituteId,
                    'start_at' => $planning['start_at'],
                    'expected_end_at' => $planning['expected_end_at'],
                    'planned_starting_odometer' => $planning['planned_starting_odometer'],
                    'ending_odometer' => $planning['ending_odometer'],
                    'expected_distance' => $planning['expected_distance'],
                    'planned_diesel_liters' => $planning['planned_diesel_liters'],
                    'diesel_rate_per_liter' => $planning['diesel_rate_per_liter'],
                    'diesel_budget' => $planning['diesel_budget'],
                    'planned_mileage_km_per_liter' => $planning['planned_mileage_km_per_liter'],
                    'planned_driver_advance' => $planning['planned_driver_advance'],
                    'planning_notes' => $planning['planning_notes'],
                ])->save();

                $lrIds = LorryReceipt::query()
                    ->where('company_id', $locked->company_id)
                    ->whereNull('deleted_at')
                    ->where(function ($q) use ($locked): void {
                        $q->where('trip_id', $locked->id)
                            ->orWhere('id', $locked->lorry_receipt_id);
                    })
                    ->pluck('id');
                if ($lrIds->isNotEmpty()) {
                    LorryReceipt::query()
                        ->whereIn('id', $lrIds)
                        ->where(function ($q) use ($driverId): void {
                            $q->whereNull('driver_party_id')
                                ->orWhere('driver_party_id', '!=', $driverId);
                        })
                        ->update(['driver_party_id' => $driverId]);
                }

                $this->recordOptionalInitialDriverAdvance($locked, $company, $branch, $actor, $driverId, $planning['planned_driver_advance'], $payload);

                $this->audit->write(
                    AuditAction::Updated,
                    Trip::class,
                    $locked->id,
                    remark: 'Update Pending OwnFleet Trip planning via Bilty Edit',
                    before: $before,
                    after: $locked->fresh()?->toArray(),
                );

                return $locked->fresh(['lorryReceipt', 'vehicle', 'driver', 'pickups.station', 'drops.station']) ?? $locked;
            });
        });
    }

    public function findForBranch(Company $company, Branch $branch, string $tripId): Trip
    {
        $this->ensureTenantMatches($company, $branch);

        $trip = Trip::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereKey($tripId)
            ->whereNull('deleted_at')
            ->with([
                'lorryReceipt',
                'lorryReceipts',
                'routeLegs.fromStation',
                'routeLegs.toStation',
                'routeLegs.consignor',
                'routeLegs.consignee',
                'vehicle',
                'driver',
                'primaryDriver',
                'substituteDriver',
                'pickups.station',
                'drops.station',
                'allocations.lorryReceipt',
            ])
            ->first();

        if ($trip === null) {
            throw new TripDomainException('Trip not found.');
        }

        return $trip;
    }

    public function findArchivedForBranch(Company $company, Branch $branch, string $tripId): Trip
    {
        $this->ensureTenantMatches($company, $branch);

        $trip = Trip::onlyTrashed()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereKey($tripId)
            ->with([
                'lorryReceipt' => fn ($q) => $q->withTrashed()->with(['fromStation', 'toStation']),
                'lorryReceipts' => fn ($q) => $q->withTrashed()->with([
                    'fromStation',
                    'toStation',
                    'brokerInvoiceLines' => fn ($lineQuery) => $lineQuery->withTrashed()->with([
                        'brokerInvoice' => fn ($invQuery) => $invQuery->withTrashed(),
                    ]),
                ]),
                'routeLegs' => fn ($q) => $q->withTrashed()->with(['fromStation', 'toStation', 'consignor', 'consignee']),
                'vehicle' => fn ($q) => $q->withTrashed(),
                'driver' => fn ($q) => $q->withTrashed(),
                'primaryDriver' => fn ($q) => $q->withTrashed(),
                'substituteDriver' => fn ($q) => $q->withTrashed(),
                'pickups' => fn ($q) => $q->withTrashed()->with(['station', 'consignor']),
                'drops' => fn ($q) => $q->withTrashed()->with(['station', 'consignee']),
                'allocations' => fn ($q) => $q->withTrashed()->with([
                    'lorryReceipt' => fn ($lrQuery) => $lrQuery->withTrashed(),
                ]),
                'expenses.category',
                'expenses.paymentMode',
            ])
            ->first();

        if ($trip === null) {
            throw new TripDomainException('Archived trip not found.');
        }

        return $trip;
    }

    public function tripForLorryReceipt(LorryReceipt $lorryReceipt): ?Trip
    {
        if ($lorryReceipt->trip_id !== null) {
            $byTripId = Trip::query()
                ->where('company_id', $lorryReceipt->company_id)
                ->whereKey($lorryReceipt->trip_id)
                ->whereNull('deleted_at')
                ->first();
            if ($byTripId !== null) {
                return $byTripId;
            }
        }

        return Trip::query()
            ->where('company_id', $lorryReceipt->company_id)
            ->where('lorry_receipt_id', $lorryReceipt->id)
            ->whereNull('deleted_at')
            ->first();
    }

    /**
     * @param  array{
     *     starting_odometer?: string|float|int|null,
     *     departure_at?: string|null
     * }  $payload
     */
    public function dispatch(Trip $trip, User $actor, array $payload): Trip
    {
        $company = Company::query()->findOrFail($trip->company_id);
        $branch = Branch::query()->findOrFail($trip->branch_id);
        $this->assertOwnFleetEntitled($company);

        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::TRIP_DISPATCH, $company, $branch)) {
            throw new TripAuthorizationException('Not authorized to dispatch OwnFleet Trips.');
        }

        $starting = $this->requireNonNegativeDecimal($payload['starting_odometer'] ?? null, 'starting_odometer', 1);
        $timezone = $this->companyTimezone($company);
        $departure = filled($payload['departure_at'] ?? null)
            ? $this->parseCompanyLocalDateTime((string) $payload['departure_at'], $timezone)
            : CarbonImmutable::now($timezone)->utc();

        return $this->auditedTransaction->run(function () use ($trip, $company, $branch, $actor, $starting, $departure): Trip {
            return $this->withTenant($company, $branch, function () use ($trip, $company, $branch, $actor, $starting, $departure): Trip {
                $locked = Trip::query()->whereKey($trip->id)->whereNull('deleted_at')->lockForUpdate()->firstOrFail();

                if ($locked->status !== TripStatus::Pending) {
                    throw new TripConflictException('Only Pending Trips can be dispatched.');
                }

                $before = $locked->toArray();
                $locked->forceFill([
                    'status' => TripStatus::InProgress,
                    'starting_odometer' => $starting,
                    'departure_at' => $departure,
                    'start_at' => $locked->start_at ?? $departure,
                ])->save();

                $this->audit->write(
                    AuditAction::Updated,
                    Trip::class,
                    $locked->id,
                    remark: 'Dispatch OwnFleet Trip',
                    before: $before,
                    after: $locked->fresh()?->toArray(),
                );

                $fresh = $locked->fresh(['lorryReceipt', 'vehicle', 'driver']) ?? $locked;
                if ($fresh->vehicle !== null) {
                    app(VehicleOdometerService::class)->syncFromTripIfHigher(
                        $company,
                        $branch,
                        $fresh->vehicle,
                        $actor,
                        $starting,
                        'trip_dispatch',
                        $fresh,
                    );
                }
                app(OperationalNotificationBridge::class)->ownFleetTripStarted($company, $branch, $fresh, $actor);

                return $fresh;
            });
        });
    }

    /**
     * @param  array{
     *     ending_odometer?: string|float|int|null,
     *     actual_arrival_at?: string|null,
     *     expected_end_at?: string|null
     * }  $payload
     */
    public function complete(Trip $trip, User $actor, array $payload): Trip
    {
        $company = Company::query()->findOrFail($trip->company_id);
        $branch = Branch::query()->findOrFail($trip->branch_id);
        $this->assertOwnFleetEntitled($company);

        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::TRIP_COMPLETE, $company, $branch)) {
            throw new TripAuthorizationException('Not authorized to complete OwnFleet Trips.');
        }

        $ending = $this->requireNonNegativeDecimal($payload['ending_odometer'] ?? null, 'ending_odometer', 1);
        $timezone = $this->companyTimezone($company);
        $arrival = filled($payload['actual_arrival_at'] ?? null)
            ? $this->parseCompanyLocalDateTime((string) $payload['actual_arrival_at'], $timezone)
            : CarbonImmutable::now($timezone)->utc();
        $expectedEndOverride = filled($payload['expected_end_at'] ?? null)
            ? $this->parseCompanyLocalDateTime((string) $payload['expected_end_at'], $timezone)
            : null;

        return $this->auditedTransaction->run(function () use ($trip, $company, $branch, $actor, $ending, $arrival, $expectedEndOverride, $timezone): Trip {
            return $this->withTenant($company, $branch, function () use ($trip, $company, $branch, $actor, $ending, $arrival, $expectedEndOverride, $timezone): Trip {
                $locked = Trip::query()->whereKey($trip->id)->whereNull('deleted_at')->lockForUpdate()->firstOrFail();

                if ($locked->status !== TripStatus::InProgress) {
                    throw new TripConflictException('Only In Progress Trips can be completed.');
                }

                if ($locked->starting_odometer === null) {
                    throw ValidationException::withMessages([
                        'ending_odometer' => 'Starting odometer is missing; re-dispatch is required.',
                    ]);
                }

                if ($locked->departure_at !== null) {
                    $departureUtc = CarbonImmutable::instance($locked->departure_at)->utc();
                    if ($arrival->lt($departureUtc)) {
                        throw ValidationException::withMessages([
                            'actual_arrival_at' => 'Actual arrival date and time cannot be earlier than departure date and time.',
                        ]);
                    }
                    if ($expectedEndOverride !== null && $expectedEndOverride->lt($departureUtc)) {
                        throw ValidationException::withMessages([
                            'expected_end_at' => 'End date cannot be earlier than trip start date.',
                        ]);
                    }
                }

                if (bccomp($ending, $this->storedDecimal($locked->starting_odometer, 1), 1) !== 1) {
                    throw ValidationException::withMessages([
                        'ending_odometer' => 'Ending odometer must be greater than starting odometer.',
                    ]);
                }

                $this->movements()->assertCompletionReconciliation($locked);

                $effectiveExpectedEnd = $expectedEndOverride ?? $locked->expected_end_at;
                $distance = bcsub($ending, $this->storedDecimal($locked->starting_odometer, 1), 1);
                $timing = $this->classifyTiming($effectiveExpectedEnd, $arrival, $timezone);

                $before = $locked->toArray();
                $locked->forceFill([
                    'status' => TripStatus::Completed,
                    'ending_odometer' => $ending,
                    'actual_arrival_at' => $arrival,
                    'expected_end_at' => $effectiveExpectedEnd,
                    'trip_distance' => $distance,
                    'timing_performance' => $timing,
                ])->save();

                $this->audit->write(
                    AuditAction::Updated,
                    Trip::class,
                    $locked->id,
                    remark: 'Complete OwnFleet Trip',
                    before: $before,
                    after: $locked->fresh()?->toArray(),
                );

                $fresh = $locked->fresh(['lorryReceipt', 'vehicle', 'driver']) ?? $locked;
                if ($fresh->vehicle !== null) {
                    app(VehicleOdometerService::class)->syncFromTripIfHigher(
                        $company,
                        $branch,
                        $fresh->vehicle,
                        $actor,
                        $ending,
                        'trip_completion',
                        $fresh,
                    );
                }
                app(OperationalNotificationBridge::class)->ownFleetTripCompleted(
                    $company,
                    $branch,
                    $fresh,
                    $timing === TripTimingPerformance::Delayed,
                    $actor,
                );
                app(TripTollAutoSync::class)->afterCompletion($fresh);

                return $fresh;
            });
        });
    }

    /**
     * Contract: operational wall-clock inputs use company timezone; persisted as UTC.
     * Classification compares arrival vs expected in company-local time.
     */
    private function classifyTiming(
        mixed $expectedEndAt,
        CarbonImmutable $arrivalUtc,
        string $timezone,
    ): TripTimingPerformance {
        if ($expectedEndAt === null) {
            return TripTimingPerformance::NotApplicable;
        }

        // Stored expected_end_at is always a UTC instant (timestampTz).
        $expectedUtc = match (true) {
            $expectedEndAt instanceof CarbonImmutable => $expectedEndAt->utc(),
            $expectedEndAt instanceof CarbonInterface => CarbonImmutable::instance($expectedEndAt)->utc(),
            default => CarbonImmutable::parse((string) $expectedEndAt, 'UTC'),
        };

        $arrivalLocal = $arrivalUtc->timezone($timezone);
        $expectedLocal = $expectedUtc->timezone($timezone);

        if ($arrivalLocal->lt($expectedLocal)) {
            return TripTimingPerformance::Early;
        }

        if ($arrivalLocal->eq($expectedLocal)) {
            return TripTimingPerformance::OnTime;
        }

        // Treat same calendar minute as on time; otherwise delayed when after expected.
        if ($arrivalLocal->format('Y-m-d H:i') === $expectedLocal->format('Y-m-d H:i')) {
            return TripTimingPerformance::OnTime;
        }

        return $arrivalLocal->gt($expectedLocal)
            ? TripTimingPerformance::Delayed
            : TripTimingPerformance::OnTime;
    }

    private function companyTimezone(Company $company): string
    {
        return filled($company->timezone) ? (string) $company->timezone : 'Asia/Kolkata';
    }

    private function parseCompanyLocalDateTime(string $value, string $timezone): CarbonImmutable
    {
        return CarbonImmutable::parse($value, $timezone)->utc();
    }

    /**
     * @return numeric-string
     */
    private function requireNonNegativeDecimal(mixed $value, string $field, int $scale): string
    {
        if (! is_numeric($value)) {
            throw ValidationException::withMessages([$field => 'A valid number is required.']);
        }

        $normalized = number_format((float) $value, $scale, '.', '');
        if (bccomp($normalized, $this->zero($scale), $scale) === -1) {
            throw ValidationException::withMessages([$field => 'Value cannot be negative.']);
        }

        return $normalized;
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
     * @return numeric-string
     */
    private function zero(int $scale): string
    {
        return bcadd('0', '0', $scale);
    }

    /**
     * Cancel Pending/In Progress Trips (Owner/Admin business rule enforced via trip.cancel permission).
     */
    public function cancel(Trip $trip, User $actor, string $remark): Trip
    {
        $company = Company::query()->findOrFail($trip->company_id);
        $branch = Branch::query()->findOrFail($trip->branch_id);
        $this->assertOwnFleetEntitled($company);

        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::TRIP_CANCEL, $company, $branch)) {
            throw new TripAuthorizationException('Not authorized to cancel OwnFleet Trips.');
        }

        $remark = trim($remark);
        if ($remark === '') {
            throw ValidationException::withMessages(['cancellation_remark' => 'Cancellation reason is required.']);
        }

        return $this->auditedTransaction->run(function () use ($trip, $company, $branch, $actor, $remark): Trip {
            return $this->withTenant($company, $branch, function () use ($company, $branch, $actor, $trip, $remark): Trip {
                $locked = Trip::query()->whereKey($trip->id)->whereNull('deleted_at')->lockForUpdate()->firstOrFail();

                if (! $locked->status->allowsCancel()) {
                    throw new TripConflictException('Only Pending or In Progress Trips can be cancelled.');
                }

                $before = $locked->toArray();
                $locked->forceFill([
                    'status' => TripStatus::Cancelled,
                    'cancelled_at' => CarbonImmutable::now('UTC'),
                    'cancellation_remark' => $remark,
                ])->save();

                $this->audit->write(
                    AuditAction::Updated,
                    Trip::class,
                    $locked->id,
                    remark: 'Cancel OwnFleet Trip',
                    before: $before,
                    after: $locked->fresh()?->toArray(),
                );

                app(CostCentreProvisioningService::class)->syncTripIfEnabled($company, $locked);

                $fresh = $locked->fresh() ?? $locked;
                app(OperationalNotificationBridge::class)->ownFleetTripCancelled($company, $branch, $fresh, $remark, $actor);

                return $fresh;
            });
        });
    }

    /**
     * Soft-delete Pending Trips only. Expenses/history remain attached to the soft-deleted trip id.
     */
    public function softDelete(Trip $trip, User $actor): void
    {
        $company = Company::query()->findOrFail($trip->company_id);
        $branch = Branch::query()->findOrFail($trip->branch_id);
        $this->assertOwnFleetEntitled($company);

        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::TRIP_DELETE, $company, $branch)) {
            throw new TripAuthorizationException('Not authorized to delete OwnFleet Trips.');
        }

        $this->auditedTransaction->run(function () use ($trip, $company, $branch): void {
            $this->withTenant($company, $branch, function () use ($trip): void {
                $locked = Trip::query()->whereKey($trip->id)->whereNull('deleted_at')->lockForUpdate()->firstOrFail();

                if (! $locked->status->allowsSoftDelete()) {
                    throw new TripConflictException('Only Pending Trips can be soft-deleted.');
                }

                $before = $locked->toArray();
                $locked->delete();

                $this->audit->write(
                    AuditAction::Deleted,
                    Trip::class,
                    $locked->id,
                    remark: 'Soft-delete OwnFleet Trip',
                    before: $before,
                    after: null,
                );
            });
        });
    }

    private function assertCanCreate(User $actor, Company $company, Branch $branch): void
    {
        if (! $this->authorizer->allowsCustomer($actor, PermissionCodes::TRIP_CREATE, $company, $branch)) {
            throw new TripAuthorizationException('Not authorized to create OwnFleet Trips.');
        }
    }

    private function assertOwnFleetEntitled(Company $company): void
    {
        $this->entitlementGate->assertBranchMutationAllowed($company);

        if (! $this->entitlements->isEntitled($company, SubscriptionModule::OwnFleet)) {
            throw new TripDomainException('OwnFleet module is not entitled for this company.');
        }
    }

    private function assertLorryReceiptEligible(LorryReceipt $lorryReceipt): void
    {
        if ($lorryReceipt->trashed()) {
            throw new TripDomainException('Cannot create a Trip for a deleted LR.');
        }

        if ($lorryReceipt->workflow_context !== LrWorkflowContext::OwnFleet) {
            throw ValidationException::withMessages([
                'lorry_receipt_id' => 'Only OwnFleet Lorry Receipts can create an OwnFleet Trip.',
            ]);
        }

        if ($lorryReceipt->status !== LrStatus::Pending) {
            throw ValidationException::withMessages([
                'lorry_receipt_id' => 'Trip can only be created from a pending OwnFleet LR.',
            ]);
        }
    }

    /**
     * One Own vehicle may only have one Pending or In Progress Trip (Rules §9).
     * Deactivated-branch trips still block; completed and soft-deleted trips do not.
     */
    private function assertVehicleHasNoActiveTrip(Company $company, Vehicle $vehicle, User $actor): void
    {
        $conflict = Trip::query()
            ->where('company_id', $company->id)
            ->where('vehicle_id', $vehicle->id)
            ->whereNull('deleted_at')
            ->whereIn('status', [TripStatus::Pending->value, TripStatus::InProgress->value])
            ->lockForUpdate()
            ->with(['branch:id,name,deactivated_at,deleted_at,company_id', 'lorryReceipt:id,lr_number,branch_id,company_id'])
            ->first();

        if ($conflict === null) {
            return;
        }

        throw ValidationException::withMessages($this->activeTripConflictMessages($company, $vehicle, $actor, $conflict));
    }

    /**
     * @return array<string, string>
     */
    private function activeTripConflictMessages(Company $company, Vehicle $vehicle, User $actor, Trip $conflict): array
    {
        $registration = (string) $vehicle->registration_number;
        $statusLabel = $conflict->status === TripStatus::InProgress ? 'in-progress' : 'pending';
        $branch = $conflict->branch;
        $biltyNumber = $conflict->lorryReceipt?->lr_number;
        $canViewConflict = $branch !== null && $this->access->canAccessBranch($actor, $company, $branch);

        if (! $canViewConflict) {
            return [
                'vehicle_id' => 'Vehicle '.$registration.' is already assigned to an active Trip in this company. Please contact the Company Owner to resolve it.',
            ];
        }

        $branchName = $branch->name;
        $deactivated = ! $branch->isActive();
        $message = 'Vehicle '.$registration.' is already assigned to '.$statusLabel
            .($biltyNumber ? ' Bilty No. '.$biltyNumber : ' Trip')
            .' under the '.$branchName.' branch.';

        if ($deactivated) {
            $message .= ' This branch is currently deactivated.';
            if (! $this->access->isCompanyOwner($actor, $company)) {
                $message .= ' Please contact the Company Owner to resolve the pending trip.';
            } else {
                $message .= ' Resolve the pending trip from that branch, or reactivate it after the work is complete.';
            }
        }

        $messages = ['vehicle_id' => $message];
        $currentBranchId = TenantContextHolder::get()?->branchId;
        $sameBranch = $currentBranchId !== null && $conflict->branch_id === $currentBranchId;

        if ($sameBranch && $this->authorizer->allowsCustomer($actor, PermissionCodes::LR_VIEW, $company, $branch) && $conflict->lorry_receipt_id) {
            $messages['vehicle_conflict_bilty_url'] = route('branch.lorry-receipts.show', $conflict->lorry_receipt_id, false);
        }

        if ($sameBranch && $this->authorizer->allowsCustomer($actor, PermissionCodes::TRIP_VIEW, $company, $branch)) {
            $messages['vehicle_conflict_trip_url'] = route('branch.trips.show', $conflict, false);
        }

        return $messages;
    }

    /**
     * Prevent new Trip allocation for vehicles under blocking maintenance/breakdown unless
     * explicitly authorized and audited (§51).
     *
     * @param  array<string, mixed>  $payload
     */
    private function assertVehicleOperationalAvailability(
        Company $company,
        Branch $branch,
        Vehicle $vehicle,
        User $actor,
        array $payload,
    ): void {
        if ($vehicle->ownership !== VehicleOwnership::Own || ! $vehicle->isBlockingMaintenance()) {
            return;
        }

        $override = filter_var($payload['allow_maintenance_override'] ?? false, FILTER_VALIDATE_BOOL);
        $canOverride = $this->authorizer->allowsCustomer($actor, PermissionCodes::FLEET_FINANCIAL_APPROVE, $company, $branch)
            || $this->authorizer->allowsCustomer($actor, PermissionCodes::PLATFORM_MANAGE_SETTINGS, $company, $branch);

        if (! $override || ! $canOverride) {
            $statusLabel = $vehicle->operational_status->label();
            throw ValidationException::withMessages([
                'vehicle_id' => "Vehicle {$vehicle->registration_number} is currently {$statusLabel} and cannot be allocated to a new Trip.",
            ]);
        }

        $remark = trim((string) ($payload['maintenance_override_remark'] ?? ''));
        if ($remark === '') {
            throw ValidationException::withMessages([
                'maintenance_override_remark' => 'An audit remark is required to override blocking vehicle maintenance status.',
            ]);
        }

        $this->audit->write(
            AuditAction::Updated,
            Vehicle::class,
            $vehicle->id,
            remark: 'Audited Trip allocation override while '.$vehicle->operational_status->value.': '.$remark,
            before: ['operational_status' => $vehicle->operational_status->value],
            after: ['operational_status' => $vehicle->operational_status->value, 'override_approved' => true],
        );
    }

    /**
     * Trip vehicle is locked to the OwnFleet LR vehicle (Rules §9).
     * Client-submitted vehicle_id must match; Market / inactive / off-branch rejected.
     */
    private function resolveOwnVehicleFromLorryReceipt(
        LorryReceipt $lorryReceipt,
        Company $company,
        Branch $branch,
        string $submittedVehicleId,
    ): Vehicle {
        if ($submittedVehicleId === '') {
            throw ValidationException::withMessages([
                'vehicle_id' => 'Vehicle is required.',
            ]);
        }

        if ($lorryReceipt->vehicle_id === null || $lorryReceipt->vehicle_id === '') {
            throw ValidationException::withMessages([
                'vehicle_id' => 'OwnFleet LR must have an Own vehicle before creating a Trip.',
            ]);
        }

        if ($submittedVehicleId !== $lorryReceipt->vehicle_id) {
            throw ValidationException::withMessages([
                'vehicle_id' => 'Trip vehicle must match the OwnFleet LR vehicle.',
            ]);
        }

        $vehicle = Vehicle::query()
            ->where('company_id', $company->id)
            ->whereKey($lorryReceipt->vehicle_id)
            ->whereNull('deleted_at')
            ->first();

        if ($vehicle === null || ! $vehicle->is_active) {
            throw ValidationException::withMessages([
                'vehicle_id' => 'Vehicle is not available in this company.',
            ]);
        }

        if ($vehicle->ownership !== VehicleOwnership::Own) {
            throw ValidationException::withMessages([
                'vehicle_id' => 'OwnFleet Trip requires an Own vehicle.',
            ]);
        }

        $vehicleVisible = Vehicle::query()
            ->whereKey($vehicle->id)
            ->visibleInBranch($company->id, $branch->id)
            ->exists();

        if (! $vehicleVisible) {
            throw ValidationException::withMessages([
                'vehicle_id' => 'Vehicle is not visible in this branch.',
            ]);
        }

        return $vehicle;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{0: string, 1: string|null, 2: string|null}
     */
    private function resolveTripDrivers(
        Company $company,
        Branch $branch,
        Vehicle $vehicle,
        array $payload,
    ): array {
        $useSubstitute = (bool) ($payload['use_substitute_driver'] ?? false);
        $primaryDriverId = $vehicle->primary_driver_party_id
            ?? app(VehicleDriverAssignmentService::class)->currentPrimaryForVehicle($company, $vehicle)?->driver_party_id;
        $substituteId = filled($payload['substitute_driver_party_id'] ?? null)
            ? (string) $payload['substitute_driver_party_id']
            : null;
        $directDriverId = filled($payload['driver_party_id'] ?? null)
            ? (string) $payload['driver_party_id']
            : null;

        if ($useSubstitute) {
            if ($substituteId === null) {
                throw ValidationException::withMessages([
                    'substitute_driver_party_id' => 'Substitute driver is required when using a substitute.',
                ]);
            }
            $this->assertDriverParty($company, $branch, $substituteId, 'substitute_driver_party_id');

            return [$substituteId, $primaryDriverId, $substituteId];
        }

        if ($directDriverId !== null) {
            $this->assertDriverParty($company, $branch, $directDriverId, 'driver_party_id');
            $effectiveSub = ($primaryDriverId !== null && $directDriverId !== $primaryDriverId)
                ? $directDriverId
                : null;

            return [$directDriverId, $primaryDriverId, $effectiveSub];
        }

        if ($primaryDriverId !== null && $primaryDriverId !== '') {
            $this->assertDriverParty($company, $branch, $primaryDriverId, 'vehicle_id');

            return [$primaryDriverId, $primaryDriverId, null];
        }

        throw ValidationException::withMessages([
            'driver_party_id' => 'Select a Driver for this Own Vehicle Bilty.',
            'vehicle_id' => 'Selected vehicle has no primary driver. Select a driver or assign a primary driver.',
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{
     *     trip_type: string,
     *     start_at: CarbonImmutable|null,
     *     expected_end_at: CarbonImmutable|null,
     *     planned_starting_odometer: numeric-string|null,
     *     ending_odometer: numeric-string|null,
     *     expected_distance: numeric-string|null,
     *     planned_diesel_liters: numeric-string|null,
     *     diesel_rate_per_liter: numeric-string|null,
     *     diesel_budget: numeric-string|null,
     *     planned_mileage_km_per_liter: numeric-string|null,
     *     planned_driver_advance: numeric-string|null,
     *     planning_notes: string|null,
     * }
     */
    private function normalizePlanningAttributes(array $payload, string $timezone): array
    {
        $tripType = filled($payload['trip_type'] ?? null)
            ? trim((string) $payload['trip_type'])
            : 'one_way';
        if (! in_array($tripType, ['one_way', 'round_trip', 'multi_point'], true)) {
            throw ValidationException::withMessages([
                'trip_type' => 'Trip type must be one_way, round_trip, or multi_point.',
            ]);
        }

        $startAt = filled($payload['start_at'] ?? null)
            ? $this->parseCompanyLocalDateTime((string) $payload['start_at'], $timezone)
            : null;
        $expectedEndAt = filled($payload['expected_end_at'] ?? null)
            ? $this->parseCompanyLocalDateTime((string) $payload['expected_end_at'], $timezone)
            : null;

        if ($startAt !== null && $expectedEndAt !== null && $expectedEndAt->lt($startAt)) {
            throw ValidationException::withMessages([
                'expected_end_at' => 'Expected end date cannot be earlier than start date.',
            ]);
        }

        $plannedDiesel = $this->optionalNonNegativeDecimal($payload['planned_diesel_liters'] ?? null, 'planned_diesel_liters', 2);
        if ($plannedDiesel !== null && bccomp($plannedDiesel, '10000.00', 2) === 1) {
            throw ValidationException::withMessages([
                'planned_diesel_liters' => 'Planned diesel quantity cannot exceed 10,000 liters.',
            ]);
        }

        $dieselRate = $this->optionalNonNegativeDecimal($payload['diesel_rate_per_liter'] ?? null, 'diesel_rate_per_liter', 2);
        if ($dieselRate !== null && bccomp($dieselRate, '1000.00', 2) === 1) {
            throw ValidationException::withMessages([
                'diesel_rate_per_liter' => 'Diesel rate cannot exceed ₹1,000 per liter.',
            ]);
        }

        $dieselBudget = $this->optionalNonNegativeDecimal($payload['diesel_budget'] ?? null, 'diesel_budget', 2);
        if ($dieselBudget === null && $plannedDiesel !== null && $dieselRate !== null) {
            $dieselBudget = bcmul($plannedDiesel, $dieselRate, 2);
        }

        $plannedMileage = $this->optionalNonNegativeDecimal($payload['planned_mileage_km_per_liter'] ?? null, 'planned_mileage_km_per_liter', 2);
        if ($plannedMileage !== null && bccomp($plannedMileage, '50.00', 2) === 1) {
            throw ValidationException::withMessages([
                'planned_mileage_km_per_liter' => 'Expected fuel efficiency cannot exceed 50 KM/LTR.',
            ]);
        }

        return [
            'trip_type' => $tripType,
            'start_at' => $startAt,
            'expected_end_at' => $expectedEndAt,
            'planned_starting_odometer' => $this->optionalNonNegativeDecimal($payload['planned_starting_odometer'] ?? null, 'planned_starting_odometer', 1),
            'ending_odometer' => $this->optionalNonNegativeDecimal($payload['ending_odometer'] ?? null, 'ending_odometer', 1),
            'expected_distance' => $this->optionalNonNegativeDecimal($payload['expected_distance'] ?? null, 'expected_distance', 1),
            'planned_diesel_liters' => $plannedDiesel,
            'diesel_rate_per_liter' => $dieselRate,
            'diesel_budget' => $dieselBudget,
            'planned_mileage_km_per_liter' => $plannedMileage,
            'planned_driver_advance' => $this->optionalNonNegativeDecimal($payload['planned_driver_advance'] ?? null, 'planned_driver_advance', 2),
            'planning_notes' => filled($payload['planning_notes'] ?? null)
                ? trim((string) $payload['planning_notes'])
                : null,
        ];
    }

    /**
     * @return numeric-string|null
     */
    private function optionalNonNegativeDecimal(mixed $value, string $field, int $scale): ?string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }

        return $this->requireNonNegativeDecimal($value, $field, $scale);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function syncInitialMultiPointStops(Trip $trip, User $actor, string $tripType, array $payload): void
    {
        if ($tripType !== 'multi_point') {
            return;
        }

        $pickups = $payload['multi_point_pickups'] ?? [];
        if (is_array($pickups)) {
            foreach ($pickups as $pickup) {
                if (! is_array($pickup) || ! filled($pickup['station_id'] ?? null)) {
                    continue;
                }
                $this->movements()->addPickup($trip, $actor, [
                    'station_id' => (string) $pickup['station_id'],
                    'consignor_party_id' => $pickup['consignor_party_id'] ?? null,
                    'goods_description' => $pickup['goods_description'] ?? null,
                    'weight' => $pickup['weight'] ?? '0',
                    'pickup_date' => (string) ($pickup['pickup_date'] ?? CompanyBusinessClock::today($trip->company()->first())),
                ]);
            }
        }

        $drops = $payload['multi_point_drops'] ?? [];
        if (is_array($drops)) {
            foreach ($drops as $drop) {
                if (! is_array($drop) || ! filled($drop['station_id'] ?? null)) {
                    continue;
                }
                $this->movements()->addDrop($trip, $actor, [
                    'station_id' => (string) $drop['station_id'],
                    'consignee_party_id' => $drop['consignee_party_id'] ?? null,
                ]);
            }
        }
    }

    /**
     * @param  numeric-string|null  $plannedAdvance
     * @param  array<string, mixed>  $payload
     */
    private function recordOptionalInitialDriverAdvance(
        Trip $trip,
        Company $company,
        Branch $branch,
        User $actor,
        string $driverId,
        ?string $plannedAdvance,
        array $payload,
    ): void {
        if ($plannedAdvance === null || bccomp($plannedAdvance, '0.00', 2) !== 1) {
            return;
        }

        $bankCashId = filled($payload['driver_advance_bank_cash_account_id'] ?? null)
            ? (string) $payload['driver_advance_bank_cash_account_id']
            : null;
        if ($bankCashId === null) {
            return;
        }

        $alreadyRecorded = DriverAdvanceEntry::query()
            ->where('company_id', $company->id)
            ->where('trip_id', $trip->id)
            ->where('entry_type', 'advance')
            ->whereNull('deleted_at')
            ->exists();

        if ($alreadyRecorded) {
            return;
        }

        $paymentMode = filled($payload['driver_advance_payment_mode'] ?? null)
            ? (string) $payload['driver_advance_payment_mode']
            : 'cash';

        $this->driverAdvances()->record($company, $branch, $actor, [
            'driver_party_id' => $driverId,
            'trip_id' => $trip->id,
            'entry_type' => 'advance',
            'entry_date' => $trip->start_at?->timezone($this->companyTimezone($company))->toDateString()
                ?? CompanyBusinessClock::today($company),
            'amount' => $plannedAdvance,
            'payment_mode' => $paymentMode,
            'bank_cash_account_id' => $bankCashId,
            'remark' => 'Initial driver advance on Bilty',
        ]);
    }

    private function assertDriverParty(Company $company, Branch $branch, string $partyId, string $field): void
    {
        $party = Party::query()
            ->where('company_id', $company->id)
            ->whereKey($partyId)
            ->whereNull('deleted_at')
            ->first();

        if ($party === null) {
            throw ValidationException::withMessages([
                $field => 'Driver party was not found.',
            ]);
        }

        $partyVisible = $party->branch_id === null || $party->branch_id === $branch->id;
        if (! $partyVisible) {
            throw ValidationException::withMessages([
                $field => 'Driver is not visible in this branch.',
            ]);
        }

        $hasDriverRole = PartyRole::query()
            ->where('company_id', $company->id)
            ->where('party_id', $party->id)
            ->where('role', PartyRoleType::Driver->value)
            ->whereNull('deleted_at')
            ->whereNull('deactivated_at')
            ->exists();

        if (! $hasDriverRole) {
            throw ValidationException::withMessages([
                $field => 'Selected party must have an active Driver role.',
            ]);
        }
    }

    private function ensureTenantMatches(Company $company, Branch $branch): void
    {
        if ($branch->company_id !== $company->id) {
            throw new TripDomainException('Branch does not belong to company.');
        }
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
