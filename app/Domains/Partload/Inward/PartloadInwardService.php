<?php

namespace App\Domains\Partload\Inward;

use App\Domains\Communications\OperationalNotificationBridge;
use App\Domains\Numbering\DocumentNumberAllocator;
use App\Domains\Numbering\Enums\DocumentNumberScopeType;
use App\Domains\Numbering\Enums\DocumentNumberType;
use App\Domains\Partload\Enums\PartloadChallanStatus;
use App\Domains\Partload\Enums\PartloadInwardDisposition;
use App\Domains\Partload\Exceptions\PartloadAuthorizationException;
use App\Domains\Partload\Exceptions\PartloadConflictException;
use App\Domains\Partload\Exceptions\PartloadDomainException;
use App\Domains\Rbac\PermissionAuthorizer;
use App\Domains\Rbac\PermissionCodes;
use App\Domains\Subscription\Entitlement\CompanyCapabilities;
use App\Domains\Subscription\Entitlement\CompanyCapabilityResolver;
use App\Domains\Subscription\Entitlement\CoreModuleEntitlementResolver;
use App\Domains\Subscription\Entitlement\SubscriptionEntitlementGate;
use App\Domains\Subscription\Enums\SubscriptionModule;
use App\Models\Branch;
use App\Models\Company;
use App\Models\PartloadChallan;
use App\Models\PartloadChallanLine;
use App\Models\PartloadInwardLine;
use App\Models\PartloadInwardRegister;
use App\Models\Station;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditedTransaction;
use App\Support\Audit\AuditWriter;
use App\Support\Tenant\TenantContext;
use App\Support\Tenant\TenantContextHolder;
use App\Support\Time\CompanyBusinessClock;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * One Inward Register per incoming Dispatched Challan (Rules §12).
 */
final class PartloadInwardService
{
    public function __construct(
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
        private readonly AuditWriter $audit = new AuditWriter,
        private readonly PermissionAuthorizer $authorizer = new PermissionAuthorizer,
        private readonly CoreModuleEntitlementResolver $entitlements = new CoreModuleEntitlementResolver,
        private readonly SubscriptionEntitlementGate $entitlementGate = new SubscriptionEntitlementGate,
        private readonly DocumentNumberAllocator $numbers = new DocumentNumberAllocator,
    ) {}

    /**
     * @return LengthAwarePaginator<int, PartloadInwardRegister>
     */
    public function search(
        Company $company,
        Branch $branch,
        ?string $search = null,
        ?string $fromDate = null,
        ?string $toDate = null,
        ?string $fromStationId = null,
        ?string $vehicleId = null,
        int $perPage = 15,
    ): LengthAwarePaginator {
        $this->ensureTenantMatches($company, $branch);

        return $this->withTenant($company, $branch, function () use (
            $company,
            $branch,
            $search,
            $fromDate,
            $toDate,
            $fromStationId,
            $vehicleId,
            $perPage,
        ): LengthAwarePaginator {
            $query = PartloadInwardRegister::query()
                ->where('company_id', $company->id)
                ->where('branch_id', $branch->id)
                ->whereNull('deleted_at')
                ->with(['challan', 'fromStation', 'toStation', 'vehicle', 'driver', 'lines'])
                ->orderByDesc('inward_date')
                ->orderByDesc('created_at');

            $term = trim((string) $search);
            if ($term !== '') {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $query->where(function ($inner) use ($like): void {
                    $inner->where('inward_number', 'like', $like)
                        ->orWhereHas('challan', fn ($c) => $c->where('challan_number', 'like', $like))
                        ->orWhereHas('vehicle', fn ($v) => $v->where('registration_number', 'like', $like))
                        ->orWhereHas('driver', fn ($d) => $d->where('name', 'like', $like));
                });
            }

            if (filled($fromDate)) {
                $query->whereDate('inward_date', '>=', (string) $fromDate);
            }
            if (filled($toDate)) {
                $query->whereDate('inward_date', '<=', (string) $toDate);
            }
            if (filled($fromStationId)) {
                $query->where('from_station_id', $fromStationId);
            }
            if (filled($vehicleId)) {
                $query->where('vehicle_id', $vehicleId);
            }

            return $query->paginate($perPage)->withQueryString();
        });
    }

    /**
     * Dispatched Challans ready to be received into an Inward Register.
     *
     * Legacy: inward is recorded at the receiving branch. Nexus electronic path therefore
     * includes origin-branch challans and destination-station challans for this branch
     * (stations sharing the branch city / city_id when geography is configured).
     *
     * @return Collection<int, PartloadChallan>
     */
    public function eligibleChallansForInward(Company $company, Branch $branch): Collection
    {
        $this->ensureTenantMatches($company, $branch);

        return $this->withTenant($company, $branch, function () use ($company, $branch): Collection {
            $receivingStationIds = $this->receivingStationIdsForBranch($company, $branch);

            return PartloadChallan::query()
                ->where('company_id', $company->id)
                ->where('status', PartloadChallanStatus::Dispatched->value)
                ->whereNull('deleted_at')
                ->where(function ($scope) use ($branch, $receivingStationIds): void {
                    $scope->where('branch_id', $branch->id);
                    if ($receivingStationIds !== []) {
                        $scope->orWhereIn('to_station_id', $receivingStationIds);
                    }
                })
                ->whereDoesntHave('inwardRegister', fn ($q) => $q->whereNull('deleted_at'))
                ->with([
                    'fromStation',
                    'toStation',
                    'vehicle',
                    'driver',
                    'lines' => fn ($q) => $q->whereNull('deleted_at')->with([
                        'toStation',
                        'lorryReceipt.consignor',
                        'lorryReceipt.consignee',
                        'lorryReceipt.toStation',
                    ]),
                ])
                ->orderByDesc('dispatched_at')
                ->orderByDesc('challan_date')
                ->limit(100)
                ->get();
        });
    }

    public function findForBranch(Company $company, Branch $branch, string $inwardId): PartloadInwardRegister
    {
        $this->ensureTenantMatches($company, $branch);

        $inward = PartloadInwardRegister::query()
            ->where('company_id', $company->id)
            ->where('branch_id', $branch->id)
            ->whereNull('deleted_at')
            ->with([
                'challan.vehicle',
                'fromStation',
                'toStation',
                'lines.lorryReceipt.consignor',
                'lines.lorryReceipt.consignee',
                'lines.lorryReceipt.goodsRows.goodsType',
            ])
            ->find($inwardId);

        if ($inward === null) {
            throw new PartloadDomainException('Inward Register was not found in this branch.');
        }

        return $inward;
    }

    /**
     * @param  array{
     *     partload_challan_id: string,
     *     inward_date?: string|null,
     *     remark?: string|null,
     *     lines?: list<array{lorry_receipt_id: string, disposition?: string, packages?: numeric-string|float|int|null, received_packages?: numeric-string|float|int|null, weight_kg?: numeric-string|float|int|null, received_weight_kg?: numeric-string|float|int|null, is_damaged?: bool, remark?: string|null}>
     * }  $payload
     */
    public function createFromChallan(Company $company, Branch $branch, User $actor, array $payload): PartloadInwardRegister
    {
        $this->assertEntitled($company);
        $this->assertPermission($actor, $company, $branch, PermissionCodes::PARTLOAD_INWARD_CREATE);
        $this->ensureTenantMatches($company, $branch);

        $challan = PartloadChallan::query()
            ->where('company_id', $company->id)
            ->whereKey((string) $payload['partload_challan_id'])
            ->whereNull('deleted_at')
            ->with(['lines' => fn ($q) => $q->whereNull('deleted_at')])
            ->first();

        if ($challan === null) {
            throw ValidationException::withMessages([
                'partload_challan_id' => 'Challan was not found.',
            ]);
        }

        if ($challan->status !== PartloadChallanStatus::Dispatched) {
            throw new PartloadConflictException('Only Dispatched Challans can be received into an Inward Register.');
        }

        $receivingStationIds = $this->receivingStationIdsForBranch($company, $branch);
        $mayReceive = $challan->branch_id === $branch->id
            || ($receivingStationIds !== [] && in_array($challan->to_station_id, $receivingStationIds, true));
        if (! $mayReceive) {
            throw new PartloadAuthorizationException('This Challan is not eligible for Inward at the active branch.');
        }

        if ($challan->inwardRegister()->whereNull('deleted_at')->exists()) {
            throw new PartloadConflictException('This Challan already has an Inward Register.');
        }

        $lineOverrides = collect($payload['lines'] ?? [])->keyBy('lorry_receipt_id');

        /** @var list<array{challan_line: PartloadChallanLine, packages: numeric-string, weight_kg: numeric-string, shortage_packages: numeric-string, shortage_weight_kg: numeric-string, is_damaged: bool, disposition: PartloadInwardDisposition, remark: string|null}> $preparedLines */
        $preparedLines = [];
        /** @var PartloadChallanLine $challanLine */
        foreach ($challan->lines as $challanLine) {
            $override = $lineOverrides->get($challanLine->lorry_receipt_id);
            // Legacy resolveDisposition: delivery when line to_station matches receiving branch station set.
            $disposition = $this->resolveDisposition($challanLine->to_station_id, $receivingStationIds, $challan->to_station_id);
            if (is_array($override) && filled($override['disposition'] ?? null)) {
                $disposition = PartloadInwardDisposition::from((string) $override['disposition']);
            }

            $dispatchedPackages = number_format((float) $challanLine->packages, 3, '.', '');
            $dispatchedWeight = number_format((float) $challanLine->weight_kg, 3, '.', '');

            $pkgOverride = is_array($override) ? ($override['packages'] ?? $override['received_packages'] ?? null) : null;
            $wtOverride = is_array($override) ? ($override['weight_kg'] ?? $override['received_weight_kg'] ?? null) : null;
            $receivedPackagesRaw = $pkgOverride !== null
                ? (float) $pkgOverride
                : (float) $dispatchedPackages;
            $receivedWeightRaw = $wtOverride !== null
                ? (float) $wtOverride
                : (float) $dispatchedWeight;

            $receivedPackages = number_format($receivedPackagesRaw, 3, '.', '');
            $receivedWeight = number_format($receivedWeightRaw, 3, '.', '');

            if (bccomp($receivedPackages, '0.000', 3) === -1 || bccomp($receivedPackages, $dispatchedPackages, 3) === 1) {
                throw ValidationException::withMessages([
                    'lines' => "Received packages ({$receivedPackages}) must be between 0 and dispatched packages ({$dispatchedPackages}).",
                ]);
            }

            if (bccomp($receivedWeight, '0.000', 3) === -1 || bccomp($receivedWeight, $dispatchedWeight, 3) === 1) {
                throw ValidationException::withMessages([
                    'lines' => "Received weight ({$receivedWeight} kg) must be between 0 and dispatched weight ({$dispatchedWeight} kg).",
                ]);
            }

            $preparedLines[] = [
                'challan_line' => $challanLine,
                'packages' => $receivedPackages,
                'weight_kg' => $receivedWeight,
                'shortage_packages' => bcsub($dispatchedPackages, $receivedPackages, 3),
                'shortage_weight_kg' => bcsub($dispatchedWeight, $receivedWeight, 3),
                'is_damaged' => (bool) (is_array($override) ? ($override['is_damaged'] ?? false) : false),
                'disposition' => $disposition,
                'remark' => is_array($override) && filled($override['remark'] ?? null)
                    ? trim((string) $override['remark'])
                    : null,
            ];
        }

        try {
            return $this->auditedTransaction->run(function () use (
                $company,
                $branch,
                $actor,
                $payload,
                $challan,
                $preparedLines,
            ): PartloadInwardRegister {
                return $this->withTenant($company, $branch, function () use (
                    $company,
                    $branch,
                    $actor,
                    $payload,
                    $challan,
                    $preparedLines,
                ): PartloadInwardRegister {
                    $allocation = $this->numbers->allocateNext(
                        companyId: $company->id,
                        documentType: DocumentNumberType::PartloadInward,
                        scopeType: DocumentNumberScopeType::Company,
                        branchId: null,
                    );

                    $inward = PartloadInwardRegister::query()->create([
                        'id' => (string) Str::uuid(),
                        'company_id' => $company->id,
                        'branch_id' => $branch->id,
                        'inward_number' => $allocation['number'],
                        'inward_date' => filled($payload['inward_date'] ?? null)
                            ? CarbonImmutable::parse((string) $payload['inward_date'])->toDateString()
                            : CompanyBusinessClock::today($company),
                        'partload_challan_id' => $challan->id,
                        'from_station_id' => $challan->from_station_id,
                        'to_station_id' => $challan->to_station_id,
                        'vehicle_id' => $challan->vehicle_id,
                        'driver_party_id' => $challan->driver_party_id,
                        'status' => 'received',
                        'remark' => filled($payload['remark'] ?? null) ? trim((string) $payload['remark']) : null,
                        'created_by_user_id' => $actor->id,
                    ]);

                    $position = 1;
                    foreach ($preparedLines as $lineData) {
                        $challanLine = $lineData['challan_line'];
                        PartloadInwardLine::query()->create([
                            'id' => (string) Str::uuid(),
                            'company_id' => $company->id,
                            'partload_inward_register_id' => $inward->id,
                            'lorry_receipt_id' => $challanLine->lorry_receipt_id,
                            'partload_challan_line_id' => $challanLine->id,
                            'position' => $position++,
                            'packages' => $lineData['packages'],
                            'weight_kg' => $lineData['weight_kg'],
                            'shortage_packages' => $lineData['shortage_packages'],
                            'shortage_weight_kg' => $lineData['shortage_weight_kg'],
                            'is_damaged' => $lineData['is_damaged'],
                            'disposition' => $lineData['disposition'],
                            'remark' => $lineData['remark'],
                        ]);
                    }

                    $challan->forceFill([
                        'status' => PartloadChallanStatus::Received,
                    ])->save();

                    $this->audit->write(
                        AuditAction::Created,
                        PartloadInwardRegister::class,
                        $inward->id,
                        remark: 'Partload Inward Register created',
                        before: null,
                        after: [
                            'inward_number' => $inward->inward_number,
                            'challan_id' => $challan->id,
                        ],
                    );

                    $fresh = $inward->fresh(['lines', 'challan']) ?? $inward;
                    app(OperationalNotificationBridge::class)->partloadInwardRecorded($company, $branch, $fresh, $actor);

                    return $fresh;
                });
            });
        } catch (UniqueConstraintViolationException $e) {
            throw new PartloadConflictException(
                'An Inward Register already exists for this Challan.',
                previous: $e,
            );
        }
    }

    private function assertEntitled(Company $company): void
    {
        $this->entitlementGate->assertBranchMutationAllowed($company);

        if (! $this->entitlements->isEntitled($company, SubscriptionModule::Partload)) {
            throw new PartloadAuthorizationException('Partload module is not entitled for this company.');
        }

        $capabilities = app(CompanyCapabilityResolver::class);
        if (! $capabilities->allowsMutate($company, CompanyCapabilities::PARTLOAD_INWARDS)) {
            throw new PartloadAuthorizationException($capabilities->denyMessage($company, CompanyCapabilities::PARTLOAD_INWARDS));
        }
    }

    private function assertPermission(User $actor, Company $company, Branch $branch, string $code): void
    {
        if ((int) $actor->id === (int) $company->owner_user_id) {
            return;
        }

        if (! $this->authorizer->allowsCustomer($actor, $code, $company, $branch)) {
            throw new PartloadAuthorizationException('You are not authorized for this Partload action.');
        }
    }

    private function ensureTenantMatches(Company $company, Branch $branch): void
    {
        if ($branch->company_id !== $company->id) {
            throw new PartloadDomainException('Branch does not belong to company.');
        }
    }

    /**
     * Station ids that represent this branch as a receiving location.
     * Prefer city_id match to owner stations; fall back to case-insensitive city name.
     *
     * @return list<string>
     */
    private function receivingStationIdsForBranch(Company $company, Branch $branch): array
    {
        $query = Station::query()
            ->where('owner_user_id', $company->owner_user_id)
            ->where('is_active', true)
            ->whereNull('deleted_at');

        if (filled($branch->city_id)) {
            $query->where('city_id', $branch->city_id);
        } elseif (filled($branch->city)) {
            $query->whereRaw('LOWER(city) = ?', [mb_strtolower(trim((string) $branch->city))]);
        } else {
            return [];
        }

        return $query->pluck('id')->map(static fn ($id): string => (string) $id)->all();
    }

    public function defaultDispositionForLine(
        Company $company,
        Branch $branch,
        ?string $lineToStationId,
        ?string $challanToStationId,
    ): PartloadInwardDisposition {
        return $this->resolveDisposition(
            $lineToStationId,
            $this->receivingStationIdsForBranch($company, $branch),
            $challanToStationId,
        );
    }

    /**
     * @param  list<string>  $receivingStationIds
     */
    private function resolveDisposition(
        ?string $lineToStationId,
        array $receivingStationIds,
        ?string $challanToStationId,
    ): PartloadInwardDisposition {
        if ($lineToStationId !== null && $lineToStationId !== '' && $receivingStationIds !== []) {
            return in_array($lineToStationId, $receivingStationIds, true)
                ? PartloadInwardDisposition::Delivery
                : PartloadInwardDisposition::Forward;
        }

        // Fallback when branch has no geography-linked stations: compare to challan header destination.
        if ($lineToStationId !== null && $challanToStationId !== null && $lineToStationId !== $challanToStationId) {
            return PartloadInwardDisposition::Forward;
        }

        return PartloadInwardDisposition::Delivery;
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
