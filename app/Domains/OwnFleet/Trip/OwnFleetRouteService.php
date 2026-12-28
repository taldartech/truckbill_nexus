<?php

namespace App\Domains\OwnFleet\Trip;

use App\Domains\Consignment\Enums\FreightRateSemantics;
use App\Domains\Consignment\Enums\FreightRateType;
use App\Domains\Consignment\Enums\LrWorkflowContext;
use App\Domains\Consignment\Exceptions\LorryReceiptDomainException;
use App\Domains\Consignment\Freight\FreightCalculator;
use App\Domains\Consignment\LorryReceiptService;
use App\Domains\Master\Catalogue\Enums\OwnerCatalogueType;
use App\Domains\Master\Party\Enums\PartyRoleType;
use App\Domains\Numbering\DocumentNumberAllocator;
use App\Models\Branch;
use App\Models\Company;
use App\Models\LorryReceipt;
use App\Models\LrAdditionalCharge;
use App\Models\LrEwayBill;
use App\Models\LrGoodsRow;
use App\Models\OwnerCatalogueItem;
use App\Models\Party;
use App\Models\PartyRole;
use App\Models\Station;
use App\Models\Trip;
use App\Models\TripDrop;
use App\Models\TripDropPickupAllocation;
use App\Models\TripPickup;
use App\Models\TripRouteLeg;
use App\Models\User;
use App\Support\Audit\AuditAction;
use App\Support\Audit\AuditWriter;
use App\Support\Weight\OperationalWeight;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * OwnFleet Trip Type route normalization & atomic persistence:
 * - Round Trip sequential route legs (`TripRouteLeg`) and the sibling Bilty billing a loaded return leg
 * - Multi-Point pickups, drops, allocations & multi-Bilty generation (`LorryReceipt` per P→D allocation)
 */
final class OwnFleetRouteService
{
    public function __construct(
        private readonly FreightCalculator $freight = new FreightCalculator,
        private readonly LorryReceiptService $lorryReceipts = new LorryReceiptService,
        private readonly AuditWriter $audit = new AuditWriter,
    ) {}

    /**
     * Validate and normalize Round Trip sequential route legs (canonical KG weights).
     *
     * @return list<array<string, mixed>>
     */
    public function normalizeRoundTripLegs(Company $company, Branch $branch, mixed $rawLegs): array
    {
        if (! is_array($rawLegs) || count($rawLegs) < 2) {
            throw ValidationException::withMessages([
                'route_legs' => 'Round Trip requires at least 2 sequential legs (outward and return to starting station).',
            ]);
        }

        $normalized = [];
        $loadedCount = 0;
        $totalFreight = '0.00';
        $lastIndex = count($rawLegs) - 1;

        foreach (array_values($rawLegs) as $index => $raw) {
            if (! is_array($raw)) {
                throw ValidationException::withMessages(["route_legs.{$index}" => 'Invalid leg payload.']);
            }

            $fromId = $this->optionalUuid($raw['from_station_id'] ?? null);
            $toId = $this->optionalUuid($raw['to_station_id'] ?? null);
            if ($fromId === null) {
                throw ValidationException::withMessages(["route_legs.{$index}.from_station_id" => 'From station is required.']);
            }
            if ($toId === null) {
                throw ValidationException::withMessages(["route_legs.{$index}.to_station_id" => 'To station is required.']);
            }
            if ($fromId === $toId) {
                throw ValidationException::withMessages([
                    "route_legs.{$index}.to_station_id" => 'Destination station must differ from origin station.',
                ]);
            }

            $this->assertStation($company, $fromId, "route_legs.{$index}.from_station_id");
            $this->assertStation($company, $toId, "route_legs.{$index}.to_station_id");

            if ($index > 0 && $fromId !== $normalized[$index - 1]['to_station_id']) {
                throw ValidationException::withMessages([
                    "route_legs.{$index}.from_station_id" => 'Leg '.($index + 1).' must start at the previous leg’s destination.',
                ]);
            }

            $consignorId = $this->optionalUuid($raw['consignor_party_id'] ?? null);
            $consigneeId = $this->optionalUuid($raw['consignee_party_id'] ?? null);
            if ($consignorId !== null) {
                $this->assertCustomerParty($company, $branch, $consignorId, "route_legs.{$index}.consignor_party_id");
            }
            if ($consigneeId !== null) {
                $this->assertCustomerParty($company, $branch, $consigneeId, "route_legs.{$index}.consignee_party_id");
            }

            $pickupDate = $this->optionalDate($raw['pickup_date'] ?? null, "route_legs.{$index}.pickup_date");
            $distanceKm = $this->optionalNonNegativeDecimal($raw['distance_km'] ?? null, "route_legs.{$index}.distance_km", 1);
            $expectedMileage = $this->optionalPositiveDecimal(
                $raw['expected_mileage_km_per_liter'] ?? null,
                "route_legs.{$index}.expected_mileage_km_per_liter",
                2,
            );

            $isEmpty = filter_var($raw['is_empty_leg'] ?? false, FILTER_VALIDATE_BOOL);
            $isReturn = $index === $lastIndex;

            if ($isEmpty) {
                $normalized[] = [
                    'sequence_no' => $index + 1,
                    'from_station_id' => $fromId,
                    'to_station_id' => $toId,
                    'consignor_party_id' => $consignorId,
                    'consignee_party_id' => $consigneeId,
                    'billing_customer_party_id' => null,
                    'gst_payable_by_selection' => null,
                    'gst_payable_by_party_id' => null,
                    'pickup_date' => $pickupDate,
                    'is_return_leg' => $isReturn,
                    'is_empty_leg' => true,
                    'goods_type_id' => null,
                    'package_type_id' => null,
                    'goods_description' => null,
                    'package_count' => null,
                    'actual_weight' => '0.000',
                    'charged_weight' => '0.000',
                    'freight_rate_type' => FreightRateType::FixedAmount,
                    'rate_semantics' => FreightRateSemantics::WeightMt,
                    'freight_rate' => '0.0000',
                    'freight_amount' => '0.00',
                    'goods_value' => null,
                    'ewaybill_no' => null,
                    'ewaybill_expiry' => null,
                    'distance_km' => $distanceKm,
                    'expected_mileage_km_per_liter' => $expectedMileage,
                ];

                continue;
            }

            $goodsTypeId = $this->optionalUuid($raw['goods_type_id'] ?? null);
            $packageTypeId = $this->optionalUuid($raw['package_type_id'] ?? null);
            if ($goodsTypeId !== null) {
                $this->assertCatalogueItem($company, $goodsTypeId, OwnerCatalogueType::GoodsType, "route_legs.{$index}.goods_type_id");
            }
            if ($packageTypeId !== null) {
                $this->assertCatalogueItem($company, $packageTypeId, OwnerCatalogueType::PackageType, "route_legs.{$index}.package_type_id");
            }

            $rateType = FreightRateType::tryFrom((string) ($raw['freight_rate_type'] ?? ''));
            if ($rateType === null) {
                throw ValidationException::withMessages([
                    "route_legs.{$index}.freight_rate_type" => 'Select a valid freight rate type.',
                ]);
            }

            $semantics = FreightRateSemantics::tryFrom((string) ($raw['rate_semantics'] ?? ''))
                ?? FreightRateSemantics::forNewRows();

            $packageCount = $this->optionalPositiveInteger($raw['package_count'] ?? null, "route_legs.{$index}.package_count");
            if ($rateType === FreightRateType::PerPackageUnit && $packageCount === null) {
                throw ValidationException::withMessages([
                    "route_legs.{$index}.package_count" => 'Enter the No. of Units when Rate Type is Per Unit.',
                ]);
            }

            $actualWeight = $this->requirePositiveDecimal($raw['actual_weight'] ?? null, "route_legs.{$index}.actual_weight", 3);
            $chargedWeight = $this->optionalPositiveDecimal($raw['charged_weight'] ?? null, "route_legs.{$index}.charged_weight", 3)
                ?? $actualWeight;
            $freightRate = $this->requirePositiveDecimal($raw['freight_rate'] ?? null, "route_legs.{$index}.freight_rate", 4);

            try {
                $freightAmount = $this->freight->compute(
                    $rateType,
                    $freightRate,
                    $packageCount,
                    $actualWeight,
                    $chargedWeight,
                    $semantics,
                );
            } catch (LorryReceiptDomainException $e) {
                throw ValidationException::withMessages([
                    "route_legs.{$index}.freight_rate" => $e->getMessage(),
                ]);
            }

            $ewbNo = $this->optionalTrimmedString($raw['ewaybill_no'] ?? null, 64);
            $ewbExpiry = $this->optionalDate($raw['ewaybill_expiry'] ?? null, "route_legs.{$index}.ewaybill_expiry");
            if ($ewbNo !== null && $ewbExpiry === null) {
                throw ValidationException::withMessages([
                    "route_legs.{$index}.ewaybill_expiry" => 'E-Way Bill Valid Until date is required when EWB number is entered.',
                ]);
            }

            // PO-P4-ROUND-TRIP-CUSTOMER: every loaded segment may bill its own Customer.
            $billingCustomerId = $this->optionalUuid($raw['billing_customer_party_id'] ?? null);
            if ($billingCustomerId !== null) {
                $this->lorryReceipts->assertBillingCustomer(
                    $company,
                    $branch,
                    $billingCustomerId,
                    "route_legs.{$index}.billing_customer_party_id",
                );
            }

            $loadedCount++;
            $totalFreight = bcadd($totalFreight, $this->toNumericString($freightAmount, 2), 2);

            $normalized[] = [
                'sequence_no' => $index + 1,
                'from_station_id' => $fromId,
                'to_station_id' => $toId,
                'consignor_party_id' => $consignorId,
                'consignee_party_id' => $consigneeId,
                'billing_customer_party_id' => $billingCustomerId,
                ...$this->gstPayableByPayload($raw),
                'pickup_date' => $pickupDate,
                'is_return_leg' => $isReturn,
                'is_empty_leg' => false,
                'goods_type_id' => $goodsTypeId,
                'package_type_id' => $packageTypeId,
                'goods_description' => $this->optionalTrimmedString($raw['goods_description'] ?? null, 255),
                'package_count' => $packageCount,
                'actual_weight' => $actualWeight,
                'charged_weight' => $chargedWeight,
                'freight_rate_type' => $rateType,
                'rate_semantics' => $semantics,
                'freight_rate' => $freightRate,
                'freight_amount' => $freightAmount,
                'goods_value' => $this->optionalNonNegativeDecimal($raw['goods_value'] ?? null, "route_legs.{$index}.goods_value", 2),
                'ewaybill_no' => $ewbNo,
                'ewaybill_expiry' => $ewbExpiry,
                'distance_km' => $distanceKm,
                'expected_mileage_km_per_liter' => $expectedMileage,
            ];
        }

        $firstFrom = $normalized[0]['from_station_id'];
        $lastTo = $normalized[count($normalized) - 1]['to_station_id'];
        if ($lastTo !== $firstFrom) {
            $lastIndex = count($normalized) - 1;
            throw ValidationException::withMessages([
                "route_legs.{$lastIndex}.to_station_id" => 'Round Trip final leg must return to the starting station.',
            ]);
        }

        if ($loadedCount < 1) {
            throw ValidationException::withMessages([
                'route_legs' => 'At least one Round Trip leg must carry cargo.',
            ]);
        }

        if (bccomp($totalFreight, '0.00', 2) !== 1) {
            throw ValidationException::withMessages([
                'route_legs' => 'Total Round Trip freight must be greater than zero.',
            ]);
        }

        return $normalized;
    }

    /**
     * Primary Round Trip Bilty carries only the first loaded segment; later loaded segments are sibling Bilties
     * (PO-P4-ROUND-TRIP-CUSTOMER). Trip distance still sums every segment.
     *
     * @param  list<array<string, mixed>>  $legs
     * @param  array<string, mixed>  $topPayload
     * @return array<string, mixed>
     */
    public function applyRoundTripToLrPayload(array $legs, array $topPayload): array
    {
        $firstLoaded = $this->firstLoadedLeg($legs);
        if ($firstLoaded === null) {
            throw ValidationException::withMessages([
                'route_legs' => 'At least one Round Trip segment must carry cargo.',
            ]);
        }

        return $this->applySequentialLegToLrPayload($legs, $topPayload, onlyFirstLoaded: false);
    }

    /**
     * One Way sequential stops: every loaded segment becomes a goods row on the single primary Bilty (legacy parity).
     *
     * @param  list<array<string, mixed>>  $legs
     * @param  array<string, mixed>  $topPayload
     * @return array<string, mixed>
     */
    public function applyOneWayToLrPayload(array $legs, array $topPayload): array
    {
        return $this->applySequentialLegToLrPayload($legs, $topPayload, onlyFirstLoaded: false);
    }

    /**
     * Validate One Way sequential route legs (Origin → stops → Destination; must NOT return to Origin).
     *
     * @return list<array<string, mixed>>
     */
    public function normalizeOneWayLegs(Company $company, Branch $branch, mixed $rawLegs): array
    {
        if (! is_array($rawLegs) || $rawLegs === []) {
            throw ValidationException::withMessages([
                'route_legs' => 'One Way requires at least one route segment (Origin to Destination).',
            ]);
        }

        // Reuse Round Trip field normalization, then enforce open (non-circular) route and no per-segment customers.
        $raw = array_values($rawLegs);
        $origin = is_array($raw[0] ?? null) ? ($raw[0]['from_station_id'] ?? null) : null;
        $last = is_array($raw[array_key_last($raw)] ?? null) ? $raw[array_key_last($raw)] : null;
        $dest = is_array($last) ? ($last['to_station_id'] ?? null) : null;
        if ($origin !== null && $dest !== null && (string) $origin === (string) $dest) {
            throw ValidationException::withMessages([
                'route_legs' => 'One Way must not return to Origin. Choose Round Trip for a circular route.',
            ]);
        }

        $closedPayload = $this->forceOpenLoopPayload($raw);
        $normalized = $this->normalizeRoundTripLegs($company, $branch, $closedPayload);
        // Drop the synthetic empty closing leg used only to satisfy Round Trip closed-loop validation.
        if (count($closedPayload) === count($raw) + 1) {
            array_pop($normalized);
        }

        foreach ($normalized as $i => $leg) {
            $normalized[$i]['is_return_leg'] = false;
            $normalized[$i]['sequence_no'] = $i + 1;
        }

        if ($normalized === []) {
            throw ValidationException::withMessages([
                'route_legs' => 'One Way requires at least one route segment (Origin to Destination).',
            ]);
        }

        return $normalized;
    }

    /**
     * @param  list<array<string, mixed>>  $legs
     * @return array<string, mixed>|null
     */
    public function firstLoadedLeg(array $legs): ?array
    {
        foreach ($legs as $leg) {
            if (! $leg['is_empty_leg']) {
                return $leg;
            }
        }

        return null;
    }

    /**
     * Loaded Round Trip segments in sequence order (each becomes its own Bilty).
     *
     * @param  list<array<string, mixed>>  $legs
     * @return list<array<string, mixed>>
     */
    public function loadedRoundTripSegments(array $legs): array
    {
        return array_values(array_filter($legs, fn (array $leg): bool => ! $leg['is_empty_leg']));
    }

    /**
     * @deprecated Prefer loadedRoundTripSegments — kept for call sites expecting the last loaded return only.
     *
     * @param  list<array<string, mixed>>  $legs
     * @return array<string, mixed>|null
     */
    public function loadedReturnLeg(array $legs): ?array
    {
        $loaded = $this->loadedRoundTripSegments($legs);

        return $loaded === [] ? null : $loaded[array_key_last($loaded)];
    }

    /**
     * True when the Trip already has sibling segment Bilties beyond the primary Round Trip Bilty.
     */
    public function returnLegBilty(Trip $trip): ?LorryReceipt
    {
        return LorryReceipt::query()
            ->where('company_id', $trip->company_id)
            ->where('trip_id', $trip->id)
            ->whereNull('deleted_at')
            ->where('trip_sequence_no', '>', 1)
            ->orderBy('trip_sequence_no')
            ->first();
    }

    /**
     * Create/update one Bilty per loaded Round Trip segment on the shared Trip (PO-P4-ROUND-TRIP-CUSTOMER).
     * Empty segments stay on the Trip with no Bilty. Additional charges stay on the lead (first) Bilty only.
     *
     * @param  list<array<string, mixed>>  $legs
     * @param  array<string, mixed>  $topPayload
     * @param  list<LorryReceipt>  $existingLrs  Lead first, then siblings
     * @return list<LorryReceipt>
     */
    public function syncRoundTripWithBilties(
        Trip $trip,
        Company $company,
        Branch $branch,
        User $actor,
        array $legs,
        array $topPayload,
        array $existingLrs = [],
        bool $isNewManualNumber = false,
    ): array {
        $loaded = $this->loadedRoundTripSegments($legs);
        if ($loaded === []) {
            throw ValidationException::withMessages([
                'route_legs' => 'At least one Round Trip segment must carry cargo.',
            ]);
        }

        $manualBase = trim((string) ($topPayload['lr_number'] ?? $topPayload['manual_number'] ?? ''));
        $resulting = [];
        $legLrMap = []; // sequence_no => lr id

        foreach ($loaded as $idx => $leg) {
            $seq = $idx + 1;
            $payload = $this->segmentBiltyPayload($trip, $leg, $topPayload, $seq === 1);

            $existing = $existingLrs[$idx] ?? null;
            if ($existing !== null) {
                $lr = $this->lorryReceipts->update($existing, $actor, $payload);
            } else {
                if ($isNewManualNumber && $manualBase !== '') {
                    $payload['lr_number'] = count($loaded) === 1
                        ? $manualBase
                        : mb_substr($manualBase, 0, 58).'-'.$seq;
                }
                $lr = $this->lorryReceipts->create($company, $branch, $actor, $payload);
            }

            $lr->forceFill([
                'trip_id' => $trip->id,
                'trip_sequence_no' => $seq,
                'trip_pickup_code' => null,
                'trip_drop_code' => null,
                'driver_party_id' => $trip->driver_party_id,
                // Each loaded Round Trip segment is its own sibling Bilty for one customer.
                'billing_scope' => 'whole_lr',
            ])->save();

            $resulting[] = $lr;
            $legLrMap[(int) $leg['sequence_no']] = $lr->id;
        }

        foreach (array_slice($existingLrs, count($loaded)) as $surplus) {
            $this->softDeleteSiblingLr($surplus, 'Round Trip segment removed on Pending edit');
        }

        if ($trip->lorry_receipt_id !== $resulting[0]->id) {
            $trip->forceFill(['lorry_receipt_id' => $resulting[0]->id])->save();
        }

        $this->syncRoundTripLegs($trip, $legs, $legLrMap);

        return $resulting;
    }

    /**
     * Persist One Way sequential legs, all billing on the primary Bilty.
     *
     * @param  list<array<string, mixed>>  $legs
     */
    public function syncOneWayLegs(Trip $trip, array $legs, LorryReceipt $primaryLr): void
    {
        $map = [];
        foreach ($legs as $leg) {
            if (! $leg['is_empty_leg']) {
                $map[(int) $leg['sequence_no']] = $primaryLr->id;
            }
        }
        $primaryCustomerId = filled($primaryLr->billing_customer_party_id)
            ? (string) $primaryLr->billing_customer_party_id
            : null;
        $hasStopWiseCustomer = collect($legs)
            ->where('is_empty_leg', false)
            ->contains(function (array $leg) use ($primaryCustomerId): bool {
                $legCustomerId = filled($leg['billing_customer_party_id'] ?? null)
                    ? (string) $leg['billing_customer_party_id']
                    : null;

                return $legCustomerId !== null && $legCustomerId !== $primaryCustomerId;
            });

        $primaryLr->forceFill([
            'billing_scope' => $hasStopWiseCustomer ? 'leg_wise' : 'whole_lr',
        ])->save();

        $this->syncRoundTripLegs($trip, $legs, $map);
    }

    /**
     * @param  list<array<string, mixed>>  $legs
     * @param  array<string, mixed>  $topPayload
     * @return array<string, mixed>
     */
    private function applySequentialLegToLrPayload(array $legs, array $topPayload, bool $onlyFirstLoaded): array
    {
        $first = $legs[0];
        $goods = [];
        $ewayBills = is_array($topPayload['eway_bills'] ?? null) ? array_values($topPayload['eway_bills']) : [];
        $seenEwb = [];
        foreach ($ewayBills as $bill) {
            if (is_array($bill) && filled($bill['ewb_number'] ?? null)) {
                $seenEwb[trim((string) $bill['ewb_number'])] = true;
            }
        }

        $legDistanceSum = '0.0';
        $hasDistance = false;
        $includedLoaded = 0;

        foreach ($legs as $leg) {
            if ($leg['distance_km'] !== null && is_numeric($leg['distance_km'])) {
                $legDistanceSum = bcadd($legDistanceSum, $this->toNumericString($leg['distance_km'], 1), 1);
                $hasDistance = true;
            }

            if ($leg['is_empty_leg']) {
                continue;
            }

            if ($onlyFirstLoaded && $includedLoaded >= 1) {
                continue;
            }

            $goods[] = $this->roundTripGoodsRow($leg);
            $includedLoaded++;

            if ($leg['ewaybill_no'] !== null && $leg['ewaybill_expiry'] !== null && ! isset($seenEwb[$leg['ewaybill_no']])) {
                $ewayBills[] = $this->roundTripEwayBill($leg);
                $seenEwb[$leg['ewaybill_no']] = true;
            }
        }

        $firstLoaded = $this->firstLoadedLeg($legs) ?? $first;
        $outPayload = $topPayload;
        $finalLeg = $legs[count($legs) - 1];
        $outPayload['from_station_id'] = $first['from_station_id'];
        $outPayload['to_station_id'] = $onlyFirstLoaded
            ? $firstLoaded['to_station_id']
            : ($first['from_station_id'] === $finalLeg['to_station_id']
                ? $firstLoaded['to_station_id']
                : $finalLeg['to_station_id']);
        if (! filled($outPayload['consignor_party_id'] ?? null) && $firstLoaded['consignor_party_id'] !== null) {
            $outPayload['consignor_party_id'] = $firstLoaded['consignor_party_id'];
        }
        if (! filled($outPayload['consignee_party_id'] ?? null) && $firstLoaded['consignee_party_id'] !== null) {
            $outPayload['consignee_party_id'] = $firstLoaded['consignee_party_id'];
        }
        if ($onlyFirstLoaded && filled($firstLoaded['billing_customer_party_id'] ?? null)) {
            $outPayload['billing_customer_party_id'] = $firstLoaded['billing_customer_party_id'];
        }
        $outPayload = [...$outPayload, ...$this->gstPayableByPayload($firstLoaded, $topPayload)];
        $outPayload['goods'] = $goods;
        $outPayload['eway_bills'] = $ewayBills;

        if (! filled($outPayload['expected_distance'] ?? null) && $hasDistance && bccomp($legDistanceSum, '0.0', 1) === 1) {
            $outPayload['expected_distance'] = $legDistanceSum;
        }

        return $outPayload;
    }

    /**
     * @param  array<string, mixed>  $leg
     * @param  array<string, mixed>  $topPayload
     * @return array<string, mixed>
     */
    private function segmentBiltyPayload(Trip $trip, array $leg, array $topPayload, bool $isLead): array
    {
        $ewayBills = $leg['ewaybill_no'] !== null && $leg['ewaybill_expiry'] !== null
            ? [$this->roundTripEwayBill($leg)]
            : [];

        return [
            'workflow_context' => LrWorkflowContext::OwnFleet->value,
            'vehicle_id' => (string) $trip->vehicle_id,
            'driver_party_id' => $trip->driver_party_id,
            'billing_customer_party_id' => $leg['billing_customer_party_id'] ?? ($topPayload['billing_customer_party_id'] ?? null),
            ...$this->gstPayableByPayload($leg, $topPayload),
            'lr_date' => $topPayload['lr_date'] ?? $leg['pickup_date'],
            'from_station_id' => $leg['from_station_id'],
            'to_station_id' => $leg['to_station_id'],
            'consignor_party_id' => $leg['consignor_party_id'],
            'consignee_party_id' => $leg['consignee_party_id'],
            'goods' => [$this->roundTripGoodsRow($leg)],
            'eway_bills' => $ewayBills,
            'additional_charges' => $isLead ? ($topPayload['additional_charges'] ?? []) : [],
            'goods_value' => $leg['goods_value'],
            'external_gr_number' => $isLead ? ($topPayload['external_gr_number'] ?? null) : null,
            'client_invoice_number' => $isLead ? ($topPayload['client_invoice_number'] ?? null) : null,
            'client_reference_number' => $isLead ? ($topPayload['client_reference_number'] ?? null) : null,
            'reference_by' => $isLead ? ($topPayload['reference_by'] ?? null) : null,
            'reference_by_party_id' => $isLead ? ($topPayload['reference_by_party_id'] ?? null) : null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rawLegs
     * @return list<array<string, mixed>>
     */
    private function forceOpenLoopPayload(array $rawLegs): array
    {
        // normalizeRoundTripLegs requires a closed loop; temporarily mirror last destination away from origin
        // by appending a dummy? No — call shared field normalizer instead. Simpler: duplicate normalize body
        // is heavy. Trick: if already open, temporarily set last to = first from for validation then revert —
        // too risky. Instead inline by calling a shared private. For now: if open, append synthetic return empty
        // for normalize then drop it.
        $legs = $rawLegs;
        $first = is_array($legs[0] ?? null) ? $legs[0] : null;
        $lastIndex = count($legs) - 1;
        $last = $lastIndex >= 0 && is_array($legs[$lastIndex] ?? null) ? $legs[$lastIndex] : null;
        if ($first === null || $last === null) {
            return $legs;
        }
        $origin = $first['from_station_id'] ?? null;
        $dest = $last['to_station_id'] ?? null;
        if ($origin === null || $dest === null || (string) $origin === (string) $dest) {
            return $legs;
        }

        $legs[] = [
            'from_station_id' => $dest,
            'to_station_id' => $origin,
            'is_empty_leg' => true,
            'is_return_leg' => true,
        ];

        return $legs;
    }

    /**
     * @param  array<string, mixed>  $leg
     * @return array<string, mixed>
     */
    private function roundTripGoodsRow(array $leg): array
    {
        $desc = OwnFleetBiltyGoodsDescription::sanitize(
            filled($leg['goods_description'] ?? null) ? (string) $leg['goods_description'] : null,
        );

        return [
            'goods_type_id' => $leg['goods_type_id'],
            'package_type_id' => $leg['package_type_id'],
            'goods_description' => $desc,
            'package_count' => $leg['package_count'],
            'actual_weight' => $leg['actual_weight'],
            'charged_weight' => $leg['charged_weight'],
            'freight_rate_type' => $leg['freight_rate_type']->value,
            'rate_semantics' => $leg['rate_semantics']->value,
            'freight_rate' => $leg['freight_rate'],
            'goods_value' => $leg['goods_value'],
        ];
    }

    /**
     * @param  array<string, mixed>  $leg
     * @return array{ewb_number: string, ewb_date: mixed, valid_until: mixed}
     */
    private function roundTripEwayBill(array $leg): array
    {
        return [
            'ewb_number' => $leg['ewaybill_no'],
            'ewb_date' => $leg['pickup_date'],
            'valid_until' => $leg['ewaybill_expiry'],
        ];
    }

    /**
     * Replace Round Trip / One Way route legs, linking loaded segments to the Bilty that bills them.
     *
     * @param  list<array<string, mixed>>  $legs
     * @param  array<int, string>  $legLrMap  sequence_no => lorry_receipt_id
     */
    private function syncRoundTripLegs(Trip $trip, array $legs, array $legLrMap): void
    {
        TripRouteLeg::query()
            ->where('trip_id', $trip->id)
            ->whereNull('deleted_at')
            ->each(fn (TripRouteLeg $leg) => $leg->delete());

        foreach ($legs as $leg) {
            TripRouteLeg::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $trip->company_id,
                'trip_id' => $trip->id,
                'lorry_receipt_id' => $legLrMap[(int) $leg['sequence_no']] ?? null,
                'sequence_no' => $leg['sequence_no'],
                'from_station_id' => $leg['from_station_id'],
                'to_station_id' => $leg['to_station_id'],
                'consignor_party_id' => $leg['consignor_party_id'],
                'consignee_party_id' => $leg['consignee_party_id'],
                'billing_customer_party_id' => $leg['billing_customer_party_id'] ?? null,
                'pickup_date' => $leg['pickup_date'],
                'is_return_leg' => $leg['is_return_leg'],
                'is_empty_leg' => $leg['is_empty_leg'],
                'goods_type_id' => $leg['goods_type_id'],
                'package_type_id' => $leg['package_type_id'],
                'goods_description' => $leg['goods_description'],
                'package_count' => $leg['package_count'],
                'actual_weight' => $leg['actual_weight'],
                'charged_weight' => $leg['charged_weight'],
                'freight_rate_type' => $leg['freight_rate_type'],
                'rate_semantics' => $leg['rate_semantics'],
                'freight_rate' => $leg['freight_rate'],
                'freight_amount' => $leg['freight_amount'],
                'goods_value' => $leg['goods_value'],
                'ewaybill_no' => $leg['ewaybill_no'],
                'ewaybill_expiry' => $leg['ewaybill_expiry'],
                'distance_km' => $leg['distance_km'],
                'expected_mileage_km_per_liter' => $leg['expected_mileage_km_per_liter'],
            ]);
        }
    }

    /**
     * Validate and normalize full Multi-Point builder payload (pickups, drops, P→D allocations).
     *
     * @param  array<string, mixed>  $topPayload
     * @return array{
     *     pickups: list<array<string, mixed>>,
     *     drops: list<array<string, mixed>>,
     *     allocations: list<array<string, mixed>>
     * }
     */
    public function normalizeMultiPointBuilder(
        Company $company,
        Branch $branch,
        mixed $rawPickups,
        mixed $rawDrops,
        array $topPayload,
    ): array {
        if (! is_array($rawPickups) || $rawPickups === []) {
            throw ValidationException::withMessages([
                'multi_point_pickups' => 'At least one Pickup point is required for a Multi-Point Trip.',
            ]);
        }

        if (! is_array($rawDrops) || $rawDrops === []) {
            throw ValidationException::withMessages([
                'multi_point_drops' => 'At least one Delivery point is required for a Multi-Point Trip.',
            ]);
        }

        $pickups = [];
        $allocatedByPickup = [];
        $pickupIndexByCode = [];
        $previousDate = null;

        foreach (array_values($rawPickups) as $pIdx => $rawPickup) {
            if (! is_array($rawPickup)) {
                throw ValidationException::withMessages(["multi_point_pickups.{$pIdx}" => 'Invalid pickup row.']);
            }

            $code = $this->optionalTrimmedString($rawPickup['pickup_code'] ?? null, 16)
                ?? ('P'.str_pad((string) ($pIdx + 1), 3, '0', STR_PAD_LEFT));
            $stationId = $this->optionalUuid($rawPickup['station_id'] ?? null);
            if ($stationId === null) {
                throw ValidationException::withMessages(["multi_point_pickups.{$pIdx}.station_id" => 'Pickup station is required.']);
            }
            $this->assertStation($company, $stationId, "multi_point_pickups.{$pIdx}.station_id");

            $consignorId = $this->optionalUuid($rawPickup['consignor_party_id'] ?? null);
            if ($consignorId !== null) {
                $this->assertCustomerParty($company, $branch, $consignorId, "multi_point_pickups.{$pIdx}.consignor_party_id");
            }

            $goodsTypeId = $this->optionalUuid($rawPickup['goods_type_id'] ?? null);
            if ($goodsTypeId !== null) {
                $this->assertCatalogueItem($company, $goodsTypeId, OwnerCatalogueType::GoodsType, "multi_point_pickups.{$pIdx}.goods_type_id");
            }

            $weight = $this->requirePositiveDecimal($rawPickup['weight'] ?? null, "multi_point_pickups.{$pIdx}.weight", 3);
            $pickupDate = $this->requireDate($rawPickup['pickup_date'] ?? null, "multi_point_pickups.{$pIdx}.pickup_date");

            if ($previousDate !== null && $pickupDate < $previousDate) {
                throw ValidationException::withMessages([
                    "multi_point_pickups.{$pIdx}.pickup_date" => "Pickup date cannot be earlier than the previous pickup date ({$previousDate}).",
                ]);
            }
            $previousDate = $pickupDate;

            $pickups[] = [
                'index' => $pIdx,
                'position' => $pIdx + 1,
                'pickup_code' => $code,
                'station_id' => $stationId,
                'consignor_party_id' => $consignorId,
                'goods_type_id' => $goodsTypeId,
                'goods_description' => $this->optionalTrimmedString($rawPickup['goods_description'] ?? null, 500),
                'weight' => $weight,
                'pickup_date' => $pickupDate,
            ];
            $allocatedByPickup[$pIdx] = '0.000';
            $pickupIndexByCode[$code] = $pIdx;
        }

        $drops = [];
        $allocations = [];
        $totalFreight = '0.00';
        $sequence = 0;

        foreach (array_values($rawDrops) as $dIdx => $rawDrop) {
            if (! is_array($rawDrop)) {
                throw ValidationException::withMessages(["multi_point_drops.{$dIdx}" => 'Invalid delivery row.']);
            }

            $dropCode = $this->optionalTrimmedString($rawDrop['drop_code'] ?? null, 16)
                ?? ('D'.str_pad((string) ($dIdx + 1), 3, '0', STR_PAD_LEFT));
            $stationId = $this->optionalUuid($rawDrop['station_id'] ?? null);
            if ($stationId === null) {
                throw ValidationException::withMessages(["multi_point_drops.{$dIdx}.station_id" => 'Delivery station is required.']);
            }
            $this->assertStation($company, $stationId, "multi_point_drops.{$dIdx}.station_id");

            $consigneeId = $this->optionalUuid($rawDrop['consignee_party_id'] ?? null);
            if ($consigneeId !== null) {
                $this->assertCustomerParty($company, $branch, $consigneeId, "multi_point_drops.{$dIdx}.consignee_party_id");
            }

            $rawAllocs = $rawDrop['allocations'] ?? null;
            if (! is_array($rawAllocs) || $rawAllocs === []) {
                throw ValidationException::withMessages([
                    "multi_point_drops.{$dIdx}.allocations" => "Delivery {$dropCode} must allocate cargo from at least one Pickup.",
                ]);
            }

            $drops[] = [
                'index' => $dIdx,
                'position' => $dIdx + 1,
                'drop_code' => $dropCode,
                'station_id' => $stationId,
                'consignee_party_id' => $consigneeId,
            ];

            $seenPickupsInDrop = [];

            foreach (array_values($rawAllocs) as $aIdx => $rawAlloc) {
                if (! is_array($rawAlloc)) {
                    throw ValidationException::withMessages([
                        "multi_point_drops.{$dIdx}.allocations.{$aIdx}" => 'Invalid allocation row.',
                    ]);
                }

                $targetPickupIndex = null;
                if (isset($rawAlloc['pickup_index']) && is_numeric($rawAlloc['pickup_index'])) {
                    $cand = (int) $rawAlloc['pickup_index'];
                    if (isset($pickups[$cand])) {
                        $targetPickupIndex = $cand;
                    }
                }
                if ($targetPickupIndex === null && filled($rawAlloc['pickup_code'] ?? null)) {
                    $codeKey = trim((string) $rawAlloc['pickup_code']);
                    if (isset($pickupIndexByCode[$codeKey])) {
                        $targetPickupIndex = $pickupIndexByCode[$codeKey];
                    }
                }

                if ($targetPickupIndex === null) {
                    throw ValidationException::withMessages([
                        "multi_point_drops.{$dIdx}.allocations.{$aIdx}.pickup_index" => 'Select a valid Pickup point for this allocation.',
                    ]);
                }

                if (isset($seenPickupsInDrop[$targetPickupIndex])) {
                    $dupCode = $pickups[$targetPickupIndex]['pickup_code'];
                    throw ValidationException::withMessages([
                        "multi_point_drops.{$dIdx}.allocations.{$aIdx}.pickup_index" => "Pickup {$dupCode} is already allocated to Delivery {$dropCode}.",
                    ]);
                }
                $seenPickupsInDrop[$targetPickupIndex] = true;

                $pickup = $pickups[$targetPickupIndex];

                $rateType = FreightRateType::tryFrom((string) ($rawAlloc['freight_rate_type'] ?? ''));
                if ($rateType === null) {
                    throw ValidationException::withMessages([
                        "multi_point_drops.{$dIdx}.allocations.{$aIdx}.freight_rate_type" => 'Select a valid freight rate type.',
                    ]);
                }
                $semantics = FreightRateSemantics::tryFrom((string) ($rawAlloc['rate_semantics'] ?? ''))
                    ?? FreightRateSemantics::forNewRows();

                $goodsTypeId = $this->optionalUuid($rawAlloc['goods_type_id'] ?? null) ?? $pickup['goods_type_id'];
                $packageTypeId = $this->optionalUuid($rawAlloc['package_type_id'] ?? null);
                if ($goodsTypeId !== null) {
                    $this->assertCatalogueItem($company, $goodsTypeId, OwnerCatalogueType::GoodsType, "multi_point_drops.{$dIdx}.allocations.{$aIdx}.goods_type_id");
                }
                if ($packageTypeId !== null) {
                    $this->assertCatalogueItem($company, $packageTypeId, OwnerCatalogueType::PackageType, "multi_point_drops.{$dIdx}.allocations.{$aIdx}.package_type_id");
                }

                $packageCount = $this->optionalPositiveInteger(
                    $rawAlloc['package_count'] ?? null,
                    "multi_point_drops.{$dIdx}.allocations.{$aIdx}.package_count",
                );
                if ($rateType === FreightRateType::PerPackageUnit && $packageCount === null) {
                    throw ValidationException::withMessages([
                        "multi_point_drops.{$dIdx}.allocations.{$aIdx}.package_count" => 'Enter the No. of Units when Rate Type is Per Unit.',
                    ]);
                }

                $actualWeight = $this->requirePositiveDecimal(
                    $rawAlloc['actual_weight'] ?? $rawAlloc['allocation_weight'] ?? null,
                    "multi_point_drops.{$dIdx}.allocations.{$aIdx}.actual_weight",
                    3,
                );
                $chargedWeight = $this->optionalPositiveDecimal(
                    $rawAlloc['charged_weight'] ?? null,
                    "multi_point_drops.{$dIdx}.allocations.{$aIdx}.charged_weight",
                    3,
                ) ?? $actualWeight;

                $rate = $this->requirePositiveDecimal(
                    $rawAlloc['freight_rate'] ?? $rawAlloc['rate'] ?? null,
                    "multi_point_drops.{$dIdx}.allocations.{$aIdx}.freight_rate",
                    4,
                );

                try {
                    $freightAmount = $this->freight->compute(
                        $rateType,
                        $rate,
                        $packageCount,
                        $actualWeight,
                        $chargedWeight,
                        $semantics,
                    );
                } catch (LorryReceiptDomainException $e) {
                    throw ValidationException::withMessages([
                        "multi_point_drops.{$dIdx}.allocations.{$aIdx}.freight_rate" => $e->getMessage(),
                    ]);
                }

                $ewbNumber = $this->optionalTrimmedString($rawAlloc['ewb_number'] ?? null, 64);
                $ewbExpiry = $this->optionalDate($rawAlloc['ewb_expiry'] ?? null, "multi_point_drops.{$dIdx}.allocations.{$aIdx}.ewb_expiry");
                if ($ewbNumber !== null && $ewbExpiry === null) {
                    throw ValidationException::withMessages([
                        "multi_point_drops.{$dIdx}.allocations.{$aIdx}.ewb_expiry" => 'E-Way Bill Valid Until date is required when EWB number is entered.',
                    ]);
                }

                $allocatedByPickup[$targetPickupIndex] = bcadd($allocatedByPickup[$targetPickupIndex], $actualWeight, 3);
                $totalFreight = bcadd($totalFreight, $this->toNumericString($freightAmount, 2), 2);
                $sequence++;

                $description = $this->optionalTrimmedString($rawAlloc['goods_description'] ?? null, 255)
                    ?? ($pickup['goods_description'] !== null ? mb_substr($pickup['goods_description'], 0, 255) : null);

                $allocations[] = [
                    'sequence_no' => $sequence,
                    'pickup_index' => $targetPickupIndex,
                    'drop_index' => $dIdx,
                    'pickup_code' => $pickup['pickup_code'],
                    'drop_code' => $dropCode,
                    'from_station_id' => $pickup['station_id'],
                    'to_station_id' => $stationId,
                    'consignor_party_id' => $pickup['consignor_party_id'],
                    'consignee_party_id' => $consigneeId,
                    'pickup_date' => $pickup['pickup_date'],
                    'goods_type_id' => $goodsTypeId,
                    'package_type_id' => $packageTypeId,
                    'goods_description' => $description,
                    'package_count' => $packageCount,
                    'actual_weight' => $actualWeight,
                    'charged_weight' => $chargedWeight,
                    'freight_rate_type' => $rateType,
                    'rate_semantics' => $semantics,
                    'rate' => $rate,
                    'freight' => $freightAmount,
                    'distance' => $this->optionalNonNegativeDecimal(
                        $rawAlloc['distance'] ?? null,
                        "multi_point_drops.{$dIdx}.allocations.{$aIdx}.distance",
                        1,
                    ),
                    'ewb_number' => $ewbNumber,
                    'ewb_expiry' => $ewbExpiry,
                    'goods_value' => $this->optionalNonNegativeDecimal(
                        $rawAlloc['goods_value'] ?? null,
                        "multi_point_drops.{$dIdx}.allocations.{$aIdx}.goods_value",
                        2,
                    ),
                    ...$this->gstPayableByPayload($rawAlloc, $topPayload),
                    'lr_date' => $this->optionalDate($topPayload['lr_date'] ?? null, 'lr_date')
                        ?? $pickup['pickup_date'],
                ];
            }
        }

        foreach ($pickups as $pIdx => $pickup) {
            $allocated = $allocatedByPickup[$pIdx] ?? '0.000';
            $diff = bcsub((string) $pickup['weight'], $allocated, 3);
            if (bccomp($diff, '0.000', 3) !== 0) {
                $pickupMt = OperationalWeight::kgToMt((string) $pickup['weight']);
                $allocMt = OperationalWeight::kgToMt($allocated);
                $label = $pickup['pickup_code'];
                $msg = bccomp($diff, '0.000', 3) === 1
                    ? "Pickup {$label} has unallocated weight ({$allocMt} MT of {$pickupMt} MT allocated). Total pickup weight must equal total delivery weight."
                    : "Pickup {$label} is over-allocated ({$allocMt} MT exceeds {$pickupMt} MT).";

                throw ValidationException::withMessages([
                    "multi_point_pickups.{$pIdx}.weight" => $msg,
                    'multi_point_drops' => $msg,
                ]);
            }
        }

        if (bccomp($totalFreight, '0.00', 2) !== 1) {
            throw ValidationException::withMessages([
                'multi_point_drops' => 'Total Multi-Point freight across allocations must be greater than zero.',
            ]);
        }

        return [
            'pickups' => $pickups,
            'drops' => $drops,
            'allocations' => $allocations,
        ];
    }

    /**
     * Persist Multi-Point pickups, drops, allocations, and generate 1 LorryReceipt per P→D allocation
     * connected to the same internal Trip inside the caller's DB transaction.
     *
     * @param  array{pickups: list<array<string, mixed>>, drops: list<array<string, mixed>>, allocations: list<array<string, mixed>>}  $builder
     * @param  array<string, mixed>  $basePayload
     * @param  list<LorryReceipt>  $existingLrs
     * @return list<LorryReceipt>
     */
    public function syncMultiPointWithBilties(
        Trip $trip,
        Company $company,
        Branch $branch,
        User $actor,
        array $builder,
        array $basePayload,
        array $existingLrs,
        bool $isNewManualNumber = false,
    ): array {
        $this->clearTripMovements($trip);

        /** @var list<TripPickup> $pickupModels */
        $pickupModels = [];
        foreach ($builder['pickups'] as $p) {
            $pickupModels[] = TripPickup::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $trip->company_id,
                'trip_id' => $trip->id,
                'position' => $p['position'],
                'pickup_code' => $p['pickup_code'],
                'station_id' => $p['station_id'],
                'consignor_party_id' => $p['consignor_party_id'],
                'goods_type_id' => $p['goods_type_id'],
                'goods_description' => $p['goods_description'],
                'weight' => $p['weight'],
                'pickup_date' => $p['pickup_date'],
            ]);
        }

        /** @var list<TripDrop> $dropModels */
        $dropModels = [];
        foreach ($builder['drops'] as $d) {
            $dropModels[] = TripDrop::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $trip->company_id,
                'trip_id' => $trip->id,
                'position' => $d['position'],
                'drop_code' => $d['drop_code'],
                'station_id' => $d['station_id'],
                'consignee_party_id' => $d['consignee_party_id'],
            ]);
        }

        $totalCount = count($builder['allocations']);
        $firstAlloc = $builder['allocations'][0];
        $lastAlloc = $builder['allocations'][$totalCount - 1];

        // Multi-Point trips must have a single billing customer at the bilty level.
        $lrBillingCustomerId = filled($basePayload['billing_customer_party_id'] ?? null)
            ? trim((string) $basePayload['billing_customer_party_id'])
            : ($firstAlloc['billing_customer_party_id'] ?? null);

        $goodsRows = [];
        $ewayBills = [];
        $totalGoodsValue = 0.0;

        foreach ($builder['allocations'] as $alloc) {
            $allocBillingCustomerId = $alloc['billing_customer_party_id'] ?? null;
            if (
                $allocBillingCustomerId !== null
                && $lrBillingCustomerId !== null
                && $allocBillingCustomerId !== $lrBillingCustomerId
            ) {
                throw ValidationException::withMessages([
                    'billing_customer_party_id' => 'Multi-Point trips support only a single billing customer.',
                ]);
            }

            $goodsRows[] = [
                'goods_type_id' => $alloc['goods_type_id'],
                'package_type_id' => $alloc['package_type_id'],
                'goods_description' => $alloc['goods_description'],
                'package_count' => $alloc['package_count'],
                'actual_weight' => $alloc['actual_weight'],
                'charged_weight' => $alloc['charged_weight'],
                'freight_rate_type' => $alloc['freight_rate_type']->value,
                'rate_semantics' => $alloc['rate_semantics']->value,
                'freight_rate' => $alloc['rate'],
                'goods_value' => $alloc['goods_value'],
            ];

            if ($alloc['ewb_number'] !== null && $alloc['ewb_expiry'] !== null) {
                $ewayBills[] = [
                    'ewb_number' => $alloc['ewb_number'],
                    'ewb_date' => $alloc['pickup_date'],
                    'valid_until' => $alloc['ewb_expiry'],
                ];
            }

            if ($alloc['goods_value'] !== null) {
                $totalGoodsValue += (float) $alloc['goods_value'];
            }
        }

        $lrPayload = [
            ...$basePayload,
            'workflow_context' => LrWorkflowContext::OwnFleet->value,
            'vehicle_id' => (string) $trip->vehicle_id,
            'driver_party_id' => $trip->driver_party_id,
            'billing_customer_party_id' => $lrBillingCustomerId,
            ...$this->gstPayableByPayload($firstAlloc, $basePayload),
            'lr_date' => $basePayload['lr_date'] ?? $firstAlloc['lr_date'],
            'from_station_id' => $firstAlloc['from_station_id'],
            'to_station_id' => $lastAlloc['to_station_id'],
            'consignor_party_id' => $firstAlloc['consignor_party_id'],
            'consignee_party_id' => $lastAlloc['consignee_party_id'],
            'goods' => $goodsRows,
            'eway_bills' => $ewayBills !== [] ? $ewayBills : ($basePayload['eway_bills'] ?? []),
            'additional_charges' => $basePayload['additional_charges'] ?? [],
            'goods_value' => $totalGoodsValue > 0 ? number_format($totalGoodsValue, 2, '.', '') : ($basePayload['goods_value'] ?? null),
        ];

        $existingPrimary = $existingLrs[0] ?? null;
        if ($existingPrimary !== null) {
            $primaryLr = $this->lorryReceipts->update($existingPrimary, $actor, $lrPayload);
        } else {
            $primaryLr = $this->lorryReceipts->create($company, $branch, $actor, $lrPayload);
        }

        $primaryLr->forceFill([
            'trip_id' => $trip->id,
            'trip_sequence_no' => 1,
            'trip_pickup_code' => $firstAlloc['pickup_code'],
            'trip_drop_code' => $lastAlloc['drop_code'],
            'driver_party_id' => $trip->driver_party_id,
        ])->save();

        foreach ($builder['allocations'] as $idx => $alloc) {
            $seq = $idx + 1;
            $pickupModel = $pickupModels[$alloc['pickup_index']];
            $dropModel = $dropModels[$alloc['drop_index']];

            TripDropPickupAllocation::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $trip->company_id,
                'trip_id' => $trip->id,
                'trip_drop_id' => $dropModel->id,
                'trip_pickup_id' => $pickupModel->id,
                'lorry_receipt_id' => $primaryLr->id,
                'billing_customer_party_id' => $lrBillingCustomerId,
                'pickup_code' => $alloc['pickup_code'],
                'drop_code' => $alloc['drop_code'],
                'drop_sequence_no' => $seq,
                'goods_type_id' => $alloc['goods_type_id'],
                'package_type_id' => $alloc['package_type_id'],
                'goods_description' => $alloc['goods_description'],
                'allocation_weight' => $alloc['actual_weight'],
                'actual_weight' => $alloc['actual_weight'],
                'charged_weight' => $alloc['charged_weight'],
                'freight_rate_type' => $alloc['freight_rate_type']->value,
                'rate_semantics' => $alloc['rate_semantics']->value,
                'rate' => $alloc['rate'],
                'freight' => $alloc['freight'],
                'distance' => $alloc['distance'],
                'package_count' => $alloc['package_count'],
                'ewb_number' => $alloc['ewb_number'],
                'ewb_expiry' => $alloc['ewb_expiry'],
                'goods_value' => $alloc['goods_value'],
                'lock_version' => 0,
            ]);
        }

        if ($trip->lorry_receipt_id !== $primaryLr->id) {
            $trip->forceFill(['lorry_receipt_id' => $primaryLr->id])->save();
        }

        // Remove any surplus legacy sibling LRs when editing a historical Multi-Point Trip.
        for ($i = 1; $i < count($existingLrs); $i++) {
            $this->softDeleteSiblingLr($existingLrs[$i], 'Consolidated into single-bilty Multi-Point Trip');
        }

        return [$primaryLr->fresh(['goodsRows', 'ewayBills', 'additionalCharges']) ?? $primaryLr];
    }

    public function clearTripMovements(Trip $trip): void
    {
        TripDropPickupAllocation::query()
            ->where('trip_id', $trip->id)
            ->whereNull('deleted_at')
            ->each(fn (TripDropPickupAllocation $row) => $row->delete());

        TripDrop::query()
            ->where('trip_id', $trip->id)
            ->whereNull('deleted_at')
            ->each(fn (TripDrop $row) => $row->delete());

        TripPickup::query()
            ->where('trip_id', $trip->id)
            ->whereNull('deleted_at')
            ->each(fn (TripPickup $row) => $row->delete());

        TripRouteLeg::query()
            ->where('trip_id', $trip->id)
            ->whereNull('deleted_at')
            ->each(fn (TripRouteLeg $row) => $row->delete());
    }

    public function softDeleteSiblingLr(LorryReceipt $receipt, string $remark): void
    {
        $before = [
            'id' => $receipt->id,
            'lr_number' => $receipt->lr_number,
            'status' => $receipt->status->value,
        ];

        $receipt->goodsRows()->each(fn (LrGoodsRow $row) => $row->delete());
        $receipt->ewayBills()->each(fn (LrEwayBill $row) => $row->delete());
        $receipt->additionalCharges()->each(fn (LrAdditionalCharge $row) => $row->delete());
        $receipt->forceFill(['trip_id' => null])->save();
        $receipt->delete();

        app(DocumentNumberAllocator::class)->releaseForAllocatedDocument(
            LorryReceipt::class,
            $receipt->id,
        );

        $this->audit->write(
            AuditAction::Deleted,
            LorryReceipt::class,
            $receipt->id,
            remark: $remark,
            before: $before,
            after: null,
        );
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  array<string, mixed>  $fallback
     * @return array{gst_payable_by_selection: mixed, gst_payable_by_party_id: mixed}
     */
    private function gstPayableByPayload(array $source, array $fallback = []): array
    {
        return [
            'gst_payable_by_selection' => $source['gst_payable_by_selection'] ?? ($fallback['gst_payable_by_selection'] ?? null),
            'gst_payable_by_party_id' => $source['gst_payable_by_party_id'] ?? ($fallback['gst_payable_by_party_id'] ?? null),
        ];
    }

    private function assertStation(Company $company, string $stationId, string $field): void
    {
        $exists = Station::query()
            ->whereKey($stationId)
            ->where('owner_user_id', $company->owner_user_id)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->exists();

        if (! $exists) {
            throw ValidationException::withMessages([$field => 'Station is invalid or inactive.']);
        }
    }

    private function assertCustomerParty(Company $company, Branch $branch, string $partyId, string $field): void
    {
        $party = Party::query()
            ->visibleInBranch($company->id, $branch->id)
            ->whereKey($partyId)
            ->whereNull('deleted_at')
            ->first();

        if ($party === null) {
            throw ValidationException::withMessages([$field => 'Selected party is invalid for this branch.']);
        }

        $hasRole = PartyRole::query()
            ->where('company_id', $company->id)
            ->where('party_id', $party->id)
            ->where('role', PartyRoleType::Customer->value)
            ->whereNull('deleted_at')
            ->whereNull('deactivated_at')
            ->exists();

        if (! $hasRole) {
            throw ValidationException::withMessages([$field => 'Party must have an active Customer role.']);
        }
    }

    private function assertCatalogueItem(
        Company $company,
        string $itemId,
        OwnerCatalogueType $type,
        string $field,
    ): void {
        $exists = OwnerCatalogueItem::query()
            ->whereKey($itemId)
            ->where('owner_user_id', $company->owner_user_id)
            ->where('catalogue_type', $type->value)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->exists();

        if (! $exists) {
            throw ValidationException::withMessages([$field => 'Selected catalogue item is invalid.']);
        }
    }

    private function optionalUuid(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function optionalTrimmedString(mixed $value, int $maxLength): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : mb_substr($trimmed, 0, $maxLength);
    }

    private function optionalDate(mixed $value, string $field): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse(trim((string) $value))->toDateString();
        } catch (\Throwable) {
            throw ValidationException::withMessages([$field => 'Date format is invalid.']);
        }
    }

    private function requireDate(mixed $value, string $field): string
    {
        $parsed = $this->optionalDate($value, $field);
        if ($parsed === null) {
            throw ValidationException::withMessages([$field => 'Date is required.']);
        }

        return $parsed;
    }

    /**
     * @return numeric-string|null
     */
    private function optionalPositiveInteger(mixed $value, string $field): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        $trimmed = trim((string) $value);
        if (preg_match('/^\d+$/', $trimmed) === 1) {
            $normalized = $trimmed;
        } elseif (preg_match('/^\d+\.0+$/', $trimmed) === 1) {
            $normalized = (string) (int) $trimmed;
        } else {
            throw ValidationException::withMessages([$field => 'Number of Units must be a positive whole number.']);
        }

        if ((int) $normalized < 1) {
            throw ValidationException::withMessages([$field => 'Number of Units must be a positive whole number.']);
        }

        return number_format((int) $normalized, 0, '.', '');
    }

    /**
     * @return numeric-string
     */
    private function requirePositiveDecimal(mixed $value, string $field, int $scale): string
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            throw ValidationException::withMessages([$field => 'A valid positive number is required.']);
        }

        $formatted = number_format((float) $value, $scale, '.', '');
        if (bccomp($formatted, bcadd('0', '0', $scale), $scale) !== 1) {
            throw ValidationException::withMessages([$field => 'Value must be greater than zero.']);
        }

        return $formatted;
    }

    /**
     * @return numeric-string|null
     */
    private function optionalPositiveDecimal(mixed $value, string $field, int $scale): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        return $this->requirePositiveDecimal($value, $field, $scale);
    }

    /**
     * @return numeric-string|null
     */
    private function optionalNonNegativeDecimal(mixed $value, string $field, int $scale): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        if (! is_numeric($value) || (float) $value < 0) {
            throw ValidationException::withMessages([$field => 'Value must be zero or positive.']);
        }

        return number_format((float) $value, $scale, '.', '');
    }

    /**
     * @return numeric-string
     */
    private function toNumericString(mixed $value, int $scale): string
    {
        return number_format(is_numeric($value) ? (float) $value : 0.0, $scale, '.', '');
    }
}
