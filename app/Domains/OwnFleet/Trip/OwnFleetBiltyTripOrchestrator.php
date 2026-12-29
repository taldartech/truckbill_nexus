<?php

namespace App\Domains\OwnFleet\Trip;

use App\Domains\Broker\Enums\BrokerInvoiceStatus;
use App\Domains\Consignment\Enums\LrStatus;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\OwnFleet\Enums\TripStatus;
use App\Domains\OwnFleet\Trip\Exceptions\TripConflictException;
use App\Domains\OwnFleet\Trip\Exceptions\TripDomainException;
use App\Models\Branch;
use App\Models\BrokerInvoiceLine;
use App\Models\Company;
use App\Models\DriverAdvanceEntry;
use App\Models\LorryReceipt;
use App\Models\Trip;
use App\Models\User;
use App\Support\Audit\AuditedTransaction;
use Illuminate\Validation\ValidationException;

/**
 * Single Own Vehicle Bilty submission creates/updates LR(s) + internal Trip atomically.
 *
 * - One Way: 1 LR (goods per loaded stop-segment) + 1 Trip + optional TripRouteLegs
 * - Round Trip: N LRs (1 per loaded Origin→stops→Origin segment, each with own Billing Customer)
 *   + 1 Trip + N TripRouteLegs linked to the Bilty billing them
 * - Multi-Point (builder): N LRs (1 per Pickup→Drop allocation) + 1 shared Trip + Pickups/Drops/Allocations
 */
final class OwnFleetBiltyTripOrchestrator
{
    public function __construct(
        private readonly LorryReceiptService $lorryReceipts = new LorryReceiptService,
        private readonly TripService $trips = new TripService,
        private readonly OwnFleetRouteService $routes = new OwnFleetRouteService,
        private readonly AuditedTransaction $auditedTransaction = new AuditedTransaction,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array{lorry_receipt: LorryReceipt, trip: Trip|null, lorry_receipts?: list<LorryReceipt>}
     */
    public function create(
        Company $company,
        Branch $branch,
        User $actor,
        array $payload,
        bool $createTrip = true,
    ): array {
        return $this->auditedTransaction->run(function () use ($company, $branch, $actor, $payload, $createTrip): array {
            $tripType = filled($payload['trip_type'] ?? null)
                ? trim((string) $payload['trip_type'])
                : 'one_way';

            $isRoundTripWithLegs = $createTrip
                && $tripType === 'round_trip'
                && is_array($payload['route_legs'] ?? null)
                && $payload['route_legs'] !== [];

            $isOneWayWithLegs = $createTrip
                && $tripType === 'one_way'
                && is_array($payload['route_legs'] ?? null)
                && $payload['route_legs'] !== [];

            $isMultiPointBuilder = $createTrip
                && $tripType === 'multi_point'
                && (
                    ($payload['multi_point_mode'] ?? null) === 'builder'
                    || $this->dropsHaveAllocations($payload['multi_point_drops'] ?? null)
                );

            if ($isMultiPointBuilder) {
                return $this->createMultiPointBuilder($company, $branch, $actor, $payload);
            }

            $roundTripLegs = null;
            $oneWayLegs = null;
            $lrPayload = $payload;
            if ($isRoundTripWithLegs) {
                $roundTripLegs = $this->routes->normalizeRoundTripLegs($company, $branch, $payload['route_legs']);
                $lrPayload = $this->routes->applyRoundTripToLrPayload($roundTripLegs, $payload);
            } elseif ($isOneWayWithLegs) {
                $oneWayLegs = $this->routes->normalizeOneWayLegs($company, $branch, $payload['route_legs']);
                $lrPayload = $this->routes->applyOneWayToLrPayload($oneWayLegs, $payload);
            }

            $lr = $this->lorryReceipts->create($company, $branch, $actor, $lrPayload);

            if (! $createTrip || $lr->workflow_context !== LrWorkflowContext::OwnFleet) {
                return ['lorry_receipt' => $lr, 'trip' => null];
            }

            $tripPayload = $this->extractTripPayload(
                $lr,
                $lrPayload,
                $isRoundTripWithLegs || $isOneWayWithLegs,
            );

            try {
                $trip = $this->trips->createFromLorryReceipt($lr, $actor, $tripPayload);
            } catch (ValidationException $e) {
                throw $e;
            } catch (TripConflictException|TripDomainException $e) {
                throw ValidationException::withMessages(['vehicle_id' => $e->getMessage()]);
            }

            $lr->forceFill([
                'trip_id' => $trip->id,
                'trip_sequence_no' => 1,
            ])->save();

            if ($roundTripLegs !== null) {
                $bilties = $this->routes->syncRoundTripWithBilties(
                    trip: $trip,
                    company: $company,
                    branch: $branch,
                    actor: $actor,
                    legs: $roundTripLegs,
                    topPayload: $payload,
                    existingLrs: [$lr],
                    isNewManualNumber: filled($payload['lr_number'] ?? $payload['manual_number'] ?? null),
                );

                return [
                    'lorry_receipt' => $bilties[0]->fresh(['vehicle', 'driver', 'trip', 'linkedTrip']) ?? $bilties[0],
                    'trip' => $trip->fresh(['routeLegs', 'pickups.station', 'drops.station']) ?? $trip,
                    'lorry_receipts' => $bilties,
                ];
            }

            if ($oneWayLegs !== null) {
                $this->routes->syncOneWayLegs($trip, $oneWayLegs, $lr);
            }

            return [
                'lorry_receipt' => $lr->fresh(['vehicle', 'driver', 'trip', 'linkedTrip']) ?? $lr,
                'trip' => $trip->fresh(['routeLegs', 'pickups.station', 'drops.station']) ?? $trip,
            ];
        });
    }

    /**
     * Atomically update a Pending OwnFleet Bilty and its linked Trip (including Trip Type switching).
     *
     * @param  array<string, mixed>  $payload
     * @return array{lorry_receipt: LorryReceipt, trip: Trip|null, lorry_receipts?: list<LorryReceipt>}
     */
    public function update(
        LorryReceipt $lorryReceipt,
        User $actor,
        array $payload,
    ): array {
        return $this->auditedTransaction->run(function () use ($lorryReceipt, $actor, $payload): array {
            if ($lorryReceipt->workflow_context !== LrWorkflowContext::OwnFleet) {
                $updated = $this->lorryReceipts->update($lorryReceipt, $actor, $payload);

                return ['lorry_receipt' => $updated, 'trip' => null];
            }

            $company = Company::query()->findOrFail($lorryReceipt->company_id);
            $branch = Branch::query()->findOrFail($lorryReceipt->branch_id);

            $trip = $this->trips->tripForLorryReceipt($lorryReceipt);
            if ($trip === null) {
                $updatedLr = $this->lorryReceipts->update($lorryReceipt, $actor, $payload);

                return ['lorry_receipt' => $updatedLr, 'trip' => null];
            }

            $lockedTrip = Trip::query()->whereKey($trip->id)->whereNull('deleted_at')->lockForUpdate()->firstOrFail();

            $hasActiveInvoice = BrokerInvoiceLine::query()
                ->where('company_id', $lorryReceipt->company_id)
                ->where('lorry_receipt_id', $lorryReceipt->id)
                ->whereNull('deleted_at')
                ->whereHas('brokerInvoice', function ($inv): void {
                    $inv->whereNull('deleted_at')
                        ->where('status', '!=', BrokerInvoiceStatus::Cancelled->value);
                })
                ->exists();

            if ($hasActiveInvoice) {
                throw ValidationException::withMessages([
                    'lorry_receipt' => 'This bilty has active customer invoice(s) and cannot be edited until those invoices are cancelled.',
                ]);
            }

            $targetTripType = filled($payload['trip_type'] ?? null)
                ? trim((string) $payload['trip_type'])
                : ($lockedTrip->trip_type ?? 'one_way');

            $isRoundTripWithLegs = $targetTripType === 'round_trip'
                && is_array($payload['route_legs'] ?? null)
                && $payload['route_legs'] !== [];

            $isOneWayWithLegs = $targetTripType === 'one_way'
                && is_array($payload['route_legs'] ?? null)
                && $payload['route_legs'] !== [];

            $isMultiPointBuilder = $targetTripType === 'multi_point'
                && (
                    ($payload['multi_point_mode'] ?? null) === 'builder'
                    || $this->dropsHaveAllocations($payload['multi_point_drops'] ?? null)
                );

            $lockReason = $this->tripStructuralLockReason($lockedTrip);
            $currentTripType = $lockedTrip->trip_type ?? 'one_way';

            if ($lockReason !== null && $targetTripType !== $currentTripType) {
                throw ValidationException::withMessages([
                    'trip_type' => 'Trip Type cannot be changed because '.$lockReason,
                ]);
            }

            $existingLrs = LorryReceipt::query()
                ->where('company_id', $lockedTrip->company_id)
                ->whereNull('deleted_at')
                ->where(function ($q) use ($lockedTrip): void {
                    $q->where('trip_id', $lockedTrip->id)
                        ->orWhere('id', $lockedTrip->lorry_receipt_id);
                })
                ->orderByRaw('CASE WHEN id = ? THEN 0 ELSE 1 END', [$lockedTrip->lorry_receipt_id])
                ->orderBy('trip_sequence_no')
                ->orderBy('created_at')
                ->get();

            if ($isMultiPointBuilder) {
                if ($lockReason !== null) {
                    throw ValidationException::withMessages([
                        'trip_type' => 'Multi-Point pickups, drops, and allocations are locked because '.$lockReason,
                    ]);
                }

                $builder = $this->routes->normalizeMultiPointBuilder(
                    $company,
                    $branch,
                    $payload['multi_point_pickups'] ?? [],
                    $payload['multi_point_drops'] ?? [],
                    $payload,
                );

                // Clear prior Multi-Point allocations before updating reused LRs inside LorryReceiptService.
                $this->routes->clearTripMovements($lockedTrip);

                $tripPayload = $this->extractTripUpdatePayload($payload, $targetTripType);
                if (! filled($tripPayload['expected_distance'] ?? null)) {
                    $sumDist = $this->sumMultiPointDistance($builder['allocations']);
                    if ($sumDist !== null) {
                        $tripPayload['expected_distance'] = $sumDist;
                    }
                }

                try {
                    $updatedTrip = $this->trips->updatePendingFromLorryReceipt($lockedTrip, $actor, $tripPayload);
                } catch (ValidationException $e) {
                    throw $e;
                } catch (TripConflictException|TripDomainException $e) {
                    throw ValidationException::withMessages(['status' => $e->getMessage()]);
                }

                $resultingLrs = $this->routes->syncMultiPointWithBilties(
                    trip: $updatedTrip,
                    company: $company,
                    branch: $branch,
                    actor: $actor,
                    builder: $builder,
                    basePayload: $payload,
                    existingLrs: array_values($existingLrs->all()),
                );

                $returnedLr = collect($resultingLrs)->firstWhere('id', $lorryReceipt->id)
                    ?? $resultingLrs[0];

                return [
                    'lorry_receipt' => $returnedLr->fresh(['vehicle', 'driver', 'trip', 'linkedTrip']) ?? $returnedLr,
                    'trip' => $updatedTrip->fresh(['routeLegs', 'pickups.station', 'drops.station', 'allocations']) ?? $updatedTrip,
                    'lorry_receipts' => $resultingLrs,
                ];
            }

            $roundTripLegs = null;
            $oneWayLegs = null;
            $lrPayload = $payload;
            if ($isRoundTripWithLegs) {
                if ($lockReason !== null) {
                    throw ValidationException::withMessages([
                        'route_legs' => 'Round Trip route is locked because '.$lockReason,
                    ]);
                }
                $roundTripLegs = $this->routes->normalizeRoundTripLegs($company, $branch, $payload['route_legs']);
                $lrPayload = $this->routes->applyRoundTripToLrPayload($roundTripLegs, $payload);
            } elseif ($isOneWayWithLegs) {
                if ($lockReason !== null) {
                    throw ValidationException::withMessages([
                        'route_legs' => 'One Way route is locked because '.$lockReason,
                    ]);
                }
                $oneWayLegs = $this->routes->normalizeOneWayLegs($company, $branch, $payload['route_legs']);
                $lrPayload = $this->routes->applyOneWayToLrPayload($oneWayLegs, $payload);
            }

            $leadLr = $existingLrs->first() ?? $lorryReceipt;

            if ($roundTripLegs !== null) {
                $this->routes->clearTripMovements($lockedTrip);
                try {
                    $updatedTrip = $this->trips->updatePendingFromLorryReceipt(
                        $lockedTrip,
                        $actor,
                        $this->extractTripUpdatePayload($lrPayload, $targetTripType),
                    );
                } catch (ValidationException $e) {
                    throw $e;
                } catch (TripConflictException|TripDomainException $e) {
                    throw ValidationException::withMessages(['status' => $e->getMessage()]);
                }

                $bilties = $this->routes->syncRoundTripWithBilties(
                    trip: $updatedTrip,
                    company: $company,
                    branch: $branch,
                    actor: $actor,
                    legs: $roundTripLegs,
                    topPayload: $payload,
                    existingLrs: array_values($existingLrs->all()),
                );

                return [
                    'lorry_receipt' => $bilties[0]->fresh(['vehicle', 'driver', 'trip', 'linkedTrip']) ?? $bilties[0],
                    'trip' => $updatedTrip->fresh(['routeLegs', 'pickups.station', 'drops.station']) ?? $updatedTrip,
                    'lorry_receipts' => $bilties,
                ];
            }

            $updatedLr = $this->lorryReceipts->update($leadLr, $actor, $lrPayload);

            $updatedLr->forceFill([
                'trip_id' => $lockedTrip->id,
                'trip_sequence_no' => 1,
                'trip_pickup_code' => null,
                'trip_drop_code' => null,
            ])->save();

            if ($targetTripType === 'one_way' || $oneWayLegs !== null) {
                $this->routes->clearTripMovements($lockedTrip);
                foreach ($existingLrs->slice(1) as $surplusLr) {
                    $this->routes->softDeleteSiblingLr($surplusLr, 'Switched Trip Type to '.$targetTripType);
                }
                if ($lockedTrip->lorry_receipt_id !== $updatedLr->id) {
                    $lockedTrip->forceFill(['lorry_receipt_id' => $updatedLr->id])->save();
                }
            }

            try {
                $updatedTrip = $this->trips->updatePendingFromLorryReceipt(
                    $lockedTrip,
                    $actor,
                    $this->extractTripUpdatePayload($lrPayload, $targetTripType),
                );
            } catch (ValidationException $e) {
                throw $e;
            } catch (TripConflictException|TripDomainException $e) {
                throw ValidationException::withMessages(['status' => $e->getMessage()]);
            }

            if ($oneWayLegs !== null) {
                $this->routes->syncOneWayLegs($updatedTrip, $oneWayLegs, $updatedLr);
            }

            return [
                'lorry_receipt' => $updatedLr->fresh(['vehicle', 'driver', 'trip', 'linkedTrip']) ?? $updatedLr,
                'trip' => $updatedTrip->fresh(['routeLegs', 'pickups.station', 'drops.station']) ?? $updatedTrip,
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{lorry_receipt: LorryReceipt, trip: Trip, lorry_receipts: list<LorryReceipt>}
     */
    private function createMultiPointBuilder(
        Company $company,
        Branch $branch,
        User $actor,
        array $payload,
    ): array {
        $builder = $this->routes->normalizeMultiPointBuilder(
            $company,
            $branch,
            $payload['multi_point_pickups'] ?? [],
            $payload['multi_point_drops'] ?? [],
            $payload,
        );

        $firstAlloc = $builder['allocations'][0];
        $totalCount = count($builder['allocations']);
        $manualBase = trim((string) ($payload['lr_number'] ?? $payload['manual_number'] ?? ''));

        $leadPayload = [
            'workflow_context' => LrWorkflowContext::OwnFleet->value,
            'vehicle_id' => $payload['vehicle_id'] ?? null,
            'driver_party_id' => $payload['driver_party_id'] ?? null,
            'billing_customer_party_id' => $payload['billing_customer_party_id'] ?? null,
            'gst_payable_by_selection' => $firstAlloc['gst_payable_by_selection'] ?? ($payload['gst_payable_by_selection'] ?? null),
            'gst_payable_by_party_id' => $firstAlloc['gst_payable_by_party_id'] ?? ($payload['gst_payable_by_party_id'] ?? null),
            'lr_date' => $payload['lr_date'] ?? $firstAlloc['lr_date'],
            'from_station_id' => $firstAlloc['from_station_id'],
            'to_station_id' => $firstAlloc['to_station_id'],
            'consignor_party_id' => $firstAlloc['consignor_party_id'],
            'consignee_party_id' => $firstAlloc['consignee_party_id'],
            'goods' => [[
                'goods_type_id' => $firstAlloc['goods_type_id'],
                'package_type_id' => $firstAlloc['package_type_id'],
                'goods_description' => $firstAlloc['goods_description'],
                'package_count' => $firstAlloc['package_count'],
                'actual_weight' => $firstAlloc['actual_weight'],
                'charged_weight' => $firstAlloc['charged_weight'],
                'freight_rate_type' => $firstAlloc['freight_rate_type']->value,
                'rate_semantics' => $firstAlloc['rate_semantics']->value,
                'freight_rate' => $firstAlloc['rate'],
                'goods_value' => $firstAlloc['goods_value'],
            ]],
            'eway_bills' => $firstAlloc['ewb_number'] !== null && $firstAlloc['ewb_expiry'] !== null ? [[
                'ewb_number' => $firstAlloc['ewb_number'],
                'ewb_date' => $firstAlloc['pickup_date'],
                'valid_until' => $firstAlloc['ewb_expiry'],
            ]] : ($payload['eway_bills'] ?? []),
            'additional_charges' => $payload['additional_charges'] ?? [],
            'goods_value' => $firstAlloc['goods_value'],
            'external_gr_number' => $payload['external_gr_number'] ?? null,
            'client_invoice_number' => $payload['client_invoice_number'] ?? null,
            'client_reference_number' => $payload['client_reference_number'] ?? null,
            'reference_by' => $payload['reference_by'] ?? null,
            'reference_by_party_id' => $payload['reference_by_party_id'] ?? null,
        ];

        if ($manualBase !== '') {
            $leadPayload['lr_number'] = $totalCount === 1
                ? $manualBase
                : mb_substr($manualBase, 0, 58).'-1';
        }

        $leadLr = $this->lorryReceipts->create($company, $branch, $actor, $leadPayload);

        $tripPayload = $this->extractTripPayload($leadLr, $payload, skipInitialMultiPointSync: true);
        if (! filled($tripPayload['expected_distance'] ?? null)) {
            $sumDist = $this->sumMultiPointDistance($builder['allocations']);
            if ($sumDist !== null) {
                $tripPayload['expected_distance'] = $sumDist;
            }
        }

        try {
            $trip = $this->trips->createFromLorryReceipt($leadLr, $actor, $tripPayload);
        } catch (ValidationException $e) {
            throw $e;
        } catch (TripConflictException|TripDomainException $e) {
            throw ValidationException::withMessages(['vehicle_id' => $e->getMessage()]);
        }

        $leadLr->forceFill([
            'trip_id' => $trip->id,
            'trip_sequence_no' => 1,
            'trip_pickup_code' => $firstAlloc['pickup_code'],
            'trip_drop_code' => $firstAlloc['drop_code'],
            'driver_party_id' => $trip->driver_party_id,
        ])->save();

        $generatedLrs = $this->routes->syncMultiPointWithBilties(
            trip: $trip,
            company: $company,
            branch: $branch,
            actor: $actor,
            builder: $builder,
            basePayload: $payload,
            existingLrs: [$leadLr],
            isNewManualNumber: $manualBase !== '',
        );

        return [
            'lorry_receipt' => $generatedLrs[0]->fresh(['vehicle', 'driver', 'trip', 'linkedTrip']) ?? $generatedLrs[0],
            'trip' => $trip->fresh(['pickups.station', 'drops.station', 'allocations', 'lorryReceipts']) ?? $trip,
            'lorry_receipts' => $generatedLrs,
        ];
    }

    public function tripStructuralLockReason(Trip $trip): ?string
    {
        if ($trip->status !== TripStatus::Pending) {
            return 'the Trip is no longer Pending (status: '.$trip->status->label().').';
        }

        if ($trip->expenses()->whereNull('deleted_at')->exists()) {
            return 'Trip expenses have already been recorded.';
        }

        $hasAdvance = DriverAdvanceEntry::query()
            ->where('company_id', $trip->company_id)
            ->where('trip_id', $trip->id)
            ->whereNull('deleted_at')
            ->exists();
        if ($hasAdvance) {
            return 'driver advance entries have already been posted on this Trip.';
        }

        $lrIds = LorryReceipt::query()
            ->where('company_id', $trip->company_id)
            ->whereNull('deleted_at')
            ->where(function ($q) use ($trip): void {
                $q->where('trip_id', $trip->id)
                    ->orWhere('id', $trip->lorry_receipt_id);
            })
            ->pluck('id');

        $hasNonPendingLr = LorryReceipt::query()
            ->whereIn('id', $lrIds)
            ->where('status', '!=', LrStatus::Pending->value)
            ->exists();
        if ($hasNonPendingLr) {
            return 'one or more linked Bilties are already beyond Pending status.';
        }

        $hasInvoice = BrokerInvoiceLine::query()
            ->where('company_id', $trip->company_id)
            ->whereIn('lorry_receipt_id', $lrIds)
            ->whereNull('deleted_at')
            ->whereHas('brokerInvoice', fn ($q) => $q
                ->where('company_id', $trip->company_id)
                ->whereNull('deleted_at')
                ->where('status', '!=', BrokerInvoiceStatus::Cancelled->value))
            ->exists();
        if ($hasInvoice) {
            return 'an active customer invoice exists for this Trip.';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{
     *     vehicle_id: string,
     *     driver_party_id: ?string,
     *     use_substitute_driver: bool,
     *     substitute_driver_party_id: ?string,
     *     trip_type: ?string,
     *     start_at: ?string,
     *     expected_end_at: ?string,
     *     planned_starting_odometer: ?string,
     *     ending_odometer: ?string,
     *     expected_distance: ?string,
     *     planned_diesel_liters: ?string,
     *     diesel_rate_per_liter: ?string,
     *     diesel_budget: ?string,
     *     planned_mileage_km_per_liter: ?string,
     *     planned_driver_advance: ?string,
     *     planning_notes: ?string,
     *     driver_advance_payment_mode: ?string,
     *     driver_advance_bank_cash_account_id: ?string,
     *     multi_point_pickups: list<array<string, mixed>>,
     *     multi_point_drops: list<array<string, mixed>>,
     * }
     */
    private function extractTripPayload(LorryReceipt $lr, array $payload, bool $skipInitialMultiPointSync = false): array
    {
        return [
            'vehicle_id' => (string) $lr->vehicle_id,
            'driver_party_id' => $this->nullableScalarString($payload['driver_party_id'] ?? null),
            'use_substitute_driver' => (bool) ($payload['use_substitute_driver'] ?? false),
            'substitute_driver_party_id' => $this->nullableScalarString($payload['substitute_driver_party_id'] ?? null),
            'trip_type' => $this->nullableScalarString($payload['trip_type'] ?? null),
            'start_at' => $this->resolveTripStartAt($payload, $lr),
            'expected_end_at' => $this->resolveExpectedEndDate($payload),
            'planned_starting_odometer' => $this->nullableScalarString($payload['planned_starting_odometer'] ?? null),
            'ending_odometer' => $this->nullableScalarString($payload['ending_odometer'] ?? null),
            'expected_distance' => $this->nullableScalarString($payload['expected_distance'] ?? null),
            'planned_diesel_liters' => $this->nullableScalarString($payload['planned_diesel_liters'] ?? null),
            'diesel_rate_per_liter' => $this->nullableScalarString($payload['diesel_rate_per_liter'] ?? null),
            'diesel_budget' => $this->nullableScalarString($payload['diesel_budget'] ?? null),
            'planned_mileage_km_per_liter' => $this->nullableScalarString($payload['planned_mileage_km_per_liter'] ?? null),
            'planned_driver_advance' => $this->nullableScalarString($payload['planned_driver_advance'] ?? null),
            'planning_notes' => $this->nullableScalarString($payload['planning_notes'] ?? null),
            'driver_advance_payment_mode' => $this->nullableScalarString($payload['driver_advance_payment_mode'] ?? null),
            'driver_advance_bank_cash_account_id' => $this->nullableScalarString($payload['driver_advance_bank_cash_account_id'] ?? null),
            'multi_point_pickups' => $skipInitialMultiPointSync || ! is_array($payload['multi_point_pickups'] ?? null)
                ? []
                : array_values(array_filter($payload['multi_point_pickups'], 'is_array')),
            'multi_point_drops' => $skipInitialMultiPointSync || ! is_array($payload['multi_point_drops'] ?? null)
                ? []
                : array_values(array_filter($payload['multi_point_drops'], 'is_array')),
        ];
    }

    private function nullableScalarString(mixed $value): ?string
    {
        if ($value === null || $value === '' || is_array($value) || is_object($value)) {
            return null;
        }

        return (string) $value;
    }

    /**
     * Bilty Date is the Trip Start Date (PO OwnFleet reconstruction, 1 Dec 2026). No start-time input;
     * timestamps use start-of-day for new/edited Pending trips while historical timestamps stay untouched.
     *
     * @param  array<string, mixed>  $payload
     */
    private function resolveTripStartAt(array $payload, ?LorryReceipt $lr = null): ?string
    {
        // Bilty Date is authoritative for Trip Start; ignore any leftover start_at form values.
        $biltyDate = $this->nullableScalarString($payload['lr_date'] ?? null)
            ?? $lr?->lr_date?->toDateString();

        if ($biltyDate !== null) {
            return $biltyDate.'T00:00';
        }

        $explicit = $this->nullableScalarString($payload['start_at'] ?? null);
        if ($explicit === null) {
            return null;
        }

        return strlen($explicit) === 10 ? $explicit.'T00:00' : $explicit;
    }

    /**
     * Expected End Date only (no time). Stored as end-of-day local for stable comparisons.
     *
     * @param  array<string, mixed>  $payload
     */
    private function resolveExpectedEndDate(array $payload): ?string
    {
        $raw = $this->nullableScalarString($payload['expected_end_at'] ?? null)
            ?? $this->nullableScalarString($payload['expected_end_date'] ?? null);
        if ($raw === null) {
            return null;
        }

        $date = strlen($raw) >= 10 ? substr($raw, 0, 10) : $raw;

        return $date.'T23:59';
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function extractTripUpdatePayload(array $payload, string $tripType): array
    {
        return [
            'driver_party_id' => $payload['driver_party_id'] ?? null,
            'use_substitute_driver' => (bool) ($payload['use_substitute_driver'] ?? false),
            'substitute_driver_party_id' => $payload['substitute_driver_party_id'] ?? null,
            'trip_type' => $tripType,
            'start_at' => $this->resolveTripStartAt($payload),
            'expected_end_at' => $this->resolveExpectedEndDate($payload),
            'planned_starting_odometer' => $payload['planned_starting_odometer'] ?? null,
            'ending_odometer' => $payload['ending_odometer'] ?? null,
            'expected_distance' => $payload['expected_distance'] ?? null,
            'planned_diesel_liters' => $payload['planned_diesel_liters'] ?? null,
            'diesel_rate_per_liter' => $payload['diesel_rate_per_liter'] ?? null,
            'diesel_budget' => $payload['diesel_budget'] ?? null,
            'planned_mileage_km_per_liter' => $payload['planned_mileage_km_per_liter'] ?? null,
            'planned_driver_advance' => $payload['planned_driver_advance'] ?? null,
            'planning_notes' => $payload['planning_notes'] ?? null,
            'driver_advance_payment_mode' => $payload['driver_advance_payment_mode'] ?? null,
            'driver_advance_bank_cash_account_id' => $payload['driver_advance_bank_cash_account_id'] ?? null,
        ];
    }

    private function dropsHaveAllocations(mixed $drops): bool
    {
        if (! is_array($drops)) {
            return false;
        }

        foreach ($drops as $drop) {
            if (is_array($drop) && is_array($drop['allocations'] ?? null) && $drop['allocations'] !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $allocations
     */
    private function sumMultiPointDistance(array $allocations): ?string
    {
        $sum = '0.0';
        $hasAny = false;
        foreach ($allocations as $alloc) {
            if ($alloc['distance'] !== null && is_numeric($alloc['distance'])) {
                $sum = bcadd($sum, number_format((float) $alloc['distance'], 1, '.', ''), 1);
                $hasAny = true;
            }
        }

        return $hasAny && bccomp($sum, '0.0', 1) === 1 ? $sum : null;
    }
}
