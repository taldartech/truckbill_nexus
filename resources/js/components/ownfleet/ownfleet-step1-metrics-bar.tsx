import {
    AlertTriangle,
    Calendar,
    Fuel,
    Gauge,
    IndianRupee,
    TrendingUp,
} from 'lucide-react';
import InputError from '@/components/input-error';
import { formatDisplayDate } from '@/lib/dates';
import {
    normalizeEditableDecimal,
    parseNumeric,
    sanitizeDecimalDraft,
} from '@/lib/operational-weight';
import {
    LEGACY_PLANNING_LIMITS,
    calculateDieselBudget,
    calculateExpectedRunningKm,
    calculatePlannedDiesel,
    dieselTankWarning,
    odometerWarning,
    type OwnFleetTripPlanningState,
} from '@/lib/ownfleet-trip';
import { cn } from '@/lib/utils';

type Props = {
    state: OwnFleetTripPlanningState;
    onChange: (patch: Partial<OwnFleetTripPlanningState>) => void;
    biltyDate: string;
    vehicleLastOdometer?: string | null;
    vehicleTankCapacity?: string | null;
    routeDistanceKm: number;
    mayViewFreight: boolean;
    licenseAlert?: {
        level: 'expired' | 'expiring_soon';
        message: string;
    } | null;
    errors: Record<string, string | undefined>;
};

function clampNumericInput(raw: string, max: number, decimals: number): string {
    const draft = sanitizeDecimalDraft(raw);
    if (
        draft === '' ||
        draft === '-' ||
        draft === '.' ||
        draft === '-.' ||
        draft.endsWith('.')
    ) {
        return draft;
    }

    const n = parseNumeric(draft);
    if (n !== null && n > max) {
        return max.toFixed(decimals);
    }

    return draft;
}

export function OwnFleetStep1MetricsBar({
    state,
    onChange,
    biltyDate,
    vehicleLastOdometer,
    vehicleTankCapacity,
    routeDistanceKm,
    mayViewFreight,
    licenseAlert = null,
    errors,
}: Props) {
    const biltyDateOnly = (biltyDate || '').trim().slice(0, 10);
    const endDateOnly = (state.expected_end_at || '').trim().slice(0, 10);
    const endBeforeBiltyError =
        Boolean(biltyDateOnly) &&
        Boolean(endDateOnly) &&
        endDateOnly < biltyDateOnly
            ? 'Expected end date cannot precede the Bilty Date.'
            : null;

    const effectiveDistanceKm = (() => {
        const running = calculateExpectedRunningKm(
            state.planned_starting_odometer,
            state.ending_odometer,
        );
        if (running !== null && running > 0) {
            return running;
        }
        if (routeDistanceKm > 0) {
            return routeDistanceKm;
        }
        return parseNumeric(state.expected_distance) ?? 0;
    })();

    const syncDerived = (patch: Partial<OwnFleetTripPlanningState>) => {
        const next: OwnFleetTripPlanningState = { ...state, ...patch };
        const manualDiesel =
            patch.planned_diesel_manually_set ??
            next.planned_diesel_manually_set;

        if (!manualDiesel) {
            const distForCalc =
                calculateExpectedRunningKm(
                    next.planned_starting_odometer,
                    next.ending_odometer,
                ) ??
                (routeDistanceKm > 0
                    ? routeDistanceKm
                    : (parseNumeric(next.expected_distance) ?? 0));
            const autoDiesel = calculatePlannedDiesel(
                distForCalc > 0 ? distForCalc : null,
                next.planned_mileage_km_per_liter,
            );
            if (autoDiesel !== null) {
                const clamped = Math.min(
                    autoDiesel,
                    LEGACY_PLANNING_LIMITS.maxDieselLiters,
                );
                next.planned_diesel_liters = clamped.toFixed(2);
            }
        }

        const autoBudget = calculateDieselBudget(
            next.planned_diesel_liters,
            next.diesel_rate_per_liter,
        );
        next.diesel_budget = autoBudget !== null ? autoBudget.toFixed(2) : '';

        onChange(next);
    };

    const odoWarn = odometerWarning(
        state.planned_starting_odometer,
        vehicleLastOdometer,
    );
    const tankWarn = dieselTankWarning(
        state.planned_diesel_liters,
        vehicleTankCapacity,
    );

    const hiddenExpectedDistance =
        routeDistanceKm > 0 ? String(routeDistanceKm) : state.expected_distance;

    const formattedRunningMeter =
        vehicleLastOdometer && parseNumeric(vehicleLastOdometer) !== null
            ? `${Math.round(parseNumeric(vehicleLastOdometer) ?? 0).toLocaleString('en-IN')} KM`
            : '—';

    const formattedTankCapacity =
        vehicleTankCapacity && parseNumeric(vehicleTankCapacity) !== null
            ? `${Number(parseNumeric(vehicleTankCapacity)).toFixed(0)} LTR`
            : '—';

    return (
        <div
            className="ownfleet-legacy-root mt-2.5 border-t border-slate-200/80 pt-2.5"
            data-testid="ownfleet-step1-metrics"
        >
            {/* Synchronized backend Trip planning hidden inputs */}
            <input
                type="hidden"
                name="start_at"
                value={biltyDateOnly ? `${biltyDateOnly}T00:00` : ''}
            />
            <input
                type="hidden"
                name="expected_end_at"
                value={endDateOnly ? `${endDateOnly}T23:59` : ''}
            />
            <input
                type="hidden"
                name="expected_distance"
                value={hiddenExpectedDistance}
            />
            <input
                type="hidden"
                name="diesel_budget"
                value={state.diesel_budget}
            />

            <div className="trf-vehicle-info trf-vehicle-info--five trf-vehicle-info--metrics">
                {/* 1. Expected End Date */}
                <div
                    className={cn(
                        'trf-vehicle-info__item trf-vehicle-info__item--editable',
                        (endBeforeBiltyError || errors.expected_end_at) &&
                            'trf-vehicle-info__item--error',
                    )}
                >
                    <div className="trf-vehicle-info__header">
                        <div
                            className="trf-vehicle-info__icon"
                            style={
                                {
                                    '--ic': '#2563eb',
                                    '--bg': '#eff6ff',
                                } as React.CSSProperties
                            }
                        >
                            <Calendar className="size-3.5" aria-hidden />
                        </div>
                        <label
                            htmlFor="trip_expected_end_at"
                            className="trf-vehicle-info__name"
                        >
                            Expected End Date
                        </label>
                    </div>
                    <div className="trf-vehicle-info__value">
                        <input
                            id="trip_expected_end_at"
                            type="date"
                            min={biltyDateOnly || undefined}
                            value={endDateOnly}
                            onChange={(e) => {
                                const val = e.target.value;
                                syncDerived({
                                    expected_end_at: val ? `${val}T23:59` : '',
                                });
                            }}
                            className={cn(
                                'trf-input trf-input--metric',
                                (endBeforeBiltyError ||
                                    errors.expected_end_at) &&
                                    'trf-input--error',
                            )}
                        />
                    </div>
                    <div className="trf-vehicle-info__meta-slot">
                        <div
                            className="trf-vehicle-info__meta"
                            data-testid="trip-start-date-from-bilty"
                        >
                            <span className="trf-vehicle-info__meta-label">
                                Start Date
                            </span>
                            <span className="trf-vehicle-info__meta-val">
                                {biltyDateOnly
                                    ? formatDisplayDate(biltyDateOnly)
                                    : 'Bilty Date'}
                            </span>
                        </div>
                    </div>
                </div>

                {/* 2. Start Meter Reading (optional) */}
                <div
                    className={cn(
                        'trf-vehicle-info__item trf-vehicle-info__item--editable',
                        (odoWarn || errors.planned_starting_odometer) &&
                            'trf-vehicle-info__item--error',
                    )}
                >
                    <div className="trf-vehicle-info__header">
                        <div
                            className="trf-vehicle-info__icon"
                            style={
                                {
                                    '--ic': '#6b7280',
                                    '--bg': '#f3f4f6',
                                } as React.CSSProperties
                            }
                        >
                            <Gauge className="size-3.5" aria-hidden />
                        </div>
                        <label
                            htmlFor="planned_starting_odometer"
                            className="trf-vehicle-info__name"
                        >
                            Start Meter Reading{' '}
                            <span className="trf-vehicle-info__optional">
                                (optional)
                            </span>
                        </label>
                    </div>
                    <div className="trf-vehicle-info__value">
                        <input
                            id="planned_starting_odometer"
                            name="planned_starting_odometer"
                            type="text"
                            inputMode="decimal"
                            placeholder="0"
                            value={state.planned_starting_odometer}
                            onChange={(e) =>
                                syncDerived({
                                    planned_starting_odometer:
                                        sanitizeDecimalDraft(e.target.value),
                                })
                            }
                            onBlur={(e) =>
                                syncDerived({
                                    planned_starting_odometer:
                                        normalizeEditableDecimal(
                                            e.target.value,
                                            1,
                                        ),
                                })
                            }
                            className={cn(
                                'trf-input trf-input--metric',
                                (odoWarn || errors.planned_starting_odometer) &&
                                    'trf-input--error',
                            )}
                        />
                    </div>
                    <div className="trf-vehicle-info__meta-slot">
                        <div className="trf-vehicle-info__meta">
                            <span className="trf-vehicle-info__meta-label">
                                Truck Running Meter
                            </span>
                            <span className="trf-vehicle-info__meta-val">
                                {formattedRunningMeter}
                            </span>
                        </div>
                    </div>
                </div>

                {/* 3. Expected Diesel (LTR) */}
                <div
                    className={cn(
                        'trf-vehicle-info__item trf-vehicle-info__item--editable',
                        (tankWarn || errors.planned_diesel_liters) &&
                            'trf-vehicle-info__item--error',
                    )}
                >
                    <div className="trf-vehicle-info__header">
                        <div
                            className="trf-vehicle-info__icon"
                            style={
                                {
                                    '--ic': '#0d9488',
                                    '--bg': '#f0fdfa',
                                } as React.CSSProperties
                            }
                        >
                            <Fuel className="size-3.5" aria-hidden />
                        </div>
                        <label
                            htmlFor="planned_diesel_liters"
                            className="trf-vehicle-info__name"
                        >
                            Expected Diesel (LTR)
                        </label>
                    </div>
                    <div className="trf-vehicle-info__value">
                        <input
                            id="planned_diesel_liters"
                            name="planned_diesel_liters"
                            type="text"
                            inputMode="decimal"
                            placeholder="0"
                            value={state.planned_diesel_liters}
                            onChange={(e) => {
                                const cleaned = clampNumericInput(
                                    e.target.value,
                                    LEGACY_PLANNING_LIMITS.maxDieselLiters,
                                    2,
                                );
                                syncDerived({
                                    planned_diesel_liters: cleaned,
                                    planned_diesel_manually_set: cleaned !== '',
                                });
                            }}
                            onBlur={(e) => {
                                const cleaned = clampNumericInput(
                                    normalizeEditableDecimal(e.target.value, 2),
                                    LEGACY_PLANNING_LIMITS.maxDieselLiters,
                                    2,
                                );
                                syncDerived({
                                    planned_diesel_liters: cleaned,
                                    planned_diesel_manually_set: cleaned !== '',
                                });
                            }}
                            className={cn(
                                'trf-input trf-input--metric',
                                (tankWarn || errors.planned_diesel_liters) &&
                                    'trf-input--error',
                            )}
                        />
                    </div>
                    <div className="trf-vehicle-info__meta-slot">
                        <div className="trf-vehicle-info__meta">
                            <span className="trf-vehicle-info__meta-label">
                                Fuel Tank Capacity
                            </span>
                            <span className="trf-vehicle-info__meta-val">
                                {formattedTankCapacity}
                            </span>
                        </div>
                    </div>
                </div>

                {/* 4. Diesel Rate (₹/LTR) */}
                <div
                    className={cn(
                        'trf-vehicle-info__item trf-vehicle-info__item--editable',
                        errors.diesel_rate_per_liter &&
                            'trf-vehicle-info__item--error',
                    )}
                >
                    <div className="trf-vehicle-info__header">
                        <div
                            className="trf-vehicle-info__icon"
                            style={
                                {
                                    '--ic': '#be185d',
                                    '--bg': '#fdf2f8',
                                } as React.CSSProperties
                            }
                        >
                            <IndianRupee className="size-3.5" aria-hidden />
                        </div>
                        <label
                            htmlFor="diesel_rate_per_liter"
                            className="trf-vehicle-info__name"
                        >
                            Diesel Rate (₹/LTR)
                        </label>
                    </div>
                    <div className="trf-vehicle-info__value">
                        <input
                            id="diesel_rate_per_liter"
                            name="diesel_rate_per_liter"
                            type="text"
                            inputMode="decimal"
                            placeholder="0.00"
                            disabled={!mayViewFreight}
                            value={
                                mayViewFreight
                                    ? state.diesel_rate_per_liter
                                    : ''
                            }
                            onChange={(e) =>
                                syncDerived({
                                    diesel_rate_per_liter: clampNumericInput(
                                        e.target.value,
                                        LEGACY_PLANNING_LIMITS.maxDieselRate,
                                        2,
                                    ),
                                })
                            }
                            onBlur={(e) =>
                                syncDerived({
                                    diesel_rate_per_liter: clampNumericInput(
                                        normalizeEditableDecimal(
                                            e.target.value,
                                            2,
                                        ),
                                        LEGACY_PLANNING_LIMITS.maxDieselRate,
                                        2,
                                    ),
                                })
                            }
                            className={cn(
                                'trf-input trf-input--metric',
                                errors.diesel_rate_per_liter &&
                                    'trf-input--error',
                            )}
                        />
                    </div>
                    <div className="trf-vehicle-info__meta-slot">
                        {effectiveDistanceKm > 0 ? (
                            <div className="trf-vehicle-info__meta">
                                <span className="trf-vehicle-info__meta-label">
                                    Diesel Est.
                                </span>
                                <span className="trf-vehicle-info__meta-val">
                                    {mayViewFreight && state.diesel_budget
                                        ? `₹${Number(state.diesel_budget).toLocaleString('en-IN')}`
                                        : '—'}
                                </span>
                            </div>
                        ) : null}
                    </div>
                </div>

                {/* 5. Fuel Average (KM/LTR) */}
                <div
                    className={cn(
                        'trf-vehicle-info__item trf-vehicle-info__item--editable',
                        errors.planned_mileage_km_per_liter &&
                            'trf-vehicle-info__item--error',
                    )}
                >
                    <div className="trf-vehicle-info__header">
                        <div
                            className="trf-vehicle-info__icon"
                            style={
                                {
                                    '--ic': '#2563eb',
                                    '--bg': '#eff6ff',
                                } as React.CSSProperties
                            }
                        >
                            <TrendingUp className="size-3.5" aria-hidden />
                        </div>
                        <label
                            htmlFor="planned_mileage_km_per_liter"
                            className="trf-vehicle-info__name"
                        >
                            Fuel Average (KM/LTR)
                        </label>
                    </div>
                    <div className="trf-vehicle-info__value">
                        <input
                            id="planned_mileage_km_per_liter"
                            name="planned_mileage_km_per_liter"
                            type="text"
                            inputMode="decimal"
                            placeholder="0"
                            value={state.planned_mileage_km_per_liter}
                            onChange={(e) =>
                                syncDerived({
                                    planned_mileage_km_per_liter:
                                        clampNumericInput(
                                            e.target.value,
                                            LEGACY_PLANNING_LIMITS.maxMileage,
                                            2,
                                        ),
                                })
                            }
                            onBlur={(e) =>
                                syncDerived({
                                    planned_mileage_km_per_liter:
                                        clampNumericInput(
                                            normalizeEditableDecimal(
                                                e.target.value,
                                                2,
                                            ),
                                            LEGACY_PLANNING_LIMITS.maxMileage,
                                            2,
                                        ),
                                })
                            }
                            className={cn(
                                'trf-input trf-input--metric',
                                errors.planned_mileage_km_per_liter &&
                                    'trf-input--error',
                            )}
                        />
                    </div>
                    <div className="trf-vehicle-info__meta-slot" />
                </div>
            </div>

            <InputError
                message={endBeforeBiltyError ?? errors.expected_end_at}
                className="mt-1"
            />
            <InputError message={errors.planned_starting_odometer} />
            <InputError message={errors.planned_diesel_liters} />
            <InputError message={errors.diesel_rate_per_liter} />
            <InputError message={errors.planned_mileage_km_per_liter} />

            {/* Conditional Legacy Alert Strips */}
            {(licenseAlert || odoWarn || tankWarn) && (
                <div className="mt-2.5 space-y-1.5">
                    {licenseAlert ? (
                        <div
                            role="status"
                            data-testid="driver-license-warning"
                            className={cn(
                                'trf-alert',
                                licenseAlert.level === 'expired'
                                    ? 'trf-alert--danger'
                                    : 'trf-alert--warn',
                            )}
                        >
                            <AlertTriangle className="size-3.5 shrink-0" />
                            <span>{licenseAlert.message}</span>
                        </div>
                    ) : null}
                    {odoWarn ? (
                        <div
                            role="status"
                            data-testid="odometer-warning"
                            className="trf-alert trf-alert--warn"
                        >
                            <AlertTriangle className="size-3.5 shrink-0" />
                            <span>{odoWarn}</span>
                        </div>
                    ) : null}
                    {tankWarn ? (
                        <div
                            role="status"
                            data-testid="diesel-tank-warning"
                            className="trf-alert trf-alert--warn"
                        >
                            <AlertTriangle className="size-3.5 shrink-0" />
                            <span>{tankWarn}</span>
                        </div>
                    ) : null}
                </div>
            )}
        </div>
    );
}
