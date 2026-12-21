import {
    ChevronDown,
    CornerDownLeft,
    Home,
    Plus,
    RotateCcw,
    Route,
    X,
} from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { EwaybillLookup } from '@/components/ewaybill/ewaybill-lookup';
import InputError from '@/components/input-error';
import {
    SearchableCombobox,
    type ComboboxOption,
} from '@/components/searchable-combobox';
import {
    SearchablePartySelect,
    type PartyOption,
} from '@/components/searchable-party-select';
import { computeFreightPreview, masterHsnCode } from '@/lib/bilty-goods';
import { GoodsHsnField } from '@/components/bilty/goods-hsn-field';
import {
    GstPayableByFields,
    type GstPayableByOption,
} from '@/components/bilty/gst-payable-by-fields';
import { formatAmount } from '@/lib/display-format';
import {
    mtToKg,
    normalizeEditableDecimal,
    parseNumeric,
    sanitizeDecimalDraft,
} from '@/lib/operational-weight';
import {
    classifyLegLoad,
    emptyRoundTripLeg,
    roundTripLegBillingCustomerId,
    summarizeRoundTripLegs,
    syncRoundTripLegGoods,
    type RoundTripLegDraft,
} from '@/lib/ownfleet-trip';
import { cn } from '@/lib/utils';

type NamedOption = { id: string; name: string; hsn_code?: string | null };

type Props = {
    legs: RoundTripLegDraft[];
    onChangeLegs: (next: RoundTripLegDraft[]) => void;
    stations: NamedOption[];
    consignors: PartyOption[];
    consignees: PartyOption[];
    billingCustomers: PartyOption[];
    outwardBillingCustomerId: string;
    tripType: 'one_way' | 'round_trip';
    onRequestReturnToSource?: () => void;
    goodsTypes: NamedOption[];
    truckCapacityMt?: string | null;
    defaultPickupDate: string;
    mayViewFreight: boolean;
    canQuickCreateStations?: boolean;
    canQuickCreateCatalogues?: boolean;
    onQuickCreateStation?: (onCreatedId: (stationId: string) => void) => void;
    onQuickCreateCatalogue?: (
        kind: 'goods' | 'package',
        onCreatedId: (itemId: string) => void,
    ) => void;
    partiesOptionsUrl?: string | null;
    partiesStoreUrl?: string | null;
    partiesCreateUrl?: string | null;
    gstPayableByOptions?: GstPayableByOption[];
    errors: Record<string, string | undefined>;
};

export function OwnFleetRouteStopsSection({
    legs,
    onChangeLegs,
    stations,
    consignors,
    consignees,
    billingCustomers,
    outwardBillingCustomerId,
    tripType,
    onRequestReturnToSource,
    goodsTypes,
    truckCapacityMt,
    defaultPickupDate,
    mayViewFreight,
    canQuickCreateStations = false,
    canQuickCreateCatalogues = false,
    onQuickCreateStation,
    onQuickCreateCatalogue,
    partiesOptionsUrl,
    partiesStoreUrl,
    partiesCreateUrl,
    gstPayableByOptions = [],
    errors,
}: Props) {
    const [expandedKey, setExpandedKey] = useState<string>(
        () => legs[0]?._key ?? '',
    );
    const [stopWiseCustomerOpen, setStopWiseCustomerOpen] = useState<
        Record<string, boolean>
    >(() => {
        const init: Record<string, boolean> = {};
        legs.forEach((leg) => {
            if (leg.billing_customer_party_id !== '') {
                init[leg._key] = true;
            }
        });
        return init;
    });

    const summary = summarizeRoundTripLegs(legs, truckCapacityMt);
    const stationName = (id: string) =>
        stations.find((s) => s.id === id)?.name || '—';
    const customerName = (id: string) =>
        billingCustomers.find((c) => c.id === id)?.name ||
        'Receipt Billing Customer';

    const updateLeg = (index: number, patch: Partial<RoundTripLegDraft>) => {
        const next = legs.map((leg, i) => {
            if (i !== index) {
                return leg;
            }
            const merged = { ...leg, ...patch };
            if (
                patch.actual_weight !== undefined &&
                !merged.charged_weight_touched
            ) {
                merged.charged_weight = patch.actual_weight;
            }
            return merged;
        });

        // Chain Source -> Stop 1 -> Stop 2 ... -> Source
        const rechained = next.map((leg, idx) => {
            if (idx === 0) {
                return leg;
            }
            const prev = next[idx - 1];
            const isClosingReturn =
                tripType === 'round_trip' && idx === next.length - 1;
            return {
                ...leg,
                from_station_id: prev.to_station_id,
                ...(isClosingReturn && next[0]?.from_station_id
                    ? {
                          to_station_id: next[0].from_station_id,
                          is_return_leg: true,
                      }
                    : { is_return_leg: false }),
            };
        });

        onChangeLegs(rechained);
    };

    const handleSourceStationChange = (stationId: string) => {
        const next = legs.map((leg, idx) => {
            if (idx === 0) {
                return { ...leg, from_station_id: stationId };
            }
            if (tripType === 'round_trip' && idx === legs.length - 1) {
                return {
                    ...leg,
                    to_station_id: stationId,
                    is_return_leg: true,
                };
            }
            return leg;
        });
        onChangeLegs(next);
    };

    const handleAddStop = () => {
        if (tripType === 'one_way') {
            const lastLeg = legs[legs.length - 1];
            const added = emptyRoundTripLeg(defaultPickupDate, {
                from_station_id: lastLeg?.to_station_id ?? '',
                to_station_id: '',
                pickup_date: lastLeg?.pickup_date || defaultPickupDate,
                is_return_leg: false,
                is_empty_leg: false,
            });
            onChangeLegs([...legs, added]);
            setExpandedKey(added._key);
            return;
        }

        // Round Trip: insert before the closing return leg
        if (legs.length < 2) {
            const added = emptyRoundTripLeg(defaultPickupDate, {
                from_station_id: legs[0]?.to_station_id ?? '',
                to_station_id: legs[0]?.from_station_id ?? '',
                pickup_date: defaultPickupDate,
                is_return_leg: true,
                is_empty_leg: true,
            });
            onChangeLegs([...legs, added]);
            setExpandedKey(added._key);
            return;
        }

        const returnIndex = legs.length - 1;
        const beforeReturn = legs.slice(0, returnIndex);
        const returnLeg = legs[returnIndex];
        const prevTo =
            beforeReturn[beforeReturn.length - 1]?.to_station_id ?? '';
        const newMidLeg = emptyRoundTripLeg(defaultPickupDate, {
            from_station_id: prevTo,
            to_station_id: '',
            pickup_date: defaultPickupDate,
            is_return_leg: false,
            is_empty_leg: false,
        });
        const next = [
            ...beforeReturn.map((l) => ({ ...l, is_return_leg: false })),
            newMidLeg,
            {
                ...returnLeg,
                from_station_id: newMidLeg.to_station_id,
                is_return_leg: true,
            },
        ];
        onChangeLegs(next);
        setExpandedKey(newMidLeg._key);
    };

    const handleReturnToSource = () => {
        if (tripType === 'one_way') {
            if (onRequestReturnToSource) {
                onRequestReturnToSource();
            }
            return;
        }
        const originId = legs[0]?.from_station_id ?? '';
        if (!originId || legs.length === 0) {
            return;
        }
        const lastIndex = legs.length - 1;
        const lastLeg = legs[lastIndex];
        if (lastIndex === 0 || lastLeg.to_station_id !== originId) {
            if (lastIndex >= 1 && lastLeg.is_return_leg) {
                onChangeLegs(
                    legs.map((l, idx) =>
                        idx === lastIndex
                            ? {
                                  ...l,
                                  to_station_id: originId,
                                  is_return_leg: true,
                              }
                            : l,
                    ),
                );
                return;
            }
            const returnStop = emptyRoundTripLeg(defaultPickupDate, {
                from_station_id: lastLeg.to_station_id,
                to_station_id: originId,
                pickup_date: lastLeg.pickup_date || defaultPickupDate,
                is_return_leg: true,
                is_empty_leg: true,
            });
            onChangeLegs([
                ...legs.map((l) => ({ ...l, is_return_leg: false })),
                returnStop,
            ]);
            setExpandedKey(returnStop._key);
            toast.info('Return to source added (empty load).');
        }
    };

    const removeLeg = (index: number) => {
        const minLegs = tripType === 'one_way' ? 1 : 2;
        if (legs.length <= minLegs || index === 0) {
            return;
        }
        const filtered = legs.filter((_, i) => i !== index);
        const rechained = filtered.map((leg, idx) => ({
            ...leg,
            from_station_id:
                idx > 0 ? filtered[idx - 1].to_station_id : leg.from_station_id,
            is_return_leg:
                tripType === 'round_trip' && idx === filtered.length - 1,
        }));
        onChangeLegs(rechained);
        if (!rechained.some((l) => l._key === expandedKey)) {
            setExpandedKey(rechained[0]?._key ?? '');
        }
    };

    const firstFrom = legs[0]?.from_station_id ?? '';
    const firstTo = legs[0]?.to_station_id ?? '';
    const returnDisabled =
        tripType === 'round_trip' && summary.isClosedLoop && Boolean(firstFrom);

    const stationComboboxOptions: ComboboxOption[] = stations.map(
        (station) => ({
            id: station.id,
            label: station.name,
        }),
    );

    const renderStationSelect = (
        id: string,
        name: string | undefined,
        label: string,
        value: string,
        onChange: (val: string) => void,
        disabled = false,
        onAdd?: () => void,
    ) => (
        <SearchableCombobox
            id={id}
            name={name ?? ''}
            label={label}
            options={stationComboboxOptions}
            value={value}
            onValueChange={onChange}
            required={!disabled}
            disabled={disabled}
            clearable={false}
            placeholder="Search and select station..."
            emptyMessage="No stations available."
            addAction={
                onAdd
                    ? {
                          label: 'Add',
                          onClick: onAdd,
                      }
                    : undefined
            }
        />
    );

    const renderStopCard = (leg: RoundTripLegDraft, index: number) => {
        const isFirst = index === 0;
        const isLast = index === legs.length - 1;
        const isExpanded = expandedKey === leg._key || legs.length === 1;
        const loadBadge = classifyLegLoad(
            leg.actual_weight,
            truckCapacityMt,
            leg.is_empty_leg,
        );
        const useRate = leg.freight_rate_type !== 'fixed_amount';
        const legFreight = leg.is_empty_leg
            ? 0
            : (computeFreightPreview(leg) ?? 0);
        const legCustomerId = roundTripLegBillingCustomerId(
            leg,
            isLast,
            outwardBillingCustomerId,
        );
        const isStopCustomerCustom =
            (tripType === 'round_trip' || tripType === 'one_way') &&
            !leg.is_empty_leg &&
            (Boolean(stopWiseCustomerOpen[leg._key]) ||
                leg.billing_customer_party_id !== '');

        const stopLoadPillClass =
            loadBadge.status === 'FULL'
                ? 'trf-pill--green'
                : loadBadge.status === 'OVERLOAD'
                  ? 'trf-pill--red'
                  : loadBadge.status === 'HALF'
                    ? 'trf-pill--blue'
                    : 'trf-pill--gray';

        const stopLoadText =
            loadBadge.status === 'FULL'
                ? 'Load Type: Full Load'
                : loadBadge.status === 'OVERLOAD'
                  ? 'Load Type: Overload'
                  : loadBadge.status === 'HALF'
                    ? 'Load Type: Partial Load'
                    : 'Load Type: Empty';

        return (
            <div
                className="trf-leg__card"
                data-testid={`round-trip-leg-${index}`}
            >
                {/* Hidden serialized backend payload inputs */}
                <input
                    type="hidden"
                    name={`route_legs[${index}][from_station_id]`}
                    value={leg.from_station_id}
                />
                {tripType === 'round_trip' && isLast ? (
                    <input
                        type="hidden"
                        name={`route_legs[${index}][to_station_id]`}
                        value={legs[0]?.from_station_id ?? ''}
                    />
                ) : null}
                <input
                    type="hidden"
                    name={`route_legs[${index}][is_return_leg]`}
                    value={tripType === 'round_trip' && isLast ? '1' : '0'}
                />
                <input
                    type="hidden"
                    name={`route_legs[${index}][is_empty_leg]`}
                    value={leg.is_empty_leg ? '1' : '0'}
                />
                <input
                    type="hidden"
                    name={`route_legs[${index}][actual_weight]`}
                    value={mtToKg(leg.actual_weight)}
                />
                <input
                    type="hidden"
                    name={`route_legs[${index}][charged_weight]`}
                    value={mtToKg(leg.actual_weight)}
                />
                <input
                    type="hidden"
                    name={`route_legs[${index}][freight_rate_type]`}
                    value={leg.freight_rate_type}
                />
                <input
                    type="hidden"
                    name={`route_legs[${index}][rate_semantics]`}
                    value={leg.rate_semantics || 'weight_mt'}
                />
                <input
                    type="hidden"
                    name={`route_legs[${index}][freight_rate]`}
                    value={leg.freight_rate}
                />
                <input
                    type="hidden"
                    name={`route_legs[${index}][goods_description]`}
                    value={leg.goods_description}
                />

                {/* Accordion Header */}
                <div
                    role="button"
                    tabIndex={0}
                    onClick={() =>
                        setExpandedKey((cur) =>
                            cur === leg._key ? '' : leg._key,
                        )
                    }
                    onKeyDown={(e) => {
                        if (e.key === 'Enter' || e.key === ' ') {
                            e.preventDefault();
                            setExpandedKey((cur) =>
                                cur === leg._key ? '' : leg._key,
                            );
                        }
                    }}
                    className={cn(
                        'trf-leg__summary',
                        !isExpanded && 'trf-leg__summary--collapsed',
                    )}
                >
                    <div className="trf-leg__summary-main">
                        <span className="trf-leg__summary-stop">
                            Stop {index + 1}
                        </span>
                        <span className="trf-leg__summary-sep">·</span>
                        <span className="font-semibold text-slate-800">
                            {stationName(leg.from_station_id)} →{' '}
                            {stationName(leg.to_station_id)}
                        </span>
                        <span className={cn('trf-pill', stopLoadPillClass)}>
                            {stopLoadText}
                        </span>
                        <span className="trf-leg__summary-sep">·</span>
                        <span className="truncate text-slate-600">
                            {leg.is_empty_leg
                                ? 'Empty run'
                                : customerName(legCustomerId)}
                        </span>
                    </div>

                    <div className="trf-leg__summary-meta">
                        {tripType === 'round_trip' && !isFirst ? (
                            <label
                                className="inline-flex cursor-pointer items-center gap-1 rounded border border-slate-200 bg-white px-2 py-0.5 text-[11px] font-medium text-slate-700"
                                onClick={(e) => e.stopPropagation()}
                            >
                                <input
                                    type="checkbox"
                                    data-testid={`round-trip-leg-${index}-empty-toggle`}
                                    checked={leg.is_empty_leg}
                                    onChange={(e) =>
                                        updateLeg(index, {
                                            is_empty_leg: e.target.checked,
                                        })
                                    }
                                />
                                Empty
                            </label>
                        ) : null}
                        <span
                            className={cn(
                                'trf-leg__summary-freight',
                                (leg.is_empty_leg || legFreight <= 0) &&
                                    'is-empty',
                            )}
                        >
                            {!mayViewFreight
                                ? 'Restricted'
                                : leg.is_empty_leg || legFreight <= 0
                                  ? 'No freight'
                                  : formatAmount(legFreight)}
                        </span>
                        <ChevronDown
                            className={cn(
                                'size-4 text-slate-400 transition-transform',
                                isExpanded && 'rotate-180',
                            )}
                            aria-hidden
                        />
                    </div>
                </div>

                {/* Accordion Body — stay mounted with .hidden when collapsed so FormData always captures all legs */}
                <div className={cn(!isExpanded && 'hidden')}>
                    <div className="trf-leg__fields">
                        {/* Row 1 Col 1: Customer / Stop-wise Customer */}
                        <div
                            className="trf-lf self-start"
                            data-testid={`round-trip-segment-${index}-billing-customer`}
                        >
                            <div className="trf-field-head mb-1.5">
                                {(tripType === 'round_trip' ||
                                    tripType === 'one_way') &&
                                !leg.is_empty_leg ? (
                                    <button
                                        type="button"
                                        className={cn(
                                            'trf-switch-pill',
                                            isStopCustomerCustom && 'is-on',
                                        )}
                                        onClick={() => {
                                            const nextOpen =
                                                !isStopCustomerCustom;
                                            setStopWiseCustomerOpen((cur) => ({
                                                ...cur,
                                                [leg._key]: nextOpen,
                                            }));
                                            if (!nextOpen) {
                                                updateLeg(index, {
                                                    billing_customer_party_id:
                                                        '',
                                                    billing_customer_name: '',
                                                });
                                            }
                                        }}
                                    >
                                        <span className="trf-switch-pill__track">
                                            <span className="trf-switch-pill__thumb" />
                                        </span>
                                        <span>
                                            Stop-wise Customer
                                            <span className="trf-pf__req">
                                                *
                                            </span>
                                        </span>
                                    </button>
                                ) : (
                                    <span className="trf-lf__lbl">
                                        Customer
                                    </span>
                                )}
                                {isStopCustomerCustom && partiesCreateUrl && (
                                    <a
                                        href={partiesCreateUrl}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="ml-auto shrink-0 text-xs font-semibold whitespace-nowrap text-emerald-600 hover:text-emerald-700"
                                    >
                                        + Add
                                    </a>
                                )}
                            </div>

                            {isStopCustomerCustom ? (
                                <div className="[&>div>div:first-child]:hidden">
                                    <SearchablePartySelect
                                        id={`leg_${index}_billing_customer`}
                                        name={`route_legs[${index}][billing_customer_party_id]`}
                                        label=""
                                        options={billingCustomers}
                                        searchUrl={partiesOptionsUrl}
                                        role="customer"
                                        value={leg.billing_customer_party_id}
                                        onValueChange={(nextId) => {
                                            const match = billingCustomers.find(
                                                (c) => c.id === nextId,
                                            );
                                            updateLeg(index, {
                                                billing_customer_party_id:
                                                    nextId,
                                                billing_customer_name:
                                                    match?.name ?? '',
                                            });
                                        }}
                                        onPartyChange={(party) => {
                                            if (party) {
                                                updateLeg(index, {
                                                    billing_customer_party_id:
                                                        party.id,
                                                    billing_customer_name:
                                                        party.name,
                                                });
                                            }
                                        }}
                                        emptyMessage="Select customer..."
                                    />
                                </div>
                            ) : (
                                <>
                                    <input
                                        type="hidden"
                                        name={`route_legs[${index}][billing_customer_party_id]`}
                                        value={
                                            leg.is_empty_leg
                                                ? ''
                                                : outwardBillingCustomerId
                                        }
                                    />
                                    <div
                                        className="trf-same-cust"
                                        title={customerName(
                                            outwardBillingCustomerId,
                                        )}
                                    >
                                        {leg.is_empty_leg
                                            ? 'No billing (Empty leg)'
                                            : customerName(
                                                  outwardBillingCustomerId,
                                              )}
                                    </div>
                                </>
                            )}
                        </div>

                        {/* Row 1 Col 2: Consignor (From) */}
                        <div className="trf-lf">
                            <SearchablePartySelect
                                id={`leg_${index}_consignor`}
                                name={`route_legs[${index}][consignor_party_id]`}
                                label="Consignor (From)"
                                options={consignors}
                                searchUrl={partiesOptionsUrl}
                                role="consignor"
                                createStoreUrl={partiesStoreUrl}
                                createHref={partiesCreateUrl}
                                createLabel="Add"
                                createRole="consignor"
                                value={leg.consignor_party_id}
                                disabled={leg.is_empty_leg}
                                onValueChange={(nextId) =>
                                    updateLeg(index, {
                                        consignor_party_id: nextId,
                                    })
                                }
                                emptyMessage="Select consignor"
                            />
                        </div>

                        {/* Row 1 Col 3: Consignee (To) */}
                        <div className="trf-lf">
                            <SearchablePartySelect
                                id={`leg_${index}_consignee`}
                                name={`route_legs[${index}][consignee_party_id]`}
                                label="Consignee (To)"
                                options={consignees}
                                searchUrl={partiesOptionsUrl}
                                role="consignee"
                                createStoreUrl={partiesStoreUrl}
                                createHref={partiesCreateUrl}
                                createLabel="Add"
                                createRole="consignee"
                                value={leg.consignee_party_id}
                                disabled={leg.is_empty_leg}
                                onValueChange={(nextId) =>
                                    updateLeg(index, {
                                        consignee_party_id: nextId,
                                    })
                                }
                                emptyMessage="Select consignee"
                            />
                        </div>

                        {!leg.is_empty_leg &&
                        (tripType === 'round_trip' ||
                            legs.findIndex((item) => !item.is_empty_leg) ===
                                index) ? (
                            <div
                                className="trf-lf col-span-full"
                                data-testid={`round-trip-segment-${index}-gst-payable-by`}
                            >
                                <GstPayableByFields
                                    applicable
                                    visible
                                    options={gstPayableByOptions}
                                    selection={
                                        leg.gst_payable_by_selection ||
                                        'automatic'
                                    }
                                    partyId={leg.gst_payable_by_party_id}
                                    searchUrl={partiesOptionsUrl}
                                    selectionName={`route_legs[${index}][gst_payable_by_selection]`}
                                    partyName={`route_legs[${index}][gst_payable_by_party_id]`}
                                    idPrefix={`leg_${index}_gst_payable_by`}
                                    errors={{
                                        [`route_legs[${index}][gst_payable_by_selection]`]:
                                            errors[
                                                `route_legs.${index}.gst_payable_by_selection`
                                            ] ?? '',
                                        [`route_legs[${index}][gst_payable_by_party_id]`]:
                                            errors[
                                                `route_legs.${index}.gst_payable_by_party_id`
                                            ] ?? '',
                                    }}
                                    onSelectionChange={(next) =>
                                        updateLeg(index, {
                                            gst_payable_by_selection: next,
                                            gst_payable_by_party_id:
                                                next === 'other'
                                                    ? leg.gst_payable_by_party_id
                                                    : '',
                                            gst_payable_by_party_name:
                                                next === 'other'
                                                    ? leg.gst_payable_by_party_name
                                                    : '',
                                        })
                                    }
                                    onPartyChange={(nextId) =>
                                        updateLeg(index, {
                                            gst_payable_by_party_id: nextId,
                                        })
                                    }
                                    onPartySelected={(party) =>
                                        updateLeg(index, {
                                            gst_payable_by_party_id:
                                                party?.id ?? '',
                                            gst_payable_by_party_name:
                                                party?.name ?? '',
                                        })
                                    }
                                />
                            </div>
                        ) : null}

                        {/* Row 1 Col 4: Pickup Date */}
                        <div className="trf-lf">
                            <div className="trf-field-head">
                                <label
                                    htmlFor={`leg_${index}_pickup_date`}
                                    className="trf-lf__lbl"
                                >
                                    Pickup Date
                                    <span className="trf-pf__req">*</span>
                                </label>
                            </div>
                            <input
                                id={`leg_${index}_pickup_date`}
                                name={`route_legs[${index}][pickup_date]`}
                                type="date"
                                value={leg.pickup_date}
                                onChange={(e) =>
                                    updateLeg(index, {
                                        pickup_date: e.target.value,
                                    })
                                }
                                className="trf-input"
                            />
                        </div>

                        {/* Row 2: Exact 6-column Cargo Strip */}
                        <div className="trf-leg__cargo-row">
                            {/* 1. Goods Type* */}
                            <div className="trf-lf">
                                <SearchableCombobox
                                    id={`leg_${index}_goods_type`}
                                    name={`route_legs[${index}][goods_type_id]`}
                                    label="Goods Type"
                                    options={goodsTypes.map((gt) => ({
                                        id: gt.id,
                                        label: gt.name,
                                    }))}
                                    value={leg.goods_type_id}
                                    disabled={leg.is_empty_leg}
                                    onValueChange={(nextId) =>
                                        updateLeg(index, {
                                            goods_type_id: nextId,
                                        })
                                    }
                                    required={!leg.is_empty_leg}
                                    clearable={false}
                                    placeholder="Search and select goods..."
                                    emptyMessage="No goods types available."
                                    error={
                                        errors[
                                            `route_legs.${index}.goods_type_id`
                                        ]
                                    }
                                    addAction={
                                        canQuickCreateCatalogues &&
                                        onQuickCreateCatalogue &&
                                        !leg.is_empty_leg
                                            ? {
                                                  label: 'Add',
                                                  onClick: () =>
                                                      onQuickCreateCatalogue(
                                                          'goods',
                                                          (id) =>
                                                              updateLeg(index, {
                                                                  goods_type_id:
                                                                      id,
                                                              }),
                                                      ),
                                              }
                                            : undefined
                                    }
                                />
                                <GoodsHsnField
                                    id={`leg_${index}_hsn`}
                                    hsnCode={masterHsnCode(
                                        goodsTypes,
                                        leg.goods_type_id,
                                    )}
                                />
                            </div>

                            {/* 2. Goods Value (₹) */}
                            <div className="trf-lf">
                                <div className="trf-field-head">
                                    <label
                                        htmlFor={`leg_${index}_goods_value`}
                                        className="trf-lf__lbl"
                                    >
                                        Goods Value
                                    </label>
                                </div>
                                <div className="trf-num-field trf-num-field--prefix">
                                    <span className="trf-num-field__prefix">
                                        ₹
                                    </span>
                                    <input
                                        id={`leg_${index}_goods_value`}
                                        name={`route_legs[${index}][goods_value]`}
                                        type="text"
                                        inputMode="decimal"
                                        placeholder="0.00"
                                        disabled={leg.is_empty_leg}
                                        value={leg.goods_value}
                                        onChange={(e) =>
                                            updateLeg(index, {
                                                goods_value:
                                                    sanitizeDecimalDraft(
                                                        e.target.value,
                                                    ),
                                            })
                                        }
                                        onBlur={(e) =>
                                            updateLeg(index, {
                                                goods_value:
                                                    normalizeEditableDecimal(
                                                        e.target.value,
                                                        2,
                                                    ),
                                            })
                                        }
                                        className="trf-input"
                                    />
                                </div>
                            </div>

                            {/* 3. No. of Units */}
                            <div className="trf-lf">
                                <div className="trf-field-head">
                                    <label
                                        htmlFor={`leg_${index}_package_count`}
                                        className="trf-lf__lbl"
                                    >
                                        No. of Units
                                    </label>
                                </div>
                                <input
                                    id={`leg_${index}_package_count`}
                                    name={`route_legs[${index}][package_count]`}
                                    type="text"
                                    inputMode="numeric"
                                    placeholder="0"
                                    disabled={leg.is_empty_leg}
                                    value={leg.package_count}
                                    onChange={(e) => {
                                        const digits = e.target.value.replace(
                                            /\D/g,
                                            '',
                                        );
                                        updateLeg(index, {
                                            package_count: digits,
                                        });
                                    }}
                                    className="trf-input"
                                />
                            </div>

                            {/* 4. Weight (Ton)* */}
                            <div className="trf-lf">
                                <div className="trf-field-head">
                                    <label
                                        htmlFor={`leg_${index}_actual_weight`}
                                        className="trf-lf__lbl"
                                    >
                                        Weight (Ton)
                                        {!leg.is_empty_leg && (
                                            <span className="trf-pf__req">
                                                *
                                            </span>
                                        )}
                                    </label>
                                </div>
                                <input
                                    id={`leg_${index}_actual_weight`}
                                    type="text"
                                    inputMode="decimal"
                                    placeholder="0"
                                    disabled={leg.is_empty_leg}
                                    value={leg.actual_weight}
                                    onChange={(e) => {
                                        const wt = sanitizeDecimalDraft(
                                            e.target.value,
                                        );
                                        const updated = syncRoundTripLegGoods(
                                            leg,
                                            {
                                                actual_weight: wt,
                                                charged_weight: wt,
                                            },
                                            'match_actual',
                                        );
                                        onChangeLegs(
                                            legs.map((l, idx) =>
                                                idx === index ? updated : l,
                                            ),
                                        );
                                    }}
                                    onBlur={(e) => {
                                        const wt = normalizeEditableDecimal(
                                            e.target.value,
                                            3,
                                        );
                                        const updated = syncRoundTripLegGoods(
                                            leg,
                                            {
                                                actual_weight: wt,
                                                charged_weight: wt,
                                            },
                                            'match_actual',
                                        );
                                        onChangeLegs(
                                            legs.map((l, idx) =>
                                                idx === index ? updated : l,
                                            ),
                                        );
                                    }}
                                    className="trf-input"
                                />
                                <InputError
                                    message={
                                        errors[
                                            `route_legs.${index}.actual_weight`
                                        ]
                                    }
                                />
                            </div>

                            {/* 5. Rate (₹/Ton) */}
                            <div className="trf-lf">
                                <div className="trf-field-head">
                                    <label
                                        htmlFor={`leg_${index}_rate`}
                                        className="trf-lf__lbl"
                                    >
                                        Rate (₹/Ton)
                                    </label>
                                </div>
                                <input
                                    id={`leg_${index}_rate`}
                                    type="text"
                                    inputMode="decimal"
                                    placeholder="0.00"
                                    disabled={
                                        leg.is_empty_leg ||
                                        !useRate ||
                                        !mayViewFreight
                                    }
                                    value={
                                        useRate && mayViewFreight
                                            ? leg.freight_rate === '0'
                                                ? ''
                                                : leg.freight_rate
                                            : ''
                                    }
                                    onChange={(e) => {
                                        const r = sanitizeDecimalDraft(
                                            e.target.value,
                                        );
                                        updateLeg(index, {
                                            freight_rate: r || '0',
                                        });
                                    }}
                                    onBlur={(e) => {
                                        const r = normalizeEditableDecimal(
                                            e.target.value,
                                            2,
                                        );
                                        updateLeg(index, {
                                            freight_rate: r || '0',
                                        });
                                    }}
                                    className="trf-input"
                                />
                            </div>

                            {/* 6. Freight (₹)* with Use Rate Switch */}
                            <div className="trf-lf trf-lf--freight">
                                <div className="trf-field-head">
                                    <label
                                        htmlFor={`leg_${index}_freight`}
                                        className="trf-lf__lbl"
                                    >
                                        Freight (₹)
                                        {!leg.is_empty_leg && (
                                            <span className="trf-pf__req">
                                                *
                                            </span>
                                        )}
                                    </label>
                                    {!leg.is_empty_leg ? (
                                        <button
                                            type="button"
                                            className={cn(
                                                'trf-switch-pill',
                                                useRate && 'is-on',
                                            )}
                                            onClick={() => {
                                                if (useRate) {
                                                    const computed =
                                                        computeFreightPreview(
                                                            leg,
                                                        ) ?? 0;
                                                    updateLeg(index, {
                                                        freight_rate_type:
                                                            'fixed_amount',
                                                        freight_rate:
                                                            computed > 0
                                                                ? computed.toFixed(
                                                                      2,
                                                                  )
                                                                : '0',
                                                    });
                                                } else {
                                                    const wt =
                                                        parseNumeric(
                                                            leg.actual_weight,
                                                        ) ?? 0;
                                                    const curTotal =
                                                        parseNumeric(
                                                            leg.freight_rate,
                                                        ) ?? 0;
                                                    const impliedRate =
                                                        wt > 0 && curTotal > 0
                                                            ? (
                                                                  curTotal / wt
                                                              ).toFixed(2)
                                                            : '0';
                                                    updateLeg(index, {
                                                        freight_rate_type:
                                                            'per_charged_weight',
                                                        freight_rate:
                                                            impliedRate,
                                                    });
                                                }
                                            }}
                                        >
                                            <span className="trf-switch-pill__track">
                                                <span className="trf-switch-pill__thumb" />
                                            </span>
                                            <span>Use Rate</span>
                                        </button>
                                    ) : null}
                                </div>
                                <div className="trf-num-field trf-num-field--prefix">
                                    <span className="trf-num-field__prefix">
                                        ₹
                                    </span>
                                    <input
                                        id={`leg_${index}_freight`}
                                        type="text"
                                        inputMode="decimal"
                                        disabled={
                                            leg.is_empty_leg ||
                                            useRate ||
                                            !mayViewFreight
                                        }
                                        value={
                                            !mayViewFreight
                                                ? 'Restricted'
                                                : leg.is_empty_leg
                                                  ? '0'
                                                  : useRate
                                                    ? legFreight > 0
                                                        ? String(
                                                              Math.round(
                                                                  legFreight *
                                                                      100,
                                                              ) / 100,
                                                          )
                                                        : '0'
                                                    : leg.freight_rate === '0'
                                                      ? ''
                                                      : leg.freight_rate
                                        }
                                        onChange={(e) => {
                                            if (!useRate) {
                                                const f = sanitizeDecimalDraft(
                                                    e.target.value,
                                                );
                                                updateLeg(index, {
                                                    freight_rate: f || '0',
                                                });
                                            }
                                        }}
                                        onBlur={(e) => {
                                            if (!useRate) {
                                                const f =
                                                    normalizeEditableDecimal(
                                                        e.target.value,
                                                        2,
                                                    );
                                                updateLeg(index, {
                                                    freight_rate: f || '0',
                                                });
                                            }
                                        }}
                                        placeholder="0"
                                        className="trf-input"
                                    />
                                </div>
                                <InputError
                                    message={
                                        errors[
                                            `route_legs.${index}.freight_rate`
                                        ]
                                    }
                                />
                            </div>
                        </div>
                    </div>

                    {/* Bottom Meta Strip: E-Way Bill · Expiry · KM/LTR · Distance */}
                    <EwaybillLookup
                        ewbNumber={leg.ewaybill_no}
                        validUntil={leg.ewaybill_expiry}
                        onApply={(dates) => {
                            if (dates.valid_until) {
                                updateLeg(index, {
                                    ewaybill_expiry: dates.valid_until,
                                });
                            }
                        }}
                    >
                        {({ fetchButton, panel }) => (
                            <div className="space-y-2">
                                <div className="trf-leg__meta">
                                    <div className="trf-leg__meta-group">
                                        <label className="trf-leg__meta-inline">
                                            <span>E-Way Bill:</span>
                                            <input
                                                type="text"
                                                placeholder="Optional"
                                                disabled={leg.is_empty_leg}
                                                name={`route_legs[${index}][ewaybill_no]`}
                                                value={leg.ewaybill_no}
                                                onChange={(e) =>
                                                    updateLeg(index, {
                                                        ewaybill_no:
                                                            e.target.value,
                                                    })
                                                }
                                                className="trf-meta-input w-28"
                                            />
                                            {leg.is_empty_leg
                                                ? null
                                                : fetchButton}
                                        </label>
                                        <label className="trf-leg__meta-inline">
                                            <span>Expiry:</span>
                                            <input
                                                type="date"
                                                disabled={leg.is_empty_leg}
                                                name={`route_legs[${index}][ewaybill_expiry]`}
                                                value={leg.ewaybill_expiry}
                                                onChange={(e) =>
                                                    updateLeg(index, {
                                                        ewaybill_expiry:
                                                            e.target.value,
                                                    })
                                                }
                                                className="trf-meta-input w-34"
                                            />
                                        </label>
                                    </div>
                                    <div className="trf-leg__meta-group">
                                        <label className="trf-leg__meta-inline">
                                            <span>KM/LTR:</span>
                                            <input
                                                type="text"
                                                inputMode="decimal"
                                                placeholder="0"
                                                name={`route_legs[${index}][expected_mileage_km_per_liter]`}
                                                value={
                                                    leg.expected_mileage_km_per_liter
                                                }
                                                onChange={(e) =>
                                                    updateLeg(index, {
                                                        expected_mileage_km_per_liter:
                                                            sanitizeDecimalDraft(
                                                                e.target.value,
                                                            ),
                                                    })
                                                }
                                                onBlur={(e) =>
                                                    updateLeg(index, {
                                                        expected_mileage_km_per_liter:
                                                            normalizeEditableDecimal(
                                                                e.target.value,
                                                                2,
                                                            ),
                                                    })
                                                }
                                                className="trf-meta-input w-16"
                                            />
                                        </label>
                                        <label className="trf-leg__meta-inline">
                                            <span>Distance:</span>
                                            <input
                                                id={`leg_${index}_distance`}
                                                type="text"
                                                inputMode="decimal"
                                                placeholder="0"
                                                name={`route_legs[${index}][distance_km]`}
                                                value={leg.distance_km}
                                                onChange={(e) =>
                                                    updateLeg(index, {
                                                        distance_km:
                                                            sanitizeDecimalDraft(
                                                                e.target.value,
                                                            ),
                                                    })
                                                }
                                                onBlur={(e) =>
                                                    updateLeg(index, {
                                                        distance_km:
                                                            normalizeEditableDecimal(
                                                                e.target.value,
                                                                1,
                                                            ),
                                                    })
                                                }
                                                className="trf-meta-input w-20"
                                            />
                                            <span>KM</span>
                                        </label>
                                    </div>
                                </div>
                                {panel}
                            </div>
                        )}
                    </EwaybillLookup>
                </div>
            </div>
        );
    };

    const minLegsToDelete = tripType === 'one_way' ? 1 : 2;

    return (
        <section
            className="lrf-section ownfleet-legacy-root"
            data-testid={
                tripType === 'one_way'
                    ? 'ownfleet-one-way-section'
                    : 'ownfleet-round-trip-section'
            }
        >
            {/* Hidden lead LR compatibility inputs */}
            <input type="hidden" name="from_station_id" value={firstFrom} />
            <input type="hidden" name="to_station_id" value={firstTo} />
            <input
                type="hidden"
                name="consignor_party_id"
                value={legs[0]?.consignor_party_id ?? ''}
            />
            <input
                type="hidden"
                name="consignee_party_id"
                value={legs[0]?.consignee_party_id ?? ''}
            />

            {/* Green Section 2 Header */}
            <div className="lrf-section__head lrf-section__head--green">
                <div className="lrf-section__head-left">
                    <div
                        className="lrf-step-num lrf-step-num--green"
                        aria-hidden
                    >
                        2
                    </div>
                    <div>
                        <div className="flex flex-wrap items-center gap-2">
                            <h2 className="lrf-section__title">
                                Route &amp; Stops
                            </h2>
                            <span
                                className={cn(
                                    'trf-route-type-badge',
                                    tripType === 'round_trip'
                                        ? 'trf-route-type-badge--round'
                                        : 'trf-route-type-badge--oneway',
                                )}
                            >
                                {tripType === 'round_trip' ? (
                                    <>
                                        <RotateCcw className="size-3" />
                                        Round trip
                                    </>
                                ) : (
                                    <>
                                        <Route className="size-3" />
                                        One way
                                    </>
                                )}
                            </span>
                        </div>
                        <p className="lrf-section__desc">
                            Add stops, then return to source or continue to
                            destination
                        </p>
                    </div>
                </div>

                <div className="lrf-section__head-right">
                    <div className="trf-route-actions">
                        <button
                            type="button"
                            disabled={returnDisabled}
                            onClick={handleReturnToSource}
                            data-testid="round-trip-return-to-source"
                            className="trf-head-btn trf-head-btn--ghost"
                        >
                            <CornerDownLeft className="size-3.5" aria-hidden />
                            <span>Return to source</span>
                        </button>
                        <button
                            type="button"
                            onClick={handleAddStop}
                            data-testid="round-trip-add-stop"
                            className="trf-head-btn trf-head-btn--solid"
                        >
                            <Plus className="size-3.5" aria-hidden />
                            <span>Add stop</span>
                        </button>
                    </div>
                </div>
            </div>

            <div className="lrf-section__body">
                <InputError message={errors.route_legs} className="mb-2" />

                <div className="trf-route-board">
                    {legs.map((leg, index) => {
                        const isFirst = index === 0;
                        const isLast = index === legs.length - 1;
                        const isReturnLockedToOrigin =
                            tripType === 'round_trip' && isLast;
                        const stopStationValue = isReturnLockedToOrigin
                            ? (legs[0]?.from_station_id ?? '')
                            : leg.to_station_id;

                        return (
                            <div
                                key={leg._key}
                                className={cn(
                                    'trf-route-group',
                                    isFirst
                                        ? 'trf-route-group--primary'
                                        : 'trf-route-group--stop',
                                )}
                            >
                                {/* Left Rail: Source + Stop N */}
                                <div className="trf-route-group__left">
                                    {isFirst ? (
                                        <div className="trf-route-station trf-route-station--home">
                                            <div className="trf-route-board__rail">
                                                <div className="trf-route-board__dot">
                                                    <Home
                                                        className="size-3.5"
                                                        aria-hidden
                                                    />
                                                </div>
                                                <div className="trf-route-board__line" />
                                            </div>
                                            <div className="trf-route-board__station">
                                                {renderStationSelect(
                                                    'leg_0_from_station',
                                                    undefined,
                                                    'Source',
                                                    leg.from_station_id,
                                                    handleSourceStationChange,
                                                    false,
                                                    canQuickCreateStations &&
                                                        onQuickCreateStation
                                                        ? () =>
                                                              onQuickCreateStation(
                                                                  (id) =>
                                                                      handleSourceStationChange(
                                                                          id,
                                                                      ),
                                                              )
                                                        : undefined,
                                                )}
                                                <InputError
                                                    message={
                                                        errors[
                                                            'route_legs.0.from_station_id'
                                                        ]
                                                    }
                                                />
                                            </div>
                                        </div>
                                    ) : null}

                                    {/* Stop N node */}
                                    <div className="trf-route-station trf-route-station--stop">
                                        <div className="trf-route-board__rail">
                                            {!isFirst ? (
                                                <div className="trf-route-board__line trf-route-board__line--lead" />
                                            ) : null}
                                            <div
                                                className={cn(
                                                    'trf-route-board__dot',
                                                    leg.is_empty_leg &&
                                                        'trf-route-board__dot--empty',
                                                )}
                                            >
                                                {index + 1}
                                            </div>
                                            {!isLast ? (
                                                <div className="trf-route-board__line" />
                                            ) : null}
                                        </div>

                                        <div className="trf-route-board__station">
                                            {!isFirst &&
                                            legs.length > minLegsToDelete ? (
                                                <div className="mb-1 flex justify-end">
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            removeLeg(index)
                                                        }
                                                        data-testid={`round-trip-remove-${index}`}
                                                        className="trf-leg__station-clear"
                                                        title={`Remove Stop ${index + 1}`}
                                                    >
                                                        <X
                                                            className="size-3"
                                                            aria-hidden
                                                        />
                                                    </button>
                                                </div>
                                            ) : null}
                                            {renderStationSelect(
                                                `leg_${index}_to_station`,
                                                isReturnLockedToOrigin
                                                    ? undefined
                                                    : `route_legs[${index}][to_station_id]`,
                                                `Stop ${index + 1}`,
                                                stopStationValue,
                                                (val) =>
                                                    updateLeg(index, {
                                                        to_station_id: val,
                                                    }),
                                                isReturnLockedToOrigin,
                                                canQuickCreateStations &&
                                                    onQuickCreateStation &&
                                                    !isReturnLockedToOrigin
                                                    ? () =>
                                                          onQuickCreateStation(
                                                              (id) =>
                                                                  updateLeg(
                                                                      index,
                                                                      {
                                                                          to_station_id:
                                                                              id,
                                                                      },
                                                                  ),
                                                          )
                                                    : undefined,
                                            )}
                                            <InputError
                                                message={
                                                    errors[
                                                        `route_legs.${index}.to_station_id`
                                                    ]
                                                }
                                            />
                                        </div>
                                    </div>
                                </div>

                                {/* Right Column: Stop Card */}
                                <div className="trf-route-group__right">
                                    {renderStopCard(leg, index)}
                                </div>
                            </div>
                        );
                    })}

                    {/* Bottom full-width dashed "+ Add stop" bar matching legacy */}
                    <button
                        type="button"
                        onClick={handleAddStop}
                        className="trf-add-stop-row"
                    >
                        <Plus className="size-3.5" aria-hidden />
                        <span>Add stop</span>
                    </button>
                </div>
            </div>
        </section>
    );
}
