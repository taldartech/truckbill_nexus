import {
    AlertTriangle,
    Check,
    FileSpreadsheet,
    GitFork,
    Info,
    ListChecks,
    X,
} from 'lucide-react';
import type { ChangeReview } from '@/components/form-confirmation/types';
import type { BiltyGoodsReview } from '@/components/lorry-receipts/bilty-confirmation-dialog';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { formatDisplayDate } from '@/lib/dates';
import { formatAmount } from '@/lib/display-format';
import { parseNumeric } from '@/lib/operational-weight';
import {
    classifyLegLoad,
    type MultiPointGeneratedBiltyPreview,
    type TripType,
} from '@/lib/ownfleet-trip';
import { cn } from '@/lib/utils';

export type OwnFleetRoundTripLegReview = {
    seq: number;
    fromStation: string;
    toStation: string;
    consignor: string;
    consignee: string;
    billingCustomer: string;
    gstPayableBy?: string;
    pickupDate?: string;
    isReturnLeg: boolean;
    isEmptyLeg: boolean;
    goodsLabel: string;
    units?: string;
    actualWeightMt: string;
    chargedWeightMt: string;
    rateType: string;
    rate: string | null;
    freight: number | null;
    mileageKmPerLtr?: string;
    distanceKm: string;
};

export type OwnFleetPlanningConfirmReview = {
    tripType: TripType;
    tripTypeLabel: string;
    assignedDriver: string;
    substituteDriver: string | null;
    startAt: string;
    expectedEndAt: string;
    startingOdometerKm: string;
    endingOdometerKm?: string;
    referenceBy?: string;
    expectedDistanceKm: string;
    fuelLitres: string;
    mileageKmPerLtr: string;
    dieselBudget: string | null;
    driverAdvance: string | null;
    notes: string;
};

export type OwnFleetCreateReview = {
    mode: 'create';
    tripType: TripType;
    biltyNumber: string;
    biltyDate: string;
    customer: string;
    vehicle: string;
    vehicleCapacityMt: string;
    driver: string;
    from: string;
    to: string;
    consignor: string;
    consignee: string;
    goods: BiltyGoodsReview[];
    roundTripLegs: OwnFleetRoundTripLegReview[];
    roundTripClosedLoop: boolean;
    multiPointPickupsSummary: Array<{
        code: string;
        station: string;
        weightMt: string;
        pickupDate: string;
    }>;
    multiPointDropsSummary: Array<{
        code: string;
        station: string;
        weightMt: string;
    }>;
    generatedBilties: MultiPointGeneratedBiltyPreview[];
    totals: {
        actualWeightMt: string;
        chargedWeightMt: string;
        units: string;
        freight: string | null;
        additional: string | null;
        total: string | null;
    };
    planning: OwnFleetPlanningConfirmReview;
    additional: { label: string; value: string }[];
};

export type OwnFleetEditReview = {
    mode: 'edit';
    tripType: TripType;
    tripTypeLabel: string;
    biltyNumber: string;
    biltyDate: string;
    customer: string;
    vehicle: string;
    vehicleCapacityMt?: string;
    driver: string;
    routeLabel: string;
    generatedBiltiesCount: number;
    roundTripLegsCount: number;
    roundTripLegs?: OwnFleetRoundTripLegReview[];
    generatedBilties?: MultiPointGeneratedBiltyPreview[];
    planning?: OwnFleetPlanningConfirmReview;
    totals: {
        actualWeightMt: string;
        chargedWeightMt: string;
        freight: string | null;
        dieselBudget: string | null;
        driverAdvance: string | null;
    };
    changes: ChangeReview[];
};

export type OwnFleetConfirmationReview =
    | OwnFleetCreateReview
    | OwnFleetEditReview;

type SecondaryAction = {
    label: string;
    onClick: () => void;
};

type Props = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    review: OwnFleetConfirmationReview | null;
    processing: boolean;
    errors?: string[];
    onConfirm: () => void;
    secondaryAction?: SecondaryAction;
};

function loadBadgeProps(
    weightMt: string | number,
    capacityMt: string | undefined,
    isEmpty = false,
): { label: string; toneClass: string; bucket: 'full' | 'half' | 'empty' } {
    const info = classifyLegLoad(weightMt, capacityMt, isEmpty);
    if (info.status === 'EMPTY') {
        return {
            label: 'Empty',
            toneClass: 'bg-slate-200 text-slate-700',
            bucket: 'empty',
        };
    }
    if (info.status === 'OVERLOAD') {
        return {
            label: 'Overload',
            toneClass: 'bg-red-100 text-red-800',
            bucket: 'full',
        };
    }
    if (info.status === 'FULL') {
        return {
            label: 'Full Load',
            toneClass: 'bg-emerald-600 text-white',
            bucket: 'full',
        };
    }
    return {
        label: 'Partial',
        toneClass: 'bg-amber-100 text-amber-800',
        bucket: 'half',
    };
}

export function OwnFleetConfirmationDialog({
    open,
    onOpenChange,
    review,
    processing,
    errors = [],
    onConfirm,
    secondaryAction,
}: Props) {
    if (!review) {
        return null;
    }

    const isEdit = review.mode === 'edit';
    const tripType = review.tripType;
    const tripTypeTitle =
        tripType === 'round_trip'
            ? 'Round Trip'
            : tripType === 'multi_point'
              ? 'Multi-Point Trip'
              : 'One Way Trip';

    const planning = review.planning;
    const capacityMt = review.vehicleCapacityMt;
    const roundTripLegs = review.roundTripLegs ?? [];
    const generatedBilties = review.generatedBilties ?? [];

    const legsCount =
        tripType === 'multi_point'
            ? generatedBilties.length
            : roundTripLegs.length;

    let fullCount = 0;
    let halfCount = 0;
    let emptyCount = 0;
    let totalKm = 0;

    if (tripType === 'multi_point') {
        generatedBilties.forEach((b) => {
            const bLoad = loadBadgeProps(b.actualWeightMt, capacityMt, false);
            if (bLoad.bucket === 'full') fullCount += 1;
            else if (bLoad.bucket === 'half') halfCount += 1;
            else emptyCount += 1;
            if (b.distanceKm && b.distanceKm > 0) {
                totalKm += b.distanceKm;
            }
        });
    } else {
        roundTripLegs.forEach((leg) => {
            const bLoad = loadBadgeProps(
                leg.actualWeightMt,
                capacityMt,
                leg.isEmptyLeg,
            );
            if (bLoad.bucket === 'full') fullCount += 1;
            else if (bLoad.bucket === 'half') halfCount += 1;
            else emptyCount += 1;
            const d = parseNumeric(leg.distanceKm) ?? 0;
            if (d > 0) {
                totalKm += d;
            }
        });
    }

    const expectedDistanceNum = parseNumeric(planning?.expectedDistanceKm) ?? 0;
    if (totalKm <= 0 && expectedDistanceNum > 0) {
        totalKm = expectedDistanceNum;
    }

    const freightTotal = parseNumeric(review.totals.freight) ?? 0;
    const dieselExpense =
        parseNumeric(
            review.mode === 'create'
                ? planning?.dieselBudget
                : review.totals.dieselBudget,
        ) ?? 0;
    const estProfit = freightTotal - dieselExpense;
    const mileageNum = parseNumeric(planning?.mileageKmPerLtr) ?? 0;
    const startMeterNum = parseNumeric(planning?.startingOdometerKm);
    const endMeterNum = parseNumeric(planning?.endingOdometerKm);

    const changeForLabel = (label: string) =>
        isEdit
            ? review.changes.find(
                  (c) => c.label.toLowerCase() === label.toLowerCase(),
              )
            : undefined;

    const metaCards = [
        {
            label: 'Bilty Number',
            value: review.biltyNumber,
            accent: true,
            changed: false,
            prev: null as string | null,
        },
        {
            label: 'Trip Type',
            value: tripTypeTitle,
            accent: false,
            changed: Boolean(changeForLabel('Trip Type')),
            prev: changeForLabel('Trip Type')?.previous ?? null,
        },
        {
            label: 'Truck',
            value: review.vehicle,
            accent: true,
            changed: false,
            prev: null,
        },
        {
            label: planning?.substituteDriver
                ? 'Substitute Driver'
                : 'Primary Driver',
            value: review.driver,
            accent: false,
            changed: Boolean(changeForLabel('Driver')),
            prev: changeForLabel('Driver')?.previous ?? null,
        },
        {
            label: 'Customer',
            value: review.customer,
            accent: false,
            changed: Boolean(changeForLabel('Billing Customer')),
            prev: changeForLabel('Billing Customer')?.previous ?? null,
        },
        ...((): Array<{
            label: string;
            value: string;
            accent: boolean;
            changed: boolean;
            prev: string | null;
        }> => {
            const gstChange = changeForLabel('GST Payable By');
            const createGst =
                review.mode === 'create'
                    ? review.additional.find(
                          (item) => item.label === 'GST Payable By',
                      )?.value
                    : undefined;
            const gstValue = gstChange?.next ?? createGst;
            if (!gstValue && !gstChange) {
                return [];
            }

            return [
                {
                    label: 'GST Payable By',
                    value: gstValue || '—',
                    accent: false,
                    changed: Boolean(gstChange),
                    prev: gstChange?.previous ?? null,
                },
            ];
        })(),
        {
            label: 'Reference by',
            value: planning?.referenceBy?.trim() || '—',
            accent: false,
            changed: false,
            prev: null,
        },
        {
            label: 'Start Date',
            value: formatDisplayDate(review.biltyDate) || '—',
            accent: false,
            changed: Boolean(changeForLabel('Trip Start Date')),
            prev: changeForLabel('Trip Start Date')?.previous ?? null,
        },
        {
            label: 'End Date',
            value:
                planning?.expectedEndAt && planning.expectedEndAt !== '—'
                    ? planning.expectedEndAt
                    : '—',
            accent: false,
            changed: Boolean(changeForLabel('Expected End Date')),
            prev: changeForLabel('Expected End Date')?.previous ?? null,
        },
        {
            label: 'Start Meter',
            value:
                startMeterNum !== null
                    ? `${startMeterNum.toLocaleString('en-IN')} km`
                    : '—',
            accent: false,
            changed: Boolean(changeForLabel('Starting Odometer')),
            prev: changeForLabel('Starting Odometer')?.previous ?? null,
        },
        {
            label: 'End Meter',
            value:
                endMeterNum !== null
                    ? `${endMeterNum.toLocaleString('en-IN')} km`
                    : '—',
            accent: false,
            changed: false,
            prev: null,
        },
    ];

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                className="ownfleet-legacy-root flex max-h-[min(94vh,calc(100dvh-2rem))] w-[96vw] flex-col gap-2.5 overflow-hidden p-4 sm:max-w-[1140px]"
                data-testid="confirmation-dialog"
                data-confirmation-size="xl"
            >
                {/* Modal Header matching Legacy TripSaveConfirmModal */}
                <div className="mb-3 flex items-start gap-3">
                    <div className="flex size-9 shrink-0 items-center justify-center rounded-xl bg-emerald-50 text-emerald-600">
                        <FileSpreadsheet className="size-5" aria-hidden />
                    </div>
                    <div className="min-w-0">
                        <DialogTitle className="text-base font-bold text-slate-900">
                            {isEdit
                                ? `Confirm OwnFleet ${review.tripTypeLabel} Update`
                                : `Confirm OwnFleet ${planning?.tripTypeLabel ?? tripTypeTitle} Bilty`}
                        </DialogTitle>
                        <DialogDescription className="mt-0.5 text-xs text-slate-500">
                            Review every detail below before saving.
                        </DialogDescription>
                    </div>
                </div>

                {/* Hidden legacy markers for E2E regression hooks */}
                <span className="sr-only" data-testid="ownfleet-confirm-badge">
                    Own Vehicle
                </span>
                <span
                    className="sr-only"
                    data-testid="ownfleet-confirm-trip-type"
                >
                    {planning?.tripTypeLabel ?? tripTypeTitle}
                </span>

                <div
                    className="min-h-0 flex-1 overflow-y-auto"
                    data-confirmation-body
                >
                    {errors.length > 0 ? (
                        <div className="mb-3 flex items-start gap-2 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-800">
                            <AlertTriangle
                                className="mt-0.5 size-4 shrink-0"
                                aria-hidden
                            />
                            <ul className="list-disc pl-4">
                                {errors.map((err) => (
                                    <li key={err}>{err}</li>
                                ))}
                            </ul>
                        </div>
                    ) : null}

                    {isEdit && review.changes.length > 0 ? (
                        <div className="mb-3 flex items-center gap-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900">
                            <Info className="size-4 shrink-0" aria-hidden />
                            <span>
                                {review.changes.length} field
                                {review.changes.length === 1 ? '' : 's'} updated
                                compared to the saved record.
                            </span>
                        </div>
                    ) : null}

                    {/* 1. Trip details grid */}
                    <div className="tscm__section">
                        <div className="tscm__section-head">
                            <Info
                                className="size-3.5 text-slate-500"
                                aria-hidden
                            />
                            <span>Trip details</span>
                        </div>
                        <div className="tscm__meta">
                            {metaCards.map((item) => (
                                <div
                                    key={item.label}
                                    className={cn(
                                        'tscm__meta-item',
                                        item.changed &&
                                            'tscm__meta-item--changed',
                                    )}
                                >
                                    <span className="tscm__meta-label">
                                        {item.label}
                                    </span>
                                    <span
                                        className={cn(
                                            'tscm__meta-value',
                                            item.accent &&
                                                'tscm__meta-value--accent',
                                        )}
                                    >
                                        {item.value}
                                    </span>
                                    {item.changed && item.prev ? (
                                        <div className="mt-0.5 text-[11px] text-slate-400 line-through">
                                            {item.prev}
                                        </div>
                                    ) : null}
                                </div>
                            ))}
                        </div>
                    </div>

                    {/* 2. Route stops table */}
                    <div
                        className="tscm__section"
                        data-testid={
                            tripType === 'multi_point'
                                ? 'ownfleet-confirm-multi-point'
                                : tripType === 'round_trip'
                                  ? 'ownfleet-confirm-round-trip'
                                  : 'ownfleet-confirm-one-way'
                        }
                    >
                        <div className="tscm__section-head">
                            {tripType === 'multi_point' ? (
                                <GitFork
                                    className="size-3.5 text-slate-500"
                                    aria-hidden
                                />
                            ) : (
                                <ListChecks
                                    className="size-3.5 text-slate-500"
                                    aria-hidden
                                />
                            )}
                            <span>Route stops ({legsCount})</span>
                        </div>
                        <div className="tscm__table-wrap">
                            <table
                                className="tscm__table"
                                data-testid={
                                    tripType === 'multi_point'
                                        ? 'ownfleet-multi-point-bilties-table'
                                        : tripType === 'round_trip'
                                          ? 'ownfleet-round-trip-legs-table'
                                          : 'ownfleet-one-way-legs-table'
                                }
                            >
                                <thead>
                                    <tr>
                                        <th>#</th>
                                        <th>From → To</th>
                                        <th>Customer</th>
                                        <th>Pickup</th>
                                        <th>Goods</th>
                                        <th>Units</th>
                                        <th>Weight</th>
                                        <th>Rate</th>
                                        <th>Freight</th>
                                        <th>Mileage</th>
                                        <th>Distance</th>
                                        <th>Load</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {tripType === 'multi_point'
                                        ? generatedBilties.map((b, idx) => {
                                              const badge = loadBadgeProps(
                                                  b.actualWeightMt,
                                                  capacityMt,
                                                  false,
                                              );
                                              return (
                                                  <tr
                                                      key={`${b.pickupCode}-${b.dropCode}-${idx}`}
                                                  >
                                                      <td>{idx + 1}</td>
                                                      <td className="font-semibold text-slate-800">
                                                          {b.fromStationName} →{' '}
                                                          {b.toStationName}{' '}
                                                          <span className="text-[11px] font-normal text-slate-500">
                                                              ({b.pickupCode}→
                                                              {b.dropCode})
                                                          </span>
                                                      </td>
                                                      <td>
                                                          <span className="inline-block max-w-[140px] truncate align-bottom">
                                                              {review.customer}
                                                          </span>
                                                          {b.gstPayableBy ? (
                                                              <div className="mt-0.5 text-[11px] text-slate-500">
                                                                  GST:{' '}
                                                                  {
                                                                      b.gstPayableBy
                                                                  }
                                                              </div>
                                                          ) : null}
                                                      </td>
                                                      <td>
                                                          {formatDisplayDate(
                                                              review.biltyDate,
                                                          )}
                                                      </td>
                                                      <td>—</td>
                                                      <td>—</td>
                                                      <td>
                                                          {Number(
                                                              b.actualWeightMt.toFixed(
                                                                  3,
                                                              ),
                                                          )}
                                                      </td>
                                                      <td>
                                                          {formatAmount(b.rate)}
                                                      </td>
                                                      <td>
                                                          <span className="tscm__amount">
                                                              {formatAmount(
                                                                  b.freightAmount,
                                                              )}
                                                          </span>
                                                      </td>
                                                      <td>
                                                          {mileageNum > 0
                                                              ? `${mileageNum} KM/LTR`
                                                              : '—'}
                                                      </td>
                                                      <td>
                                                          {b.distanceKm
                                                              ? `${b.distanceKm} km`
                                                              : '—'}
                                                      </td>
                                                      <td>
                                                          <span
                                                              className={cn(
                                                                  'inline-flex rounded px-2 py-0.5 text-[11px] font-semibold',
                                                                  badge.toneClass,
                                                              )}
                                                          >
                                                              {badge.label}
                                                          </span>
                                                      </td>
                                                  </tr>
                                              );
                                          })
                                        : roundTripLegs.map((leg) => {
                                              const badge = loadBadgeProps(
                                                  leg.actualWeightMt,
                                                  capacityMt,
                                                  leg.isEmptyLeg,
                                              );
                                              const distNum =
                                                  parseNumeric(
                                                      leg.distanceKm,
                                                  ) ?? 0;
                                              const legMil =
                                                  parseNumeric(
                                                      leg.mileageKmPerLtr,
                                                  ) ?? mileageNum;
                                              return (
                                                  <tr key={leg.seq}>
                                                      <td>{leg.seq}</td>
                                                      <td className="font-semibold text-slate-800">
                                                          {leg.fromStation} →{' '}
                                                          {leg.toStation}
                                                      </td>
                                                      <td>
                                                          <span className="inline-block max-w-[140px] truncate align-bottom">
                                                              {leg.isEmptyLeg
                                                                  ? '—'
                                                                  : leg.billingCustomer}
                                                          </span>
                                                          {!leg.isEmptyLeg &&
                                                          leg.gstPayableBy ? (
                                                              <div className="mt-0.5 text-[11px] text-slate-500">
                                                                  GST:{' '}
                                                                  {
                                                                      leg.gstPayableBy
                                                                  }
                                                              </div>
                                                          ) : null}
                                                      </td>
                                                      <td>
                                                          {leg.pickupDate
                                                              ? formatDisplayDate(
                                                                    leg.pickupDate,
                                                                )
                                                              : formatDisplayDate(
                                                                    review.biltyDate,
                                                                )}
                                                      </td>
                                                      <td>
                                                          {leg.isEmptyLeg
                                                              ? '—'
                                                              : leg.goodsLabel ||
                                                                '—'}
                                                      </td>
                                                      <td>
                                                          {leg.isEmptyLeg
                                                              ? '—'
                                                              : leg.units ||
                                                                '0'}
                                                      </td>
                                                      <td>
                                                          {leg.isEmptyLeg
                                                              ? '0'
                                                              : leg.actualWeightMt}
                                                      </td>
                                                      <td>
                                                          {leg.isEmptyLeg ||
                                                          leg.rate === null
                                                              ? '₹0.00'
                                                              : formatAmount(
                                                                    leg.rate,
                                                                )}
                                                      </td>
                                                      <td>
                                                          <span className="tscm__amount">
                                                              {leg.freight ===
                                                              null
                                                                  ? 'Restricted'
                                                                  : formatAmount(
                                                                        leg.freight,
                                                                    )}
                                                          </span>
                                                      </td>
                                                      <td>
                                                          {legMil > 0
                                                              ? `${legMil} KM/LTR`
                                                              : '0 KM/LTR'}
                                                      </td>
                                                      <td>
                                                          {distNum > 0
                                                              ? `${distNum} km`
                                                              : '—'}
                                                      </td>
                                                      <td>
                                                          <span
                                                              className={cn(
                                                                  'inline-flex rounded px-2 py-0.5 text-[11px] font-semibold',
                                                                  badge.toneClass,
                                                              )}
                                                          >
                                                              {badge.label}
                                                          </span>
                                                      </td>
                                                  </tr>
                                              );
                                          })}
                                </tbody>
                            </table>
                        </div>
                    </div>

                    {/* 3. Bottom 8 Metric Boxes */}
                    <div className="tscm__totals">
                        <div className="tscm__total">
                            <span className="tscm__total-label">Full</span>
                            <strong>{fullCount}</strong>
                        </div>
                        <div className="tscm__total">
                            <span className="tscm__total-label">Half</span>
                            <strong>{halfCount}</strong>
                        </div>
                        <div className="tscm__total">
                            <span className="tscm__total-label">Empty</span>
                            <strong>{emptyCount}</strong>
                        </div>
                        <div className="tscm__total">
                            <span className="tscm__total-label">Total KM</span>
                            <strong>
                                {totalKm > 0
                                    ? Number(totalKm.toFixed(1)).toLocaleString(
                                          'en-IN',
                                      )
                                    : '0'}
                            </strong>
                        </div>
                        <div className="tscm__total">
                            <span className="tscm__total-label">Mileage</span>
                            <strong>
                                {mileageNum > 0
                                    ? `${mileageNum} KM/LTR`
                                    : '0 KM/LTR'}
                            </strong>
                        </div>
                        <div className="tscm__total">
                            <span className="tscm__total-label">Freight</span>
                            <strong>
                                {review.totals.freight === null
                                    ? 'Restricted'
                                    : formatAmount(freightTotal)}
                            </strong>
                        </div>
                        <div className="tscm__total">
                            <span className="tscm__total-label">Expenses</span>
                            <strong>
                                {review.totals.freight === null
                                    ? 'Restricted'
                                    : formatAmount(dieselExpense)}
                            </strong>
                        </div>
                        <div className="tscm__total tscm__total--profit">
                            <span className="tscm__total-label">
                                Est. Profit
                            </span>
                            <strong>
                                {review.totals.freight === null
                                    ? 'Restricted'
                                    : formatAmount(estProfit)}
                            </strong>
                        </div>
                    </div>
                </div>

                {/* Footer Actions: Cancel | Save & Manage Expenses | Yes, Save Bilty */}
                <div className="mt-4 flex flex-wrap items-center justify-center gap-2.5 border-t border-slate-200 pt-3">
                    <button
                        type="button"
                        disabled={processing}
                        onClick={() => onOpenChange(false)}
                        className="inline-flex h-9 items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-4 text-xs font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-50"
                    >
                        <X className="size-3.5" aria-hidden />
                        <span>Cancel</span>
                    </button>

                    {secondaryAction ? (
                        <button
                            type="button"
                            disabled={processing}
                            onClick={secondaryAction.onClick}
                            className="inline-flex h-9 items-center gap-1.5 rounded-lg bg-[#198754] px-4 text-xs font-semibold text-white shadow-xs hover:bg-[#146c43] disabled:opacity-50"
                        >
                            <span>{secondaryAction.label}</span>
                        </button>
                    ) : null}

                    <button
                        type="button"
                        disabled={processing}
                        onClick={onConfirm}
                        data-testid="ownfleet-confirm-submit"
                        className="inline-flex h-9 items-center gap-1.5 rounded-lg border border-blue-600 bg-white px-4 text-xs font-semibold text-blue-600 hover:bg-blue-50 disabled:opacity-50"
                    >
                        <Check className="size-3.5" aria-hidden />
                        <span>
                            {processing
                                ? 'Saving…'
                                : isEdit
                                  ? 'Yes, Update Bilty'
                                  : 'Yes, Save Bilty'}
                        </span>
                    </button>
                </div>
            </DialogContent>
        </Dialog>
    );
}
