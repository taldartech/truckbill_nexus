import {
    computeFreightPreview,
    syncGoodsRow,
    type BiltyGoodsFieldSource,
    type BiltyGoodsRow,
} from '@/lib/bilty-goods';
import { formatDisplayDate } from '@/lib/dates';
import { licenceExpiryStatus } from '@/lib/driver-licence';
import { DEFAULT_FREIGHT_RATE_TYPE } from '@/lib/freight-rate-type-options';
import {
    formatFixed,
    kgToMt,
    normalizeEditableDecimal,
    parseNumeric,
} from '@/lib/operational-weight';

export type TripType = 'one_way' | 'round_trip' | 'multi_point';

export const TRIP_TYPE_LABEL: Record<TripType, string> = {
    one_way: 'One Way',
    round_trip: 'Round Trip',
    multi_point: 'Multi-Point',
};

export const TRIP_TYPE_OPTIONS: Array<{
    value: TripType;
    label: string;
    subtitle: string;
}> = [
    {
        value: 'one_way',
        label: 'One Way',
        subtitle: 'Origin → optional stops → Destination · 1 Bilty',
    },
    {
        value: 'round_trip',
        label: 'Round Trip',
        subtitle: 'Origin → stops → Origin · 1 Bilty per loaded segment',
    },
    {
        value: 'multi_point',
        label: 'Multi-Point',
        subtitle: 'Multiple pickups & deliveries · 1 Bilty per allocation',
    },
];

export const LEGACY_PLANNING_LIMITS = {
    maxDieselLiters: 10000,
    maxDieselRate: 1000,
    maxMileage: 50,
} as const;

export type BankCashAccountOption = {
    id: string;
    name: string;
    account_type: string;
};

export type OwnFleetTripPlanningState = {
    trip_type: TripType;
    start_at: string;
    expected_end_at: string;
    planned_starting_odometer: string;
    ending_odometer: string;
    expected_distance: string;
    planned_diesel_liters: string;
    diesel_rate_per_liter: string;
    diesel_budget: string;
    planned_mileage_km_per_liter: string;
    planned_diesel_manually_set: boolean;
    diesel_budget_manually_set: boolean;
    planned_driver_advance: string;
    driver_advance_payment_mode: 'cash' | 'bank';
    driver_advance_bank_cash_account_id: string;
    planning_notes: string;
};

export type RoundTripLegDraft = BiltyGoodsRow & {
    _key: string;
    from_station_id: string;
    to_station_id: string;
    consignor_party_id: string;
    consignee_party_id: string;
    /** Loaded Round Trip segment override; '' follows Receipt Details Billing Customer. */
    billing_customer_party_id: string;
    billing_customer_name: string;
    gst_payable_by_selection: string;
    gst_payable_by_party_id: string;
    gst_payable_by_party_name: string;
    pickup_date: string;
    is_return_leg: boolean;
    is_empty_leg: boolean;
    ewaybill_no: string;
    ewaybill_expiry: string;
    distance_km: string;
    expected_mileage_km_per_liter: string;
    charged_weight_touched: boolean;
};

export type MultiPointPickupDraft = {
    _key: string;
    pickup_code: string;
    station_id: string;
    consignor_party_id: string;
    goods_type_id: string;
    goods_description: string;
    weight: string;
    pickup_date: string;
};

export type MultiPointAllocationDraft = BiltyGoodsRow & {
    _key: string;
    lorry_receipt_id?: string | null;
    lr_number?: string | null;
    pickup_key: string;
    distance: string;
    ewb_number: string;
    ewb_expiry: string;
    gst_payable_by_selection: string;
    gst_payable_by_party_id: string;
    gst_payable_by_party_name: string;
    charged_weight_touched: boolean;
};

export type MultiPointDropDraft = {
    _key: string;
    drop_code: string;
    station_id: string;
    consignee_party_id: string;
    allocations: MultiPointAllocationDraft[];
};

let draftSequence = 1;

export function nextDraftKey(prefix: string): string {
    draftSequence += 1;
    return `${prefix}-${draftSequence}`;
}

export function emptyOwnFleetPlanningState(
    todayDate: string,
): OwnFleetTripPlanningState {
    return {
        trip_type: 'one_way',
        /** Internal mirror of Bilty Date (start-of-day); operators no longer enter this. */
        start_at: `${todayDate}T00:00`,
        expected_end_at: '',
        planned_starting_odometer: '',
        ending_odometer: '',
        expected_distance: '',
        planned_diesel_liters: '',
        diesel_rate_per_liter: '',
        diesel_budget: '',
        planned_mileage_km_per_liter: '',
        planned_diesel_manually_set: false,
        diesel_budget_manually_set: false,
        planned_driver_advance: '',
        driver_advance_payment_mode: 'cash',
        driver_advance_bank_cash_account_id: '',
        planning_notes: '',
    };
}

export function emptyRoundTripLeg(
    todayDate: string,
    overrides: Partial<RoundTripLegDraft> = {},
): RoundTripLegDraft {
    return {
        _key: nextDraftKey('leg'),
        from_station_id: '',
        to_station_id: '',
        consignor_party_id: '',
        consignee_party_id: '',
        billing_customer_party_id: '',
        billing_customer_name: '',
        gst_payable_by_selection: 'automatic',
        gst_payable_by_party_id: '',
        gst_payable_by_party_name: '',
        pickup_date: todayDate,
        is_return_leg: false,
        is_empty_leg: false,
        goods_type_id: '',
        package_type_id: '',
        goods_description: '',
        package_count: '',
        weight_per_unit: '',
        actual_weight: '',
        charged_weight: '',
        freight_rate_type: DEFAULT_FREIGHT_RATE_TYPE,
        rate_semantics: 'weight_mt',
        freight_rate: '0',
        goods_value: '',
        ewaybill_no: '',
        ewaybill_expiry: '',
        distance_km: '',
        expected_mileage_km_per_liter: '',
        charged_weight_touched: false,
        ...overrides,
    };
}

export function createInitialRoundTripLegs(
    todayDate: string,
    seed?: {
        fromStationId?: string;
        toStationId?: string;
        consignorId?: string;
        consigneeId?: string;
        goodsRow?: BiltyGoodsRow | null;
        ewbNo?: string;
        ewbExpiry?: string;
    },
): RoundTripLegDraft[] {
    const goods = seed?.goodsRow;
    const fromId = seed?.fromStationId ?? '';
    const toId = seed?.toStationId ?? '';
    const outward = emptyRoundTripLeg(todayDate, {
        from_station_id: fromId,
        to_station_id: toId,
        consignor_party_id: seed?.consignorId ?? '',
        consignee_party_id: seed?.consigneeId ?? '',
        pickup_date: todayDate,
        is_return_leg: false,
        is_empty_leg: false,
        goods_type_id: goods?.goods_type_id ?? '',
        package_type_id: goods?.package_type_id ?? '',
        goods_description: goods?.goods_description ?? '',
        package_count: goods?.package_count ?? '',
        weight_per_unit: goods?.weight_per_unit ?? '',
        actual_weight: goods?.actual_weight ?? '',
        charged_weight: goods?.charged_weight ?? '',
        freight_rate_type:
            goods?.freight_rate_type ?? DEFAULT_FREIGHT_RATE_TYPE,
        rate_semantics: goods?.rate_semantics ?? 'weight_mt',
        freight_rate: goods?.freight_rate ?? '0',
        goods_value: goods?.goods_value ?? '',
        ewaybill_no: seed?.ewbNo ?? '',
        ewaybill_expiry: seed?.ewbExpiry ?? '',
        charged_weight_touched: Boolean(
            goods &&
            goods.actual_weight !== '' &&
            goods.charged_weight !== '' &&
            goods.charged_weight !== goods.actual_weight,
        ),
    });
    const returnLeg = emptyRoundTripLeg(todayDate, {
        from_station_id: toId,
        to_station_id: fromId,
        consignor_party_id: seed?.consigneeId ?? '',
        consignee_party_id: seed?.consignorId ?? '',
        pickup_date: todayDate,
        is_return_leg: true,
        is_empty_leg: true,
    });
    return [outward, returnLeg];
}

/** One Way starts as a single Origin → Destination segment (stops are optional). */
export function createInitialOneWayLegs(
    todayDate: string,
    seed?: {
        fromStationId?: string;
        toStationId?: string;
        consignorId?: string;
        consigneeId?: string;
        goodsRow?: BiltyGoodsRow | null;
        ewbNo?: string;
        ewbExpiry?: string;
    },
): RoundTripLegDraft[] {
    return createInitialRoundTripLegs(todayDate, seed).slice(0, 1);
}

export function syncRoundTripLegGoods(
    leg: RoundTripLegDraft,
    patch: Partial<RoundTripLegDraft>,
    source: BiltyGoodsFieldSource,
): RoundTripLegDraft {
    const touched =
        source === 'charged_weight'
            ? true
            : source === 'match_actual'
              ? false
              : leg.charged_weight_touched;
    const synced = syncGoodsRow(leg, patch, source, touched);
    return {
        ...leg,
        ...synced,
        ...patch,
        charged_weight_touched: touched,
        ...(source === 'match_actual'
            ? { charged_weight: synced.charged_weight }
            : {}),
    };
}

export function emptyMultiPointPickup(
    todayDate: string,
    index: number,
    overrides: Partial<MultiPointPickupDraft> = {},
): MultiPointPickupDraft {
    return {
        _key: nextDraftKey('pickup'),
        pickup_code: `P${String(index + 1).padStart(3, '0')}`,
        station_id: '',
        consignor_party_id: '',
        goods_type_id: '',
        goods_description: '',
        weight: '',
        pickup_date: todayDate,
        ...overrides,
    };
}

export function emptyMultiPointAllocation(
    overrides: Partial<MultiPointAllocationDraft> = {},
): MultiPointAllocationDraft {
    return {
        _key: nextDraftKey('alloc'),
        pickup_key: '',
        goods_type_id: '',
        package_type_id: '',
        goods_description: '',
        package_count: '',
        weight_per_unit: '',
        actual_weight: '',
        charged_weight: '',
        freight_rate_type: DEFAULT_FREIGHT_RATE_TYPE,
        rate_semantics: 'weight_mt',
        freight_rate: '0',
        goods_value: '',
        distance: '',
        ewb_number: '',
        ewb_expiry: '',
        gst_payable_by_selection: 'automatic',
        gst_payable_by_party_id: '',
        gst_payable_by_party_name: '',
        charged_weight_touched: false,
        ...overrides,
    };
}

export function emptyMultiPointDrop(
    index: number,
    defaultPickupKey = '',
    overrides: Partial<MultiPointDropDraft> = {},
): MultiPointDropDraft {
    return {
        _key: nextDraftKey('drop'),
        drop_code: `D${String(index + 1).padStart(3, '0')}`,
        station_id: '',
        consignee_party_id: '',
        allocations: [
            emptyMultiPointAllocation({ pickup_key: defaultPickupKey }),
        ],
        ...overrides,
    };
}

export function createInitialMultiPointDraft(
    todayDate: string,
    seed?: {
        fromStationId?: string;
        toStationId?: string;
        consignorId?: string;
        consigneeId?: string;
        goodsRow?: BiltyGoodsRow | null;
        ewbNo?: string;
        ewbExpiry?: string;
    },
): {
    pickups: MultiPointPickupDraft[];
    drops: MultiPointDropDraft[];
} {
    const goods = seed?.goodsRow;
    const pickup = emptyMultiPointPickup(todayDate, 0, {
        station_id: seed?.fromStationId ?? '',
        consignor_party_id: seed?.consignorId ?? '',
        goods_type_id: goods?.goods_type_id ?? '',
        goods_description: goods?.goods_description ?? '',
        weight: goods?.actual_weight ?? '',
        pickup_date: todayDate,
    });
    const drop = emptyMultiPointDrop(0, pickup._key, {
        station_id: seed?.toStationId ?? '',
        consignee_party_id: seed?.consigneeId ?? '',
        allocations: [
            emptyMultiPointAllocation({
                pickup_key: pickup._key,
                goods_type_id: goods?.goods_type_id ?? '',
                package_type_id: goods?.package_type_id ?? '',
                goods_description: goods?.goods_description ?? '',
                package_count: goods?.package_count ?? '',
                weight_per_unit: goods?.weight_per_unit ?? '',
                actual_weight: goods?.actual_weight ?? '',
                charged_weight: goods?.charged_weight ?? '',
                freight_rate_type:
                    goods?.freight_rate_type ?? DEFAULT_FREIGHT_RATE_TYPE,
                rate_semantics: goods?.rate_semantics ?? 'weight_mt',
                freight_rate: goods?.freight_rate ?? '0',
                goods_value: goods?.goods_value ?? '',
                ewb_number: seed?.ewbNo ?? '',
                ewb_expiry: seed?.ewbExpiry ?? '',
                charged_weight_touched: Boolean(
                    goods &&
                    goods.actual_weight !== '' &&
                    goods.charged_weight !== '' &&
                    goods.charged_weight !== goods.actual_weight,
                ),
            }),
        ],
    });
    return { pickups: [pickup], drops: [drop] };
}

export function syncAllocationGoods(
    allocation: MultiPointAllocationDraft,
    patch: Partial<MultiPointAllocationDraft>,
    source: BiltyGoodsFieldSource,
): MultiPointAllocationDraft {
    const touched =
        source === 'charged_weight'
            ? true
            : source === 'match_actual'
              ? false
              : allocation.charged_weight_touched;
    const synced = syncGoodsRow(allocation, patch, source, touched);
    return {
        ...allocation,
        ...synced,
        ...patch,
        charged_weight_touched: touched,
        ...(source === 'match_actual'
            ? { charged_weight: synced.charged_weight }
            : {}),
    };
}

export function renumberMultiPointCodes(
    pickups: MultiPointPickupDraft[],
    drops: MultiPointDropDraft[],
): { pickups: MultiPointPickupDraft[]; drops: MultiPointDropDraft[] } {
    return {
        pickups: pickups.map((p, idx) => ({
            ...p,
            pickup_code: `P${String(idx + 1).padStart(3, '0')}`,
        })),
        drops: drops.map((d, idx) => ({
            ...d,
            drop_code: `D${String(idx + 1).padStart(3, '0')}`,
        })),
    };
}

export function roundTo(value: number, decimals: number): number {
    const factor = 10 ** decimals;
    return Math.round((value + Number.EPSILON) * factor) / factor;
}

/** Legacy formula (`tripFuelCalculator.js`): expectedKm / mileage when both > 0. */
export function calculatePlannedDiesel(
    distanceKmRaw: string | number | null | undefined,
    mileageRaw: string | number | null | undefined,
): number | null {
    const km = parseNumeric(String(distanceKmRaw ?? ''));
    const mileage = parseNumeric(String(mileageRaw ?? ''));
    if (km === null || mileage === null || km <= 0 || mileage <= 0) {
        return null;
    }
    return roundTo(km / mileage, 2);
}

/** Legacy formula: plannedDiesel * mileage when both > 0. */
export function calculateExpectedTotalKm(
    dieselLitersRaw: string | number | null | undefined,
    mileageRaw: string | number | null | undefined,
): number | null {
    const liters = parseNumeric(String(dieselLitersRaw ?? ''));
    const mileage = parseNumeric(String(mileageRaw ?? ''));
    if (liters === null || mileage === null || liters <= 0 || mileage <= 0) {
        return null;
    }
    return roundTo(liters * mileage, 2);
}

export function calculateDieselBudget(
    dieselLitersRaw: string | number | null | undefined,
    dieselRateRaw: string | number | null | undefined,
): number | null {
    const liters = parseNumeric(String(dieselLitersRaw ?? ''));
    const rate = parseNumeric(String(dieselRateRaw ?? ''));
    if (liters === null || rate === null || liters < 0 || rate < 0) {
        return null;
    }
    return roundTo(liters * rate, 2);
}

export type OwnFleetDieselPerformance = {
    planned_mileage_km_per_liter: number;
    planned_diesel_liters: number;
    diesel_rate_per_liter: number | null;
    total_trip_cost: number | null;
    expected_total_km: number;
    actual_total_km: number | null;
    rate_per_km: number | null;
    unused_km: number | null;
    extra_km: number | null;
    remaining_amount: number | null;
    performance_status: 'over' | 'under' | 'within' | 'pending';
    unused_diesel_liters: number | null;
    extra_diesel_liters: number | null;
    extra_diesel_cost: number | null;
};

/** Legacy `tripFuelCalculator.js`: End - Start when valid end >= start and start > 0. */
export function calculateExpectedRunningKm(
    startMeterRaw: string | number | null | undefined,
    endMeterRaw: string | number | null | undefined,
): number | null {
    const start = parseNumeric(String(startMeterRaw ?? ''));
    const endStr = String(endMeterRaw ?? '').trim();
    if (endStr === '') {
        return null;
    }
    const end = parseNumeric(endStr);
    if (start === null || start <= 0 || end === null || end < start) {
        return null;
    }
    return roundTo(end - start, 2);
}

/** Legacy `TripFuelCalculator.calculatePerformanceSummary`. */
export function calculateDieselPerformanceSummary(params: {
    plannedMileageKmPerLiter?: string | number | null;
    plannedDieselLiters?: string | number | null;
    dieselRatePerLiter?: string | number | null;
    actualTotalKm?: string | number | null;
}): OwnFleetDieselPerformance | null {
    const plannedMileage = Number(params.plannedMileageKmPerLiter ?? 0);
    const plannedDiesel = Number(params.plannedDieselLiters ?? 0);
    const dieselRate = Number(params.dieselRatePerLiter ?? 0);
    const actualKm = Number(params.actualTotalKm ?? 0);

    if (
        !Number.isFinite(plannedMileage) ||
        plannedMileage <= 0 ||
        !Number.isFinite(plannedDiesel) ||
        plannedDiesel <= 0
    ) {
        return null;
    }

    const expectedTotalKm =
        calculateExpectedTotalKm(plannedDiesel, plannedMileage) ?? 0;
    const totalTripCost =
        dieselRate > 0 ? roundTo(plannedDiesel * dieselRate, 2) : null;
    const ratePerKm =
        totalTripCost !== null && expectedTotalKm > 0
            ? roundTo(totalTripCost / expectedTotalKm, 2)
            : null;
    const hasActual = Number.isFinite(actualKm) && actualKm > 0;

    let extraKm = 0;
    let unusedKm = 0;
    let performanceStatus: OwnFleetDieselPerformance['performance_status'] =
        hasActual ? 'within' : 'pending';

    if (hasActual) {
        const diffKm = roundTo(actualKm - expectedTotalKm, 2);
        if (diffKm > 0) {
            extraKm = diffKm;
            performanceStatus = 'over';
        } else if (diffKm < 0) {
            unusedKm = Math.abs(diffKm);
            performanceStatus = 'under';
        }
    }

    const extraDiesel =
        extraKm > 0 && plannedMileage > 0
            ? roundTo(extraKm / plannedMileage, 2)
            : 0;
    const unusedDiesel =
        unusedKm > 0 && plannedMileage > 0
            ? roundTo(unusedKm / plannedMileage, 2)
            : 0;
    const extraDieselCost =
        extraDiesel > 0 && dieselRate > 0
            ? roundTo(extraDiesel * dieselRate, 2)
            : 0;
    const remainingAmount =
        unusedKm > 0 && ratePerKm !== null
            ? roundTo(unusedKm * ratePerKm, 2)
            : 0;

    return {
        planned_mileage_km_per_liter: roundTo(plannedMileage, 2),
        planned_diesel_liters: roundTo(plannedDiesel, 2),
        diesel_rate_per_liter: dieselRate > 0 ? roundTo(dieselRate, 2) : null,
        total_trip_cost: totalTripCost,
        expected_total_km: expectedTotalKm,
        actual_total_km: hasActual ? roundTo(actualKm, 2) : null,
        rate_per_km: ratePerKm,
        unused_km: hasActual ? roundTo(unusedKm, 2) : null,
        extra_km: hasActual ? extraKm : null,
        remaining_amount: hasActual ? remainingAmount : null,
        performance_status: performanceStatus,
        unused_diesel_liters: hasActual ? unusedDiesel : null,
        extra_diesel_liters: hasActual ? extraDiesel : null,
        extra_diesel_cost: hasActual ? extraDieselCost : null,
    };
}

export function calculateRatePerKm(
    dieselBudgetRaw: string | number | null | undefined,
    totalKmRaw: string | number | null | undefined,
): number | null {
    const budget = parseNumeric(String(dieselBudgetRaw ?? ''));
    const km = parseNumeric(String(totalKmRaw ?? ''));
    if (budget === null || km === null || budget <= 0 || km <= 0) {
        return null;
    }
    return roundTo(budget / km, 2);
}

export type LegLoadStatus = 'EMPTY' | 'HALF' | 'FULL' | 'OVERLOAD';

/** Legacy `classifyLegLoad` in MT against truck `capacity_mt`. */
export function classifyLegLoad(
    weightMtRaw: string | number | null | undefined,
    capacityMtRaw: string | number | null | undefined,
    isEmpty = false,
): { status: LegLoadStatus; label: string } {
    if (isEmpty) {
        return { status: 'EMPTY', label: 'Empty Return' };
    }
    const weight = parseNumeric(String(weightMtRaw ?? ''));
    if (weight === null || weight <= 0) {
        return { status: 'EMPTY', label: 'Empty' };
    }
    const cap = parseNumeric(String(capacityMtRaw ?? ''));
    if (cap === null || cap <= 0) {
        return { status: 'FULL', label: 'Loaded' };
    }
    if (weight > cap + 0.0005) {
        return {
            status: 'OVERLOAD',
            label: `Over capacity (${formatFixed(weight, 3)} / ${formatFixed(cap, 2)} MT)`,
        };
    }
    if (weight >= cap - 0.0005) {
        return { status: 'FULL', label: 'Full Load' };
    }
    return { status: 'HALF', label: 'Partial Load' };
}

export function dieselTankWarning(
    plannedLitersRaw: string | number | null | undefined,
    tankCapacityRaw: string | number | null | undefined,
): string | null {
    const planned = parseNumeric(String(plannedLitersRaw ?? ''));
    const capacity = parseNumeric(String(tankCapacityRaw ?? ''));
    if (
        planned === null ||
        capacity === null ||
        planned <= 0 ||
        capacity <= 0 ||
        planned <= capacity
    ) {
        return null;
    }
    const stops = Math.ceil(planned / capacity) - 1;
    return `Planned fuel (${formatFixed(planned, 2)} LTR) exceeds tank capacity (${formatFixed(capacity, 2)} LTR) — requires at least ${stops} refueling stop${stops === 1 ? '' : 's'}.`;
}

export function odometerWarning(
    plannedStartRaw: string | number | null | undefined,
    vehicleLastOdometerRaw: string | number | null | undefined,
): string | null {
    const planned = parseNumeric(String(plannedStartRaw ?? ''));
    const last = parseNumeric(String(vehicleLastOdometerRaw ?? ''));
    if (planned === null || last === null || planned <= 0 || last <= 0) {
        return null;
    }
    if (planned < last) {
        return `Starting odometer (${formatFixed(planned, 1)} KM) is below vehicle running meter (${formatFixed(last, 1)} KM).`;
    }
    return null;
}

export function driverLicenseWarning(
    licenseExpiryRaw: string | null | undefined,
    referenceDateRaw: string | null | undefined,
): { level: 'expired' | 'expiring_soon'; message: string } | null {
    const status = licenceExpiryStatus(licenseExpiryRaw, referenceDateRaw);
    if (status === null || status.state === 'valid') {
        return null;
    }
    const expiresOn = formatDisplayDate(licenseExpiryRaw);
    if (status.state === 'expired') {
        return {
            level: 'expired',
            message: `Driver license expired on ${expiresOn}.`,
        };
    }
    const days = status.daysRemaining;

    return {
        level: 'expiring_soon',
        message: `Driver license expires in ${days} day${days === 1 ? '' : 's'} (${expiresOn}).`,
    };
}

export type RoundTripSummary = {
    legCount: number;
    loadedCount: number;
    emptyCount: number;
    totalActualMt: number;
    totalChargedMt: number;
    totalUnits: number;
    totalFreight: number;
    totalGoodsValue: number;
    totalDistanceKm: number;
    avgMileageKmPerLiter: number | null;
    isClosedLoop: boolean;
    hasOverload: boolean;
    validationIssues: string[];
};

export function summarizeRoundTripLegs(
    legs: RoundTripLegDraft[],
    truckCapacityMt?: string | null,
): RoundTripSummary {
    let loadedCount = 0;
    let emptyCount = 0;
    let totalActualMt = 0;
    let totalChargedMt = 0;
    let totalUnits = 0;
    let totalFreight = 0;
    let totalGoodsValue = 0;
    let totalDistanceKm = 0;
    let mileageSum = 0;
    let mileageCount = 0;
    let hasOverload = false;
    const validationIssues: string[] = [];

    if (legs.length < 2) {
        validationIssues.push(
            'Round Trip requires at least 2 sequential legs (outward and return).',
        );
    }

    legs.forEach((leg, index) => {
        const dist = parseNumeric(leg.distance_km);
        if (dist !== null && dist > 0) {
            totalDistanceKm += dist;
        }
        const mil = parseNumeric(leg.expected_mileage_km_per_liter);
        if (mil !== null && mil > 0) {
            mileageSum += mil;
            mileageCount += 1;
        }
        if (
            leg.from_station_id &&
            leg.to_station_id &&
            leg.from_station_id === leg.to_station_id
        ) {
            validationIssues.push(
                `Leg ${index + 1}: destination station must differ from origin station.`,
            );
        }
        if (
            index > 0 &&
            leg.from_station_id &&
            legs[index - 1].to_station_id &&
            leg.from_station_id !== legs[index - 1].to_station_id
        ) {
            validationIssues.push(
                `Leg ${index + 1}: must start at Leg ${index}'s destination.`,
            );
        }

        if (leg.is_empty_leg) {
            emptyCount += 1;
            return;
        }

        loadedCount += 1;
        if (!leg.goods_type_id || leg.goods_type_id.trim() === '') {
            validationIssues.push(`Leg ${index + 1}: select a Goods Type.`);
        }
        const actual = parseNumeric(leg.actual_weight) ?? 0;
        const charged = parseNumeric(leg.charged_weight) ?? 0;
        const units = parseNumeric(leg.package_count) ?? 0;
        const gv = parseNumeric(leg.goods_value) ?? 0;
        const freight = computeFreightPreview(leg) ?? 0;

        totalActualMt += actual;
        totalChargedMt += charged;
        totalUnits += units;
        totalFreight += freight;
        totalGoodsValue += gv;

        if (
            classifyLegLoad(actual, truckCapacityMt, false).status ===
            'OVERLOAD'
        ) {
            hasOverload = true;
        }
    });

    const firstFrom = legs[0]?.from_station_id ?? '';
    const lastTo = legs[legs.length - 1]?.to_station_id ?? '';
    const isClosedLoop = Boolean(firstFrom && lastTo && firstFrom === lastTo);

    if (legs.length >= 2 && firstFrom && lastTo && !isClosedLoop) {
        validationIssues.push(
            'Round Trip final leg must return to the starting station.',
        );
    }
    if (loadedCount === 0) {
        validationIssues.push(
            'At least one Round Trip leg must carry loaded cargo.',
        );
    }

    return {
        legCount: legs.length,
        loadedCount,
        emptyCount,
        totalActualMt: roundTo(totalActualMt, 3),
        totalChargedMt: roundTo(totalChargedMt, 3),
        totalUnits: Math.round(totalUnits),
        totalFreight: roundTo(totalFreight, 2),
        totalGoodsValue: roundTo(totalGoodsValue, 2),
        totalDistanceKm: roundTo(totalDistanceKm, 1),
        avgMileageKmPerLiter:
            mileageCount > 0 ? roundTo(mileageSum / mileageCount, 2) : null,
        isClosedLoop,
        hasOverload,
        validationIssues,
    };
}

export type MultiPointPickupBalance = {
    pickup_key: string;
    pickup_code: string;
    pickupWeightMt: number;
    allocatedMt: number;
    remainingMt: number;
    isBalanced: boolean;
    isOverAllocated: boolean;
};

export type MultiPointGeneratedBiltyPreview = {
    seq: number;
    pickupCode: string;
    dropCode: string;
    fromStationId: string;
    fromStationName: string;
    toStationId: string;
    toStationName: string;
    consignorName: string;
    consigneeName: string;
    actualWeightMt: number;
    chargedWeightMt: number;
    rateType: string;
    rate: string;
    freightAmount: number;
    distanceKm: number | null;
    ewbNumber: string;
    existingLrNumber: string | null;
    gstPayableBy?: string;
};

export type MultiPointBalanceSummary = {
    totalPickupMt: number;
    totalAllocatedMt: number;
    totalChargedMt: number;
    remainingMt: number;
    totalFreight: number;
    totalGoodsValue: number;
    totalDistanceKm: number;
    totalUnits: number;
    isBalanced: boolean;
    perPickup: MultiPointPickupBalance[];
    dropTotals: Array<{
        drop_code: string;
        weightMt: number;
        chargedMt: number;
        freight: number;
        allocationCount: number;
    }>;
    generatedBilties: MultiPointGeneratedBiltyPreview[];
    validationIssues: string[];
};

export function computeMultiPointBalance(
    pickups: MultiPointPickupDraft[],
    drops: MultiPointDropDraft[],
    stations: Array<{ id: string; name: string }>,
    consignors: Array<{ id: string; name: string }>,
    consignees: Array<{ id: string; name: string }>,
): MultiPointBalanceSummary {
    const stationName = (id: string) =>
        stations.find((s) => s.id === id)?.name || '—';
    const partyName = (list: Array<{ id: string; name: string }>, id: string) =>
        list.find((p) => p.id === id)?.name || '—';

    const allocatedByPickup = new Map<string, number>();
    const pickupIndexByKey = new Map<string, number>();
    pickups.forEach((p, idx) => {
        pickupIndexByKey.set(p._key, idx);
        allocatedByPickup.set(p._key, 0);
    });

    const validationIssues: string[] = [];
    if (pickups.length === 0) {
        validationIssues.push('Add at least one Pickup point.');
    }
    if (drops.length === 0) {
        validationIssues.push('Add at least one Delivery point.');
    }

    let previousDate = '';
    pickups.forEach((p, idx) => {
        if (previousDate && p.pickup_date && p.pickup_date < previousDate) {
            validationIssues.push(
                `${p.pickup_code || `P${idx + 1}`}: pickup date (${p.pickup_date}) cannot be earlier than the previous pickup (${previousDate}).`,
            );
        }
        if (p.pickup_date) {
            previousDate = p.pickup_date;
        }
    });

    const dropTotals: MultiPointBalanceSummary['dropTotals'] = [];
    const generatedBilties: MultiPointGeneratedBiltyPreview[] = [];
    let totalFreight = 0;
    let totalChargedMt = 0;
    let totalGoodsValue = 0;
    let totalDistanceKm = 0;
    let totalUnits = 0;
    let seq = 0;

    drops.forEach((drop, dIdx) => {
        const dropCode =
            drop.drop_code || `D${String(dIdx + 1).padStart(3, '0')}`;
        let dropWeight = 0;
        let dropCharged = 0;
        let dropFreight = 0;
        const seenPickups = new Set<string>();

        if (drop.allocations.length === 0) {
            validationIssues.push(
                `${dropCode}: add at least one Pickup allocation.`,
            );
        }

        drop.allocations.forEach((alloc) => {
            const actual = parseNumeric(alloc.actual_weight) ?? 0;
            const charged = (parseNumeric(alloc.charged_weight) ?? actual) || 0;
            const freight = computeFreightPreview(alloc) ?? 0;
            const dist = parseNumeric(alloc.distance);
            const units = parseNumeric(alloc.package_count) ?? 0;
            const gv = parseNumeric(alloc.goods_value) ?? 0;

            dropWeight += actual;
            dropCharged += charged;
            dropFreight += freight;
            totalFreight += freight;
            totalChargedMt += charged;
            totalUnits += units;
            totalGoodsValue += gv;
            if (dist !== null && dist > 0) {
                totalDistanceKm += dist;
            }

            if (alloc.pickup_key) {
                if (seenPickups.has(alloc.pickup_key)) {
                    validationIssues.push(
                        `${dropCode}: duplicate allocation from the same Pickup.`,
                    );
                }
                seenPickups.add(alloc.pickup_key);
                allocatedByPickup.set(
                    alloc.pickup_key,
                    (allocatedByPickup.get(alloc.pickup_key) ?? 0) + actual,
                );
            }

            const pickup = pickups.find((p) => p._key === alloc.pickup_key);
            if (pickup) {
                seq += 1;
                generatedBilties.push({
                    seq,
                    pickupCode: pickup.pickup_code,
                    dropCode,
                    fromStationId: pickup.station_id,
                    fromStationName: stationName(pickup.station_id),
                    toStationId: drop.station_id,
                    toStationName: stationName(drop.station_id),
                    consignorName: partyName(
                        consignors,
                        pickup.consignor_party_id,
                    ),
                    consigneeName: partyName(
                        consignees,
                        drop.consignee_party_id,
                    ),
                    actualWeightMt: roundTo(actual, 3),
                    chargedWeightMt: roundTo(charged, 3),
                    rateType: alloc.freight_rate_type,
                    rate: alloc.freight_rate,
                    freightAmount: roundTo(freight, 2),
                    distanceKm:
                        dist !== null && dist > 0 ? roundTo(dist, 1) : null,
                    ewbNumber: alloc.ewb_number,
                    existingLrNumber: alloc.lr_number ?? null,
                });
            }
        });

        dropTotals.push({
            drop_code: dropCode,
            weightMt: roundTo(dropWeight, 3),
            chargedMt: roundTo(dropCharged, 3),
            freight: roundTo(dropFreight, 2),
            allocationCount: drop.allocations.length,
        });
    });

    let totalPickupMt = 0;
    let totalAllocatedMt = 0;

    const perPickup: MultiPointPickupBalance[] = pickups.map((p, idx) => {
        const weight = parseNumeric(p.weight) ?? 0;
        const allocated = allocatedByPickup.get(p._key) ?? 0;
        const remaining = roundTo(weight - allocated, 3);
        const code = p.pickup_code || `P${String(idx + 1).padStart(3, '0')}`;
        totalPickupMt += weight;
        totalAllocatedMt += allocated;

        if (remaining < -0.0005) {
            validationIssues.push(
                `${code}: allocated ${formatFixed(allocated, 3)} MT exceeds pickup weight ${formatFixed(weight, 3)} MT.`,
            );
        } else if (remaining > 0.0005) {
            validationIssues.push(
                `${code}: ${formatFixed(remaining, 3)} MT remaining unallocated.`,
            );
        }

        return {
            pickup_key: p._key,
            pickup_code: code,
            pickupWeightMt: roundTo(weight, 3),
            allocatedMt: roundTo(allocated, 3),
            remainingMt: remaining,
            isBalanced: weight > 0 && Math.abs(remaining) <= 0.0005,
            isOverAllocated: remaining < -0.0005,
        };
    });

    totalPickupMt = roundTo(totalPickupMt, 3);
    totalAllocatedMt = roundTo(totalAllocatedMt, 3);
    const remainingMt = roundTo(totalPickupMt - totalAllocatedMt, 3);
    const isBalanced =
        pickups.length > 0 &&
        drops.length > 0 &&
        totalPickupMt > 0 &&
        Math.abs(remainingMt) <= 0.0005 &&
        perPickup.every((p) => p.isBalanced) &&
        validationIssues.length === 0;

    return {
        totalPickupMt,
        totalAllocatedMt,
        totalChargedMt: roundTo(totalChargedMt, 3),
        remainingMt,
        totalFreight: roundTo(totalFreight, 2),
        totalGoodsValue: roundTo(totalGoodsValue, 2),
        totalDistanceKm: roundTo(totalDistanceKm, 1),
        totalUnits: Math.round(totalUnits),
        isBalanced,
        perPickup,
        dropTotals,
        generatedBilties,
        validationIssues,
    };
}

/**
 * Billing Customer for a Round Trip segment (PO-P4-ROUND-TRIP-CUSTOMER):
 * each loaded segment may override; empty segments bill nobody.
 */
export function roundTripLegBillingCustomerId(
    leg: Pick<RoundTripLegDraft, 'billing_customer_party_id' | 'is_empty_leg'>,
    _isReturnLeg: boolean,
    outwardBillingCustomerId: string,
): string {
    if (leg.is_empty_leg) {
        return '';
    }
    if (leg.billing_customer_party_id !== '') {
        return leg.billing_customer_party_id;
    }
    return outwardBillingCustomerId;
}

export function hydrateRoundTripLegsFromServer(
    legs: Array<{
        from_station_id: string;
        to_station_id: string;
        consignor_party_id?: string | null;
        consignee_party_id?: string | null;
        billing_customer_party_id?: string | null;
        billing_customer_name?: string | null;
        gst_payable_by_selection?: string | null;
        gst_payable_by_party_id?: string | null;
        gst_payable_by_party_name?: string | null;
        pickup_date?: string | null;
        is_return_leg?: boolean;
        is_empty_leg?: boolean;
        goods_type_id?: string | null;
        package_type_id?: string | null;
        goods_description?: string | null;
        package_count?: string | null;
        actual_weight?: string | null;
        charged_weight?: string | null;
        freight_rate_type?: string | null;
        rate_semantics?: string | null;
        freight_rate?: string | null;
        goods_value?: string | null;
        ewaybill_no?: string | null;
        ewaybill_expiry?: string | null;
        distance_km?: string | null;
        expected_mileage_km_per_liter?: string | null;
    }>,
    fallbackDate: string,
    outwardBillingCustomerId = '',
): RoundTripLegDraft[] {
    return legs.map((leg) => {
        const ownSegmentCustomer =
            !leg.is_empty_leg &&
            Boolean(leg.billing_customer_party_id) &&
            leg.billing_customer_party_id !== outwardBillingCustomerId;
        const actualMt = leg.is_empty_leg
            ? ''
            : normalizeEditableDecimal(kgToMt(leg.actual_weight), 3);
        const chargedMt = leg.is_empty_leg
            ? ''
            : normalizeEditableDecimal(kgToMt(leg.charged_weight), 3);
        return emptyRoundTripLeg(fallbackDate, {
            from_station_id: leg.from_station_id ?? '',
            to_station_id: leg.to_station_id ?? '',
            consignor_party_id: leg.consignor_party_id ?? '',
            consignee_party_id: leg.consignee_party_id ?? '',
            billing_customer_party_id: ownSegmentCustomer
                ? (leg.billing_customer_party_id ?? '')
                : '',
            billing_customer_name: ownSegmentCustomer
                ? (leg.billing_customer_name ?? '')
                : '',
            gst_payable_by_selection:
                leg.gst_payable_by_selection || 'automatic',
            gst_payable_by_party_id: leg.gst_payable_by_party_id ?? '',
            gst_payable_by_party_name: leg.gst_payable_by_party_name ?? '',
            pickup_date: leg.pickup_date ?? fallbackDate,
            is_return_leg: Boolean(leg.is_return_leg),
            is_empty_leg: Boolean(leg.is_empty_leg),
            goods_type_id: leg.goods_type_id ?? '',
            package_type_id: leg.package_type_id ?? '',
            goods_description: leg.goods_description ?? '',
            package_count:
                leg.package_count && parseNumeric(leg.package_count) !== null
                    ? String(Math.round(parseNumeric(leg.package_count) ?? 0))
                    : '',
            actual_weight: actualMt,
            charged_weight: chargedMt,
            freight_rate_type:
                leg.freight_rate_type ?? DEFAULT_FREIGHT_RATE_TYPE,
            rate_semantics: leg.rate_semantics ?? 'weight_mt',
            freight_rate: leg.freight_rate
                ? normalizeEditableDecimal(leg.freight_rate, 2)
                : '0',
            goods_value: leg.goods_value
                ? normalizeEditableDecimal(leg.goods_value, 2)
                : '',
            ewaybill_no: leg.ewaybill_no ?? '',
            ewaybill_expiry: leg.ewaybill_expiry ?? '',
            distance_km: leg.distance_km
                ? normalizeEditableDecimal(leg.distance_km, 1)
                : '',
            expected_mileage_km_per_liter: leg.expected_mileage_km_per_liter
                ? normalizeEditableDecimal(leg.expected_mileage_km_per_liter, 2)
                : '',
            charged_weight_touched:
                actualMt !== '' && chargedMt !== '' && actualMt !== chargedMt,
        });
    });
}

export function hydrateMultiPointFromServer(
    serverPickups: Array<{
        pickup_code?: string;
        station_id: string;
        consignor_party_id?: string | null;
        goods_type_id?: string | null;
        weight: string;
        pickup_date: string | null;
        goods_description?: string | null;
    }>,
    serverDrops: Array<{
        drop_code?: string;
        station_id: string;
        consignee_party_id?: string | null;
        allocations?: Array<{
            lorry_receipt_id?: string | null;
            lr_number?: string | null;
            pickup_index?: number;
            goods_type_id?: string | null;
            package_type_id?: string | null;
            goods_description?: string | null;
            package_count?: string | null;
            actual_weight?: string | null;
            charged_weight?: string | null;
            freight_rate_type?: string | null;
            rate_semantics?: string | null;
            freight_rate?: string | null;
            distance?: string | null;
            ewb_number?: string | null;
            ewb_expiry?: string | null;
            goods_value?: string | null;
            gst_payable_by_selection?: string | null;
            gst_payable_by_party_id?: string | null;
            gst_payable_by_party_name?: string | null;
        }>;
    }>,
    fallbackDate: string,
): { pickups: MultiPointPickupDraft[]; drops: MultiPointDropDraft[] } {
    const pickups = serverPickups.map((p, idx) =>
        emptyMultiPointPickup(fallbackDate, idx, {
            pickup_code:
                p.pickup_code ?? `P${String(idx + 1).padStart(3, '0')}`,
            station_id: p.station_id ?? '',
            consignor_party_id: p.consignor_party_id ?? '',
            goods_type_id: p.goods_type_id ?? '',
            goods_description: p.goods_description ?? '',
            weight: normalizeEditableDecimal(kgToMt(p.weight), 3),
            pickup_date: p.pickup_date ?? fallbackDate,
        }),
    );

    const drops = serverDrops.map((d, idx) => {
        const allocs =
            d.allocations && d.allocations.length > 0
                ? d.allocations.map((a) => {
                      const targetPickup =
                          pickups[a.pickup_index ?? 0] ?? pickups[0];
                      const actualMt = normalizeEditableDecimal(
                          kgToMt(a.actual_weight),
                          3,
                      );
                      const chargedMt = normalizeEditableDecimal(
                          kgToMt(a.charged_weight ?? a.actual_weight),
                          3,
                      );
                      return emptyMultiPointAllocation({
                          lorry_receipt_id: a.lorry_receipt_id ?? null,
                          lr_number: a.lr_number ?? null,
                          pickup_key: targetPickup?._key ?? '',
                          goods_type_id: a.goods_type_id ?? '',
                          package_type_id: a.package_type_id ?? '',
                          goods_description: a.goods_description ?? '',
                          package_count:
                              a.package_count &&
                              parseNumeric(a.package_count) !== null
                                  ? String(
                                        Math.round(
                                            parseNumeric(a.package_count) ?? 0,
                                        ),
                                    )
                                  : '',
                          actual_weight: actualMt,
                          charged_weight: chargedMt,
                          freight_rate_type:
                              a.freight_rate_type ?? DEFAULT_FREIGHT_RATE_TYPE,
                          rate_semantics: a.rate_semantics ?? 'weight_mt',
                          freight_rate: a.freight_rate
                              ? normalizeEditableDecimal(a.freight_rate, 2)
                              : '0',
                          distance: a.distance
                              ? normalizeEditableDecimal(a.distance, 1)
                              : '',
                          ewb_number: a.ewb_number ?? '',
                          ewb_expiry: a.ewb_expiry ?? '',
                          goods_value: a.goods_value
                              ? normalizeEditableDecimal(a.goods_value, 2)
                              : '',
                          gst_payable_by_selection:
                              a.gst_payable_by_selection || 'automatic',
                          gst_payable_by_party_id:
                              a.gst_payable_by_party_id ?? '',
                          gst_payable_by_party_name:
                              a.gst_payable_by_party_name ?? '',
                          charged_weight_touched:
                              actualMt !== '' &&
                              chargedMt !== '' &&
                              actualMt !== chargedMt,
                      });
                  })
                : [
                      emptyMultiPointAllocation({
                          pickup_key: pickups[0]?._key ?? '',
                      }),
                  ];

        return emptyMultiPointDrop(idx, pickups[0]?._key ?? '', {
            drop_code: d.drop_code ?? `D${String(idx + 1).padStart(3, '0')}`,
            station_id: d.station_id ?? '',
            consignee_party_id: d.consignee_party_id ?? '',
            allocations: allocs,
        });
    });

    return { pickups, drops };
}

export type OwnFleetTripSummaryMetrics = {
    totalActualMt: string;
    totalChargedMt: string;
    totalCustomerFreight: string;
    totalAdditionalCharges: string;
    totalCustomerRevenue: string;
    expectedDistanceKm: string;
    plannedDieselLiters: string;
    dieselBudget: string;
    plannedDriverAdvance: string;
    ratePerKm: string;
    estimatedContribution: string;
};

export function computeOwnFleetTripSummary(params: {
    totalActualMt: number;
    totalChargedMt: number;
    totalFreight: number;
    totalAdditionalCharges: number;
    planning: OwnFleetTripPlanningState;
}): OwnFleetTripSummaryMetrics {
    const {
        totalActualMt,
        totalChargedMt,
        totalFreight,
        totalAdditionalCharges,
        planning,
    } = params;
    const distanceNum = parseNumeric(planning.expected_distance) ?? 0;
    const dieselQtyNum = parseNumeric(planning.planned_diesel_liters) ?? 0;
    const dieselBudgetNum = parseNumeric(planning.diesel_budget) ?? 0;
    const driverAdvNum = parseNumeric(planning.planned_driver_advance) ?? 0;
    const totalRevenue = totalFreight + totalAdditionalCharges;
    const ratePerKm = calculateRatePerKm(dieselBudgetNum, distanceNum) ?? 0;
    // Planned contribution estimate = Total Customer Revenue - Planned Diesel Budget (excludes actual road expenses)
    const estimatedContribution = totalRevenue - dieselBudgetNum;

    return {
        totalActualMt: formatFixed(totalActualMt, 3),
        totalChargedMt: formatFixed(totalChargedMt, 3),
        totalCustomerFreight: formatFixed(totalFreight, 2),
        totalAdditionalCharges: formatFixed(totalAdditionalCharges, 2),
        totalCustomerRevenue: formatFixed(totalRevenue, 2),
        expectedDistanceKm: formatFixed(distanceNum, 1),
        plannedDieselLiters: formatFixed(dieselQtyNum, 2),
        dieselBudget: formatFixed(dieselBudgetNum, 2),
        plannedDriverAdvance: formatFixed(driverAdvNum, 2),
        ratePerKm: formatFixed(ratePerKm, 2),
        estimatedContribution: formatFixed(estimatedContribution, 2),
    };
}
